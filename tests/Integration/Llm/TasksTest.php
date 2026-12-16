<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Llm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Pramnos\Llm\CallLog;
use Pramnos\Llm\Chat\BaseAssistant;
use Pramnos\Llm\Chat\Conversations;
use Pramnos\Llm\Chat\Routines;
use Pramnos\Llm\Chat\Scope;
use Pramnos\Llm\Chat\TaskPolicy;
use Pramnos\Llm\Chat\TaskReminder;
use Pramnos\Llm\Chat\TaskRunTask;
use Pramnos\Tests\Unit\Llm\LlmTestCase;

/**
 * Scheduled AI tasks beyond a question asked again: reminders, one-offs, the nth weekday of a
 * month, runs claimed so none runs twice, runs queued, a history of runs, failures that pause, a
 * maker who may no longer run one, and a member's tasks handed to another — on MySQL and
 * PostgreSQL.
 *
 * What a routine already did is held by RoutinesAsksConsentTest, which runs unchanged.
 */
#[CoversClass(Routines::class)]
#[CoversClass(Conversations::class)]
#[CoversClass(TaskPolicy::class)]
#[CoversClass(TaskReminder::class)]
#[CoversClass(TaskRunTask::class)]
class TasksTest extends LlmTestCase
{
    use ChatDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('llm_openai_api_key', 'sk-test');
        RanPolicy::$ran = [];
        RanPolicy::$allowed = true;
    }

    protected function tearDown(): void
    {
        $this->disconnectDatabase();
        parent::tearDown();
    }

    /** Tasks over a conversation service, with deliveries recorded rather than sent. */
    private function tasks(?BaseAssistant $assistant = null, ?\Pramnos\Queue\QueueManager $queue = null): RecordingTasks
    {
        return new RecordingTasks(new Conversations($assistant ?? new BaseAssistant()), $queue);
    }

    /** Make a task due a minute ago. */
    private function due(int $routineId): void
    {
        $this->db->queryBuilder()->table('pramnos.ai_routines')->where('routine_id', $routineId)
            ->update(['next_run_at' => CallLog::instant(time() - 60)]);
    }

    /**
     * A row as an installation holds it from before kinds existed — only the original columns
     * written — runs as it did: asked into its owner's conversation, told, its next run moved on;
     * and now its run is kept in the history.
     */
    #[DataProvider('databases')]
    public function testARoutineOfTheOlderShapeRunsAsItDid(string $type, string $host, int $port): void
    {
        // Arrange — inserted as the older code inserted it
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([[200, self::says('All quiet.')]]);
        $stamp = CallLog::instant(time());
        $this->db->queryBuilder()->table('pramnos.ai_routines')->insert([
            'organization_id' => 3, 'userid' => 7, 'space' => 'chat', 'title' => 'Morning', 'prompt' => 'Anything new?',
            'template' => null, 'cadence' => 'daily', 'at' => '08:00', 'day' => null, 'timezone' => 'Europe/Athens',
            'is_active' => true, 'next_run_at' => CallLog::instant(time() - 60), 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $tasks = $this->tasks();

        // Act
        $claimed = $tasks->runDue(time());
        $task    = $tasks->ownedBy(3, 7)['tasks'][0];

        // Assert
        $this->assertSame(1, $claimed);
        $this->assertSame('ask', $task['kind'], 'the default kind');
        $this->assertSame('user', $task['owner']);
        $this->assertTrue($task['active']);
        $this->assertSame(0, $task['failures']);
        $this->assertGreaterThan(time(), strtotime((string) $task['next_run_at']));
        $this->assertNull($tasks->byId($task['routine_id'])['run_at']);
        $this->assertSame('Morning', $tasks->delivered[0][1]->title, 'told as before');
        $runs = $tasks->runs($task['routine_id']);
        $this->assertSame(['ok', 'All quiet.'], [$runs[0]['status'], $runs[0]['content']]);
        $this->assertSame($task['conversation_id'], $runs[0]['conversation_id']);
    }

    /**
     * A due task is claimed once: a second tick at the same moment finds nothing, and a task
     * claimed by a run still holding it is not claimed again.
     */
    #[DataProvider('databases')]
    public function testADueTaskIsClaimedOnce(string $type, string $host, int $port): void
    {
        // Arrange — runs go to a queue, so claiming is all a tick does
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['task_queue' => true]]);
        $queue = new RecordingQueue();
        $tasks = $this->tasks(null, $queue);
        $made  = $tasks->create(new Scope(7, null), ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);
        $this->due($made['routine_id']);

        // Act
        $first  = $tasks->runDue(time());
        $this->due($made['routine_id']);
        $second = $tasks->runDue(time());

        // Assert — queued once, with what the worker needs; the lease still holds it
        $this->assertSame(1, $first);
        $this->assertSame(0, $second, 'held by the run that claimed it');
        $this->assertCount(1, $queue->tasks);
        $this->assertSame(Routines::TASK, $queue->tasks[0][0]);
        $this->assertSame($made['routine_id'], $queue->tasks[0][1]['routine_id']);
        $this->assertSame([], $this->sent, 'nothing ran in the tick');
        $this->assertNotNull($tasks->byId($made['routine_id'])['next_run_at']);
    }

    /** The worker runs a queued task by id, and frees it; a task gone since is a warning. */
    #[DataProvider('databases')]
    public function testTheWorkerRunsAQueuedTask(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $this->answer([[200, self::says('Done.')]]);
        $made = $this->tasks()->create(new Scope(7, null), ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);
        $item = $this->getMockBuilder(\Pramnos\Queue\QueueItem::class)->disableOriginalConstructor()->getMock();
        $item->payload = json_encode(['routine_id' => $made['routine_id'], 'space' => 'chat']);
        $gone = $this->getMockBuilder(\Pramnos\Queue\QueueItem::class)->disableOriginalConstructor()->getMock();
        $gone->payload = json_encode(['routine_id' => 999999]);
        $task = (new \ReflectionClass(TaskRunTask::class))->newInstanceWithoutConstructor();

        // Act
        $result  = $task->execute($item);
        $missing = $task->execute($gone);

        // Assert
        $this->assertTrue($result);
        $this->assertSame(['warning' => 'The scheduled task is gone.'], $missing);
        $this->assertSame('ok', $this->tasks()->runs($made['routine_id'])[0]['status']);
        $this->assertNull($this->tasks()->byId($made['routine_id'])['last_error']);
        $this->assertStringContainsString((string) $made['routine_id'], $task->getDescription($item));
    }

    /**
     * "Remind me in an hour about the invoice": no model is asked; the owner is told in their own
     * words, with a link to the conversation it was asked in; a one-off is done once it ran.
     */
    #[DataProvider('databases')]
    public function testAReminderIsTheOwnersWordsAndNoModel(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $made  = $tasks->create(new Scope(7, null), ['kind' => 'reminder', 'title' => 'Invoice', 'prompt' => 'Send the invoice to Acme', 'cadence' => 'once', 'in_minutes' => 60, 'conversation_id' => 42]);
        $this->assertEqualsWithDelta(time() + 3600, strtotime((string) $made['next_run_at']), 5);
        $this->due($made['routine_id']);

        // Act
        $tasks->runDue(time());
        $after = $tasks->byId($made['routine_id']);

        // Assert
        $this->assertSame([], $this->sent, 'no model was asked');
        $this->assertInstanceOf(TaskReminder::class, $tasks->delivered[0][1]);
        // The conversation's address — from the site's root, when there is no site address to build it on
        $url = \Pramnos\Http\SiteUrl::to('chat?c=42');
        $this->assertSame(['message' => 'Send the invoice to Acme', 'url' => preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1 ? $url : '/' . ltrim($url, '/')], $tasks->delivered[0][1]->toDatabase(null));
        $this->assertFalse($after['active'], 'a one-off is done');
        $this->assertNull($after['next_run_at']);
        $this->assertSame('Send the invoice to Acme', $tasks->runs($made['routine_id'])[0]['content']);
        // Told from the space it ran in (FW-413): `chat`, which has no app here — the site's devices
        $this->assertSame('', $tasks->delivered[0][1]->pushApp(null));
        $this->configure(['chat' => ['app_url' => 'https://app.example/']]);
        $this->assertSame('chat', $tasks->delivered[0][1]->pushApp(null), 'with an app: the app\'s devices');
        $this->assertSame('https://app.example/', $tasks->delivered[0][1]->toPush(null)['url'], 'and the push opens the app');
    }

    /**
     * A reminder tries the application's own `tellReminder(Scope, object): bool` first — the same
     * hook `askedMorning()` already offers for a morning thought — so a reminder can reach one
     * profile of a shared account or device rather than the account as a whole, with the routine's
     * own partition on the scope it is given. Taking it (`true`) sends no ordinary push beside it;
     * declining (`false`) falls back to the ordinary push, as before the hook existed at all.
     */
    #[DataProvider('databases')]
    public function testAReminderTriesTheApplicationsOwnHookFirst(string $type, string $host, int $port): void
    {
        // Arrange — partition 2's hook takes it; partition 9's declines
        $this->connectDatabase($type, $host, $port);
        $told      = [];
        $assistant = new class ($told) extends BaseAssistant {
            /** @param list<array{0: int, 1: ?int}> $told */
            public function __construct(private array &$told)
            {
            }

            public function tellReminder(Scope $scope, object $notice): bool
            {
                $this->told[] = [$scope->userId, $scope->partition];

                return $scope->partition === 2;
            }
        };
        $tasks  = $this->tasks($assistant);
        $taken  = $tasks->create(new Scope(7, null, 'chat', null, 2), ['kind' => 'reminder', 'title' => 'Pills', 'prompt' => 'Take the morning pills', 'cadence' => 'once', 'in_minutes' => 60]);
        $this->due($taken['routine_id']);

        // Act
        $tasks->runDue(time());

        // Assert — offered, taken, nothing pushed as well
        $this->assertSame([[7, 2]], $told);
        $this->assertSame([], $tasks->delivered, 'taken: no ordinary push beside it');

        // Arrange — a second reminder, a partition the hook declines
        $declined = $tasks->create(new Scope(7, null, 'chat', null, 9), ['kind' => 'reminder', 'title' => 'Water', 'prompt' => 'Drink water', 'cadence' => 'once', 'in_minutes' => 60]);
        $this->due($declined['routine_id']);

        // Act
        $tasks->runDue(time());

        // Assert — offered again, declined, falls back to the ordinary push
        $this->assertSame([[7, 2], [7, 9]], $told);
        $this->assertCount(1, $tasks->delivered, 'declined: the ordinary push still goes');
        $this->assertSame(7, $tasks->delivered[0][0]);
    }

    /**
     * A one-off at a time is that time on the asker's clock; one already past is refused, and so
     * is a one-off with no time at all.
     */
    #[DataProvider('databases')]
    public function testAOneOffIsOnTheAskersClock(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);

        // Act
        $athens = $tasks->create($scope, ['kind' => 'reminder', 'title' => 'Call', 'prompt' => 'Call Maria', 'cadence' => 'once', 'run_at' => '2030-01-15 17:00', 'timezone' => 'Europe/Athens']);
        $past   = $tasks->create($scope, ['kind' => 'reminder', 'title' => 'Late', 'prompt' => 'x', 'cadence' => 'once', 'run_at' => '2001-01-01 10:00']);
        $none   = $tasks->create($scope, ['kind' => 'reminder', 'title' => 'When', 'prompt' => 'x', 'cadence' => 'once']);
        $kind   = $tasks->create($scope, ['kind' => 'magic', 'title' => 'x', 'prompt' => 'x', 'cadence' => 'daily']);

        // Assert — 17:00 in Athens in winter is 15:00 UTC
        $this->assertSame('2030-01-15 15:00', gmdate('Y-m-d H:i', (int) strtotime((string) $athens['next_run_at'])));
        $this->assertSame('17:00', $athens['at']);
        $this->assertSame('That time has passed: give one still to come.', $past);
        $this->assertStringStartsWith('A one-off needs when', $none);
        $this->assertStringStartsWith('A task is a question asked again', $kind);
    }

    /** The nth weekday of a month — the second Tuesday, the last Friday — and what it refuses. */
    #[DataProvider('databases')]
    public function testTheNthWeekdayOfAMonth(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $after = (int) strtotime('2026-10-15 12:00 UTC');

        // Act
        $secondTuesday = Routines::nextFor(['cadence' => 'monthly_weekday', 'at' => '09:00', 'day' => 2, 'nth' => 2, 'timezone' => 'UTC'], $after);
        $lastFriday    = Routines::nextFor(['cadence' => 'monthly_weekday', 'at' => '18:30', 'day' => 5, 'nth' => 5, 'timezone' => 'Europe/Athens'], $after);
        $bad           = $this->tasks()->create(new Scope(7, null), ['title' => 'x', 'prompt' => 'x', 'cadence' => 'monthly_weekday', 'at' => '09:00', 'day' => 9, 'nth' => 2]);
        $made          = $this->tasks()->create(new Scope(7, null), ['title' => 'Board', 'prompt' => 'Summarise the month', 'cadence' => 'monthly_weekday', 'at' => '09:00', 'day' => 2, 'nth' => 1]);

        // Assert — the 13th of October has passed, so November's; the 30th is October's last Friday
        $this->assertSame('2026-11-10 09:00 Tue', gmdate('Y-m-d H:i D', (int) $secondTuesday));
        $this->assertSame('2026-10-30 18:30', (new \DateTimeImmutable('@' . $lastFriday))->setTimezone(new \DateTimeZone('Europe/Athens'))->format('Y-m-d H:i'));
        $this->assertStringStartsWith('Monthly on a weekday needs', $bad);
        $this->assertSame([2, 1], [$made['day'], $made['nth']]);
        $this->assertSame('Tue', gmdate('D', (int) strtotime((string) $made['next_run_at'])));
    }

    /**
     * Failures in a row pause a task at the limit and say so; a success in between starts the
     * count again; resuming starts it again too.
     */
    #[DataProvider('databases')]
    public function testFailuresInARowPause(string $type, string $host, int $port): void
    {
        // Arrange — an assistant whose plan refuses every run
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $refusing = $this->tasks(new NoRoutines());
        $scope    = new Scope(7, null);
        $made     = $this->tasks()->create($scope, ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);

        // Act
        for ($i = 0; $i < 3; $i++) {
            $refusing->run($refusing->byId($made['routine_id']), time());
        }
        $after   = $refusing->byId($made['routine_id']);
        $resumed = $this->tasks()->setActive($scope, $made['routine_id'], true);

        // Assert
        $this->assertFalse($after['active'], 'paused at the third');
        $this->assertSame(3, $after['failures']);
        $this->assertStringContainsString('paused after 3 failures in a row', $refusing->delivered[2][1]->why);
        $this->assertStringNotContainsString('paused', $refusing->delivered[1][1]->why, 'not before');
        $this->assertTrue($resumed);
        $this->assertSame(0, $this->tasks()->byId($made['routine_id'])['failures']);
        $this->assertCount(3, $this->tasks()->runs($made['routine_id']));
    }

    /**
     * A task whose maker may no longer run it is paused and its maker told, before anything runs;
     * and the policy hears of every run, a hook that throws included.
     */
    #[DataProvider('databases')]
    public function testThePolicyDecidesAndHears(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['task_policy' => RanPolicy::class, 'routine_notification' => CapturedNotice::class]]);
        $this->answer([[200, self::says('Fine.')]]);
        $tasks = $this->tasks();
        $made  = $tasks->create(new Scope(7, 3), ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00', 'timezone' => 'Pacific/Auckland']);

        // Act — a run heard; then the maker left the organisation
        $tasks->run($tasks->byId($made['routine_id']), (int) strtotime('2026-10-15 23:30 UTC'));
        RanPolicy::$allowed = false;
        $refused = $tasks->run($tasks->byId($made['routine_id']), time());

        // Assert
        $this->assertSame([$made['routine_id']], array_column(RanPolicy::$ran, 'routine_id'), 'heard once: the refused run never ran');
        $this->assertSame('ok', RanPolicy::$ran[0]['status']);
        $this->assertStringContainsString('run on Friday 16 October 2026', self::spoken($this->sent[0])[0]['content'], 'the day on the owner\'s clock, not UTC\'s');
        $this->assertFalse($refused['ok']);
        $this->assertFalse($tasks->byId($made['routine_id'])['active']);
        $this->assertSame('It was paused: you may no longer run it here.', end($tasks->delivered)[1]->why);
    }

    /**
     * A member's tasks in an organisation go to another: each keeps its schedule, not its
     * conversation; one the new owner may not run stays paused, saying why; the leaver's
     * subscriptions go; the new owner is told. Another organisation's are untouched.
     */
    #[DataProvider('databases')]
    public function testAMembersTasksGoToAnother(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $mine  = $tasks->create(new Scope(7, 3), ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00', 'conversation_id' => 5]);
        $other = $tasks->create(new Scope(7, 4), ['title' => 'Elsewhere', 'prompt' => 'x', 'cadence' => 'daily', 'at' => '09:00']);
        $this->db->queryBuilder()->table('pramnos.ai_task_subscriptions')->insert(['routine_id' => $mine['routine_id'], 'userid' => 7, 'email' => false]);
        $listed = $tasks->ownedBy(3, 7);

        // Act
        $result = $tasks->transfer(3, 7, 8);
        $moved  = $tasks->byId($mine['routine_id']);

        // Assert
        $this->assertSame([$mine['routine_id']], array_column($listed['tasks'], 'routine_id'));
        $this->assertSame([$mine['routine_id']], $listed['subscriptions']);
        $this->assertSame(['moved' => [$mine['routine_id']], 'paused' => []], $result);
        $this->assertSame([8, null, '08:00'], [$moved['userid'], $moved['conversation_id'], $moved['at']]);
        $this->assertSame(7, $tasks->byId($other['routine_id'])['userid'], 'another organisation\'s stays');
        $this->assertSame([], $tasks->ownedBy(3, 7)['subscriptions'], 'subscriptions are not passed on');
        $this->assertSame(8, end($tasks->delivered)[0]);
        $this->assertSame('A scheduled task was passed to you.', end($tasks->delivered)[1]->toDatabase(null)['message']);

        // A new owner the plan refuses: theirs, but paused
        $refusing = $this->tasks(new NoRoutines());
        $back     = $refusing->transfer(3, 8, 7);
        $this->assertSame([$mine['routine_id'] => 'Not on this plan.'], $back['paused']);
        $this->assertFalse($refusing->byId($mine['routine_id'])['active']);
    }

    /**
     * The model schedules a reminder in the conversation it was asked in, once, an hour on; asked
     * the same again, the tool refuses with the id of the one there is; it changes that one's time
     * and pauses and resumes it; it lists what there is; and it cancels by id.
     */
    #[DataProvider('databases')]
    public function testTheModelManagesTasksThroughItsTools(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);
        $tools = $tasks->toolsFor($scope, 'Europe/Athens', 42);

        // Act — scheduled, then asked for again
        $made  = $tools['schedule_task']['run'](['kind' => 'reminder', 'title' => 'Invoice', 'prompt' => 'Send the invoice to Acme', 'cadence' => 'once', 'in_minutes' => 60]);
        $again = $tools['schedule_task']['run'](['kind' => 'reminder', 'title' => 'invoice', 'prompt' => 'something else', 'cadence' => 'once', 'in_minutes' => 30]);
        $daily = $tools['schedule_task']['run'](['kind' => 'ask', 'title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '8:00']);
        $twice = $tools['schedule_task']['run'](['kind' => 'ask', 'title' => 'Other name', 'prompt' => 'report', 'cadence' => 'daily', 'at' => '08:00']);
        // A reminder asked for with no kind — as one model sent it — is refused, not made a question
        $kindless = $tools['schedule_task']['run'](['title' => 'Test', 'prompt' => 'Δοκιμή reminder', 'cadence' => 'once', 'in_minutes' => 2]);
        $id    = (int) preg_replace('/\D.*$/s', '', substr($made, strlen('Scheduled as task ')));
        $where = $tasks->byId($id)['conversation_id'];
        $moved = $tools['update_scheduled_task']['run'](['routine_id' => $id, 'in_minutes' => 120, 'cadence' => 'once']);
        $pause = $tools['update_scheduled_task']['run'](['routine_id' => $id, 'active' => false]);
        $back  = $tools['update_scheduled_task']['run'](['routine_id' => $id, 'active' => true, 'title' => 'Invoice to Acme']);
        $list  = json_decode($tools['list_scheduled_tasks']['run']([]), true);
        $gone  = $tools['cancel_scheduled_task']['run'](['routine_id' => $id]);

        // Assert
        $this->assertStringStartsWith('Scheduled as task ' . $id . '. Next run: ', $made);
        $this->assertSame(42, $where, 'it leads back to where it was asked');
        $this->assertStringStartsWith('Error: task ' . $id . ' ("Invoice") already does this', $again);
        $this->assertStringStartsWith('Scheduled as task ', $daily);
        $this->assertStringStartsWith('Error: say which kind', $kindless);
        $this->assertSame(['kind', 'title', 'prompt', 'cadence'], $tools['schedule_task']['parameters']['required']);
        $this->assertStringContainsString('already does this', $twice, 'the same words at the same time, under another name');
        $this->assertStringStartsWith('Task ' . $id . ' changed. Next run: ', $moved);
        $this->assertSame('Task ' . $id . ' changed. It is paused.', $pause);
        $this->assertStringStartsWith('Task ' . $id . ' changed. Next run: ', $back);
        $this->assertSame(['reminder', 'Invoice to Acme', true], [$list[0]['kind'], $list[0]['title'], $list[0]['active']]);
        $this->assertArrayHasKey('last_error', $list[0]);
        $this->assertSame('Deleted.', $gone);
        $this->assertSame('Error: there is no such task.', $tools['cancel_scheduled_task']['run'](['routine_id' => $id]));
    }

    /**
     * A reminder asked for in the first question of a conversation leads back to it: the
     * conversation exists only once the question is answered, and the task the model made during
     * the answer is given its id then. A task made elsewhere with no conversation is left alone.
     */
    #[DataProvider('databases')]
    public function testAReminderInANewConversationLeadsBackToIt(string $type, string $host, int $port): void
    {
        // Arrange — a task of another turn, with no conversation, that must stay so
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $other = $tasks->create(new Scope(7, null), ['kind' => 'reminder', 'title' => 'Other', 'prompt' => 'x', 'cadence' => 'once', 'in_minutes' => 30]);
        $this->answer([
            [200, self::calls([['schedule_task', ['kind' => 'reminder', 'title' => 'Test', 'prompt' => 'Δοκιμή reminder', 'cadence' => 'once', 'in_minutes' => 2]]])],
            [200, self::says('Θα σου το θυμίσω.')],
        ]);

        // Act
        $answer = (new Conversations(new BaseAssistant()))->as(new Scope(7, null))->ask(null, 'Θύμισέ μου σε 2 λεπτά: Δοκιμή reminder');
        $made   = array_values(array_filter($tasks->ownedBy(null, 7)['tasks'], static fn (array $t): bool => $t['title'] === 'Test'));

        // Assert
        $this->assertTrue($answer['ok']);
        $this->assertSame('reminder', $made[0]['kind']);
        $this->assertSame($answer['conversation_id'], $made[0]['conversation_id'], 'linked to the conversation it was asked in');
        $this->assertNull($tasks->byId($other['routine_id'])['conversation_id'], 'another turn\'s task untouched');
        $this->assertSame(0, $tasks->linkMade(5), 'nothing this instance made');
    }

    /** What a change refuses: no such task, an unknown cadence, a bad time, a time already gone, a plan that will not resume it. */
    #[DataProvider('databases')]
    public function testWhatAChangeRefuses(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);
        $made  = $tasks->create($scope, ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);
        $tasks->setActive($scope, $made['routine_id'], false);

        // Act & Assert
        $this->assertSame('There is no such task.', $tasks->update($scope, 999999, ['title' => 'x']));
        $this->assertStringStartsWith('There is no such cadence', $tasks->update($scope, $made['routine_id'], ['cadence' => 'hourly']));
        $this->assertSame('The time is HH:MM, for example 08:00.', $tasks->update($scope, $made['routine_id'], ['at' => '25:00']));
        $this->assertSame('That time has passed: give one still to come.', $tasks->update($scope, $made['routine_id'], ['cadence' => 'once', 'run_at' => '2001-01-01 10:00', 'active' => true]));
        $this->assertSame('Not on this plan.', $this->tasks(new NoRoutines())->update($scope, $made['routine_id'], ['active' => true]));
        $this->assertSame([], $this->tasks(new NoRoutines())->toolsFor($scope, 'UTC', null), 'a plan with nothing scheduled offers no tools');
        $kept = $tasks->update($scope, $made['routine_id'], ['prompt' => 'A fuller report']);
        $this->assertSame(['A fuller report', false, null], [$kept['prompt'], $kept['active'], $kept['next_run_at']]);
    }

    /**
     * A run of a scheduled question tells its owner with a link to that run's answer, not to the
     * top of a conversation holding every run so far: `m` names the message, the fragment scrolls
     * to it. A run that failed has no answer to open, and links to the conversation as before.
     */
    #[DataProvider('databases')]
    public function testAnAsksNoticeOpensAtItsRun(string $type, string $host, int $port): void
    {
        // Arrange — one run that answers, then one the provider refuses
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([[200, self::says('All quiet.')], [500, ['error' => ['message' => 'down']]]]);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);
        $made  = $tasks->create($scope, ['kind' => 'ask', 'title' => 'Morning', 'prompt' => 'Anything new?', 'cadence' => 'daily', 'at' => '08:00']);
        $this->due($made['routine_id']);

        // Act
        $tasks->runDue(time());
        $answerId = (int) $this->db->queryBuilder()->table('assist.chat_messages')->where('role', 'assistant')
            ->orderBy('message_id', 'desc')->first()->fields['message_id'];
        $this->due($made['routine_id']);
        $tasks->runDue(time());

        // Assert — the answered run's message, by query and by fragment
        $conversationId = (int) $tasks->byId($made['routine_id'])['conversation_id'];
        $this->assertStringEndsWith('?c=' . $conversationId . '&m=' . $answerId . '#pf-chat-m' . $answerId, $tasks->delivered[0][1]->link);
        // The failure: nothing to open at, so the conversation itself.
        $this->assertStringEndsWith('?c=' . $conversationId, $tasks->delivered[1][1]->link);
    }

    /**
     * FW-635: a scheduled run whose numbers its tools still do not bear out after it was written
     * again shows its reader no warning — not the line under the answer, not a notice that it was
     * not reliable — and nothing of it is cut. The numbers are kept for the developers, on the
     * message and on the run (`extra.untraced`). The same for an ask and for a report; a report
     * that judged nothing new tells nobody.
     */
    #[DataProvider('databases')]
    public function testAScheduledRunShowsNoWarningAndKeepsTheUntracedNumbersForDevelopers(string $type, string $host, int $port): void
    {
        // Arrange — a numeric sales tool that returns 43; a model that adds 55 new ones, three times
        // per run: corrected, corrected again by name, then kept (FW-636)
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $invented = array_fill(0, 3, [200, self::says('Yesterday: 43 bookings. Of them 55 new.')]);
        $this->answer([[200, self::calls([['sales', []]])], ...$invented,
            [200, self::calls([['sales', []], ['report_relevance', ['relevant' => false]]])], ...$invented]);
        $assistant = new class extends BaseAssistant {
            /** A numeric tool: what the answer's figures are held to. */
            public function tools(\Pramnos\Llm\Chat\Turn $turn): array
            {
                return ['sales' => ['description' => 'Sales', 'parameters' => ['type' => 'object', 'properties' => []], 'numeric' => true,
                    'run' => static fn (): string => '{"bookings":43}']];
            }
        };
        $tasks  = $this->tasks($assistant);
        $scope  = new Scope(7, null);
        $ask    = $tasks->create($scope, ['kind' => 'ask', 'title' => 'Payments', 'prompt' => 'Yesterday?', 'cadence' => 'daily', 'at' => '08:00']);
        $report = $tasks->create($scope, ['kind' => 'report', 'title' => 'Sales', 'prompt' => 'Yesterday?', 'cadence' => 'daily', 'at' => '08:00', 'notify' => 'relevant']);

        // Act — the ask, then the report
        $this->due($ask['routine_id']);
        $tasks->runDue(time());
        $this->due($report['routine_id']);
        $tasks->runDue(time());

        // Assert — the ask's stored answer, whole, without the line under it; the numbers in extra
        $said = $this->db->queryBuilder()->table('assist.chat_messages')->where('role', 'assistant')
            ->orderBy('message_id', 'desc')->first()->fields;
        $this->assertSame('Yesterday: 43 bookings. Of them 55 new.', (string) $said['content']);
        $this->assertSame(['55'], json_decode((string) $said['extra'], true)['untraced']);
        // The report's run, the same.
        $run = $tasks->runs($report['routine_id'])[0];
        $this->assertSame('Yesterday: 43 bookings. Of them 55 new.', $run['content']);
        $this->assertSame(['55'], $run['extra']['untraced'] ?? json_decode((string) ($run['extra'] ?? '{}'), true)['untraced']);
        // Its owner told of the ask as of any run; the report that judged nothing new, nobody.
        $this->assertSame([[7, true, '']], array_map(static fn (array $d): array => [$d[0], $d[1]->ok, $d[1]->why], $tasks->delivered));
    }

    /**
     * FW-639: a scheduled ask runs with its prompt alone — not its conversation, a summary of it
     * or the last run. Given those, the model copied the last run's layout and way of working, and
     * three runs of the same prompt on the same data gave three different tables. The answers still
     * go into the one conversation, run after run.
     */
    #[DataProvider('databases')]
    public function testAScheduledAskRunsWithItsPromptAlone(string $type, string $host, int $port): void
    {
        // Arrange — summaries on, which folded a run's conversation before
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class, 'summarize' => true]]);
        $this->answer([
            [200, self::says('Monday: all quiet.')],
            [200, self::says('Tuesday: two refunds.')],
            [200, self::says('Wednesday: one refund.')],
        ]);
        $tasks = $this->tasks();
        $made  = $tasks->create(new Scope(7, null), ['kind' => 'ask', 'title' => 'Morning', 'prompt' => 'Anything new?', 'cadence' => 'daily', 'at' => '08:00']);

        // Act
        foreach ([1, 2, 3] as $ignored) {
            $this->due($made['routine_id']);
            $tasks->runDue(time());
        }

        // Assert — three calls, no summary call; the third sent neither earlier run
        $this->assertCount(3, $this->sent);
        $third = json_encode($this->sent[2]['body']['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Anything new?', $third);
        $this->assertStringNotContainsString('Monday: all quiet.', $third);
        $this->assertStringNotContainsString('Tuesday: two refunds.', $third);
        $this->assertStringNotContainsString('Earlier in this conversation', $third);
        // Every run in the one conversation.
        $conversationId = (int) $tasks->byId($made['routine_id'])['conversation_id'];
        $said = (new Conversations(new BaseAssistant()))->as(new Scope(7, null))->find($conversationId)['messages'];
        $this->assertSame(['Monday: all quiet.', 'Tuesday: two refunds.', 'Wednesday: one refund.'],
            array_values(array_column(array_filter($said, static fn (array $m): bool => $m['role'] === 'assistant'), 'content')));
    }

    /**
     * FW-639: in the conversation a task's runs are answered into, the model is told the task's
     * instruction, that a run is given it alone, and that a correction of what the runs give is a
     * change to it — with the tool to make it at hand, not behind the tasks skill. A conversation
     * without a task is told nothing of the kind.
     */
    #[DataProvider('databases')]
    public function testATasksConversationIsToldThatACorrectionChangesItsInstruction(string $type, string $host, int $port): void
    {
        // Arrange — a run, then the person's correction in its conversation; and a conversation of its own
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([
            [200, self::says('Greece: 43.')],
            [200, self::says('Noted.')],
            [200, self::says('Hello.')],
        ]);
        $tasks = $this->tasks();
        $made  = $tasks->create(new Scope(7, null), ['kind' => 'ask', 'title' => 'Sales', 'prompt' => 'Sales by country, as a table', 'cadence' => 'daily', 'at' => '08:00']);
        $this->due($made['routine_id']);
        $tasks->runDue(time());
        $conversationId = (int) $tasks->byId($made['routine_id'])['conversation_id'];
        $chat = (new Conversations(new BaseAssistant()))->as(new Scope(7, null));

        // Act
        $chat->ask($conversationId, 'Add Cyprus too');
        $chat->ask(null, 'Hi');

        // Assert
        $told = json_encode($this->sent[1]['body']['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('[' . $made['routine_id'] . '] \"Sales\": Sales by country, as a table', $told);
        $this->assertStringContainsString('A run is given its instruction alone', $told);
        $this->assertContains('update_scheduled_task', array_column(array_column($this->sent[1]['body']['tools'], 'function'), 'name'));
        $this->assertStringNotContainsString('A run is given its instruction alone', json_encode($this->sent[2]['body']['messages'], JSON_UNESCAPED_UNICODE));
    }

    /**
     * FW-639: an ask made while runs still read their conversation (`needs_rewrite`, set by the
     * migration) has its prompt written again once, standing on its own, from the corrections made
     * there, before its next run — which runs with it. Not again after that. A provider that fails
     * the rewrite leaves it owed, and the run goes on with the prompt it has; a conversation no
     * longer there has nothing to write from, and owes nothing.
     */
    #[DataProvider('databases')]
    public function testAnAskMadeBeforeIsWrittenAgainOnceFromItsConversation(string $type, string $host, int $port): void
    {
        // Arrange — a run and a correction in its conversation; then marked as the migration marks it
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([
            [200, self::says('Greece: 43.')],
            [200, self::says('Noted, Cyprus too.')],
            [400, ['error' => ['message' => 'bad request']]],
            [200, self::says('Old prompt run.')],
            [200, self::says('Sales by country, Greece and Cyprus, as a table')],
            [200, self::says('Greece: 44, Cyprus: 3.')],
            [200, self::says('Greece: 45, Cyprus: 4.')],
            [200, self::says('Gone run.')],
        ]);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);
        $made  = $tasks->create($scope, ['kind' => 'ask', 'title' => 'Sales', 'prompt' => 'Sales by country', 'cadence' => 'daily', 'at' => '08:00']);
        $this->due($made['routine_id']);
        $tasks->runDue(time());
        $conversationId = (int) $tasks->byId($made['routine_id'])['conversation_id'];
        (new Conversations(new BaseAssistant()))->as($scope)->ask($conversationId, 'Add Cyprus too');
        $mark = fn () => $this->db->queryBuilder()->table('pramnos.ai_routines')->where('routine_id', $made['routine_id'])->update(['needs_rewrite' => true]);
        $mark();
        $run  = function () use ($tasks, $made): void {
            $this->due($made['routine_id']);
            $tasks->runDue(time());
        };

        // Act — the rewrite fails; then it is written; then a run with nothing owed
        $run();
        $failed = $tasks->byId($made['routine_id']);
        $run();
        $written = $tasks->byId($made['routine_id']);
        $run();

        // Assert
        $this->assertTrue($failed['needs_rewrite'], 'still owed after the provider failed');
        $this->assertStringContainsString('Sales by country', json_encode($this->sent[3]['body']['messages'], JSON_UNESCAPED_UNICODE), 'the run went on');
        $rewrite = json_encode($this->sent[4]['body']['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertSame(Conversations::STANDALONE, $this->sent[4]['body']['messages'][0]['content'], 'asked to write the instruction again');
        $this->assertStringContainsString('Add Cyprus too', $rewrite, 'written from the corrections');
        $this->assertSame('Sales by country, Greece and Cyprus, as a table', $written['prompt']);
        $this->assertFalse($written['needs_rewrite']);
        $this->assertStringContainsString('Sales by country, Greece and Cyprus, as a table', json_encode($this->sent[5]['body']['messages'], JSON_UNESCAPED_UNICODE), 'the run had the new prompt');
        $this->assertStringContainsString('Sales by country, Greece and Cyprus, as a table', json_encode($this->sent[6]['body']['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertCount(7, $this->sent, 'written once');

        // Act — a conversation deleted: nothing to write from, nothing owed
        $mark();
        $this->db->queryBuilder()->table('assist.chat_messages')->where('conversation_id', $conversationId)->delete();
        $this->db->queryBuilder()->table('assist.chat_conversations')->where('conversation_id', $conversationId)->delete();
        $run();

        // Assert
        $this->assertFalse($tasks->byId($made['routine_id'])['needs_rewrite']);
        $this->assertSame('Sales by country, Greece and Cyprus, as a table', $tasks->byId($made['routine_id'])['prompt']);
    }

    /**
     * A scheduled run may take more rounds than the assistant gives a conversation: at least
     * `Conversations::SCHEDULED_ROUNDS`, or `chat.scheduled_rounds`. Nobody waits on it, and a
     * report that reads many figures needs them; the turn budget bounds its cost. A question asked
     * in the conversation keeps the assistant's own count. And a run's first round must call a
     * tool, where a question of the person's own may answer at once (FW-634).
     */
    #[DataProvider('databases')]
    public function testAScheduledRunHasMoreRoundsThanAConversation(string $type, string $host, int $port): void
    {
        // Arrange — an assistant of two rounds, with one tool
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([
            [200, self::calls([['sales', []]])], [200, self::calls([['sales', []]])], [200, self::says('Done.')],
            [200, self::calls([['sales', []]])], [200, self::says('Done.')],
        ]);
        $assistant = new class extends BaseAssistant {
            /** Two rounds: a tool, then the answer. */
            public function rounds(): int
            {
                return 2;
            }

            /** One read. */
            public function tools(\Pramnos\Llm\Chat\Turn $turn): array
            {
                return ['sales' => ['description' => 'Sales', 'parameters' => ['type' => 'object', 'properties' => []], 'run' => static fn (): string => 'ok']];
            }
        };
        $tasks = $this->tasks($assistant);
        $made  = $tasks->create(new Scope(7, null), ['kind' => 'ask', 'title' => 'Morning', 'prompt' => 'Anything new?', 'cadence' => 'daily', 'at' => '08:00']);

        // Act — the run, then a question of the person's own
        $this->due($made['routine_id']);
        $tasks->runDue(time());
        (new Conversations($assistant))->as(new Scope(7, null))->ask(null, 'And today?');

        // Assert — the run's second round could still call; the conversation's could not
        $this->assertSame('required', $this->sent[0]['body']['tool_choice'], 'a scheduled run reads before it writes (FW-634)');
        $this->assertSame('auto', $this->sent[1]['body']['tool_choice'], 'a scheduled run goes on reading');
        $this->assertSame('auto', $this->sent[3]['body']['tool_choice'], 'a question of the person\'s own may answer at once');
        $this->assertSame('none', $this->sent[4]['body']['tool_choice'], 'a conversation stops at its own count');
    }

    /**
     * FW-633: a conversation a scheduled ask starts — its first run, or a run after its owner
     * deleted the one it had — is called by the task, not by the run's own question ("Scheduled
     * task "…", run on Friday…"), which is what the conversation list then showed.
     */
    #[DataProvider('databases')]
    public function testAConversationARunStartsIsCalledByItsTask(string $type, string $host, int $port): void
    {
        // Arrange — a task with no conversation yet
        $this->connectDatabase($type, $host, $port);
        $this->configure(['chat' => ['routine_notification' => CapturedNotice::class]]);
        $this->answer([[200, self::says('All quiet.')]]);
        $tasks = $this->tasks();
        $made  = $tasks->create(new Scope(7, null), ['kind' => 'ask', 'title' => 'Ανάλυση πληρωμών', 'prompt' => 'Anything new?', 'cadence' => 'daily', 'at' => '08:00']);
        $this->due($made['routine_id']);

        // Act
        $tasks->runDue(time());

        // Assert
        $conversationId = (int) $tasks->byId($made['routine_id'])['conversation_id'];
        $title = $this->db->queryBuilder()->table('assist.chat_conversations')->where('conversation_id', $conversationId)->first()->fields['title'];
        $this->assertSame('Ανάλυση πληρωμών', $title);
    }

    /**
     * An ask becomes a report and a report an ask, by a change like any other — what the model
     * does when asked to "make this a report". A reminder is neither; a shared report has readers
     * and does not become one person's question; an unknown kind is refused; a plan that does not
     * allow the new kind refuses it.
     */
    #[DataProvider('databases')]
    public function testAnAskAndAReportTurnIntoEachOther(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $tasks    = $this->tasks();
        $scope    = new Scope(7, null);
        $ask      = $tasks->create($scope, ['kind' => 'ask', 'title' => 'Morning', 'prompt' => 'The table above', 'cadence' => 'daily', 'at' => '08:00']);
        $reminder = $tasks->create($scope, ['kind' => 'reminder', 'title' => 'Call', 'prompt' => 'Call Maria', 'cadence' => 'daily', 'at' => '09:00']);
        $shared   = $tasks->create($scope, ['kind' => 'report', 'title' => 'Week', 'prompt' => 'The week', 'cadence' => 'weekly', 'at' => '08:00', 'day' => 1]);
        $this->db->queryBuilder()->table('pramnos.ai_routines')->where('routine_id', $shared['routine_id'])->update(['owner' => 'organization']);
        $tools    = $tasks->toolsFor($scope, 'UTC', null);

        // Act — through the model's tool, with the prompt made to stand on its own
        $said    = $tools['update_scheduled_task']['run'](['routine_id' => $ask['routine_id'], 'kind' => 'report', 'prompt' => 'Sign-ups by day, the last 7 days, as a table']);
        $report  = $tasks->find($scope, $ask['routine_id']);
        $back    = $tasks->update($scope, $ask['routine_id'], ['kind' => 'ask']);

        // Assert
        $this->assertStringStartsWith('Task ' . $ask['routine_id'] . ' changed.', $said);
        $this->assertSame(['report', 'Sign-ups by day, the last 7 days, as a table', true], [$report['kind'], $report['prompt'], $report['active']]);
        $this->assertSame('ask', $back['kind'], 'and back to a question');
        $this->assertSame('Only an ask becomes a report, or a report an ask.', $tasks->update($scope, $reminder['routine_id'], ['kind' => 'report']));
        $this->assertSame('Only an ask becomes a report, or a report an ask.', $tasks->update($scope, $ask['routine_id'], ['kind' => 'reminder']));
        $this->assertSame('A shared report has readers: it cannot become one person\'s question.', $tasks->update($scope, $shared['routine_id'], ['kind' => 'ask']));
        $this->assertSame('Not on this plan.', $this->tasks(new NoRoutines())->update($scope, $ask['routine_id'], ['kind' => 'report']));
        $this->assertSame('ask', $tasks->find($scope, $ask['routine_id'])['kind'], 'a refusal changes nothing');
        $this->assertArrayHasKey('kind', $tools['update_scheduled_task']['parameters']['properties'], 'the model is offered it');
    }

    /**
     * A reminder's notification: in the person's notifications always, as a push where they have
     * a browser subscribed; the push carries the words, cut to a title, the rest as its body.
     */
    public function testTheReminderNotification(): void
    {
        // Arrange
        $short = new TaskReminder('Call Maria', 'https://app.test/chat?c=4');
        $long  = new TaskReminder(str_repeat('Send the quarterly figures to the board ', 4), 'https://app.test/chat');

        // Act
        $push     = $short->toPush(null);
        $longPush = $long->toPush(null);

        // Assert
        $this->assertSame(['database'], $short->via((object) ['userid' => 0]), 'no browser subscribed: no push');
        $this->assertSame(['title' => 'Call Maria', 'body' => '', 'url' => 'https://app.test/chat?c=4', 'tag' => 'reminder-' . md5('Call Maria' . 'https://app.test/chat?c=4')], $push);
        $this->assertSame(90, mb_strlen($longPush['title']));
        $this->assertNotSame('', $longPush['body'], 'the rest as the body');
    }

    /** The added columns reach a table of the older shape, and go again on the way down. */
    #[DataProvider('databases')]
    public function testTheMigrationExtendsAndShrinks(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $schema    = $this->db->schema();
        $app       = $this->getMockBuilder(\Pramnos\Application\Application::class)->disableOriginalConstructor()->getMock();
        $app->database = $this->db;
        $migration = new \Pramnos\Framework\Migrations\Llm\ExtendAiRoutinesForTasks($app);

        // Act
        $this->llmSchemaChanged();
        $migration->down();
        $shrunk = $schema->hasColumn('pramnos.ai_routines', 'kind');
        $migration->up();
        $migration->up();

        // Assert
        $this->assertFalse($shrunk);
        foreach (['kind', 'owner', 'resource_type', 'resource_id', 'run_at', 'nth', 'notify', 'failures', 'locked_until'] as $column) {
            $this->assertTrue($schema->hasColumn('pramnos.ai_routines', $column), $column);
        }
    }

    /**
     * "Run now" goes to the worker, as a question in Ask does: the task is held and says
     * `running` until that run lets go of it, and a second press meanwhile is refused rather than
     * queued again. Without a worker (`answer_in_request`), or where the queue will not take it,
     * it runs in the request instead of not at all.
     */
    #[DataProvider('databases')]
    public function testRunningNowGoesToTheWorker(string $type, string $host, int $port): void
    {
        // Arrange
        $this->connectDatabase($type, $host, $port);
        $this->answer([[200, self::says('Done.')]]);
        $queue = new RecordingQueue();
        $tasks = $this->tasks(null, $queue);
        $made  = $tasks->create(new Scope(7, null), ['title' => 'Morning', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);
        $task  = $tasks->byId($made['routine_id']);

        // Act — queued, then pressed again while it waits
        $queued  = $tasks->runNow($task, time());
        $waiting = $tasks->byId($made['routine_id']);
        $again   = $tasks->runNow($task, time());

        // Assert
        $this->assertSame(['ok' => true, 'says' => '', 'queued' => true], $queued);
        $this->assertCount(1, $queue->tasks, 'one run handed to the worker');
        $this->assertSame([Routines::TASK, $made['routine_id'], null], [$queue->tasks[0][0], $queue->tasks[0][1]['routine_id'], $queue->tasks[0][1]['due_at']]);
        $this->assertTrue($waiting['running'], 'the page says it is running');
        $this->assertSame(['ok' => false, 'says' => 'It is already running.', 'queued' => false], $again);
        $this->assertSame([], $this->sent, 'nothing ran in the request');

        // Act — the worker's run lets go of it
        $tasks->run($task, time());

        // Assert
        $this->assertFalse($tasks->byId($made['routine_id'])['running']);

        // Act — no worker here: in the request
        $this->configure(['chat' => ['answer_in_request' => true]]);
        $here = $tasks->runNow($task, time());

        // Assert
        $this->assertTrue($here['ok'] && $here['queued'] === false);
        $this->assertCount(1, $queue->tasks, 'not queued again');

        // Act — a queue that will not take it
        $this->configure([]);
        $broken = $this->tasks(null, new RefusingQueue())->runNow($task, time());

        // Assert — run in the request, and let go of
        $this->assertTrue($broken['ok'] && $broken['queued'] === false, $broken['says']);
        $this->assertFalse($tasks->byId($made['routine_id'])['running']);
    }

    /**
     * `task_runs` reads back a task's history, newest first, so it is asked to compare one run
     * against another ("compare the latest report with last week's") without a file in sight —
     * and refuses a routine that is not this person's.
     */
    #[DataProvider('databases')]
    public function testTaskRunsReadsBackPastRuns(string $type, string $host, int $port): void
    {
        // Arrange — the same task run twice, each time with a different answer
        $this->connectDatabase($type, $host, $port);
        $this->answer([[200, self::says('Αθήνα: 10')], [200, self::says('Αθήνα: 12')]]);
        $tasks = $this->tasks();
        $scope = new Scope(7, null);
        $made  = $tasks->create($scope, ['kind' => 'ask', 'title' => 'Daily', 'prompt' => 'Report', 'cadence' => 'daily', 'at' => '08:00']);
        $task  = $tasks->byId($made['routine_id']);

        // Act
        $tasks->run($task, time());
        $tasks->run($task, time());
        $tools   = $tasks->toolsFor($scope, 'UTC', null);
        $latest  = json_decode($tools['task_runs']['run'](['routine_id' => $made['routine_id'], 'limit' => 1]), true);
        $both    = json_decode($tools['task_runs']['run'](['routine_id' => $made['routine_id']]), true);
        $someone = $tools['task_runs']['run'](['routine_id' => $made['routine_id'] + 1]);

        // Assert — newest first, the limit respected, each run's own answer kept, and nothing of somebody else's
        $this->assertSame(['Αθήνα: 12'], array_column($latest, 'content'));
        $this->assertSame(['Αθήνα: 12', 'Αθήνα: 10'], array_column($both, 'content'));
        $this->assertSame('Error: no such task of theirs. list_scheduled_tasks or list_reports finds its id.', $someone);
    }
}

/** Tasks whose notifications are recorded rather than sent, and whose queue is the test's. */
final class RecordingTasks extends Routines
{
    /** @var list<array{0: int, 1: object}> */
    public array $delivered = [];

    public function __construct(Conversations $chat, private readonly ?\Pramnos\Queue\QueueManager $recording = null)
    {
        parent::__construct($chat, $recording);
    }

    /** Record instead of sending. */
    protected function deliver(int $userId, object $notification): void
    {
        $this->delivered[] = [$userId, $notification];
    }
}

/** A policy that records each run and can refuse the maker — and whose hook throws. */
final class RanPolicy extends TaskPolicy
{
    /** @var list<array<string, mixed>> */
    public static array $ran = [];

    public static bool $allowed = true;

    /** Whether the maker may still run it. */
    public function stillAllowed(array $task): bool
    {
        return self::$allowed;
    }

    /** Record the run, then fail: a hook that throws is logged, not the run's failure. */
    public function onRan(array $task, array $run): void
    {
        self::$ran[] = $run;

        throw new \RuntimeException('a Discord that is down');
    }
}

/** A queue that refuses every task, as one without its table does. */
final class RefusingQueue extends \Pramnos\Queue\QueueManager
{
    public function __construct()
    {
    }

    /** Refuse. */
    public function addTask(string $taskType, mixed $data, int $priority = 10, int $maxAttempts = 3, bool $unique = false): ?int
    {
        throw new \RuntimeException('No queue here.');
    }
}

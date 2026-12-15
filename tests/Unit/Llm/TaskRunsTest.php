<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Llm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pramnos\Llm\Chat\Routines;
use Pramnos\Llm\Chat\Web\TaskRuns;

/**
 * How the conversation page draws the runs of a scheduled question: the latest open, the older
 * ones folded behind "Previous reports (N)" each on its own, what the person said between runs
 * left where it was, and the run a notice opened at left unfolded.
 */
#[CoversClass(TaskRuns::class)]
#[CoversClass(Routines::class)]
final class TaskRunsTest extends TestCase
{
    /** A run's question, as Routines::run() asks it. */
    private static function runQuestion(int $id, string $day): array
    {
        return ['message_id' => $id, 'role' => 'user', 'content' => "Scheduled task \"Sign-ups\", run on {$day}: \n\nSign-ups by day"];
    }

    /** An answer. */
    private static function answer(int $id): array
    {
        return ['message_id' => $id, 'role' => 'assistant', 'content' => 'A table'];
    }

    /** The HTML the page would draw around the messages, the messages as their ids. */
    private static function drawn(array $messages, array $marks): string
    {
        $html = '';
        foreach ($messages as $i => $m) {
            // A run's question is drawn as its label, written here as {id}.
            $html .= ($marks[$i]['before'] ?? '') . (isset($marks[$i]['question']) ? '{' : '[') . $m['message_id'] . (isset($marks[$i]['question']) ? '}' : ']') . ($marks[$i]['after'] ?? '');
        }

        return $html;
    }

    /**
     * Three runs one after another, then the person's correction and its answer, then the
     * latest run: the first three fold into one group of three, each a details of its own named by
     * its day; the correction and the latest run stay open.
     */
    public function testOlderRunsFoldAndWhatWasSaidStays(): void
    {
        // Arrange
        $messages = [self::runQuestion(1, 'Monday 7 December 2026'), self::answer(2), self::runQuestion(3, 'Tuesday'), self::answer(4),
            self::runQuestion(5, 'Wednesday'), self::answer(6),
            ['message_id' => 7, 'role' => 'user', 'content' => 'Add the cancellations too'], self::answer(8),
            self::runQuestion(9, 'Thursday'), self::answer(10)];

        // Act
        $html = self::drawn($messages, TaskRuns::marks($messages));

        // Assert
        $this->assertSame(
            '<details class="pf-chat-runs" style="margin-bottom:16px"><summary>Previous reports (3)</summary>'
            . '<details class="pf-chat-run" style="margin:8px 0 8px 1rem"><summary>Monday 7 December 2026</summary>{1}[2]</details>'
            . '<details class="pf-chat-run" style="margin:8px 0 8px 1rem"><summary>Tuesday</summary>{3}[4]</details>'
            . '<details class="pf-chat-run" style="margin:8px 0 8px 1rem"><summary>Wednesday</summary>{5}[6]</details></details>'
            . '[7][8]{9}[10]',
            $html
        );
    }

    /**
     * A correction between two older runs splits them into two groups, each counted on its own;
     * and the run a notice opened at (`m`) stays open even though it is not the latest.
     */
    public function testACorrectionSplitsTheGroupsAndTheTargetStaysOpen(): void
    {
        // Arrange
        $messages = [self::runQuestion(1, 'Mon'), self::answer(2), ['message_id' => 3, 'role' => 'user', 'content' => 'Shorter'], self::answer(4),
            self::runQuestion(5, 'Tue'), self::answer(6), self::runQuestion(7, 'Wed'), self::answer(8), self::runQuestion(9, 'Thu'), self::answer(10)];

        // Act — opened at the Wednesday run's answer
        $html = self::drawn($messages, TaskRuns::marks($messages, 8));

        // Assert
        $this->assertStringStartsWith('<details class="pf-chat-runs" style="margin-bottom:16px"><summary>Previous reports (1)</summary>', $html);
        $this->assertStringContainsString('[2]</details></details>[3][4]<details class="pf-chat-runs" style="margin-bottom:16px"><summary>Previous reports (1)</summary>', $html);
        // Wednesday, the target, is drawn as it is, between the folded Tuesday and the latest.
        $this->assertStringEndsWith('[6]</details></details>{7}[8]{9}[10]', $html);
    }

    /**
     * Each run's answer offers "Turn into a report": a link to the page with the question to the
     * model left in the composer, the task named; a conversation without runs is drawn untouched.
     */
    public function testEachAnswerOffersToBecomeAReport(): void
    {
        // Arrange
        $messages = [self::runQuestion(1, 'Mon'), self::answer(2)];

        // Act
        $marks = TaskRuns::marks($messages, 0, '/admin/Ai?c=5&q=', 'btn');

        // Assert
        $this->assertStringContainsString('<a class="btn" href="/admin/Ai?c=5&amp;q=Turn%20the%20scheduled%20task%20%22Sign-ups%22%20into%20a%20report', $marks[1]['after']);
        $this->assertStringContainsString('>Turn into a report</a>', $marks[1]['after']);
        $this->assertSame([], TaskRuns::marks([['message_id' => 1, 'role' => 'user', 'content' => 'Hello'], self::answer(2)]), 'no runs, nothing drawn');
        $this->assertSame([], TaskRuns::marks([]));
    }

    /**
     * A run's question is the model's, not the person's: drawn as a label, "Scheduled run" and
     * when it ran as a <time> pf-chat.js shows on the reader's clock and in their language — and
     * the folded run's title is that time too, not the English day in the question.
     */
    public function testTheQuestionIsALabelWithTheReadersTime(): void
    {
        // Arrange
        $messages = [self::runQuestion(1, 'Monday') + ['created_at' => '2026-12-07 06:00:00'], self::answer(2),
            self::runQuestion(3, 'Tuesday'), self::answer(4)];

        // Act
        $marks = TaskRuns::marks($messages);

        // Assert
        $time = '<time datetime="2026-12-07T06:00:00Z" data-pf-chat-time>7 Dec 2026 06:00 UTC</time>';
        $this->assertStringContainsString('>Scheduled run · ' . $time . '</p>', $marks[0]['question']);
        $this->assertStringContainsString('<summary>' . $time . '</summary>', $marks[0]['before'], 'the folded run named by its time');
        $this->assertStringContainsString('>Scheduled run · Tuesday</p>', $marks[2]['question'], 'without a time, the day it was asked on');
        $this->assertArrayNotHasKey('question', $marks[1] ?? [], 'an answer is drawn as it is');
    }

    /** A message's address: `m` and the fragment after the query the address already has; none without a message. */
    public function testTheAddressOfAMessage(): void
    {
        // Act & Assert
        $this->assertSame('/admin/Ai?c=4&m=9#pf-chat-m9', Routines::toMessage('/admin/Ai?c=4', 9));
        $this->assertSame('/chat?m=9#pf-chat-m9', Routines::toMessage('/chat', 9));
        $this->assertNull(Routines::toMessage('/chat?c=4', 0));
    }
}

<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Conversations;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Application\Application;
use Pramnos\Conversations\Access;
use Pramnos\Conversations\Conversations;
use Pramnos\Conversations\Events\ConversationCreated;
use Pramnos\Conversations\Events\MentionReceived;
use Pramnos\Conversations\Events\MessagePosted;
use Pramnos\Conversations\Files;
use Pramnos\Conversations\Messages;
use Pramnos\Conversations\People;

/**
 * The conversations engine on MySQL, prefixed MySQL and PostgreSQL with TimescaleDB: who may use
 * them, channels, direct and group conversations and who is in them; messages, threads, mentions,
 * edits, deletions, reactions, pins, reading and what is unread; an import written once.
 */
#[CoversClass(Access::class)]
#[CoversClass(Conversations::class)]
#[CoversClass(Messages::class)]
#[CoversClass(People::class)]
#[CoversClass(Files::class)]
#[CoversClass(MessagePosted::class)]
#[CoversClass(MentionReceived::class)]
#[CoversClass(ConversationCreated::class)]
class ConversationsTest extends TestCase
{
    use ConversationsProbe;

    /** Sales and the administrators may use them; a translator not; root reads them all. */
    private function team(): void
    {
        Application::getInstance()->applicationInfo['conversations'] = ['usertype' => 30];
    }

    /**
     * The conversations are an ability with a floor of their own: sales in, a translator out,
     * root reading everything; a deactivated account out at once.
     */
    #[DataProvider('databases')]
    public function testWhoMayUseThem(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();

        // Act
        $use = array_map(fn (string $n): bool => Access::canUse($this->user($n)), ['eleni' => 'eleni', 'nikos' => 'nikos', 'tasos' => 'tasos', 'root' => 'root']);
        $all = array_map(fn (string $n): bool => Access::readsAll($this->user($n)), ['eleni' => 'eleni', 'root' => 'root']);
        $off = $this->user('nikos');
        $off->active = 0;

        // Assert
        $this->assertSame(['eleni' => true, 'nikos' => true, 'tasos' => false, 'root' => true], $use);
        $this->assertSame(['eleni' => false, 'root' => true], $all);
        $this->assertFalse(Access::canUse($off), 'deactivated: out at once');
        $this->assertFalse(Access::canUse(null));
        unset(Application::getInstance()->applicationInfo['conversations']);
        $this->assertFalse(Access::canUse($this->user('nikos')), 'without a floor of its own, the administration\'s');
    }

    /**
     * Channels have a unique name; a dm is two people (or one, their own) and the same two have one; a group is three
     * to nine; open ones are joined, closed ones added to by a member; a dm cannot be left; who
     * reads and who writes follows.
     */
    #[DataProvider('databases')]
    public function testConversationsAndWhoIsInThem(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos, $root] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos'], $this->ids['root']];

        // Act
        $general = Conversations::create('channel', 'Γενικά Θέματα', [], $eleni, 'Για όλους');
        $secret  = Conversations::create('private', 'finance', [$maria], $eleni);
        $dm      = Conversations::create('dm', null, [$maria], $eleni);
        $again   = Conversations::create('dm', null, [$eleni], $maria);
        $group   = Conversations::create('group', null, [$maria, $nikos], $eleni);
        Conversations::join($general, $nikos);
        Conversations::add($secret, $nikos, $maria);
        $refusals = [];
        foreach ([
            fn () => Conversations::create('channel', 'γενικά-θέματα', [], $eleni),
            fn () => Conversations::create('channel', ' # ', [], $eleni),
            fn () => Conversations::create('dm', null, [$maria, $nikos], $eleni),
            fn () => Conversations::create('group', null, [$maria], $eleni),
            fn () => Conversations::create('room', null),
            fn () => Conversations::join($secret, $root),
            fn () => Conversations::add($secret, $root, $root),
            fn () => Conversations::add($dm, $nikos, $eleni),
            fn () => Conversations::leave($dm, $eleni),
        ] as $refused) {
            try {
                $refused();
            } catch (\InvalidArgumentException $e) {
                $refusals[] = $e->getMessage();
            }
        }
        Conversations::leave($secret, $nikos);
        Conversations::notify($general, $nikos, 'mentions');
        Conversations::mute($general, $nikos);

        // Assert
        $this->assertSame('γενικά-θέματα', Conversations::get($general)['slug']);
        $this->assertSame(['#γενικά-θέματα', '🔒 finance'], [Conversations::names([$general])[$general], Conversations::names([$secret])[$secret]],
            'a channel is shown with #, a private one with 🔒 instead, as Slack shows a private channel');
        $this->assertSame([Conversations::get($general), Conversations::get($secret)], [Conversations::many([$general, $secret])[$general], Conversations::many([$general, $secret])[$secret]],
            'many() shows the same full row get() does, just several at once');
        $this->assertSame($dm, $again, 'the same two have one');
        $this->assertSame([$eleni, $nikos], Conversations::members($general));
        $this->assertSame([$eleni, $maria], Conversations::members($secret), 'nikos left');
        $this->assertSame('owner', Conversations::member($general, $eleni)['role']);
        $this->assertSame(['mentions', true], [Conversations::member($general, $nikos)['notify'], Conversations::member($general, $nikos)['muted']]);
        $this->assertCount(9, $refusals);
        $this->assertSame('There is a channel called #γενικά-θέματα already.', $refusals[0]);
        $this->assertTrue(Conversations::canRead($general, $this->user('tasos')) === false, 'a translator reads nothing');
        $this->assertTrue(Conversations::canRead($general, $this->user('maria')), 'an open channel is read by the team');
        $this->assertFalse(Conversations::canRead($secret, $this->user('nikos')), 'a closed one by its members');
        $this->assertTrue(Conversations::canRead($secret, $this->user('root')), 'and root');
        $this->assertFalse(Conversations::canWrite($general, $this->user('maria')), 'writing takes joining');
        $this->assertTrue(Conversations::canWrite($group, $this->user('nikos')));
        Conversations::archive($group);
        $this->assertFalse(Conversations::canWrite($group, $this->user('nikos')), 'archived: read, not written');
        $this->assertSame([[$general, false, 2]], array_map(static fn (array $c): array => [$c['id'], $c['joined'], $c['memberCount']], Conversations::browse($maria)),
            'the open ones only, and whether she is in them');
        $this->assertSame(ConversationCreated::EVENT, $this->dispatched[0][0]);
        $this->expectExceptionMessage('Told of all of it, of mentions, or of nothing.');
        Conversations::notify($general, $nikos, 'sometimes');
    }

    /**
     * A message: its writer must be in the conversation; a reply counts on its root; the
     * conversation's newest moves; mentions are rows and events, `@all` for everybody but the
     * writer; an edit keeps what it said; a deletion keeps the place; reactions and pins; an import
     * is written once; references are kept for cards.
     */
    #[DataProvider('databases')]
    public function testMessagesThreadsMentionsAndTheRest(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $general = Conversations::create('channel', 'general', [$maria, $nikos], $eleni);

        // Act
        $first  = Messages::post($general, $eleni, 'Ο <@' . $this->ids['root'] . '> ζητά επιστροφή για #user:48211 — το βλέπει η <@' . $maria . '>;');
        $reply  = Messages::post($general, $maria, 'Το κοιτάζω **τώρα**', ['thread' => $first]);
        $all    = Messages::post($general, $nikos, '@all συνάντηση στις 3');
        $system = Messages::post($general, null, '', ['card' => ['title' => 'Πληρωμή', 'fields' => ['Ποσό' => '29,90 €']]]);
        $import = Messages::post($general, $eleni, 'από αλλού', ['source' => 'legacy', 'externalid' => '1700000000.000100', 'at' => 1700000000]);
        $twice  = Messages::post($general, $eleni, 'από αλλού', ['source' => 'legacy', 'externalid' => '1700000000.000100']);
        Messages::edit($reply, $maria, 'Το κοιτάζω **τώρα**, <@' . $eleni . '>');
        Messages::react($first, $nikos, ':eyes:');
        Messages::react($first, $maria, ':eyes:');
        Messages::react($first, $maria, '👍');
        Messages::react($first, $maria, '👍', false);
        Messages::pin($first, $eleni);
        Messages::delete($all, $this->user('nikos'));
        $refusals = [];
        foreach ([
            fn () => Messages::post($general, $this->ids['tasos'], 'μπαίνω;'),
            fn () => Messages::post($general, $eleni, '   '),
            fn () => Messages::post($general, $eleni, str_repeat('x', Messages::MAX_LENGTH + 1)),
            fn () => Messages::post($general, $eleni, 'απάντηση σε απάντηση', ['thread' => $reply]),
            fn () => Messages::edit($first, $maria, 'δεν είναι δικό μου'),
            fn () => Messages::delete($first, $this->user('maria')),
            fn () => Messages::react($first, $maria, ''),
            fn () => Messages::post(424242, $eleni, 'πουθενά'),
        ] as $refused) {
            try {
                $refused();
            } catch (\InvalidArgumentException $e) {
                $refusals[] = $e->getMessage();
            }
        }
        $call   = Messages::post($general, $maria, '<@' . $nikos . '> πάρε με τηλέφωνο');
        $top    = Messages::list($general);
        $thread = Messages::list($general, ['thread' => $first]);
        $after  = Messages::list($general, ['after' => $first]);
        $before = Messages::list($general, ['before' => $all]);
        $nikosSide = Conversations::forPerson($nikos);

        // Assert
        $this->assertSame($import, $twice, 'an import is written once');
        // The import was written in 2023: it stands first, by when it was written, not by its id.
        $this->assertSame([$import, $first, $all, $system, $call], array_column($top, 'id'), 'top level only, oldest first');
        $this->assertSame([$first, $reply], array_column($thread, 'id'));
        $this->assertSame([$reply, $all, $system, $call], array_column($after, 'id'), 'what a reconnect missed, replies too; not the past');
        $this->assertSame([$import, $first], array_column($before, 'id'));
        $byId = array_column($top, null, 'id');
        $this->assertSame([1, 'Μαρία Κ.'], [$byId[$first]['replyCount'], Messages::list($general, ['thread' => $first])[1]['author']]);
        $this->assertStringContainsString('@Μαρία Κ.', $byId[$first]['html']);
        $this->assertSame(['user:48211'], $byId[$first]['refs']);
        $this->assertSame([['emoji' => ':eyes:', 'count' => 2, 'people' => [$nikos, $maria]]], $byId[$first]['reactions']);
        $this->assertTrue($byId[$first]['pinned']);
        $this->assertSame([$first], array_column(Messages::pinned($general), 'id'));
        $this->assertSame(['', ''], [$byId[$all]['body'], $byId[$all]['html']], 'deleted: its place, nothing else');
        $this->assertNotNull($byId[$all]['deletedAt']);
        $this->assertSame(['system', null, 'Πληρωμή'], [$byId[$system]['authorType'], $byId[$system]['author'], $byId[$system]['card']['title']]);
        $this->assertSame(1700000000, $byId[$import]['at']);
        $this->assertSame(['Το κοιτάζω **τώρα**'], array_column(Messages::edits($reply), 'body'), 'what it said before');
        $this->assertNotNull(Messages::get($reply)['editedAt']);
        $mentions = array_values(array_filter($this->dispatched, static fn (array $d): bool => $d[0] === MentionReceived::EVENT));
        $this->assertSame([[$maria, 'person'], [$eleni, 'all'], [$maria, 'all'], [$nikos, 'person']], array_map(static fn (array $d): array => [$d[1]->personId, $d[1]->kind], $mentions),
            'root is no member and is not mentioned; @all is everybody but its writer');
        $posted = array_values(array_filter($this->dispatched, static fn (array $d): bool => $d[0] === MessagePosted::EVENT));
        $this->assertSame([$first, $reply], [$posted[0][1]->messageId, $posted[1][1]->messageId]);
        $this->assertSame($first, $posted[1][1]->threadRootId);
        $this->assertSame(MessagePosted::class, $posted[0][1]::class);
        $this->assertSame(['messageId' => $first, 'conversationId' => $general, 'authorId' => $eleni, 'threadRootId' => null], $posted[0][1]->jsonSerialize());
        $this->assertEquals($posted[0][1], MessagePosted::fromQueue($posted[0][1]->jsonSerialize()), 'it travels through the queue');
        $this->assertEquals($mentions[0][1], MentionReceived::fromQueue($mentions[0][1]->jsonSerialize()));
        $created = $this->dispatched[0][1];
        $this->assertEquals($created, ConversationCreated::fromQueue($created->jsonSerialize()));
        $this->assertCount(8, $refusals);
        $this->assertSame('Only its members write in a conversation.', $refusals[0]);
        $this->assertSame(['unread' => 2, 'mentions' => 1], ['unread' => $nikosSide[0]['unread'], 'mentions' => $nikosSide[0]['mentions']],
            'writing @all read what came before it — the import too, written in the past; after it, the system\'s and maria\'s call, which mentions him');
        Conversations::markRead($general, $nikos, $call);
        Conversations::markRead($general, $nikos, $first);
        $this->assertSame(0, Conversations::forPerson($nikos)[0]['unread'], 'read, never back');
        $this->assertSame([], Files::forMessages([]));
        $this->assertSame([], People::names([0]));
    }

    /**
     * {@see Messages::getMany()} — several messages in one query, not one per id (FW-597; it
     * replaced an `array_map(self::get(...), $ids)` in {@see Messages::pinned()}) — keeps `$ids`'
     * own order, not the order the table happens to return rows in, and drops an id with no row
     * instead of returning a hole: a caller does not have to filter nulls back out.
     */
    #[DataProvider('databases')]
    public function testGetManyKeepsTheRequestedOrderAndDropsMissingIds(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $first   = Messages::post($general, $eleni, 'ένα');
        $second  = Messages::post($general, $maria, 'δύο');
        $third   = Messages::post($general, $eleni, 'τρία');

        // Act — asked back to front, with a non-existent id mixed in; also both pinned, so
        // pinned() (which now calls getMany()) still reads every pinned message, not only the first.
        Messages::pin($third, $eleni);
        Messages::pin($first, $eleni);
        $many   = Messages::getMany([$third, 999999, $first, $second]);
        $pinned = Messages::pinned($general);

        // Assert
        $this->assertSame([$third, $first, $second], array_column($many, 'id'), 'the asked order, the missing id just gone');
        $this->assertSame([], Messages::getMany([]), 'nothing asked: nothing read');
        $this->assertSame([], Messages::getMany([999999, 888888]), 'none of them exist: nothing, not an error');
        $this->assertSame([$first], array_column(Messages::getMany([$first]), 'id'), 'a single id, still a list');
        // Asked twice: it comes back twice, in $ids' own order — getMany() does not deduplicate.
        $this->assertSame([$first, $second, $first], array_column(Messages::getMany([$first, $second, $first]), 'id'), 'a repeated id is read once but returned at both its positions');
        $this->assertEqualsCanonicalizing([$first, $third], array_column($pinned, 'id'), 'pinned() still reads every pinned message through getMany()');
    }

    /**
     * The sidebar's counts are those {@see Conversations::counts()} gives each conversation, read
     * for all of them in a few queries, however many there are (FW-390).
     *
     * It is asked every few seconds. One count of the unread, one of the mentions, two lookups of
     * where the last read message stands, and the members, for every conversation, came to
     * seconds for a hundred conversations over a hypertable of many chunks. The shapes that must
     * stay right: read to the newest (no unread), behind, never read, a mention in a thread reply
     * (not in the stream, still a mention), `@all`, history written into the past, and a dm's
     * members. Two more queries join in only where there is at least one mention delivered as a
     * thread reply (FW-581) — the thread's own read pointers and their positions, read once for
     * every such mention across every conversation, not once per conversation.
     */
    #[DataProvider('databases')]
    public function testTheSidebarCountsEveryConversationInAFewQueries(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $read    = Conversations::create('channel', 'read', [$maria], $eleni);
        $behind  = Conversations::create('channel', 'behind', [$maria, $nikos], $eleni);
        $never   = Conversations::create('channel', 'never', [$maria], $maria);
        Conversations::enroll($never, $eleni);
        $dm      = Conversations::create('dm', null, [$maria], $eleni);
        Messages::post($read, $maria, 'καλημέρα');
        Messages::post($read, $eleni, 'καλημέρα');                      // writing reads up to it
        $root    = Messages::post($behind, $eleni, 'ερώτηση');
        Messages::post($behind, $maria, 'πρώτη απάντηση');
        Messages::post($behind, $nikos, '@all συνάντηση');
        Messages::post($behind, $maria, 'στο νήμα, <@' . $eleni . '>', ['thread' => $root]);
        Messages::post($behind, $maria, 'παλιό', ['at' => 1700000000]);     // into the past: already read
        Messages::post($never, $maria, 'ένα');
        Messages::post($never, $maria, 'δύο, <@' . $eleni . '>');
        Messages::post($dm, $maria, 'γεια');
        $expected = [];
        foreach ([$read, $behind, $never, $dm] as $id) {
            $expected[$id] = Conversations::counts($id, $eleni, (int) Conversations::member($id, $eleni)['lastReadId']);
        }
        $this->db->enableQueryLog()->clearQueryLog();

        // Act
        $side    = array_column(Conversations::forPerson($eleni), null, 'id');
        $queries = count($this->db->getQueryLog());

        // Assert — every conversation as counts() has it
        foreach ($expected as $id => $counts) {
            $this->assertSame($counts, ['unread' => $side[$id]['unread'], 'mentions' => $side[$id]['mentions']], 'conversation ' . $id);
        }
        // The shapes the counts are checked on, so a test of nothing cannot pass.
        $this->assertSame(['unread' => 0, 'mentions' => 0], $expected[$read]);
        $this->assertSame(['unread' => 2, 'mentions' => 2], $expected[$behind], 'two in the stream; @all and the thread reply\'s mention');
        $this->assertSame(['unread' => 2, 'mentions' => 1], $expected[$never]);
        $this->assertSame([$eleni, $maria], $side[$dm]['members']);
        $this->assertNull($side[$read]['members'], 'a channel lists no members');
        // The memberships, the positions, the unread, the mentions, the members — not per
        // conversation; plus the thread read pointers and their positions (FW-581), since $behind
        // has a mention delivered as a thread reply.
        $this->assertLessThanOrEqual(8, $queries);
        // Somebody read to the newest everywhere — the past message and the thread reply move no
        // newest — has nothing unread without a count being asked; somebody in none has no list.
        $nikosBehind = Conversations::counts($behind, $nikos, (int) Conversations::member($behind, $nikos)['lastReadId']);
        $this->assertSame(0, $nikosBehind['unread']);
        $this->assertSame($nikosBehind, array_intersect_key(array_column(Conversations::forPerson($nikos), null, 'id')[$behind], $nikosBehind));
        $this->assertSame([], Conversations::forPerson($this->ids['tasos']));
    }

    /**
     * A quiet source's message (FW-522) — a reminder a bot posts, {@see Inbox::quietSources()} —
     * does not count as unread anywhere {@see Conversations::counts()} and {@see
     * Conversations::forPerson()} are asked, just as {@see Inbox::unreads()} already left it out of
     * its own aggregate: the sidebar/badge and the single-conversation count must agree with it,
     * not count the reminder a second time on top of whatever counts it as due elsewhere (the
     * to-do list).
     */
    #[DataProvider('databases')]
    public function testQuietSourcesAreNotUnreadInTheSidebarOrCounts(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        Application::getInstance()->applicationInfo['conversations'] = ['usertype' => 30, 'quiet_sources' => ['todo']];
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $said    = Messages::post($general, $maria, 'γεια');
        Messages::post($general, $maria, 'Υπενθύμιση: γάλα', ['source' => 'todo', 'externalid' => 'todo:1']);

        // Act
        $counts = Conversations::counts($general, $eleni, (int) Conversations::member($general, $eleni)['lastReadId']);
        $side   = array_column(Conversations::forPerson($eleni), null, 'id')[$general];

        // Assert — one, the plain message; not two, with the reminder on top
        $this->assertSame(1, $counts['unread'], 'the reminder is not counted by counts()');
        $this->assertSame(1, $side['unread'], 'nor by forPerson(), which feeds the sidebar badge');
        Conversations::markRead($general, $eleni, $said);
        $this->assertSame(0, Conversations::counts($general, $eleni, $said)['unread'], 'reading the plain message clears it, reminder or not');
    }

    /**
     * A mention delivered as a reply in a thread (FW-581) is read once the thread's own pointer
     * ({@see Threads::markRead()}, FW-498) passes it — in {@see Conversations::counts()} (one
     * conversation) and in {@see Conversations::forPerson()} (the sidebar, many at once) alike.
     *
     * The conversation-level read pointer only ever moves with top-level messages, so without
     * consulting the thread's own it never advances past the reply at all: before this fix, the
     * mention stayed "unread" for ever, even with the thread open and read, unless some later
     * top-level message in the same conversation happened to be read afterward.
     */
    #[DataProvider('databases')]
    public function testAMentionInAThreadReplyIsReadThroughTheThreadsOwnPointer(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $root    = Messages::post($general, $maria, 'ερώτηση');
        Conversations::markRead($general, $eleni, $root);
        // A top-level mention alongside the reply's: one stays unread by the conversation-level
        // pointer alone, the other only once its own thread is read — a mixed batch, so
        // readByThread() also has to rule a row *out* (threadrootid null) once it has run at all.
        $topMention = Messages::post($general, $maria, 'γεια <@' . $eleni . '>');
        $reply      = Messages::post($general, $maria, 'απάντηση <@' . $eleni . '>', ['thread' => $root]);
        $lastRead = (int) Conversations::member($general, $eleni)['lastReadId'];

        // Act — before the thread is ever opened, and after
        $before     = Conversations::counts($general, $eleni, $lastRead);
        $sideBefore = array_column(Conversations::forPerson($eleni), null, 'id')[$general];
        \Pramnos\Conversations\Threads::markRead($root, $eleni, $reply);
        $after     = Conversations::counts($general, $eleni, $lastRead);
        $sideAfter = array_column(Conversations::forPerson($eleni), null, 'id')[$general];

        // Assert
        $this->assertSame($lastRead, $root, 'a reply never moves the conversation-level pointer');
        $this->assertSame(2, $before['mentions'], 'both unread before the thread is ever read');
        $this->assertSame(2, $sideBefore['mentions']);
        $this->assertSame(1, $after['mentions'], 'the reply is read through its thread; the top-level mention is not, and stays');
        $this->assertSame(1, $sideAfter['mentions']);
        $this->assertSame(1, $after['unread'], 'the top-level mention, still unread; a reply is never in the top-level unread stream to begin with');
    }

    /**
     * A conversation opened at a message — a link to it, a to-do from it — shows the stream around
     * it, not the newest page, and says whether there is more each way (FW-393).
     *
     * About half the page up to the message and the rest after, in the stream's order; a thread's
     * reply is shown where its thread starts, and named, so the client opens the thread too. A
     * message of another conversation, deleted, or none is no anchor: the newest are shown.
     */
    #[DataProvider('databases')]
    public function testAConversationOpensAroundAMessage(string $type, string $host, int $port, string $user): void
    {
        // Arrange — twelve messages; a thread on the third; another conversation's message
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $other   = Conversations::create('channel', 'other', [$maria], $eleni);
        $ids     = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[$i] = Messages::post($general, $i % 2 ? $eleni : $maria, 'μήνυμα ' . $i);
        }
        $reply   = Messages::post($general, $maria, 'στο νήμα', ['thread' => $ids[3]]);
        $elsewhere = Messages::post($other, $eleni, 'αλλού');
        $gone    = Messages::post($general, $eleni, 'θα σβηστεί');
        Messages::delete($gone, $this->user('eleni'));
        $newest  = array_column(Messages::list($general, ['limit' => 6]), 'id');

        // Act
        $middle  = Messages::around($general, $ids[7], 6);
        $early   = Messages::around($general, $ids[2], 6);
        $last    = Messages::around($general, $ids[12], 6);
        $threaded = Messages::around($general, $reply, 6);
        $listed  = array_column(Messages::list($general, ['around' => $ids[7], 'limit' => 6]), 'id');
        $foreign = array_column(Messages::list($general, ['around' => $elsewhere, 'limit' => 6]), 'id');

        // Assert — two before, the message, three after
        $this->assertSame([$ids[5], $ids[6], $ids[7], $ids[8], $ids[9], $ids[10]], array_column($middle['messages'], 'id'));
        $this->assertSame(['messageId' => $ids[7], 'threadRootId' => null], $middle['around']);
        $this->assertSame([true, true], [$middle['older'], $middle['newer']]);
        // Near the start there is less before, and nothing older.
        $this->assertSame([$ids[1], $ids[2], $ids[3], $ids[4], $ids[5]], array_column($early['messages'], 'id'));
        $this->assertSame([false, true], [$early['older'], $early['newer']]);
        // The newest: nothing newer (the deleted one is in the stream, shown as deleted).
        $this->assertSame([$ids[10], $ids[11], $ids[12], $gone], array_column($last['messages'], 'id'));
        $this->assertFalse($last['newer']);
        // A reply: the stream around its thread's start, which is named.
        $this->assertSame(['messageId' => $reply, 'threadRootId' => $ids[3]], $threaded['around']);
        $this->assertContains($ids[3], array_column($threaded['messages'], 'id'));
        $this->assertNotContains($reply, array_column($threaded['messages'], 'id'), 'a reply is in its thread, not the stream');
        $this->assertSame(array_column($middle['messages'], 'id'), $listed, 'list() with around gives the same messages');
        // No anchor: another conversation's, deleted, none — the newest are shown.
        $this->assertNull(Messages::around($general, $elsewhere));
        $this->assertNull(Messages::around($general, $gone));
        $this->assertNull(Messages::around($general, 0));
        $this->assertSame($newest, $foreign);
    }

    /**
     * History brought in from another system is written as it was, through the public API, with no
     * table touched by the application: a message found again by where it came from, never written
     * twice; when it was written and last changed; a writer with no account here shown by name as
     * somebody who left; a reaction dated when it was put, and nobody told of any of it.
     */
    #[DataProvider('databases')]
    public function testHistoryIsWrittenAsItWas(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $events  = count($this->dispatched);

        // Act
        $before = Messages::find('legacy', 'C1:100');
        $first  = Messages::post($general, $eleni, 'από παλιά', ['quiet' => true, 'source' => 'legacy', 'externalid' => 'C1:100', 'at' => 1700000000, 'editedAt' => 1700000600]);
        $again  = Messages::post($general, $eleni, 'από παλιά', ['quiet' => true, 'source' => 'legacy', 'externalid' => 'C1:100']);
        $gone   = Messages::post($general, null, 'έφυγε πια', ['quiet' => true, 'source' => 'legacy', 'externalid' => 'C1:200', 'authorName' => 'Κώστας Λ.']);
        Messages::react($first, $maria, ':tada:', true, 1700000300, true);
        Messages::react($first, $maria, ':tada:', true, 1700000400, true);
        $reaction = $this->db->queryBuilder()->table('chat.conversation_reactions')->where('messageid', $first)->getAllOrFail();

        // Assert
        $this->assertNull($before);
        $this->assertSame([$first, $first, $gone], [Messages::find('legacy', 'C1:100'), $again, Messages::find('legacy', 'C1:200')], 'found by where it came from, written once');
        $this->assertNull(Messages::find('other', 'C1:100'), 'the source is part of it');
        $this->assertSame([1700000000, 1700000600], [Messages::get($first)['at'], Messages::get($first)['editedAt']]);
        $this->assertSame([null, ['from' => 'Κώστας Λ.', 'former' => true]], [Messages::get($gone)['authorId'], Messages::get($gone)['card']], 'by name, as somebody who left');
        $this->assertCount(1, $reaction, 'a reaction once');
        $this->assertSame([1700000300, ':tada:'], [(int) $reaction[0]['createdat'], $reaction[0]['emoji']]);
        $this->assertSame([], array_slice($this->dispatched, $events), 'nobody told');
    }

    /**
     * A conversation with somebody who has no account here — a colleague who left, brought in by
     * an import — keeps them by name: a dm of one account and them, found again by their id where
     * they came from; a group of accounts and them, three or more in all. They are in its title, they
     * never read or count, and a message of theirs carries their name. Nothing else keeps them.
     */
    #[DataProvider('databases')]
    public function testAConversationKeepsSomebodyWithNoAccount(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $kostas = ['name' => 'Κώστας Λ.', 'externalid' => 'slack:U123'];

        // Act
        $dm      = Conversations::create('dm', null, [], $eleni, '', [$kostas]);
        $again   = Conversations::create('dm', null, [], $eleni, '', [['name' => 'άλλο όνομα', 'externalid' => 'slack:U123']]);
        $byName  = Conversations::create('dm', null, [], $eleni, '', [['name' => 'Λένα']]);
        $group   = Conversations::create('group', null, [$maria], $eleni, '', [$kostas]);
        $said    = Messages::post($dm, null, 'γεια', ['quiet' => true, 'former' => 'slack:U123']);
        Messages::post($dm, $eleni, 'σημείωση');
        $refused = [];
        foreach ([fn () => Conversations::create('dm', null, [], null, '', [$kostas, ['name' => 'Λένα']]),
            fn () => Conversations::create('group', null, [], null, '', [$kostas, ['name' => 'Λένα'], ['name' => 'Νίκη']]),
            fn () => Conversations::create('group', null, [], $eleni, '', [$kostas]),
            fn () => Conversations::create('channel', 'gone', [], $eleni, '', [$kostas])] as $try) {
            try {
                $try();
            } catch (\InvalidArgumentException) {
                $refused[] = true;
            }
        }

        // Assert
        $this->assertSame($dm, $again, 'the same person by where they came from: the same dm');
        $this->assertSame($byName, Conversations::dmWithFormer($eleni, 'Λένα'), 'by name where there is no id');
        $this->assertNotSame($dm, $byName);
        $this->assertSame([$eleni], Conversations::members($dm), 'only accounts are members');
        $this->assertSame([[ 'former' => true, 'name' => 'Κώστας Λ.']], Conversations::formers([$dm])[$dm]);
        $this->assertSame('Ελένη Σ., Κώστας Λ.', Conversations::names([$dm])[$dm], 'named by everybody in it, as any dm');
        $this->assertStringContainsString('Κώστας Λ.', Conversations::names([$group])[$group], 'in a group\'s title too');
        $this->assertSame(['from' => 'Κώστας Λ.', 'former' => true], Messages::get($said)['card'], 'their message carries their name');
        $mine = array_values(array_filter(Conversations::forPerson($eleni), static fn (array $c): bool => $c['id'] === $dm))[0];
        $this->assertSame(0, $mine['unread'], 'the account reads and writes it, as notes');
        $this->assertCount(4, $refused, 'a dm of formers, a group with no account or too few people, a channel: refused');
    }

    /**
     * Somebody kept with no account turns out to have one: in a dm they become its second account,
     * read up to its newest message, their messages the account's — and the dm is merged into the
     * older one the two accounts already had; in a group they become a member and it stays a group;
     * where the account is in it already the former member just goes. A second call does nothing.
     */
    #[DataProvider('databases')]
    public function testAnAccountClaimsSomebodyKeptWithNoAccount(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $kostas  = ['name' => 'Κώστας Λ.', 'externalid' => 'slack:U123'];
        $before  = Conversations::create('dm', null, [$nikos], $eleni);
        Messages::post($before, $eleni, 'εδώ πρώτα');
        $dm      = Conversations::create('dm', null, [], $eleni, '', [$kostas]);
        $said    = Messages::post($dm, null, 'από το slack', ['quiet' => true, 'former' => 'slack:U123']);
        $mine    = Messages::post($dm, $eleni, 'απάντηση');
        $group   = Conversations::create('group', null, [], $maria, '', [$kostas, ['name' => 'Λένα']]);
        $inThere = Conversations::create('group', null, [$nikos, $eleni], $maria, '', [$kostas]);
        Messages::post($group, null, 'στην ομάδα', ['quiet' => true, 'former' => 'slack:U123']);

        // Act
        $done  = Conversations::claimFormer('slack:U123', $nikos, $eleni);
        $again = Conversations::claimFormer('slack:U123', $nikos, $eleni);

        // Assert
        $this->assertSame(['conversations' => 3, 'messages' => 2, 'merged' => 1], $done);
        $this->assertSame(['conversations' => 0, 'messages' => 0, 'merged' => 0], $again, 'nothing left to claim');
        $this->assertNull(Conversations::get($dm), 'the newer dm is merged into the older');
        $this->assertSame([$nikos, null], [Messages::get($said)['authorId'], Messages::get($said)['card']], 'their message is the account\'s');
        $this->assertSame([$before, $before], [Messages::get($said)['conversationId'], Messages::get($mine)['conversationId']]);
        $this->assertSame($before, Conversations::dmBetween($eleni, $nikos));
        $this->assertSame(0, array_values(array_filter(Conversations::forPerson($nikos), static fn (array $c): bool => $c['id'] === $before))[0]['unread'] ?? null,
            'read up to the newest: history is not unread');
        $this->assertSame('group', Conversations::get($group)['kind'], 'a group stays a group');
        $this->assertSame([$maria, $nikos], Conversations::members($group));
        $this->assertSame([['former' => true, 'name' => 'Λένα']], Conversations::formers([$group])[$group]);
        $this->assertArrayNotHasKey($inThere, Conversations::formers([$inThere]), 'already in it: the former member just goes');
        $this->assertSame([$eleni, $maria, $nikos], Conversations::members($inThere));
    }

    /**
     * A person alone is their own dm — their notes, as Slack keeps one for each: one per person,
     * made by them or for them, found by `dmBetween($p, $p)`, never confused with a dm they share,
     * with somebody who has no account among them. What they write there is never unread and tells
     * nobody — a mention of themselves or `@all` included. Somebody claiming who they were in a dm
     * with themselves gets the two merged, into the older.
     */
    #[DataProvider('databases')]
    public function testAPersonHasADmWithThemselves(string $type, string $host, int $port, string $user): void
    {
        // Arrange — a dm with somebody else, and one with somebody who has no account
        $this->boot($type, $host, $port, $user);
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $shared = Conversations::create('dm', null, [$maria], $eleni);
        $former = Conversations::create('dm', null, [], $eleni, '', [['name' => 'Ελένη (παλιά)', 'externalid' => 'slack:U5']]);
        $before = Conversations::dmBetween($eleni, $eleni);

        // Act
        $own    = Conversations::create('dm', null, [], $eleni);
        $forHer = Conversations::create('dm', null, [$eleni]);
        $events = count($this->dispatched);
        Messages::post($own, $eleni, 'σημείωση για <@' . $eleni . '> και @all');
        $posted = array_column(array_slice($this->dispatched, $events), 0);
        $mine   = array_values(array_filter(Conversations::forPerson($eleni), static fn (array $c): bool => $c['id'] === $own))[0];
        $found  = Conversations::dmBetween($eleni, $eleni);
        $alone  = Conversations::members($own);
        $done   = Conversations::claimFormer('slack:U5', $eleni, $eleni);

        // Assert
        $this->assertNull($before, 'nobody has one before it is made');
        $this->assertSame([$own, $own], [$forHer, $found], 'one each, made by them or for them');
        $this->assertNotContains($own, [$shared, $former], 'not a dm they share');
        $this->assertSame([$eleni], $alone);
        $this->assertSame([0, 0], [$mine['unread'], $mine['mentions']], 'their own words are never unread');
        $this->assertNotContains(MentionReceived::EVENT, $posted, 'nobody told, themselves included');
        $this->assertSame(1, $done['merged'], 'who they were, with themselves: merged with their own');
        $this->assertNull(Conversations::get($own), 'into the older, as any merged dm');
        $this->assertSame([$former, [$eleni]], [Conversations::dmBetween($eleni, $eleni), Conversations::members($former)]);
    }

    /**
     * Messages stand by when they were written, then by id — not by id alone: a dm merged into an
     * older one (FW-270) interleaves with it, a page ends between two messages of the same second
     * and the next page starts at the second of them, history in the past is not unread for
     * somebody who read past it, the conversation's newest is the newest written, and a thread's
     * replies follow when each was written.
     */
    #[DataProvider('databases')]
    public function testMessagesStandByWhenTheyWereWritten(string $type, string $host, int $port, string $user): void
    {
        // Arrange — a live dm, then the history of one with somebody who had no account, in between
        $this->boot($type, $host, $port, $user);
        [$eleni, $nikos] = [$this->ids['eleni'], $this->ids['nikos']];
        $t     = 1750000000;
        $live  = Conversations::create('dm', null, [$nikos], $eleni);
        $m10   = Messages::post($live, $eleni, 'δέκα', ['at' => $t + 10]);
        $m20   = Messages::post($live, $nikos, 'είκοσι', ['at' => $t + 20]);
        Conversations::markRead($live, $eleni, $m10);
        $past  = Conversations::create('dm', null, [], $eleni, '', [['name' => 'Νίκος', 'externalid' => 'slack:U9']]);
        $as    = ['quiet' => true, 'former' => 'slack:U9'];
        $m5    = Messages::post($past, null, 'πέντε', $as + ['at' => $t + 5]);
        $m15a  = Messages::post($past, null, 'δεκαπέντε α', $as + ['at' => $t + 15]);
        $m15b  = Messages::post($past, null, 'δεκαπέντε β', $as + ['at' => $t + 15]);
        $r18   = Messages::post($past, null, 'απάντηση 18', $as + ['at' => $t + 18, 'thread' => $m15a]);
        $r17   = Messages::post($past, null, 'απάντηση 17', $as + ['at' => $t + 17, 'thread' => $m15a]);

        // Act
        Conversations::claimFormer('slack:U9', $nikos, $eleni);
        $all    = array_column(Messages::list($live), 'id');
        $page   = array_column(Messages::list($live, ['limit' => 2]), 'id');
        $next   = array_column(Messages::list($live, ['limit' => 2, 'before' => $m15b]), 'id');
        $after  = array_column(Messages::list($live, ['after' => $m15a]), 'id');
        $thread = array_column(Messages::list($live, ['thread' => $m15a]), 'id');
        $eleniSide = array_values(array_filter(Conversations::forPerson($eleni), static fn (array $c): bool => $c['id'] === $live))[0];

        // Assert
        $this->assertSame([$m5, $m10, $m15a, $m15b, $m20], $all, 'merged, in the order written');
        $this->assertSame([$m15b, $m20], $page, 'the newest page');
        $this->assertSame([$m10, $m15a], $next, 'the next page starts at the other message of that second');
        $this->assertSame([$m15b, $r17, $r18, $m20], $after, 'after a message: the same second\'s next, replies too');
        $this->assertSame([$m15a, $r17, $r18], $thread, 'a thread\'s replies by when written');
        $this->assertSame(3, $eleniSide['unread'], 'what came after what she read, not the history before it');
        $this->assertSame($m20, Conversations::get($live)['lastMessageId'], 'the newest written, though not the highest id');
    }

    /**
     * A name's card and profile: who they are, when last signed in, their local time where their
     * account names a zone (and none for a zone that is no zone), the direct conversation the two
     * have and whether the reader muted it, the channels both are in — not one only the reader is
     * in — and the application's fields and links for this reader, a script address dropped.
     * Somebody who may not use the conversations is shown only to a reader who sees them anyway — in a
     * conversation the reader reads, or to root — and never as somebody to write to; and with a person's profile come
     * what they wrote, what mentions them and what they sent, in what the reader reads.
     */
    #[DataProvider('databases')]
    public function testAPersonAsTheirCardShowsThem(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $this->db->queryBuilder()->table('users')->where('userid', $maria)->update(['timezone' => 'EET', 'lastlogin' => 1700000000]);
        $this->db->queryBuilder()->table('users')->where('userid', $nikos)->update(['timezone' => 'XYZ']);
        Application::getInstance()->applicationInfo['conversations']['profile'] = fn (int $person, object $reader): array => [
            'fields' => ['Ρόλος' => 'Υποστήριξη #' . $person, 'Κενό' => ''],
            'links'  => [['label' => 'Καρτέλα', 'url' => '/admin/Users/' . $person, 'icon' => '👤'], ['label' => 'Κακό', 'url' => 'javascript:alert(1)']],
        ];
        $general = Conversations::create('channel', 'general', [$maria, $nikos], $eleni);
        Conversations::create('private', 'board', [], $eleni);
        $dm = Conversations::create('dm', null, [$eleni, $maria]);
        Conversations::mute($dm, $eleni);
        $said = Messages::post($general, $maria, 'το τιμολόγιο στάλθηκε');
        Messages::post($general, $maria, 'καλημέρα');
        $named = Messages::post($general, $nikos, 'ρώτα την <@' . $maria . '>');
        $board = Conversations::create('private', 'secret', [$maria], $nikos);
        foreach ([[$general, 'report.txt'], [$board, 'hidden.txt']] as [$where, $name]) {
            // A file's row as it is once sent; the disk is FilesTest's.
            $this->db->queryBuilder()->table('chat.conversation_files')->insert(['conversationid' => $where, 'messageid' => $said, 'uploadedby' => $maria,
                'name' => $name, 'path' => 'x/' . $name, 'mime' => 'text/plain', 'size' => 5, 'createdat' => 1700000000]);
        }

        // Act
        $profile = People::profile($maria, $this->user('eleni'), 1700000000);
        $other   = People::profile($nikos, $this->user('eleni'));
        $none    = People::profile($this->ids['tasos'], $this->user('eleni'));
        Conversations::enroll($board, $this->ids['tasos']);
        $seen    = People::profile($this->ids['tasos'], $this->user('nikos'));
        $byRoot  = People::profile($this->ids['tasos'], $this->user('root'));
        $hidden  = People::profile($this->ids['tasos'], $this->user('eleni'));
        $self    = People::profile($maria, $this->user('maria'));
        $hers    = Messages::search($this->user('eleni'), 'τιμολ', null, 50, $maria);
        $all     = Messages::search($this->user('eleni'), '', null, 50, $maria);
        $about   = Messages::search($this->user('eleni'), '', null, 50, null, $maria);
        $files   = Files::sentBy($maria, $this->user('eleni'));
        $rootAll = Files::sentBy($maria, $this->user('root'));
        $refused = [Files::sentBy($maria, $this->user('tasos')), Messages::search($this->user('eleni'), '', null, 50, null, $this->ids['tasos'])];

        // Assert
        $this->assertSame(['Μαρία Κ.', 1700000000, 7200, $dm, true], [$profile['name'], $profile['lastSignIn'], $profile['utcOffset'], $profile['dm'], $profile['muted']]);
        $this->assertSame([['id' => $general, 'title' => '#general']], $profile['shared'], 'not the channel only the reader is in, nor the direct one');
        $this->assertSame(['Ρόλος' => 'Υποστήριξη #' . $maria], $profile['fields']);
        $this->assertSame([['label' => 'Καρτέλα', 'url' => '/admin/Users/' . $maria, 'icon' => '👤']], $profile['links'], 'a script address is no link');
        $this->assertSame([null, null, false], [$other['utcOffset'], $other['dm'], $other['muted']]);
        $this->assertNull($none, 'a translator who may not use the conversations, in none the reader reads: a stranger');
        $this->assertSame(['Τάσος', false, null], [$seen['name'], $seen['canMessage'], $seen['dm']], 'in a conversation the reader reads: shown, but not to be written to');
        $this->assertNotNull($byRoot, 'root reads every conversation');
        $this->assertNull($hidden, 'in a closed one the reader does not read: still a stranger');
        $this->assertTrue($profile['canMessage']);
        $this->assertFalse($self['canMessage'], 'nobody writes to themselves');
        $this->assertSame([$said], array_column($hers, 'id'));
        $this->assertCount(2, $all, 'hers alone, without words');
        $this->assertSame([$named], array_column($about, 'id'));
        $this->assertSame(['report.txt'], array_column($files, 'name'), 'not one in a conversation the reader does not read');
        $this->assertSame(['hidden.txt', 'report.txt'], array_column($rootAll, 'name'), 'root reads them all');
        $this->assertSame([[], []], $refused, 'a translator reads none; nobody mentions tasos');
    }

    /**
     * People's faces are the application's: `conversations.avatars` is asked once for the ids, with
     * the reader, and what it answers is kept only for ids asked about and for an address of the site
     * or http(s) — a script is no picture. Without the hook nobody has one; a profile carries its own.
     */
    #[DataProvider('databases')]
    public function testFacesAreTheApplicationsPictures(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $none  = People::avatars([$eleni, $maria], $this->user('eleni'));
        $asked = [];
        Application::getInstance()->applicationInfo['conversations']['avatars'] = function (array $ids, object $reader) use (&$asked, $maria, $nikos): array {
            $asked[] = [$ids, (int) $reader->userid];

            return [$maria => '/photos/' . $maria . '.jpg', $nikos => 'javascript:alert(1)', 4242 => '/photos/stranger.jpg'];
        };

        // Act
        $faces   = People::avatars([$eleni, $maria, $nikos, $maria, 0], $this->user('eleni'));
        $profile = People::profile($maria, $this->user('eleni'));
        $empty   = People::avatars([], $this->user('eleni'));

        // Assert
        $this->assertSame([], $none, 'no hook: the initials');
        $this->assertSame([$maria => '/photos/' . $maria . '.jpg'], $faces, 'not a script, not somebody not asked about');
        $this->assertSame([[$eleni, $maria, $nikos], $eleni], $asked[0], 'each id once, with the reader');
        $this->assertSame('/photos/' . $maria . '.jpg', $profile['avatar']);
        $this->assertSame([], $empty);
    }

    /**
     * People's names are the application's too: `conversations.names` is asked once for the ids
     * — after the default first/last-name (or username) names are already computed — with the
     * reader where one is known, null otherwise; what it answers replaces the default, but only
     * for an id asked about and only with a non-empty name, same rule-shape as the avatars hook
     * above. Without the hook, or for an id it has nothing to say about, the default stands.
     */
    #[DataProvider('databases')]
    public function testNamesAreTheApplicationsToo(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria, $nikos] = [$this->ids['eleni'], $this->ids['maria'], $this->ids['nikos']];
        $default = People::names([$eleni, $maria]);
        $asked   = [];
        Application::getInstance()->applicationInfo['conversations']['names'] = function (array $ids, ?object $reader) use (&$asked, $eleni, $maria): array {
            $asked[] = [$ids, $reader !== null ? (int) $reader->userid : null];

            return [$maria => 'Μαρία (nickname)', 4242 => 'a stranger', $eleni => ''];
        };

        // Act
        $named   = People::names([$eleni, $maria, $nikos], $this->user('eleni'));
        $noOne   = People::names([$eleni, $maria, $nikos]);
        $profile = People::profile($maria, $this->user('eleni'));
        $empty   = People::names([]);

        // Assert
        $this->assertArrayHasKey($maria, $default, 'named by the default before any hook runs');
        $this->assertNotSame('Μαρία (nickname)', $default[$maria], 'the default, not yet overridden');
        $this->assertSame('Μαρία (nickname)', $named[$maria], 'replaced by the hook');
        $this->assertSame($default[$eleni] ?? null, $named[$eleni], 'an empty override from the hook leaves the default');
        $this->assertArrayHasKey($nikos, $named, 'untouched by the hook, still named by the default');
        $this->assertArrayNotHasKey(4242, $named, 'not one of the ids asked about');
        $this->assertSame([[$eleni, $maria, $nikos], $eleni], $asked[0], 'each id once, with the reader');
        $this->assertArrayHasKey(1, $asked, 'the hook ran for $noOne too, without a reader');
        $this->assertSame([$eleni, $maria, $nikos], $asked[1][0]);
        $this->assertNull($asked[1][1], 'no reader — $reader is null, not an error');
        $this->assertSame('Μαρία (nickname)', $noOne[$maria], 'the hook runs with or without a reader');
        $this->assertSame('Μαρία (nickname)', $profile['name'], 'a profile uses the same, overridden name');
        $this->assertSame([], $empty);
    }

    /**
     * A reply also sent to the conversation stays in its thread and is listed with the conversation's
     * own messages, in order, showing what it answers; it counts as unread like them and moves the
     * conversation's newest; `broadcast` without a thread is refused. Told as any message is, marked.
     */
    #[DataProvider('databases')]
    public function testAReplyAlsoSentToTheConversation(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);
        $root    = Messages::post($general, $eleni, '**Ποιος** κοιτάζει το <@' . $maria . '> θέμα;');
        Conversations::markRead($general, $maria, $root);

        // Act
        $quiet = Messages::post($general, $maria, 'μόνο στο νήμα', ['thread' => $root]);
        $loud  = Messages::post($general, $maria, 'και στο κανάλι', ['thread' => $root, 'broadcast' => true]);
        $after = Messages::post($general, $eleni, 'ευχαριστώ');
        $top   = Messages::list($general);
        $inThread = Messages::list($general, ['thread' => $root]);
        $unread = Conversations::counts($general, $eleni, $root);
        try {
            Messages::post($general, $eleni, 'χωρίς νήμα', ['broadcast' => true]);
            $refused = null;
        } catch (\InvalidArgumentException $e) {
            $refused = $e->getMessage();
        }
        $activity = array_values(array_filter($this->dispatched, static fn (array $d): bool => $d[0] === 'conversation.message.posted'));

        // Assert
        $this->assertSame([$root, $loud, $after], array_column($top, 'id'), 'the broadcast reply among the conversation\'s own, the other not');
        $this->assertSame([$root, $quiet, $loud], array_column($inThread, 'id'), 'and in its thread');
        $this->assertSame(['id' => $root, 'author' => 'Ελένη Σ.', 'text' => 'Ποιος κοιτάζει το @Μαρία Κ. θέμα;'], $top[1]['rootPreview']);
        $this->assertSame([true, $root], [$top[1]['broadcast'], $top[1]['threadRootId']]);
        $this->assertNull($top[0]['rootPreview']);
        $this->assertSame(2, $top[0]['replyCount']);
        $this->assertSame(1, $unread['unread'], 'eleni: maria\'s broadcast reply, not the quiet one nor her own');
        $this->assertSame($after, Conversations::get($general)['lastMessageId']);
        $this->assertNotNull($refused);
        $this->assertCount(4, $activity, 'every message is told, the broadcast one too');
    }

    /**
     * Two different emoji from one person on one message are two reactions, and the same emoji
     * twice is one. MySQL's `utf8mb4_unicode_ci` compares every emoji equal (😍 = 💝), so under
     * the unique key the second was dropped; the migration makes the column binary and keeps
     * every row it had. PostgreSQL tells them apart under either, and the migration skips it.
     */
    #[DataProvider('databases')]
    public function testEveryEmojiIsItsOwnReaction(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general     = Conversations::create('channel', 'general', [$maria], $eleni);
        $first       = Messages::post($general, $eleni, 'καλημέρα');
        $application = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $application->database = $this->db;
        $migration   = new \Pramnos\Framework\Migrations\Conversations\MakeConversationReactionsEmojiBinary($application);
        $count       = fn (): int => count($this->db->queryBuilder()->table('chat.conversation_reactions')->where('messageid', $first)->getAll());

        // Act
        $migration->down();
        Messages::react($first, $maria, '😍');
        Messages::react($first, $maria, '💝');
        $before = $count();
        $migration->up();
        Messages::react($first, $maria, '💝');
        Messages::react($first, $maria, '😍');
        $emoji = array_column($this->db->queryBuilder()->table('chat.conversation_reactions')->where('messageid', $first)->orderBy('id')->getAll(), 'emoji');

        // Assert
        // The old collation on MySQL: 💝 taken for the 😍 already there.
        $this->assertSame($type === 'postgresql' ? 2 : 1, $before);
        $this->assertSame(['😍', '💝'], $emoji, 'both, the row already there kept, and 😍 again written once');
    }

    /**
     * On TimescaleDB the messages are a hypertable, compressed after a quarter and never dropped.
     */
    public function testOnTimescaleTheMessagesAreAHypertable(): void
    {
        // Arrange
        $this->boot('postgresql', 'timescaledb', 5432, 'postgres');

        // Act
        $rows = $this->db->queryBuilder()->table('timescaledb_information.hypertables')->where('hypertable_name', 'conversation_messages')->getAll();
        $jobs = $this->db->queryBuilder()->table('timescaledb_information.jobs')->where('hypertable_name', 'conversation_messages')->getAll();

        // Assert
        $this->assertCount(1, $rows);
        $this->assertSame(['policy_compression'], array_column($jobs, 'proc_name'), 'compressed, and no retention');
    }

    /**
     * The very first message on a freshly-opened connection gets a correct, loadable id.
     *
     * `Messages::post()` used to read the new id back with `Database::getInsertId()`, which
     * on PostgreSQL runs `currval()` on `messageid`'s own sequence — a second statement,
     * after the INSERT. `conversation_messages` is a hypertable (see
     * {@see testOnTimescaleTheMessagesAreAHypertable()}), and a row that opens a new chunk
     * can leave `currval()` answering "not yet defined in this session" even though the
     * INSERT that just ran defined it — reported against this exact code path (FW-280).
     * `post()` now reads the id back with `RETURNING`, in the same statement as the INSERT,
     * which has no such race. This boots a fresh probe connection and posts as the first
     * write to the table — the shape of the report — rather than relying on an earlier
     * insert in the same test to have already warmed up the session.
     */
    public function testTheFirstMessageOnAFreshConnectionGetsAUsableId(): void
    {
        // Arrange
        $this->boot('postgresql', 'timescaledb', 5432, 'postgres');
        $this->team();
        $general = Conversations::create('channel', 'general', [$this->ids['maria']], $this->ids['eleni']);

        // Act — the first write to conversation_messages on this connection
        $id = Messages::post($general, $this->ids['eleni'], 'πρώτο μήνυμα');

        // Assert — a real id, not 0 from a RETURNING clause that silently found nothing
        $this->assertGreaterThan(0, $id);
        $loaded = Messages::get($id);
        $this->assertNotNull($loaded, 'the id RETURNING handed back must be the row that was just written');
        $this->assertSame('πρώτο μήνυμα', $loaded['body'] ?? null);
    }

    /**
     * A temporary mute (FW-610): `mute($id, $person, true, $until)` mutes only until `$until`, not
     * for good — `member()['muted']` and `forPerson()`'s own `muted` agree it is muted while that
     * holds, and stop agreeing once it is in the past, without anybody having un-muted it by hand.
     * The permanent `muted` column is left exactly as it was by a temporary mute, and a real
     * un-mute (no `$until`) clears a temporary one still running too.
     */
    #[DataProvider('databases')]
    public function testATemporaryMuteExpiresByItselfWithoutTouchingThePermanentOne(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $this->team();
        [$eleni, $maria] = [$this->ids['eleni'], $this->ids['maria']];
        $general = Conversations::create('channel', 'general', [$maria], $eleni);

        // Act
        Conversations::mute($general, $maria, true, time() + 3600);           // snoozed an hour
        $whileSnoozed = Conversations::member($general, $maria)['muted'];
        $sidebarWhileSnoozed = Conversations::forPerson($maria)[0]['muted'];
        Conversations::mute($general, $maria, true, time() - 10);             // already in the past: as if never snoozed
        $afterExpiry = Conversations::member($general, $maria)['muted'];
        Conversations::mute($general, $maria, true, time() + 3600);
        Conversations::mute($general, $maria, false);                        // a real un-mute, no $until
        $afterUnmute = Conversations::member($general, $maria)['muted'];

        // Assert
        $this->assertTrue($whileSnoozed, 'muted while the snooze still runs');
        $this->assertTrue($sidebarWhileSnoozed, 'forPerson() agrees: the same single source of truth');
        $this->assertFalse($afterExpiry, 'an expired snooze is not muted any more, by itself');
        $this->assertFalse($afterUnmute, 'un-muting for good also clears a snooze still running');
    }
}

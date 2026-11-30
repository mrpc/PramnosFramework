<?php

declare(strict_types=1);

namespace Pramnos\Conversations;

/**
 * What the sidebar's entries above the conversations show one reader, across all of theirs: the
 * threads they take part in, what happened to them (mentions, reactions, replies), every unread
 * message, what they sent, and what they kept for later.
 *
 * Only conversations the reader is in count — an `@all` in a channel they never joined is not
 * theirs. Each list is newest first and bounded; messages come as {@see Messages::present()} gives
 * them, with their conversation's name.
 */
final class Inbox
{
    /** The most a list gives. */
    public const LIMIT = 50;

    /**
     * The threads somebody takes part in — they wrote the root or a reply — newest reply first,
     * each with how many replies came from others since their own last word there, and the latest.
     *
     * `newReplies` counts past the later of their own last word there and the thread's own read
     * point ({@see Threads}, FW-498): merely reading a thread, without replying, used to leave
     * every reply in it "new" for ever.
     *
     * @return list<array{root: array<string, mixed>, latest: ?array<string, mixed>, replies: int, newReplies: int}>
     */
    public static function threads(int $person, int $limit = 30): array
    {
        $roots = self::roots($person);
        if ($roots === []) {
            return [];
        }
        $rows = self::messages()->select(['messageid'])->whereIn('messageid', $roots)->whereIn('conversationid', self::mine($person))
            ->where('replycount', '>', 0)->orderBy('lastreplyat', 'desc')->limit(max(1, min(self::LIMIT, $limit)))->getAllOrFail();
        $ids         = array_map('intval', array_column($rows, 'messageid'));
        $threadReads = Threads::readMany($ids, $person);
        $out  = [];
        foreach (Messages::many($ids) as $root) {
            // Their own newest reply, by when written; else the root, if it is theirs.
            $mine = (int) (Messages::inOrder(self::messages()->select(['messageid'])->where('threadrootid', $root['id'])
                ->where('authorid', $person), 'desc')->limit(1)->getAllOrFail()[0]['messageid'] ?? 0);
            $since = $mine ?: ($root['authorId'] === $person ? $root['id'] : 0);
            $threadRead = $threadReads[$root['id']]['lastReadId'] ?? 0;
            if ($threadRead > 0 && ($since === 0 || Messages::isAfter($threadRead, $since))) {
                $since = $threadRead;
            }
            $new   = (int) (Messages::beyond(self::messages()->select([new \Pramnos\Database\Expression('COUNT(*) AS n')])->where('threadrootid', $root['id']), $since)
                ->whereNull('deletedat')->where(self::others($person))->getAllOrFail()[0]['n'] ?? 0);
            $latest = Messages::inOrder(self::messages()->select(['messageid'])->where('threadrootid', $root['id'])->whereNull('deletedat'), 'desc')
                ->limit(1)->getAllOrFail()[0]['messageid'] ?? null;
            $out[] = ['root' => $root, 'latest' => $latest === null ? null : (Messages::many([(int) $latest])[0] ?? null),
                'replies' => $root['replyCount'], 'newReplies' => $new];
        }

        return $out;
    }

    /**
     * What happened to somebody, newest first: messages that mention them, `@all` or `@online`
     * where they are; reactions to what they wrote; replies in the threads they take part in — and,
     * with `conversations.activity_dms_and_all_posts` on (FW-595, off by default), every other
     * message in a dm/group (`kind: 'dm'`) or in a channel where their own `notify` is `'all'`
     * (`kind: 'channel'`), as Slack's "What to show in Activity" also counts those two. Their own
     * doing is left out, and so are the messages of the quiet sources ({@see quietSources()}).
     *
     * @return list<array{kind: string, at: int, message: array<string, mixed>, by: ?int, emoji: ?string, byName: ?string}>
     */
    public static function activity(int $person, int $limit = self::LIMIT): array
    {
        $limit = max(1, min(self::LIMIT, $limit));
        $mine  = self::mine($person);
        if ($mine === []) {
            return [];
        }
        $db    = Conversations::db();
        $items = [];
        foreach ($db->queryBuilder()->table('chat.conversation_mentions')->select(['messageid', 'createdat'])->whereIn('conversationid', $mine)
            ->where(static function ($q) use ($person): void {
                $q->where('participantid', $person)->whereIn('kind', ['all', 'online'], 'or');
            })->orderBy('id', 'desc')->limit($limit)->getAllOrFail() as $row) {
            $items['m' . $row['messageid']] = ['kind' => 'mention', 'at' => (int) $row['createdat'], 'id' => (int) $row['messageid'], 'by' => null, 'emoji' => null];
        }
        foreach ($db->queryBuilder()->table('chat.conversation_reactions AS r')
            ->join('chat.conversation_messages AS m', 'm.messageid', '=', 'r.messageid')
            ->select(['r.messageid', 'r.participantid', 'r.emoji', 'r.createdat'])
            ->where('m.authorid', $person)->where('r.participantid', '!=', $person)->whereIn('m.conversationid', $mine)
            ->orderBy('r.createdat', 'desc')->limit($limit)->getAllOrFail() as $row) {
            $items[] = ['kind' => 'reaction', 'at' => (int) $row['createdat'], 'id' => (int) $row['messageid'],
                'by' => (int) $row['participantid'], 'emoji' => (string) $row['emoji']];
        }
        $roots = self::roots($person);
        if ($roots !== []) {
            foreach (self::messages()->select(['messageid'])->whereIn('threadrootid', $roots)->whereIn('conversationid', $mine)
                ->whereNull('deletedat')->where(self::others($person))->orderBy('created_at', 'desc')->orderBy('messageid', 'desc')->limit($limit)->getAllOrFail() as $row) {
                // A reply that mentions them is told once, as the mention.
                $items['m' . $row['messageid']] ??= ['kind' => 'reply', 'at' => 0, 'id' => (int) $row['messageid'], 'by' => null, 'emoji' => null];
            }
        }
        if ((bool) (Conversations::settings()['activity_dms_and_all_posts'] ?? false)) {
            foreach (self::plainActivity($person, $mine, $limit) as $key => $item) {
                $items[$key] ??= $item;
            }
        }
        $quiet = self::quietSources();
        $messages = [];
        foreach (Messages::many(array_values(array_unique(array_column($items, 'id')))) as $message) {
            $messages[$message['id']] = $message;
        }
        $out = [];
        foreach ($items as $item) {
            $message = $messages[$item['id']] ?? null;
            // Gone, or what they wrote themselves: not something that happened to them.
            // A quiet source's message — a bot's reminder — is not activity: it stays in its conversation.
            if ($message === null || $message['deletedAt'] !== null || ($item['kind'] !== 'reaction' && $message['authorId'] === $person)
                || in_array($message['source'], $quiet, true)) {
                continue;
            }
            $out[] = ['kind' => $item['kind'], 'at' => $item['at'] ?: $message['at'], 'message' => $message, 'by' => $item['by'], 'emoji' => $item['emoji']];
        }
        usort($out, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $out   = array_slice($out, 0, $limit);
        $names = People::names(array_values(array_unique(array_filter(array_column($out, 'by')))));

        return array_map(static fn (array $item): array => $item + ['byName' => $item['by'] === null ? null : ($names[$item['by']] ?? '#' . $item['by'])], $out);
    }

    /** The user detail the moment somebody last saw their activity is kept in. */
    public const ACTIVITY_SEEN = 'activityseen';

    /** When somebody last saw their activity, kept on the server so every device agrees; null for never. */
    public static function activitySeen(int $person): ?int
    {
        $at = (new \Pramnos\User\User($person))->{self::ACTIVITY_SEEN} ?? null;

        return is_numeric($at) && (int) $at > 0 ? (int) $at : null;
    }

    /** Somebody saw their activity: up to now, or to `$at`. Never moved back. */
    public static function sawActivity(int $person, ?int $at = null): void
    {
        $user = new \Pramnos\User\User($person);
        $at ??= time();
        if ((int) ($user->userid ?? 0) !== $person || $at <= (int) (self::activitySeen($person) ?? 0)) {
            return;
        }
        $user->{self::ACTIVITY_SEEN} = (string) $at;
        $user->save();
    }

    /**
     * How many of somebody's activity they have not seen yet, for a badge: newer than
     * {@see activitySeen()}, and — a mention or a reply — still unread past their read point,
     * which is the conversation's own (`lastreadid`) for a mention, and a thread's own
     * ({@see Threads}, FW-498) for a reply in one — falling back to the conversation's when the
     * thread has never been read at all, which is what happens before this existed. Read there,
     * it was seen. A reaction has no message of its own to be "unread", so it counts past
     * `readat` instead (FW-497) — the moment {@see Conversations::markRead()} last ran there,
     * whether or not that moved `lastreadid`: a reaction arriving while they are already caught
     * up on every message would otherwise count for ever, since nothing about it is ever "read".
     * Counted over the newest {@see LIMIT}; the activity itself still lists everything.
     *
     * @param list<array<string, mixed>>|null $activity Their activity, where it was read already
     */
    public static function unseenActivity(int $person, ?array $activity = null): int
    {
        $seen = self::activitySeen($person) ?? 0;
        $new  = array_filter($activity ?? self::activity($person), static fn (array $a): bool => (int) $a['at'] > $seen);
        if ($new === []) {
            return 0;
        }
        $read   = [];
        $readAt = [];
        foreach (Conversations::db()->queryBuilder()->table('chat.conversation_members')->select(['conversationid', 'lastreadid', 'readat'])
            ->where('participantid', $person)->getAllOrFail() as $row) {
            $read[(int) $row['conversationid']]   = (int) $row['lastreadid'];
            $readAt[(int) $row['conversationid']] = (int) ($row['readat'] ?? 0);
        }
        $roots       = array_values(array_unique(array_filter(array_map(
            static fn (array $a): int => $a['kind'] === 'reply' ? (int) ($a['message']['threadRootId'] ?? 0) : 0,
            $new
        ))));
        $threadReads = Threads::readMany($roots, $person);
        $at          = Messages::positions([...array_values($read),
            ...array_map(static fn (array $r): int => $r['lastReadId'], $threadReads),
            ...array_map(static fn (array $a): int => (int) $a['message']['id'], $new)]);

        return count(array_filter($new, static function (array $a) use ($read, $readAt, $threadReads, $at): bool {
            $conversationId = (int) $a['message']['conversationId'];
            if ($a['kind'] === 'reaction') {
                return (int) $a['at'] > ($readAt[$conversationId] ?? 0);
            }
            $id   = (int) $a['message']['id'];
            $root = $a['kind'] === 'reply' ? (int) ($a['message']['threadRootId'] ?? 0) : 0;
            $upto = $root > 0 && isset($threadReads[$root]) ? $threadReads[$root]['lastReadId'] : ($read[$conversationId] ?? 0);

            return Messages::standsAfter($id, $at[$id] ?? null, $upto, $at[$upto] ?? null);
        }));
    }

    /**
     * The sources of the messages that are not conversation — a reminder a bot posts, say
     * (`SystemPost::post(..., ['source' => 'todo'])`): `'conversations' => ['quiet_sources' =>
     * ['todo']]`. {@see unreads()} and {@see activity()} leave them out; they stay in their conversation.
     *
     * @return list<string>
     */
    public static function quietSources(): array
    {
        $quiet = Conversations::settings()['quiet_sources'] ?? [];

        return is_array($quiet) ? array_values(array_filter(array_map('strval', $quiet), static fn (string $s): bool => $s !== '')) : [];
    }

    /**
     * Every message somebody has not read, conversation by conversation — the newest first, each
     * conversation's messages oldest first, at most `$each` of them. Muted ones are left out, and
     * so are the messages of the quiet sources ({@see quietSources()}): a conversation with only
     * those unread is not listed, and `unread` does not count them.
     *
     * @return list<array{id: int, title: string, unread: int, lastMessageId: ?int, messages: list<array<string, mixed>>}>
     */
    public static function unreads(int $person, int $each = 20): array
    {
        $out   = [];
        $quiet = self::quietSources();
        foreach (Conversations::forPerson($person) as $c) {
            if ($c['muted'] || $c['unread'] === 0 || $c['archivedAt'] !== null) {
                continue;
            }
            $unread = static fn (): \Pramnos\Database\QueryBuilder => Messages::beyond(Messages::inStream(self::messages())
                ->where('conversationid', $c['id']), $c['lastReadId'])->whereNull('deletedat')->where(self::others($person));
            $query = $unread()->select(['messageid']);
            if ($quiet !== []) {
                $query->where(static function ($q) use ($quiet): void {
                    $q->whereNull('source')->orWhereNotIn('source', $quiet);
                });
            }
            $ids = array_map('intval', array_column(Messages::inOrder($query, 'desc')->limit(max(1, min(self::LIMIT, $each)))->getAllOrFail(), 'messageid'));
            $out[] = ['id' => $c['id'], 'title' => Conversations::names([$c['id']])[$c['id']] ?? '', 'unread' => $c['unread'],
                'lastMessageId' => $c['lastMessageId'], 'messages' => Messages::many(array_reverse($ids))];
        }

        return $out;
    }

    /** What somebody wrote, newest first, where they can still read it. @return list<array<string, mixed>> */
    public static function sent(int $person, int $limit = self::LIMIT): array
    {
        $mine = self::mine($person);
        if ($mine === []) {
            return [];
        }

        return Messages::many(array_map('intval', array_column(self::messages()->select(['messageid'])->where('authorid', $person)
            ->whereIn('conversationid', $mine)->whereNull('deletedat')->orderBy('created_at', 'desc')->orderBy('messageid', 'desc')
            ->limit(max(1, min(self::LIMIT, $limit)))->getAllOrFail(), 'messageid')));
    }

    /** Keep a message for later, or let it go. */
    public static function save(int $messageId, int $person, bool $on = true): void
    {
        $table = Conversations::db()->queryBuilder()->table('chat.conversation_saved');
        if ($on) {
            $table->insertOrIgnore(['participantid' => $person, 'messageid' => $messageId, 'savedat' => time()]);

            return;
        }
        $table->where('participantid', $person)->where('messageid', $messageId)->delete();
    }

    /**
     * What somebody kept for later, the newest kept first — those they can still read.
     *
     * @return list<array<string, mixed>>
     */
    public static function saved(int $person): array
    {
        $readable = array_flip(Conversations::readable($person));

        return array_values(array_filter(Messages::many(self::savedIds($person)),
            static fn (array $m): bool => isset($readable[$m['conversationId']])));
    }

    /**
     * Which of these messages somebody kept, or all they kept.
     *
     * @param list<int>|null $among
     * @return list<int>
     */
    public static function savedIds(int $person, ?array $among = null): array
    {
        if ($among === []) {
            return [];
        }
        $query = Conversations::db()->queryBuilder()->table('chat.conversation_saved')->select(['messageid'])->where('participantid', $person);
        if ($among !== null) {
            $query->whereIn('messageid', $among);
        }

        return array_map('intval', array_column($query->orderBy('savedat', 'desc')->orderBy('messageid', 'desc')->limit(self::LIMIT * 4)->getAllOrFail(), 'messageid'));
    }

    /**
     * Every other message in a dm/group, or in a channel where their own `notify` is `'all'`
     * (FW-595) — `conversations.activity_dms_and_all_posts`'s two kinds, keyed as `mention`/`reply`
     * already are, so {@see activity()} only fills in what a mention or a reply did not already
     * cover.
     *
     * @param list<int> $mine
     * @return array<string, array{kind: string, at: int, id: int, by: null, emoji: null}>
     */
    private static function plainActivity(int $person, array $mine, int $limit): array
    {
        $db   = Conversations::db();
        $dm   = array_map('intval', array_column($db->queryBuilder()->table('chat.conversations')->select(['conversationid'])
            ->whereIn('conversationid', $mine)->whereIn('kind', ['dm', 'group'])->getAllOrFail(), 'conversationid'));
        $told = array_map('intval', array_column($db->queryBuilder()->table('chat.conversation_members')->select(['conversationid'])
            ->whereIn('conversationid', $mine)->where('participantid', $person)->where('notify', 'all')->getAllOrFail(), 'conversationid'));
        $channel = array_values(array_diff($told, $dm));
        if ($dm === [] && $channel === []) {
            return [];
        }
        $kindOf = array_fill_keys($dm, 'dm') + array_fill_keys($channel, 'channel');
        $out = [];
        foreach (Messages::inStream(self::messages())->select(['messageid', 'conversationid'])
            ->whereIn('conversationid', [...$dm, ...$channel])->whereNull('deletedat')->where(self::others($person))
            ->orderBy('created_at', 'desc')->orderBy('messageid', 'desc')->limit($limit)->getAllOrFail() as $row) {
            $out['m' . $row['messageid']] = ['kind' => $kindOf[(int) $row['conversationid']], 'at' => 0, 'id' => (int) $row['messageid'], 'by' => null, 'emoji' => null];
        }

        return $out;
    }

    /**
     * The roots of the threads somebody takes part in: theirs with replies, and those they replied in.
     *
     * @return list<int>
     */
    private static function roots(int $person): array
    {
        $replied = array_column(self::messages()->select(['threadrootid'])->where('authorid', $person)->whereNotNull('threadrootid')
            ->orderBy('created_at', 'desc')->orderBy('messageid', 'desc')->limit(500)->getAllOrFail(), 'threadrootid');
        $own     = array_column(self::messages()->select(['messageid'])->where('authorid', $person)->whereNull('threadrootid')
            ->where('replycount', '>', 0)->orderBy('created_at', 'desc')->orderBy('messageid', 'desc')->limit(500)->getAllOrFail(), 'messageid');

        return array_values(array_unique(array_map('intval', array_merge($replied, $own))));
    }

    /** The conversations somebody is in. @return list<int> */
    private static function mine(int $person): array
    {
        return array_map('intval', array_column(Conversations::db()->queryBuilder()->table('chat.conversation_members')->select(['conversationid'])
            ->where('participanttype', 'user')->where('participantid', $person)->whereNull('leftat')->getAllOrFail(), 'conversationid'));
    }

    /** Written by somebody else, or by the system. */
    private static function others(int $person): \Closure
    {
        return static function ($q) use ($person): void {
            $q->whereNull('authorid')->orWhere('authorid', '!=', $person);
        };
    }

    /** The messages table. */
    private static function messages(): \Pramnos\Database\QueryBuilder
    {
        return Conversations::db()->queryBuilder()->table('chat.conversation_messages');
    }
}

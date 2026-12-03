/**
 * The conversations client's logic (`resources/js/conversations/logic.js`), without a DOM: what the
 * Svelte components draw is worked out here.
 *
 * What has to hold: a message arriving twice is kept once, in order; a day gets its line, the unread
 * start where the reader stopped — never at their own message — and the same writer's messages
 * within minutes read as one block; the sidebar counts unread and mentions only where the reader is
 * not looking and did not write; a picked `@Name` is sent as `<@id>` and comes back as `@Name` to
 * edit; `@` and `:` are recognised at the cursor; people are matched ignoring accents.
 *
 * Run:
 *   node --test tests/js/conversations-logic.test.js
 */
'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

const load = () => import(pathToFileURL(path.join(__dirname, '..', '..', 'resources', 'js', 'conversations', 'logic.js')).href);

/** A message as the server gives it, with what a test needs to say. */
const message = (id, authorId, at, extra = {}) => ({ id, authorId, authorType: authorId === null ? 'system' : 'user', at, card: null, threadRootId: null, ...extra });

test('a message arriving twice is kept once, the newer copy, in order; replace adds nothing', async () => {
    // Arrange
    const { upsert, replace } = await load();
    const list = [message(1, 5, 100), message(3, 5, 300)];

    // Act
    const added = upsert(upsert(list, message(2, 7, 200)), message(2, 7, 200, { body: 'edited' }));
    const replaced = replace(list, message(9, 5, 900));

    // Assert
    assert.deepEqual(added.map((m) => m.id), [1, 2, 3], 'by id, oldest first');
    assert.equal(added[1].body, 'edited', 'the newer copy wins');
    assert.deepEqual(replaced.map((m) => m.id), [1, 3], 'a message not there is not added by replace');
});

test('a message stands by when it was written, then its id: history arriving later sits in its place, and unread starts after what was read', async () => {
    // Arrange — 7 was read; 9 is history written before it, 5 a message of the same second as 7
    const { upsert, timeline } = await load();
    let list = [message(4, 5, 100), message(7, 5, 300), message(8, 5, 400)];

    // Act
    list = upsert(list, message(9, 6, 200));
    list = upsert(list, message(5, 6, 300));
    const marks = timeline(list, 7, 1).map((i) => i.type === 'new' ? 'new' : i.message?.id).filter(Boolean);

    // Assert
    assert.deepEqual(list.map((m) => m.id), [4, 9, 5, 7, 8], 'by when written, then id');
    // 9 has a higher id than 7 but was written before it: read, as everything before 7.
    assert.deepEqual(marks, [4, 9, 5, 7, 'new', 8]);
});

test('the timeline: a line per day, the unread line once and never at the reader\'s own, blocks by writer', async () => {
    // Arrange
    const { timeline } = await load();
    const day1 = new Date(2026, 9, 21, 10, 0).getTime() / 1000;
    const day2 = new Date(2026, 9, 22, 9, 0).getTime() / 1000;
    const messages = [
        message(1, 7, day1),
        message(2, 7, day1 + 60),              // same writer, a minute later: continued
        message(3, 7, day1 + 60 * 20),         // twenty minutes later: a new block
        message(4, 5, day2),                   // the reader's own, after what they read: no line
        message(5, 9, day2 + 30),              // the first unread from someone else: the line
        message(6, null, day2 + 40, { card: { title: 'x' } }),   // a card is never continued
        message(7, null, day2 + 50, { card: { title: 'y' } }),
    ];

    // Act
    const items = timeline(messages, 3, 5);

    // Assert
    assert.deepEqual(items.map((i) => (i.type === 'message' ? i.message.id + (i.continued ? 'c' : '') : i.type)),
        ['day', '1', '2c', '3', 'day', '4', 'new', '5', '6', '7']);
    assert.equal(timeline(messages, 0, 5).some((i) => i.type === 'new'), false, 'nothing read yet: no line');
});

test('grouping (continued) does not change between a message\'s pending and settled state', async () => {
    // Arrange — the same writer, seconds apart: a pending message that would be grouped under the
    // previous one must still be grouped once settled, or the reader sees it gain and then lose a
    // header, avatar and name the instant the server answers.
    const { timeline, pendingMessage, failPending } = await load();
    const at = new Date(2026, 9, 21, 10, 0).getTime() / 1000;
    const pending = pendingMessage('pending:a', 'hello', 7, 'Μαρία', 12, null, []);
    pending.at = at + 5;
    const settled = { ...message(2, 7, at + 5) };          // what the server sends back for it — no pending/failed
    const failedMsg = failPending([pendingMessage('pending:b', 'again', 7, 'Μαρία', 12, null, [])], 'pending:b')[0];
    failedMsg.at = at + 10;

    // Act — each phase, timed alone against the same previous message
    const base = [message(1, 7, at)];
    const continuedWhile = (extra) => timeline([...base, extra], 0, 7).find((i) => i.type === 'message' && i.message.id === extra.id)?.continued;

    // Assert — pending, settled and failed all read the same: grouped, like any other reply this soon
    assert.equal(continuedWhile(pending), true);
    assert.equal(continuedWhile(settled), true);
    assert.equal(continuedWhile(failedMsg), true);
});

test('a picked @Name is sent as <@id>, longest names first, and comes back as @Name to edit', async () => {
    // Arrange
    const { mentionsToTokens, tokensToText } = await load();
    const picked = [{ id: 7, name: 'Μαρία' }, { id: 8, name: 'Μαρία Κ.' }];

    // Act
    const sent = mentionsToTokens('@Μαρία Κ. και @Μαρία, δείτε το', picked);
    const back = tokensToText('<@8> και <@7> και <@99>', { 7: 'Μαρία', 8: 'Μαρία Κ.' });

    // Assert
    assert.equal(sent, '<@8> και <@7>, δείτε το');
    assert.equal(back.text, '@Μαρία Κ. και @Μαρία και <@99>', 'an unknown id stays as it is');
    assert.deepEqual(back.picked, [{ id: 8, name: 'Μαρία Κ.' }, { id: 7, name: 'Μαρία' }]);
    assert.equal(mentionsToTokens(back.text, back.picked), '<@8> και <@7> και <@99>', 'round trip');
});

test('@ and : are recognised at the cursor; people are matched by any word, ignoring accents', async () => {
    // Arrange
    const { wordAt, suggestPeople, fold } = await load();
    const people = [{ id: 5, name: 'Ελένη Σ.' }, { id: 7, name: 'Μαρία Κ.' }, { id: 9, name: 'Νίκος Παππάς' }];

    // Act
    const mention = wordAt('γεια @μαρ', 9);
    const emoji = wordAt('τέλειο :thu', 11);
    const none = wordAt('email@host', 10);
    const found = suggestPeople(people, 'παπ', 5);
    const all = suggestPeople(people, 'a', 5, ['here', 'channel', 'everyone', 'all']);
    const here = suggestPeople(people, 'h', 5);
    const group = suggestPeople(people, 'sa', 5, ['here', 'channel', 'sales']);

    // Assert
    assert.deepEqual(mention, { sign: '@', word: 'μαρ', start: 5 });
    assert.deepEqual(emoji, { sign: ':', word: 'thu', start: 7 });
    assert.equal(none, null, 'an @ inside a word is not a mention');
    assert.deepEqual(found.map((p) => p.id), [9], 'by the surname, without its accent');
    assert.deepEqual(all.map((p) => p.name), ['all'], 'and a handle where it matches; never the reader');
    assert.deepEqual(here.map((p) => p.name), ['here'], 'without the conversation\'s handles, @here and @channel');
    assert.deepEqual(group.map((p) => p.name), ['sales'], 'a group of the application\'s');
    assert.equal(fold('Νίκος'), 'νικοσ');
});

test('who is typing fades; faces and sizes', async () => {
    // Arrange
    const { typingNow, initials, hue, size } = await load();

    // Act
    const typing = typingNow({ 5: { name: 'Α', until: 2000 }, 7: { name: 'Β', until: 500 } }, 1000);

    // Assert
    assert.deepEqual(Object.keys(typing), ['5']);
    assert.equal(initials('μαρία κωνσταντίνου'), 'ΜΚ');
    assert.equal(initials(''), '?');
    assert.equal(hue(7), hue(7));
    assert.deepEqual([size(500), size(2048), size(1536 * 1024), size(2 * 1024 * 1024)], ['500 B', '2 KB', '1.5 MB', '2 MB']);
});

test('the dock: the windows that fit, newest kept; the faces of recent conversations without one', async () => {
    // Arrange
    const { dockLayout } = await load();
    const conversations = [
        { id: 1, members: null, lastMessageAt: 900 },                 // a channel: never a face
        { id: 2, members: [5, 7], lastMessageAt: 800 },
        { id: 3, members: [5, 9], lastMessageAt: 700 },
        { id: 4, members: [5, 9, 12], lastMessageAt: 950 },
        { id: 5, members: [5, 14], lastMessageAt: 100 },
        { id: 6, members: [5, 15], lastMessageAt: 990, archivedAt: 1 },
    ];
    const windows = [{ id: 2, min: false }, { id: 3, min: true }, { id: 5, min: false }, { id: 4, min: false }];

    // Act
    const wide = dockLayout(conversations, windows, 1440);
    const middling = dockLayout(conversations, windows, 800);
    const narrow = dockLayout(conversations, windows, 390);
    const none = dockLayout(conversations, [], 1440);

    // Assert
    assert.deepEqual(wide.windows.map((w) => w.id), [3, 5, 4], 'three fit, the most recent');
    assert.deepEqual(wide.heads.map((c) => c.id), [2], 'a face for the one whose window did not fit');
    assert.deepEqual(middling.windows.map((w) => w.id), [5, 4], 'two fit');
    assert.deepEqual(narrow.windows.map((w) => w.id), [4], 'one on a phone');
    assert.deepEqual(narrow.heads, [], 'and no faces');
    assert.deepEqual(none.heads.map((c) => c.id), [4, 2, 3], 'newest first, three at most; no channel, nothing archived');
});

test('a command is one the application declared; anything else is sent as written', async () => {
    // Arrange
    const { commandIn } = await load();
    const list = [{ name: 'jira' }, { name: 'remind' }];

    // Act
    const found = [commandIn('/jira NAN-1', list), commandIn('  /Remind 15:00', list), commandIn('/shrug', list), commandIn('δες /jira', list), commandIn('/jira', list)];

    // Assert
    assert.deepEqual(found, ['jira', 'remind', null, null, 'jira']);
});

test('references are read in one request for everybody who asked at once, and kept', async () => {
    // Arrange
    const extras = await import(pathToFileURL(path.join(__dirname, '..', '..', 'resources', 'js', 'conversations', 'extras.js')).href);
    extras.forget();
    extras.configure({ refTypes: ['user', 'jira'], commands: [{ name: 'jira' }] });
    const asked = [];
    const api = { get: (p, q) => { asked.push(q.keys); return Promise.resolve({ cards: { 'user:5': { title: 'Ελένη' }, 'jira:NAN-1': null } }); } };

    // Act
    const [a, b] = await Promise.all([extras.cardsFor(api, ['user:5', 'invoice:9']), extras.cardsFor(api, ['jira:NAN-1', 'user:5'])]);
    const again = await extras.cardsFor(api, ['user:5']);
    const failing = { get: () => Promise.reject(new Error('down')) };
    const down = await extras.cardsFor(failing, ['user:7']);

    // Assert
    assert.deepEqual(asked, ['user:5,jira:NAN-1'], 'one request; nobody draws invoices');
    assert.deepEqual(a, { 'user:5': { title: 'Ελένη' } });
    assert.deepEqual(b, { 'jira:NAN-1': null, 'user:5': { title: 'Ελένη' } });
    assert.deepEqual(again, { 'user:5': { title: 'Ελένη' } }, 'kept: nothing asked again');
    assert.deepEqual(down, { 'user:7': null }, 'a failure shows the plain text');
    assert.deepEqual(extras.drawable(['user:1', 'x:2']), ['user:1']);
    assert.deepEqual(extras.commands(), [{ name: 'jira' }]);
});

test('a deleted message is left out, unless replies hang from it', async () => {
    // Arrange
    const { timeline } = await load();
    const at = new Date(2026, 9, 22, 10, 0).getTime() / 1000;
    const messages = [
        message(1, 7, at),
        message(2, 7, at + 10, { deletedAt: at + 20, replyCount: 0 }),
        message(3, 9, at + 30, { deletedAt: at + 40, replyCount: 2 }),
        message(4, 7, at + 50),
    ];

    // Act
    const shown = timeline(messages, 0, 5).filter((i) => i.type === 'message').map((i) => i.message.id);

    // Assert
    assert.deepEqual(shown, [1, 3, 4], 'gone, but a thread keeps its root');
});

/**
 * A face put away stays away until its conversation has a newer message, and nothing takes its
 * place — otherwise closing one face would only bring up the next, and the owner could never
 * clear the dock.
 */
test('the dock: a face put away stays away until a newer message, and nothing takes its place', async () => {
    // Arrange
    const { dockLayout } = await load();
    const conversations = [
        { id: 2, members: [5, 7], lastMessageAt: 800, lastMessageId: 20 },
        { id: 3, members: [5, 9], lastMessageAt: 700, lastMessageId: 30 },
        { id: 4, members: [5, 9, 12], lastMessageAt: 950, lastMessageId: 40 },
        { id: 5, members: [5, 14], lastMessageAt: 100, lastMessageId: 50 },
    ];

    // Act
    const away = dockLayout(conversations, [], 1440, { 4: 40 });
    const back = dockLayout(conversations.map((c) => (c.id === 4 ? { ...c, lastMessageId: 41 } : c)), [], 1440, { 4: 40 });

    // Assert
    assert.deepEqual(away.heads.map((c) => c.id), [2, 3], 'two faces, not the fourth moved up');
    assert.deepEqual(back.heads.map((c) => c.id), [4, 2, 3], 'a newer message brings it back');
});

/**
 * What the reader left in the sidebar is read back per reader, and a browser with nothing kept,
 * something unreadable, or storage that throws gives the sidebar as it starts — never an error.
 */
test('the sidebar\'s choices are kept per reader, and storage that fails is the sidebar as it starts', async () => {
    // Arrange
    const { sidebarPrefs, keepSidebarPrefs } = await load();
    const box = {};
    const storage = { getItem: (k) => box[k] ?? null, setItem: (k, v) => { box[k] = v; } };
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };

    // Act
    keepSidebarPrefs(5, { collapsed: { channels: true }, sort: {}, unreadOnly: true, noFaces: false }, storage);
    keepSidebarPrefs(5, { unreadOnly: true }, broken);
    box['pf-conv-side:6'] = '{nope';

    // Assert
    assert.equal(sidebarPrefs(5, storage).collapsed.channels, true);
    assert.equal(sidebarPrefs(5, storage).unreadOnly, true);
    assert.deepEqual(sidebarPrefs(6, storage), { collapsed: {}, sort: {}, unreadOnly: false, noFaces: false, hidden: {}, kept: {} }, 'unreadable');
    assert.deepEqual(sidebarPrefs(7, broken), { collapsed: {}, sort: {}, unreadOnly: false, noFaces: false, hidden: {}, kept: {} }, 'refused');
});

/**
 * The reader's own choices about the floating dock (FW-605) — showing at all, a message opening
 * its own window by itself, and for whom — kept and read back the same way the sidebar's are:
 * per reader, nothing kept or nothing readable is the dock as it starts.
 */
test('the dock\'s own choices — show it, open by itself, for whom — are kept per reader', async () => {
    // Arrange
    const { dockPrefs, keepDockPrefs } = await load();
    const box = {};
    const storage = { getItem: (k) => box[k] ?? null, setItem: (k, v) => { box[k] = v; } };
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };

    // Act
    keepDockPrefs(5, { off: true, autoOpenOff: true, vipOnly: [9] }, storage);
    keepDockPrefs(5, { autoOpenOff: true }, broken);
    box['pf-conv-dock-prefs:6'] = '{nope';

    // Assert
    assert.deepEqual(dockPrefs(5, storage), { off: true, autoOpenOff: true, vipOnly: [9], snoozeMinutes: 5, closeMarksRead: true }, 'snoozeMinutes/closeMarksRead default where not kept');
    assert.deepEqual(dockPrefs(6, storage), { off: false, autoOpenOff: false, vipOnly: [], snoozeMinutes: 5, closeMarksRead: true }, 'unreadable');
    assert.deepEqual(dockPrefs(7, broken), { off: false, autoOpenOff: false, vipOnly: [], snoozeMinutes: 5, closeMarksRead: true }, 'refused');
});

/**
 * Closing a window by hand (FW-608) holds its auto-open back for `snoozeMinutes` — the counter
 * and the face above the button keep updating regardless, only the window itself stays shut —
 * until that time passes, or the reader opens it again by hand, which lifts the snooze at once.
 */
test('closing a window by hand snoozes its auto-open; opening it again lifts the snooze', async () => {
    // Arrange
    const { isSnoozed, snoozeAfterClose, liftSnooze } = await load();
    const now = 1_800_000_000_000;

    // Act
    const untouched = snoozeAfterClose(12, {}, 0, now);                 // snoozeMinutes: 0 — no holding back
    const snoozed   = snoozeAfterClose(12, {}, 5, now);                  // 5 minutes
    const lifted    = liftSnooze(12, snoozed);
    const untouchedByLift = liftSnooze(99, snoozed);                     // nothing to lift: handed back as-is

    // Assert
    assert.deepEqual(untouched, {}, 'snoozeMinutes 0 never holds a window back');
    assert.equal(isSnoozed(12, snoozed, now), true, 'snoozed right after the close');
    assert.equal(isSnoozed(12, snoozed, now + 5 * 60000 - 1), true, 'still snoozed a moment before its minutes are up');
    assert.equal(isSnoozed(12, snoozed, now + 5 * 60000 + 1), false, 'no longer snoozed once its minutes have passed');
    assert.equal(isSnoozed(13, snoozed, now), false, 'a conversation never closed is never snoozed');
    assert.equal(isSnoozed(12, lifted, now), false, 'opened by hand: its own snooze is lifted at once');
    assert.deepEqual(untouchedByLift, snoozed, 'lifting a conversation with no snooze changes nothing');
});

/**
 * A new message opens its own window by itself unless the reader turned that off, or picked out
 * only a few people it should still happen for — in which case it opens only where one of them is
 * in the conversation, direct or group (FW-605).
 */
test('a new message opens its own window by itself, unless auto-open is off or the conversation has nobody picked out', async () => {
    // Arrange
    const { shouldAutoOpen } = await load();
    const everybody = { autoOpenOff: false, vipOnly: [] };
    const off = { autoOpenOff: true, vipOnly: [] };
    const onlyNine = { autoOpenOff: false, vipOnly: [9] };

    // Act & Assert
    assert.equal(shouldAutoOpen({ members: [1, 2] }, everybody), true, 'nobody picked out: everybody');
    assert.equal(shouldAutoOpen({ members: [1, 2] }, off), false, 'auto-open turned off entirely');
    assert.equal(shouldAutoOpen({ members: [1, 9] }, onlyNine), true, 'one of the people picked out is in it');
    assert.equal(shouldAutoOpen({ members: [1, 2] }, onlyNine), false, 'none of them are');
    assert.equal(shouldAutoOpen({ members: null }, onlyNine), false, 'no members at all (a bot) picks out nobody');
});

/**
 * A draft is kept per reader and conversation, an empty one forgotten — and storage that refuses
 * keeps nothing, without an error in the composer.
 */
test('drafts: kept per conversation, an empty one forgotten', async () => {
    // Arrange
    const { draftOf, keepDraft } = await load();
    const box = new Map();
    const storage = {
        getItem: (k) => (box.has(k) ? box.get(k) : null), setItem: (k, v) => box.set(k, v), removeItem: (k) => box.delete(k),
        key: (i) => [...box.keys()][i] ?? null, get length() { return box.size; },
    };
    const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); },
        key() { throw new Error('denied'); }, get length() { return 1; } };

    // Act
    keepDraft(5, 1, 'μισό', storage, 100);
    keepDraft(5, 2, 'άλλο', storage, 200);
    keepDraft(5, 3, 'θα σβηστεί', storage, 300);
    keepDraft(5, 3, '   ', storage, 400);
    keepDraft(6, 1, 'κάποιου άλλου', storage, 500);
    keepDraft(5, 9, 'x', broken);

    // Assert
    assert.equal(draftOf(5, 1, storage), 'μισό');
    assert.equal(draftOf(5, 3, storage), '', 'an empty draft is forgotten');
    assert.equal(draftOf(5, 1, broken), '');
});

/**
 * Somebody inactive is suggested for an `@` only when a whole part of their name is typed, so the
 * people who have long stopped signing in do not crowd the suggestions; their last sign-in reads as
 * a date, and never as none.
 */
test('an inactive person is suggested only by a whole part of their name', async () => {
    // Arrange
    const { suggestPeople, lastSignIn } = await load();
    const people = [{ id: 7, name: 'Νίκος Παππάς', inactive: 0 }, { id: 8, name: 'Νικολέτα Σ.', inactive: null }, { id: 9, name: 'Νίκη Α.' }];

    // Act
    const partial = suggestPeople(people, 'νικ', 5).map((p) => p.id);
    const whole = suggestPeople(people, 'νικος', 5).map((p) => p.id);

    // Assert
    assert.deepEqual(partial, [8, 9], 'not the inactive one');
    assert.deepEqual(whole, [7], 'his whole first name');
    assert.equal(lastSignIn(0), null);
    assert.equal(typeof lastSignIn(1700000000), 'string');
});

/**
 * A link card's video plays in its site's own player, YouTube's from its cookie-free domain and
 * Vimeo's without tracking, starting at once; an id cannot break out of the address, and a
 * provider with no player has none. YouTube's own player needs the embedding page's origin
 * (FW-602, its postMessage origin check otherwise refuses to play) when the caller has one to
 * give — an embedding page with no obvious origin of its own (an Electron shell, say) — and
 * carries on exactly as before when it does not.
 */
test('a card\'s video plays in its site\'s player, without cookies where there is such a player', async () => {
    // Arrange
    const { playerUrl } = await load();

    // Act
    const youtube = playerUrl({ provider: 'youtube', id: 'dQw4w9WgXcQ' });
    const vimeo = playerUrl({ provider: 'vimeo', id: '76979871' });
    const odd = playerUrl({ provider: 'youtube', id: 'a"b/c' });
    const withOrigin = playerUrl({ provider: 'youtube', id: 'dQw4w9WgXcQ' }, 'http://127.0.0.1:17873');
    const vimeoWithOrigin = playerUrl({ provider: 'vimeo', id: '76979871' }, 'http://127.0.0.1:17873');

    // Assert
    assert.equal(youtube, 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1');
    assert.equal(vimeo, 'https://player.vimeo.com/video/76979871?autoplay=1&dnt=1');
    assert.equal(odd, 'https://www.youtube-nocookie.com/embed/a%22b%2Fc?autoplay=1', 'escaped');
    assert.equal(playerUrl({ provider: 'spotify', id: 'x' }), null);
    assert.equal(playerUrl(null), null);
    assert.equal(withOrigin, 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&origin=http%3A%2F%2F127.0.0.1%3A17873', 'YouTube gets the origin, escaped');
    assert.equal(vimeoWithOrigin, 'https://player.vimeo.com/video/76979871?autoplay=1&dnt=1', 'origin is YouTube-only, unaffected here');
});

/**
 * A reaction is drawn as a standard shortcode's emoji, as one of the team's own pictures, or as it
 * is: a name with no emoji left (removed) reads as its text, never as a broken picture.
 */
test('a reaction is drawn as its emoji, its picture, or its text', async () => {
    // Arrange
    const { reactionGlyph } = await load();
    const emoji = { tada: '🎉' };
    const custom = { 'team-heart': '/e?name=team-heart' };

    // Act
    const shortcode = reactionGlyph(':tada:', emoji, custom);
    const ours = reactionGlyph(':team-heart:', emoji, custom);
    const gone = reactionGlyph(':old-one:', emoji, custom);
    const plain = reactionGlyph('👍', emoji, custom);

    // Assert
    assert.deepEqual(shortcode, { text: '🎉' });
    assert.deepEqual(ours, { src: '/e?name=team-heart', alt: ':team-heart:' });
    assert.deepEqual(gone, { text: ':old-one:' });
    assert.deepEqual(plain, { text: '👍' });
});

/**
 * The team's own emoji in HTML drawn on the client, as the server draws them: `:name:` becomes its
 * picture with the name as its words; inside code, inside a tag's attribute and for a name with
 * no emoji, it stays as written; an address cannot break out of the attribute.
 */
test('the team\'s emoji are drawn in HTML as the server draws them, never in code', async () => {
    // Arrange
    const { customEmojiHtml } = await load();
    const custom = { 'team-heart': '/e?name=team-heart&v=1', bad: '/x"onerror="y' };

    // Act
    const html = customEmojiHtml('<p>We :team-heart: it <code>:team-heart:</code> <a title=":team-heart:">x</a> :nope:</p>', custom);
    const odd = customEmojiHtml(':bad:', custom);

    // Assert
    assert.equal(html, '<p>We <img class="pf-conv-custom-emoji" src="/e?name=team-heart&amp;v=1" alt=":team-heart:" title=":team-heart:"> it '
        + '<code>:team-heart:</code> <a title=":team-heart:">x</a> :nope:</p>');
    assert.ok(odd.includes('src="/x&quot;onerror=&quot;y"'), 'escaped: ' + odd);
});

/**
 * `:kappa:` is a smirk until the application or the team gives it a picture; then the picture wins
 * over the shortcode of the same name.
 */
test('a picture given to a replaceable shortcode wins over its emoji', async () => {
    // Arrange
    const { reactionGlyph } = await load();
    const emoji = { kappa: '😏' };

    // Act
    const plain = reactionGlyph(':kappa:', emoji, {});
    const given = reactionGlyph(':kappa:', emoji, { kappa: '/e?name=kappa' });

    // Assert
    assert.deepEqual(plain, { text: '😏' });
    assert.deepEqual(given, { src: '/e?name=kappa', alt: ':kappa:' });
});

/**
 * A `:word` suggests the team's own emoji first, written `:name:` with their pictures, then the
 * shortcodes — and not a shortcode a picture of the team's has the name of (`:kappa:` is the
 * picture, not 😏). Fewer than two letters suggest nothing.
 */
test('the team\'s emoji are suggested first, in place of a shortcode of the same name', async () => {
    // Arrange
    const { suggestEmoji } = await load();
    const emoji = { kappa: '😏', kiss: '😘', smile: '😄' };
    const custom = { kappa: '/e?name=kappa', 'ka-team': '/e?name=ka-team' };

    // Act
    const ka = suggestEmoji('ka', emoji, custom);
    const ki = suggestEmoji('ki', emoji, custom);
    const short = suggestEmoji('k', emoji, custom);

    // Assert
    assert.deepEqual(ka, [
        { emoji: ':ka-team:', src: '/e?name=ka-team', label: ':ka-team:' },
        { emoji: ':kappa:', src: '/e?name=kappa', label: ':kappa:' },
    ], 'no 😏 beside the picture');
    assert.deepEqual(ki, [{ emoji: '😘', label: '😘 :kiss:' }]);
    assert.deepEqual(short, []);
});

/**
 * The dock never takes the focus from a field of the page the person reached first: a window that
 * finishes loading after they clicked into an input, a text area, a choice or an editable region
 * leaves it there. A field inside the chat, or nothing focused, is no reason to wait.
 */
test('the chat waits while the person is in a field of the page', async () => {
    // Arrange
    const { mayTakeFocus } = await load();
    const { createDom } = require('../../resources/js/pramnos-testing');
    const { document } = createDom({ url: 'https://app.test/admin/Users/edit' });
    const field = document.createElement('input');
    const editor = document.createElement('div');
    editor.setAttribute('contenteditable', 'true');
    const chat = document.createElement('section');
    const box = document.createElement('textarea');
    chat.appendChild(box);
    document.body.append(field, editor, chat);

    // Act
    const idle = mayTakeFocus(document, chat);
    field.focus();
    const inField = mayTakeFocus(document, chat);
    editor.focus();
    const inEditor = mayTakeFocus(document, chat);
    box.focus();
    const inChat = mayTakeFocus(document, chat);

    // Assert
    assert.equal(idle, true, 'nothing focused');
    assert.equal(inField, false, 'the person is typing in the page');
    assert.equal(inEditor, false);
    assert.equal(inChat, true, 'a field of the chat itself');
});

/**
 * A window the person opens — a click on a conversation or its head, or opening a minimised one —
 * asks for the focus; one opened by a message arriving, or restored on the next page, does not,
 * and what the next page restores carries no such ask.
 */
test('only a window the person opens takes the focus', async () => {
    // Arrange
    const { openWindow, minimiseWindow, keptWindows } = await load();

    // Act
    const clicked = openWindow([], 4);
    const arrived = openWindow([], 5, false);
    const already = openWindow([{ id: 5, min: true }], 5, false);
    const reopened = minimiseWindow([{ id: 6, min: true }], 6);
    const minimised = minimiseWindow([{ id: 6, min: false, focus: true }], 6);
    const restored = keptWindows([{ id: 4, min: false, focus: true }, { id: 'x' }]);

    // Assert
    assert.deepEqual(clicked, [{ id: 4, min: false, focus: true }]);
    assert.deepEqual(arrived, [{ id: 5, min: false, focus: false }]);
    assert.deepEqual(already, [{ id: 5, min: true }], 'a message does not open a minimised window');
    assert.deepEqual(reopened, [{ id: 6, min: false, focus: true }]);
    assert.deepEqual(minimised, [{ id: 6, min: true, focus: false }]);
    assert.deepEqual(restored, [{ id: 4, min: false }], 'the next page restores, it does not focus');
});

/** The emoji data: eight categories, each emoji named; what a search finds and what is kept. */
const loadEmoji = () => import(pathToFileURL(path.join(__dirname, '..', '..', 'resources', 'js', 'conversations', 'emoji-data.js')).href);

/**
 * A search finds the team's own first (as `:name:`, with its picture), then shortcodes, then any
 * emoji by its English name — a name starting with the words before one merely holding them, each
 * once; a leading colon is ignored, and nothing is found for nothing.
 */
test('emoji are found by name: the team\'s own, shortcodes, then English names', async () => {
    // Arrange
    const { searchEmoji, CATEGORIES } = await loadEmoji();
    const shortcodes = { fire: '🔥', kappa: '😏' };
    const custom = { kappa: '/e?name=kappa', firefly: '/e?name=firefly' };

    // Act
    const fire = searchEmoji('fire', shortcodes, custom);
    const kappa = searchEmoji(':kap', shortcodes, custom);
    const heart = searchEmoji('heart', {}, {});

    // Assert
    assert.equal(CATEGORIES.length, 8);
    assert.ok(CATEGORIES.every((c) => c.emoji.every(([e, name]) => e && name)), 'every emoji has a name');
    // A repeated emoji inside the same category gives Svelte's keyed {#each} two elements with
    // the same key; the tab for that category then stops reconciling (FW-587) — every category's
    // own list must hold each emoji once.
    assert.ok(
        CATEGORIES.every((c) => new Set(c.emoji.map(([e]) => e)).size === c.emoji.length),
        'no category repeats one of its own emoji',
    );
    assert.deepEqual(fire.slice(0, 2), [{ emoji: ':firefly:', name: 'firefly', src: '/e?name=firefly' }, { emoji: '🔥', name: 'fire' }]);
    assert.equal(new Set(fire.map((f) => f.emoji)).size, fire.length, 'each once');
    assert.deepEqual(kappa, [{ emoji: ':kappa:', name: 'kappa', src: '/e?name=kappa' }], 'the picture, not the smirk');
    assert.ok(heart.some((h) => h.emoji === '❤️' || h.name.includes('heart')));
    assert.deepEqual(searchEmoji('  ', shortcodes, custom), []);
});

/**
 * Frequent: the defaults until one is picked; a pick goes first, once, at most thirty; a browser
 * that keeps nothing gets the defaults and loses no pick.
 */
test('the frequent emoji are the latest picked, else the defaults', async () => {
    // Arrange
    const { frequentEmoji, rememberEmoji, DEFAULT_FREQUENT, FREQUENT_MAX } = await loadEmoji();
    const store = {};
    const storage = { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v; } };
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };

    // Act
    const before = frequentEmoji(storage);
    rememberEmoji('🔥', storage);
    rememberEmoji('👍', storage);
    const after = rememberEmoji('🔥', storage);
    for (let i = 0; i < 40; i++) { rememberEmoji(String(i), storage); }

    // Assert
    assert.deepEqual(before, DEFAULT_FREQUENT);
    assert.equal(DEFAULT_FREQUENT.length, 30);
    assert.deepEqual(after, ['🔥', '👍']);
    assert.equal(frequentEmoji(storage).length, FREQUENT_MAX);
    assert.deepEqual(frequentEmoji(broken), DEFAULT_FREQUENT);
    assert.deepEqual(rememberEmoji('🎉', broken), ['🎉'], 'not kept, not lost');
});

/** `/gif words` searches, `/gif` alone is trending; anything else, or no GIF provider, is text. */
test('/gif opens the GIF picker where GIFs are set up', async () => {
    // Arrange
    const { gifCommand } = await load();

    // Act
    const words = gifCommand('/gif happy dance ', true);
    const alone = gifCommand('/GIF', true);
    const off = gifCommand('/gif cats', false);
    const other = gifCommand('/giffy', true);

    // Assert
    assert.deepEqual(words, { query: 'happy dance' });
    assert.deepEqual(alone, { query: '' }, 'trending');
    assert.equal(off, null, 'no provider: sent as written');
    assert.equal(other, null);
});

/**
 * A pop-up closes on a press outside it and on Escape — not on a press inside it, nor on its own
 * toggle button — and only from the next tick, so the press that opened it does not close it;
 * destroyed, it listens no more.
 */
test('a pop-up closes on a press outside or Escape, but not on its own button', async () => {
    // Arrange
    const { dismiss } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'resources', 'js', 'conversations', 'dismiss.js')).href);
    const { createDom, Event } = require('../../resources/js/pramnos-testing');
    const { document } = createDom({ url: 'https://app.test/' });
    const pop = document.createElement('div');
    const inside = document.createElement('button');
    pop.appendChild(inside);
    const toggle = document.createElement('button');
    toggle.setAttribute('data-pf-toggle', '');
    const elsewhere = document.createElement('p');
    document.body.append(pop, toggle, elsewhere);
    let closed = 0;
    const press = (target) => target.dispatchEvent(new Event('pointerdown', { bubbles: true }));
    const escape = () => { const e = new Event('keydown', { bubbles: true }); e.key = 'Escape'; document.dispatchEvent(e); };

    // Act
    const action = dismiss(pop, () => { closed++; });
    press(elsewhere);
    const beforeTick = closed;
    await new Promise((r) => setTimeout(r, 5));
    press(inside);
    press(toggle);
    const afterOwn = closed;
    press(elsewhere);
    escape();
    const afterBoth = closed;
    action.destroy();
    press(elsewhere);

    // Assert
    assert.equal(beforeTick, 0, 'the press that opened it does not close it');
    assert.equal(afterOwn, 0, 'inside, and its own button');
    assert.equal(afterBoth, 2, 'a press outside, and Escape');
    assert.equal(closed, 2, 'destroyed: no longer listening');
});

/**
 * What stands for a conversation in the dock: a channel's or a group's picture where it has one —
 * never a direct conversation's, whose picture is its person's — else 🔒, #, ⚙ or the number of
 * members.
 */
test('a conversation is shown by its picture, else by its sign', async () => {
    // Arrange
    const { sign } = await load();

    // Act
    const shown = [
        sign({ kind: 'channel', slug: 'general', image: '/admin/Conversations/image?id=1&v=2' }),
        sign({ kind: 'group', members: [1, 2, 3], image: '/admin/Conversations/image?id=4&v=5' }),
        sign({ kind: 'dm', members: [1, 2], image: '/x.png' }),
        sign({ kind: 'private', slug: 'board' }),
        sign({ kind: 'system', slug: 'alerts', image: null }),
        sign({ kind: 'bot' }),
        sign({ kind: 'group', members: [1, 2, 3] }),
    ];

    // Assert
    assert.deepEqual(shown, [
        { image: '/admin/Conversations/image?id=1&v=2' },
        { image: '/admin/Conversations/image?id=4&v=5' },
        { text: '2' },            // a direct one: never the conversation's picture
        { text: '🔒' },
        { text: '#' },
        { text: '⚙' },
        { text: '3' },
    ]);
});

test('a pending message carries its own client id, not one the server could ever give a real message', async () => {
    // Arrange — the composer's optimistic placeholder, before `post/` has answered
    const { pendingMessage } = await load();

    // Act
    const message = pendingMessage('pending:abc', 'hello <@9>', 5, 'Γιώργος', 12, null, [{ id: 3, name: 'cat.png', size: 100 }]);

    // Assert
    assert.equal(message.id, 'pending:abc');
    assert.equal(typeof message.id, 'string', 'never a number: it must never collide with a real message id');
    assert.equal(message.pending, true);
    assert.equal(message.failed, false);
    assert.equal(message.authorId, 5);
    assert.equal(message.author, 'Γιώργος', 'its own name, not left for the "#id" fallback to show while it is pending');
    assert.equal(message.conversationId, 12);
    assert.equal(message.threadRootId, null);
    assert.equal(message.deletedAt, null, 'not deleted: shown, not skipped by timeline()');
    assert.ok(message.html.includes('hello &lt;@9&gt;'), 'shown escaped — the server has not rendered its markdown yet');
    assert.deepEqual(message.files, [{ id: 3, name: 'cat.png', size: 100 }]);
});

test('a pending message that could not be sent is kept, marked failed, not pending any more', async () => {
    // Arrange
    const { pendingMessage, failPending } = await load();
    const list = [pendingMessage('pending:a', 'one', 5, 'Γιώργος', 12, null, []), pendingMessage('pending:b', 'two', 5, 'Γιώργος', 12, null, [])];

    // Act
    const after = failPending(list, 'pending:a');

    // Assert — only the one named is touched; a server message id never named is left alone
    assert.equal(after[0].pending, false);
    assert.equal(after[0].failed, true);
    assert.equal(after[1].pending, true, 'the other pending message is untouched');
    assert.equal(failPending(list, 999).every((m) => !m.failed), true, 'an id nothing in the list has changes nothing');
});

test('a real message drops its own pending placeholder, whichever of its two paths (post/ answering, or its realtime echo) gets there first', async () => {
    // Arrange — the placeholder and the real message the server eventually sent back for it
    const { pendingMessage, dropOwnPending } = await load();
    const list = [message(1, 9, 50), pendingMessage('pending:a', 'hello', 5, 'Γιώργος', 12, null, [])];
    const real = message(2, 5, 60, { body: 'hello', threadRootId: null });

    // Act
    const after = dropOwnPending(list, real);

    // Assert — the placeholder for the same writer, thread and text is gone; everything else stands
    assert.deepEqual(after.map((m) => m.id), [1]);
    assert.deepEqual(dropOwnPending(list, { ...real, body: 'something else' }).map((m) => m.id), [1, 'pending:a'],
        'a different text is not this placeholder\'s match');
    assert.deepEqual(dropOwnPending([message(1, 9, 50)], real).map((m) => m.id), [1], 'no pending message at all: nothing to drop');
});

/**
 * "Mute until tomorrow" (FW-612) is minutes to the reader's own next local midnight — rounded, and
 * never 0 (a mute that ends the instant it is set is no mute at all).
 */
test('minutesUntilTomorrow() is the minutes to the next local midnight', async () => {
    // Arrange
    const { minutesUntilTomorrow } = await load();

    // Act & Assert
    assert.equal(minutesUntilTomorrow(new Date(2026, 11, 2, 0, 0, 0)), 24 * 60, 'exactly midnight: a full day to the next one');
    assert.equal(minutesUntilTomorrow(new Date(2026, 11, 2, 23, 59, 30)), 1, 'thirty seconds before midnight: rounds up to a minute, never 0');
    assert.equal(minutesUntilTomorrow(new Date(2026, 11, 2, 12, 0, 0)), 12 * 60, 'noon: twelve hours left in the day');
});

/**
 * "Open the whole page" (`props.popout`) opens in the same tab by default, or a named popup — the
 * same window reused by name, not piling up a new one each time — where the reader prefers that;
 * `?window=1` joins an existing query string with `&`, never breaking it.
 */
test('pageLink() opens the same tab, or a named popup where the reader prefers that', async () => {
    // Arrange
    const { pageLink } = await load();

    // Act & Assert
    assert.deepEqual(pageLink('/admin/Conversations', false, '#/c/12'), { href: '/admin/Conversations#/c/12', target: null });
    assert.deepEqual(pageLink('/admin/Conversations', true, '#/c/12'), { href: '/admin/Conversations?window=1#/c/12', target: 'pf-conversations' });
    assert.deepEqual(pageLink('/admin/Conversations?area=1', true), { href: '/admin/Conversations?area=1&window=1', target: 'pf-conversations' },
        'an existing query string is joined with &, not broken');
});

/**
 * FW-614: the emoji picker must clamp inside the nearest clipping ancestor (a Dock window), not
 * the browser viewport -- otherwise it can land visually detached from a small floating window,
 * over whatever sits behind it.
 */
test('pickerPlacement() clamps inside the given bounds, not the viewport', async () => {
    // Arrange: a Dock window's small clipping box, far from the edge of a much larger viewport.
    const { pickerPlacement } = await load();
    const bounds = { top: 400, left: 600, right: 920, bottom: 800 };
    const panel = { width: 260, height: 300 };

    // Act: an anchor near the bottom of that small box -- plenty of room in the viewport below it,
    // none left inside the box itself.
    const anchor = { top: 740, bottom: 760, left: 650 };
    const { top, left } = pickerPlacement(anchor, panel, bounds);

    // Assert: placed above the anchor, inside the box's own top edge -- not off at
    // anchor.bottom + 4 (760), which a viewport-only calculation would have allowed.
    assert.equal(top, 740 - 300 - 4);
    assert.ok(top >= bounds.top, 'never above the clipping box\'s own top edge');
    assert.ok(left >= bounds.left && left + panel.width <= bounds.right, 'kept within the box horizontally too');
});

test('pickerPlacement() falls back to below the anchor when there is room', async () => {
    // Arrange
    const { pickerPlacement } = await load();
    const bounds = { top: 0, left: 0, right: 1200, bottom: 900 };
    const anchor = { top: 100, bottom: 120, left: 50 };

    // Act
    const { top, left } = pickerPlacement(anchor, { width: 260, height: 300 }, bounds);

    // Assert
    assert.equal(top, 120 + 4);
    assert.equal(left, 50);
});

/**
 * FW-615: a Dock window shorter than the picker's own natural size (tabs+search+grid) must not
 * let the panel's bottom edge run past the window's own bottom -- `.pf-conv-window`'s
 * `overflow:hidden` clipped that silently, even though `top`/`left` themselves already landed
 * inside the window. The panel itself gets clamped to fit, via `maxHeight`/`maxWidth`.
 */
test('pickerPlacement() also clamps the panel\'s own size when bounds are too small to hold it', async () => {
    // Arrange: a Dock window only 300px tall and 280px wide -- shorter and narrower than the
    // picker's natural 400x352 (tabs+search+grid, and the emoji panel's fixed 22rem).
    const { pickerPlacement } = await load();
    const bounds = { top: 100, left: 600, right: 880, bottom: 400 };
    const panel = { width: 352, height: 400 };
    const anchor = { top: 150, bottom: 170, left: 620 };

    // Act
    const { top, left, maxWidth, maxHeight } = pickerPlacement(anchor, panel, bounds);

    // Assert: the panel's own clamped size (maxHeight/maxWidth) never exceeds what bounds has to
    // offer, and top+maxHeight / left+maxWidth never run past the window's own edges -- the bug
    // let top+panel.height (the UNCLAMPED size) exceed bounds.bottom even while top itself fit.
    assert.ok(maxHeight <= bounds.bottom - bounds.top, 'the panel cannot be taller than the window itself');
    assert.ok(maxWidth <= bounds.right - bounds.left, 'nor wider than the window itself');
    assert.ok(top + maxHeight <= bounds.bottom + 1, 'bottom edge stays inside, off by at most rounding');
    assert.ok(left + maxWidth <= bounds.right + 1, 'right edge stays inside, off by at most rounding');
});

/**
 * FW-617: the dock's own list groups conversations by section (channels, groups, direct messages,
 * the assistant) instead of one flat list sorted only by activity -- `conversationSection()` is the
 * classifier `DockList.svelte` groups by.
 */
test('conversationSection() sorts every conversation kind into one of four sections', async () => {
    // Arrange
    const { conversationSection } = await load();

    // Act & Assert
    assert.equal(conversationSection('channel'), 'channel');
    assert.equal(conversationSection('private'), 'channel', 'a closed channel groups with the open ones');
    assert.equal(conversationSection('system'), 'channel', 'the system channel groups with the others too');
    assert.equal(conversationSection('group'), 'group');
    assert.equal(conversationSection('dm'), 'dm');
    assert.equal(conversationSection('bot'), 'bot');
});

/**
 * FW-619: the dock's own list applies the same put-away filter the full sidebar does, mirrored
 * here from its own `isHidden()` — put away with its × until a newer message arrives than the one
 * it had then; still shown while open (no `current` concept in a flat, filterable list, unlike the
 * sidebar's single open pane, so it is left out of this signature).
 */
test('isHidden() stays hidden until a message newer than the one it had when put away', async () => {
    // Arrange
    const { isHidden } = await load();
    const c = { id: 5, lastMessageId: 40 };

    // Act & Assert
    assert.equal(isHidden(c, { 5: 40 }), true, 'put away at its own newest message: still hidden');
    assert.equal(isHidden({ ...c, lastMessageId: 41 }, { 5: 40 }), false, 'a newer message brings it back');
    assert.equal(isHidden(c, { 5: 50 }), true, 'hidden after an even newer message than this one: hidden');
    assert.equal(isHidden(c, {}), false, 'never put away at all');
});

/**
 * FW-619: a conversation nobody has written in for 30 days goes quiet on its own, same as one put
 * away by hand — unless starred or muted (an explicit choice, not inactivity) or already picked
 * back by the reader (`kept`, which then holds for good).
 */
test('isAutoHidden() goes quiet after 30 days of nothing written, unless starred, muted or kept', async () => {
    // Arrange
    const { isAutoHidden } = await load();
    const now = 1_700_000_000_000;
    const old = { id: 7, lastMessageAt: now / 1000 - 31 * 86400 };
    const recent = { id: 8, lastMessageAt: now / 1000 - 29 * 86400 };

    // Act & Assert
    assert.equal(isAutoHidden(old, {}, now), true, 'nothing in 31 days: gone quiet');
    assert.equal(isAutoHidden(recent, {}, now), false, 'only 29 days: still recent enough');
    assert.equal(isAutoHidden({ ...old, starred: true }, {}, now), false, 'starred is kept on purpose, never quiet');
    assert.equal(isAutoHidden({ ...old, muted: true }, {}, now), false, 'muted is its own choice, not inactivity');
    assert.equal(isAutoHidden(old, { 7: true }, now), false, 'picked back once: stays back for good');
});

/**
 * The conversations' client logic, without a DOM: what the Svelte components draw is worked out
 * here, so it is tested with `node --test` (tests/js/conversations-logic.test.js) and the components
 * stay drawing.
 */

/** Two messages by the same writer this close together read as one block. */
export const RUN_SECONDS = 5 * 60;

/** How long a "is typing" lasts without being said again. */
export const TYPING_MS = 6000;

/**
 * Where a message stands: when it was written, then its id — the server's order. History brought
 * in later, or a dm merged into another, sits by when it was written, not at the end.
 *
 * @param {object} a
 * @param {object} b
 * @returns {number}
 */
export function byPosition(a, b) {
    return (a.at - b.at) || (a.id - b.id);
}

/**
 * A list of messages with one more, or one changed: where each stands, oldest first, the newer copy kept.
 *
 * @param {Array<object>} list
 * @param {object} message
 * @returns {Array<object>}
 */
export function upsert(list, message) {
    const rest = list.filter((m) => m.id !== message.id);
    rest.push(message);
    rest.sort(byPosition);

    return rest;
}

/**
 * A list with a message replaced where it is, and nothing added where it is not.
 *
 * @param {Array<object>} list
 * @param {object} message
 * @returns {Array<object>}
 */
export function replace(list, message) {
    return list.map((m) => (m.id === message.id ? message : m));
}

/**
 * What a conversation shows, in order: a line for each day, a line where what was not read
 * starts, and each message — `continued` when it follows the same writer's within a few minutes,
 * so it is drawn without the name again. A deleted message is left out, unless it has a thread:
 * then it keeps its place, for the replies under it.
 *
 * @param {Array<object>} messages Oldest first
 * @param {number} lastReadId What the reader had read when the conversation opened
 * @param {number} me The reader
 * @returns {Array<{type: string, key: string, at?: number, message?: object, continued?: boolean}>}
 */
export function timeline(messages, lastReadId, me) {
    const items = [];
    let day = '';
    let previous = null;
    let marked = false;
    // What was read is a message: unread starts after where it stands. One not on this page is
    // compared by id, the best there is without it.
    const read = messages.find((m) => m.id === lastReadId);
    const unread = (message) => (read ? byPosition(message, read) > 0 : message.id > lastReadId);
    for (const message of messages) {
        if (message.deletedAt !== null && message.deletedAt !== undefined && !(message.replyCount > 0)) {
            continue;
        }
        const today = dayKey(message.at);
        if (today !== day) {
            items.push({ type: 'day', key: 'day-' + today, at: message.at });
            day = today;
            previous = null;
        }
        if (!marked && lastReadId > 0 && unread(message) && message.authorId !== me) {
            items.push({ type: 'new', key: 'new' });
            marked = true;
            previous = null;
        }
        // Never keyed on `pending`/`failed`: those turn themselves off once the server answers,
        // and a message whose `continued` changed with them would visibly reflow — its own header,
        // avatar and name flashing in, then gone — the moment it was no longer pending.
        const continued = previous !== null && previous.authorId === message.authorId && previous.authorType === message.authorType
            && message.authorType === 'user' && !message.card && message.at - previous.at < RUN_SECONDS;
        items.push({ type: 'message', key: 'm' + message.id, message, continued });
        previous = message;
    }

    return items;
}

/** A day as the reader's calendar has it, `YYYY-M-D`. */
export function dayKey(unix) {
    const d = new Date(unix * 1000);

    return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();
}

/** Minutes from `now` to the reader's own local midnight — "Mute until tomorrow" (FW-612). */
export function minutesUntilTomorrow(now = new Date()) {
    const midnight = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 0, 0, 0, 0);

    return Math.max(1, Math.round((midnight.getTime() - now.getTime()) / 60000));
}

/** Text as HTML text, for a pending message's own preview — the server has not rendered it yet. */
function escapeHtml(text) {
    return String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}

/**
 * A message not yet confirmed by the server, shown at once while `post/` is still in flight. Its
 * own id — `clientId`, never a number, so it can never collide with one the server gives a real
 * message — is how the real message, once it comes back, is told which placeholder it replaces.
 * Carries its writer's own name — a real message gets `author` from the server
 * (`Messages::present()`); this one never reaches the server until it is already confirmed, so
 * without it `MessageItem.svelte`'s `#id` fallback would flash in the writer's own header.
 *
 * @param {string} clientId
 * @param {string} body
 * @param {number} me
 * @param {string} authorName
 * @param {number} conversationId
 * @param {number|null} threadRootId
 * @param {Array<{id: number, name: string, size: number}>} files
 * @returns {object}
 */
export function pendingMessage(clientId, body, me, authorName, conversationId, threadRootId, files) {
    return {
        id: clientId,
        pending: true,
        failed: false,
        body,
        html: '<p>' + escapeHtml(body) + '</p>',
        authorId: me,
        author: authorName,
        authorType: 'user',
        at: Math.floor(Date.now() / 1000),
        conversationId,
        threadRootId,
        card: null,
        deletedAt: null,
        files,
    };
}

/** A pending message that could not be sent — kept visible as `failed`, not removed, so nothing typed is lost. */
export function failPending(list, clientId) {
    return list.map((m) => (m.id === clientId ? { ...m, pending: false, failed: true } : m));
}

/**
 * A list with its own pending placeholder dropped for a real message that just arrived — the
 * oldest one matching the same writer, thread and text. A real message can arrive two ways: the
 * `post/` answer that made it, or the realtime echo of the same send on its own channel —
 * whichever gets there first. Both call this before adding the real message, so the placeholder is
 * gone the first time either path runs, and the second is a no-op rather than a second, now stale,
 * bubble shown beside the real one until `post/` itself answers.
 *
 * @param {Array<object>} list
 * @param {object} message
 * @returns {Array<object>}
 */
export function dropOwnPending(list, message) {
    const match = list.find((m) => m.pending === true && m.authorId === message.authorId
        && m.threadRootId === message.threadRootId && m.body === message.body);

    return match ? list.filter((m) => m.id !== match.id) : list;
}

/**
 * What the composer sends: each `@Name` the writer picked from the list written as `<@id>`, the
 * form a mention is kept in, so a name can change without the message changing.
 *
 * @param {string} text
 * @param {Array<{id: number, name: string}>} picked
 * @returns {string}
 */
export function mentionsToTokens(text, picked) {
    let out = text;
    // The longest names first, so "Μαρία Κ." is not taken for "Μαρία".
    for (const person of [...picked].sort((a, b) => b.name.length - a.name.length)) {
        out = out.split('@' + person.name).join('<@' + person.id + '>');
    }

    return out;
}

/**
 * A message's text for editing: each `<@id>` as `@Name`, and who those are, so sending it again
 * writes them back as they were.
 *
 * @param {string} body
 * @param {Object<number, string>} names
 * @returns {{text: string, picked: Array<{id: number, name: string}>}}
 */
export function tokensToText(body, names) {
    const picked = [];
    const text = body.replace(/<@(\d+)>/g, (whole, id) => {
        const name = names[id];
        if (!name) {
            return whole;
        }
        if (!picked.some((p) => p.id === Number(id))) {
            picked.push({ id: Number(id), name });
        }

        return '@' + name;
    });

    return { text, picked };
}

/**
 * The word being typed at the cursor when it starts with `@` or `:`, for the suggestions —
 * `{ sign, word, start }` — or null.
 *
 * @param {string} text
 * @param {number} cursor
 */
export function wordAt(text, cursor) {
    const before = text.slice(0, cursor);
    const match = /(^|\s)([@:])([\p{L}\p{N}_+-]*)$/u.exec(before);
    if (!match) {
        return null;
    }

    return { sign: match[2], word: match[3], start: cursor - match[3].length - 1 };
}

/**
 * The people a typed `@word` may mean: those whose name has a word starting with it, ignoring case
 * and accents, then the handles that match — `here`, `channel`, `everyone`, a group — as the
 * conversation offers them.
 *
 * @param {Array<{id: number, name: string}>} people
 * @param {string} word
 * @param {number} me
 * @param {string[]} [handles]
 */
export function suggestPeople(people, word, me, handles = ['here', 'channel']) {
    const w = fold(word);
    // Somebody inactive only when a whole part of their name is typed.
    const found = people.filter((p) => p.id !== me && fold(p.name).split(/\s+/)
        .some((part) => (p.inactive != null ? part === w : part.startsWith(w)))).slice(0, 8);
    for (const special of handles) {
        if (fold(special).startsWith(w)) {
            found.push({ id: 0, name: special, special: true });
        }
    }

    return found;
}

/** A text without case and accents, `ς` as `σ`, for matching what was typed. */
export function fold(text) {
    return String(text).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ς/g, 'σ');
}

/** Who is typing, without those who stopped: `{ id: { name, until } }` as of `now`. */
export function typingNow(typing, now) {
    const out = {};
    for (const [id, who] of Object.entries(typing)) {
        if (who.until > now) {
            out[id] = who;
        }
    }

    return out;
}

/** Whether a direct conversation is with somebody who has no account here any more. */
export function withFormer(conversation, me) {
    return conversation.kind === 'dm' && !(conversation.members || []).some((id) => id !== me) && (conversation.formers || []).length > 0;
}

/** Which section of a grouped conversation list a kind belongs in (FW-617): a channel (or its
 * private/system cousins) together, a group, a direct message, the assistant. */
export function conversationSection(kind) {
    if (kind === 'dm') {
        return 'dm';
    }
    if (kind === 'bot') {
        return 'bot';
    }
    if (kind === 'group') {
        return 'group';
    }

    return 'channel';
}

/** Two letters for a face: the first of the first two words. */
export function initials(name) {
    const parts = String(name || '?').trim().split(/\s+/).filter(Boolean);

    return ((parts[0] || '?')[0] + (parts.length > 1 ? parts[1][0] : '')).toUpperCase();
}

/** A hue of its own for each person, the same every time. */
export function hue(id) {
    return (Number(id) * 137) % 360;
}

/** A size as people read it. */
export function size(bytes) {
    const value = Number(bytes || 0);
    if (value < 1024) {
        return value + ' B';
    }

    return value < 1024 * 1024 ? Math.round(value / 1024) + ' KB' : (value / (1024 * 1024)).toFixed(1).replace('.0', '') + ' MB';
}

/**
 * The command a text runs — `/jira NAN-6212` → `jira` — when it is one of the application's, else
 * null: `/shrug` that nobody declared is sent as it was written.
 *
 * @param {string} text
 * @param {Array<{name: string}>} list
 */
export function commandIn(text, list) {
    const match = /^\/([a-z0-9][a-z0-9_-]*)(\s|$)/i.exec(String(text).trim());

    return match && list.some((c) => c.name === match[1].toLowerCase()) ? match[1].toLowerCase() : null;
}

/** The widest a dock window is, with the gap beside it, in pixels. */
export const DOCK_WINDOW = 336;

/**
 * Where "open the whole page" goes (FW-607's `props.popout`) — the same tab by default, or a
 * popup of its own, reused by name rather than piling up a new one each time, where the reader
 * prefers that.
 *
 * @param {string} page
 * @param {boolean} popout
 * @param {string} hash e.g. `'#/c/12'`
 * @returns {{href: string, target: string|null}}
 */
export function pageLink(page, popout, hash = '') {
    if (!popout) {
        return { href: page + hash, target: null };
    }

    return { href: page + (page.includes('?') ? '&' : '?') + 'window=1' + hash, target: 'pf-conversations' };
}

/**
 * What the dock shows at a screen width: the windows that fit — the most recent ones, at most
 * three, one on a narrow screen — and the faces of the recent direct and group conversations
 * that have no window, at most three, none on a narrow screen — less those the reader put away.
 *
 * @param {Array<object>} conversations The reader's, as the sidebar has them
 * @param {Array<{id: number, min: boolean}>} windows Oldest first
 * @param {number} width
 * @param {Record<number, number>} hidden Faces put away: the newest message each had then
 * @returns {{windows: Array<{id: number, min: boolean}>, heads: Array<object>}}
 */
export function dockLayout(conversations, windows, width, hidden = {}) {
    const narrow = width < 761;
    const fit = narrow ? 1 : Math.max(1, Math.min(3, Math.floor((width - 96) / DOCK_WINDOW)));
    const shown = windows.slice(-fit);
    const open = new Set(shown.map((w) => w.id));
    const heads = narrow ? [] : conversations
        .filter((c) => c.members !== null && !open.has(c.id) && !c.archivedAt)
        .sort((a, b) => (b.lastMessageAt || 0) - (a.lastMessageAt || 0))
        .slice(0, 3)
        // A face put away stays away until a newer message; nothing takes its place.
        .filter((c) => hidden[c.id] === undefined || (c.lastMessageId || 0) > hidden[c.id]);

    return { windows: shown, heads };
}

/**
 * What this reader left in the sidebar — sections folded, each section's sort, only what is
 * unread, faces in the dock or not, which conversations were put away by hand (`hidden`, id → the
 * newest message it had then) or picked back after going quiet on their own (`kept`) — from this
 * browser. Nothing kept, or nothing readable, is the sidebar as it starts.
 *
 * @returns {{collapsed: object, sort: object, unreadOnly: boolean, noFaces: boolean, hidden: Record<number, number>, kept: Record<number, boolean>}}
 */
export function sidebarPrefs(me, storage = globalThis.localStorage) {
    const start = { collapsed: {}, sort: {}, unreadOnly: false, noFaces: false, hidden: {}, kept: {} };
    try {
        const kept = JSON.parse(storage.getItem('pf-conv-side:' + me) || 'null');

        return kept && typeof kept === 'object' ? { ...start, ...kept } : start;
    } catch {
        return start;
    }
}

/**
 * Put away from a conversation list with its ×, as the sidebar's: until a message newer than the
 * one it had then arrives (FW-619 — the dock's own list applies the same filter the sidebar does).
 */
export function isHidden(c, hidden = {}) {
    return hidden[c.id] !== undefined && (c.lastMessageId || 0) <= hidden[c.id];
}

/** How long with nothing written counts as "not participating", here and in the sidebar. */
const QUIET_SECONDS = 30 * 86400;

/**
 * As the sidebar: a conversation nobody has written in for a while leaves a list on its own, the
 * same as one put away by hand — unless starred, muted (an explicit choice, not inactivity), or the
 * reader already picked it back (`kept`, once brought back it stays) (FW-619).
 */
export function isAutoHidden(c, kept = {}, now = Date.now()) {
    return !c.starred && !c.muted && !kept[c.id] && (c.lastMessageAt || 0) < now / 1000 - QUIET_SECONDS;
}

/** Keep what the reader left in the sidebar, for the next page; a browser that refuses keeps nothing. */
export function keepSidebarPrefs(me, prefs, storage = globalThis.localStorage) {
    try {
        storage.setItem('pf-conv-side:' + me, JSON.stringify(prefs));
    } catch {
        /* private window, or storage refused */
    }
}

/**
 * This reader's own choices about the floating dock, from this browser (FW-605): whether it shows
 * at all, whether a direct or group message still opens its window by itself, when that should
 * still happen for only a few people — who those are, for how long closing a window by hand holds
 * its own auto-open back (FW-608), and whether that close also reads it for real (FW-609). Nothing
 * kept, or nothing readable, is the dock as it starts: showing, opening by itself, for everybody,
 * five minutes after a close, a close itself reading it.
 *
 * @returns {{off: boolean, autoOpenOff: boolean, vipOnly: number[], snoozeMinutes: number, closeMarksRead: boolean}}
 */
export function dockPrefs(me, storage = globalThis.localStorage) {
    const start = { off: false, autoOpenOff: false, vipOnly: [], snoozeMinutes: 5, closeMarksRead: true };
    try {
        const kept = JSON.parse(storage.getItem('pf-conv-dock-prefs:' + me) || 'null');

        return kept && typeof kept === 'object' ? { ...start, ...kept } : start;
    } catch {
        return start;
    }
}

/** Keep this reader's dock choices, for the next page; a browser that refuses keeps nothing. */
export function keepDockPrefs(me, prefs, storage = globalThis.localStorage) {
    try {
        storage.setItem('pf-conv-dock-prefs:' + me, JSON.stringify(prefs));
    } catch {
        /* private window, or storage refused */
    }
}

/**
 * Whether a direct or group conversation that just got a message should open its own window —
 * under this reader's own dock choices: never, where auto-open is off; for everybody, where no
 * one is picked out; otherwise only where one of the people picked out is in it.
 *
 * @param {{members: number[]|null}} conversation
 * @param {{autoOpenOff: boolean, vipOnly: number[]}} prefs
 * @returns {boolean}
 */
export function shouldAutoOpen(conversation, prefs) {
    if (prefs.autoOpenOff) {
        return false;
    }

    return prefs.vipOnly.length === 0 || (conversation.members || []).some((id) => prefs.vipOnly.includes(id));
}

/**
 * Whether a conversation's window is snoozed (FW-608): closed by the reader's own × a moment ago,
 * so a message arriving since does not reopen it by itself until this holds back — the counter and
 * the face above the button still update as ever, only the window stays put.
 *
 * @param {number} id
 * @param {Record<number, number>} snoozed Conversation id → the Unix millisecond its snooze ends
 * @returns {boolean}
 */
export function isSnoozed(id, snoozed, now = Date.now()) {
    return (snoozed[id] || 0) > now;
}

/** Snooze a conversation's auto-open after its window is closed by hand; `snoozeMinutes` 0 is no snooze at all. */
export function snoozeAfterClose(id, snoozed, snoozeMinutes, now = Date.now()) {
    return snoozeMinutes > 0 ? { ...snoozed, [id]: now + snoozeMinutes * 60000 } : snoozed;
}

/** Lift a conversation's snooze — opened by hand, so a message arriving after may open its window again. */
export function liftSnooze(id, snoozed) {
    if (!(id in snoozed)) {
        return snoozed;
    }
    const rest = { ...snoozed };
    delete rest[id];

    return rest;
}

const DRAFT = (me) => 'pf-conv-draft:' + me + ':';

/** What the reader left unsent in a conversation, from this browser, or ''. */
export function draftOf(me, conversationId, storage = globalThis.localStorage) {
    try {
        return JSON.parse(storage.getItem(DRAFT(me) + conversationId) || 'null')?.text ?? '';
    } catch {
        return '';
    }
}

/** Keep what is unsent in a conversation — or, when it is empty, forget it. */
export function keepDraft(me, conversationId, text, storage = globalThis.localStorage, now = Date.now()) {
    try {
        if (String(text).trim() === '') {
            storage.removeItem(DRAFT(me) + conversationId);
        } else {
            storage.setItem(DRAFT(me) + conversationId, JSON.stringify({ text, at: now }));
        }
    } catch {
        /* private window, or storage refused: the draft is not kept */
    }
}

/** When somebody inactive last signed in, as a date — or null for never. */
export function lastSignIn(since) {
    return since > 0 ? new Date(since * 1000).toLocaleDateString() : null;
}

/**
 * Where a link card's video plays in place: its site's player — YouTube's without its cookies,
 * Vimeo's without tracking — starting at once; null for a provider without one.
 *
 * YouTube's player checks its `postMessage` origin against the embedding page's, and refuses to
 * play (error 153) when none was given — so a page whose own origin is not obvious to YouTube
 * (an Electron shell serving its chat window from a local static origin, not a public site) must
 * pass its own `window.location.origin` as `origin`. This stays DOM-free: the caller reads it.
 *
 * @param {{provider: string, id: string}} embed
 * @param {string} [origin] this page's own origin, for YouTube's postMessage origin check
 * @returns {string|null}
 */
export function playerUrl(embed, origin) {
    const id = encodeURIComponent(String(embed?.id ?? ''));
    const players = {
        youtube: 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1'
            + (origin ? '&origin=' + encodeURIComponent(origin) : ''),
        vimeo: 'https://player.vimeo.com/video/' + id + '?autoplay=1&dnt=1',
        loom: 'https://www.loom.com/embed/' + id + '?autoplay=1',
    };

    return id !== '' && players[embed.provider] ? players[embed.provider] : null;
}

/**
 * A reaction as it is drawn: the team's own emoji (`:name:`) as its picture — before a shortcode
 * of the same name, such as `:kappa:` — a shortcode as its emoji, anything else as it is.
 *
 * @param {string} reaction
 * @param {Record<string, string>} emoji shortcode → emoji
 * @param {Record<string, string>} custom name → picture
 * @returns {{text: string}|{src: string, alt: string}}
 */
export function reactionGlyph(reaction, emoji = {}, custom = {}) {
    const name = /^:([a-z0-9_+-]+):$/.exec(reaction)?.[1];
    if (name && custom[name]) {
        // The team's own first: a name it has is one of the shortcodes it may replace, or none.
        return { src: custom[name], alt: reaction };
    }

    return { text: (name && emoji[name]) || reaction };
}

/**
 * The team's own emoji drawn in HTML the server did not draw (a preview, a message before the
 * server answers), as the server draws them: `:name:` as its picture, never inside code, and a
 * name there is none for left as it is.
 *
 * @param {string} html
 * @param {Record<string, string>} custom name → picture
 * @returns {string}
 */
export function customEmojiHtml(html, custom = {}) {
    const attr = (v) => String(v).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

    return String(html).split(/(<(?:code|pre)\b[\s\S]*?<\/(?:code|pre)>|<[^>]*>)/i).map((part, i) => (i % 2 === 1 ? part
        : part.replace(/:([a-z0-9_+-]+):/g, (all, name) => (custom[name]
            ? '<img class="pf-conv-custom-emoji" src="' + attr(custom[name]) + '" alt="' + attr(all) + '" title="' + attr(all) + '">' : all)))).join('');
}

/**
 * The emoji a `:word` suggests: the team's own first, each with its picture, written `:name:`;
 * then the shortcodes, as their emoji — never a shortcode a picture of the team's has the name of.
 *
 * @param {string} word What follows the colon, folded
 * @param {Record<string, string>} emoji shortcode → emoji
 * @param {Record<string, string>} custom name → picture
 * @returns {Array<{emoji: string, src?: string, label: string}>}
 */
export function suggestEmoji(word, emoji = {}, custom = {}, max = 8) {
    if (word.length < 2) {
        return [];
    }
    const ours = Object.keys(custom).filter((name) => name.startsWith(word)).sort().map((name) => {
        const written = ':' + name + ':';

        return { emoji: written, src: custom[name], label: written };
    });
    const standard = Object.entries(emoji).filter(([name]) => name.startsWith(word) && !custom[name])
        .map(([name, glyph]) => ({ emoji: glyph, label: glyph + ' :' + name + ':' }));

    return [...ours, ...standard].slice(0, max);
}

/**
 * Whether the chat may take the focus now, after waiting for an answer: not while the person is
 * in a field of the page outside it — an input, a text area, a choice, an editable region — which
 * they clicked into while the chat was loading.
 *
 * @param {Document} doc
 * @param {Element|null} within The chat's own element: a field inside it is no reason to wait
 * @returns {boolean}
 */
export function mayTakeFocus(doc, within = null) {
    const active = doc.activeElement;
    if (!active || active === doc.body || (within && within.contains(active))) {
        return true;
    }
    const tag = (active.tagName || '').toLowerCase();

    return !(tag === 'input' || tag === 'textarea' || tag === 'select' || active.isContentEditable || active.getAttribute?.('contenteditable') === 'true');
}

/**
 * The dock's windows after the person, or a message, opens one: opened by the person, its box
 * takes the focus (`focus: true`), and a minimised one opens; opened by a message arriving, it
 * is added without the focus, and one already there is left as it is.
 *
 * @param {Array<{id: number, min: boolean, focus?: boolean}>} windows
 * @returns {Array<{id: number, min: boolean, focus?: boolean}>}
 */
export function openWindow(windows, id, byPerson = true) {
    if (windows.some((w) => w.id === id)) {
        return windows.map((w) => (w.id === id && byPerson ? { ...w, min: false, focus: true } : w));
    }

    return [...windows, { id, min: false, focus: byPerson }];
}

/** A window minimised, or opened again — which, being the person's doing, takes the focus. */
export function minimiseWindow(windows, id) {
    return windows.map((w) => (w.id === id ? { ...w, min: !w.min, focus: w.min } : w));
}

/** The windows as the next page restores them: where they were, none asking for the focus. */
export function keptWindows(windows) {
    return (Array.isArray(windows) ? windows : []).filter((w) => Number.isInteger(w?.id)).slice(0, 3).map((w) => ({ id: w.id, min: Boolean(w.min) }));
}

/**
 * `/gif` as Slack's `/giphy`: what to search for (`''` for the trending ones), or null for text that
 * is not the command, or where GIFs are not set up — it is then sent as written.
 *
 * @param {string} text
 * @param {boolean} enabled Whether the application has a GIF provider
 * @returns {{query: string}|null}
 */
export function gifCommand(text, enabled) {
    const m = /^\/gif(?:\s+([\s\S]*))?$/i.exec(String(text).trim());

    return enabled && m ? { query: (m[1] || '').trim() } : null;
}

/**
 * Where the emoji picker floats beside its anchor: below it, or above where `bounds` has no room
 * below — `bounds` is the nearest ancestor that actually clips (a Dock window), not the viewport,
 * so the picker lands over its own small window rather than wherever the full page has room.
 *
 * The panel itself is clamped to fit `bounds` too (FW-615): a window shorter, or narrower, than
 * the picker's own fixed size otherwise let `top`/`left` land inside bounds while the panel's
 * bottom or right edge still ran past it, clipped invisibly by the window's `overflow:hidden`.
 * `maxWidth`/`maxHeight` are what the panel itself must additionally be capped to; the picker
 * scrolls internally past that, same as the grid already does past its own `max-height`.
 *
 * @param {{top: number, bottom: number, left: number}} anchor
 * @param {{width: number, height: number}} panel
 * @param {{top: number, left: number, right: number, bottom: number}} bounds
 * @returns {{top: number, left: number, maxWidth: number, maxHeight: number}}
 */
export function pickerPlacement(anchor, panel, bounds) {
    const maxHeight = Math.max(80, bounds.bottom - bounds.top - 16);
    const maxWidth = Math.max(80, bounds.right - bounds.left - 16);
    const height = Math.min(panel.height, maxHeight);
    const width = Math.min(panel.width, maxWidth);
    const unclampedTop = anchor.bottom + height + 8 > bounds.bottom
        ? Math.max(bounds.top + 8, anchor.top - height - 4)
        : anchor.bottom + 4;
    const top = Math.max(bounds.top + 8, Math.min(unclampedTop, bounds.bottom - height - 8));
    const left = Math.max(bounds.left + 8, Math.min(anchor.left, bounds.right - width - 8));

    return { top, left, maxWidth, maxHeight };
}

/**
 * What stands for a conversation that is not a direct one, in the list, the heads and a window's
 * header: its picture where it has one (`image`, a channel's or a group's own or the application's
 * default), else 🔒 for a private channel, # for a channel, ⚙ for a system one's bot, or a group's
 * member count.
 *
 * @param {{kind: string, slug?: string|null, image?: string|null, members?: number[]}} c
 * @returns {{image: string}|{text: string}}
 */
export function sign(c) {
    if (c.image && c.kind !== 'dm') {
        return { image: c.image };
    }
    if (c.kind === 'private') {
        return { text: '🔒' };
    }
    if (c.slug) {
        return { text: '#' };
    }

    return { text: c.kind === 'bot' ? '⚙' : String((c.members || []).length) };
}

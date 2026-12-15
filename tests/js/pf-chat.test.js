/**
 * The conversation page's script, `scaffolding/assets/js/pf-chat.js`, driven end to end.
 *
 * What has to hold: asking sends the form without leaving the page, shows the question and a
 * thinking line at once, follows the queued question, and swaps the answered page in without a
 * reload; files are picked, dropped or pasted within the server's limits and shown as chips; a
 * refusal is said in place and gives the question back; Enter sends and Shift+Enter does not.
 *
 * Run:
 *   node --test tests/js/pf-chat.test.js
 *
 * Zero npm dependencies: node:test, node:assert, node:vm, node:fs.
 */
'use strict';

const { test } = require('node:test');
const assert   = require('node:assert/strict');
const vm       = require('node:vm');
const fs       = require('node:fs');
const path     = require('node:path');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', '..', 'scaffolding/assets/js/pf-chat.js'), 'utf8');

/** A small element: attributes, children, listeners — only what the script touches. */
function element(tag, attributes = {}) {
    const el = {
        tagName: tag.toUpperCase(),
        attributes: { ...attributes },
        children: [],
        listeners: {},
        parentNode: null,
        style: { setProperty(name, value) { this[name] = value; } },
        className: '',
        value: '',
        disabled: false,
        clicked: 0,
        get textContent() { return this._text ?? this.children.map((c) => c.textContent).join(''); },
        set textContent(value) { this._text = String(value); this.children = []; },
        getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; },
        setAttribute(name, value) { this.attributes[name] = String(value); },
        removeAttribute(name) { delete this.attributes[name]; },
        appendChild(child) { child.parentNode = this; this.children.push(child); this._text = undefined; return child; },
        insertBefore(child, before) { child.parentNode = this; this.children.splice(this.children.indexOf(before), 0, child); return child; },
        removeChild(child) { this.children.splice(this.children.indexOf(child), 1); child.parentNode = null; return child; },
        addEventListener(type, handler) { (this.listeners[type] ||= []).push(handler); },
        click() { this.clicked++; this.dispatch('click'); },
        dispatch(type, event = {}) {
            const e = { preventDefault() { this.prevented = true; }, ...event };
            (this.listeners[type] || []).forEach((h) => h(e));
            return e;
        },
        querySelector(selector) { return find(this, selector); },
        querySelectorAll(selector) { return findAll(this, selector); },
        focus() { this.focused = true; },
    };

    return el;
}

/** The descendant matching `[attr]`, `tag`, or `tag[attr="value"]`. */
function find(root, selector) {
    for (const child of root.children) {
        const attr = selector.match(/^\[([\w-]+)\]$/);
        const typed = selector.match(/^(\w+)\[([\w-]+)="([\w-]+)"\]$/);
        const hit = attr ? attr[1] in child.attributes
            : typed ? child.tagName === typed[1].toUpperCase() && child.attributes[typed[2]] === typed[3]
            : child.tagName === selector.toUpperCase();
        if (hit) {
            return child;
        }
        const deeper = find(child, selector);
        if (deeper) {
            return deeper;
        }
    }

    return null;
}

/** Whether an element is `[attr]`, `.class` or `tag`. */
function simple(el, selector) {
    const attr = selector.match(/^\[([\w-]+)\]$/);
    if (attr) {
        return attr[1] in el.attributes;
    }
    if (selector.startsWith('.')) {
        return el.className.split(' ').includes(selector.slice(1));
    }

    return el.tagName === selector.toUpperCase();
}

/** Whether an element matches `a, b` or `ancestor descendant`, of simple selectors. */
function matches(el, selector) {
    return selector.split(',').some((one) => {
        const parts = one.trim().split(/\s+/);
        if (!simple(el, parts[parts.length - 1])) {
            return false;
        }
        let up = el.parentNode;
        for (let i = parts.length - 2; i >= 0; i--) {
            while (up && !simple(up, parts[i])) {
                up = up.parentNode;
            }
            if (!up) {
                return false;
            }
            up = up.parentNode;
        }

        return true;
    });
}

/** Every descendant matching, in document order. */
function findAll(root, selector) {
    return root.children.flatMap((child) => (matches(child, selector) ? [child] : []).concat(findAll(child, selector)));
}

/** A file as the browser hands it over. */
const file = (name, size = 10, type = 'text/plain') => ({ name, size, type });

/**
 * The page, the script run over it, and a fetch answering from a queue of bodies — JSON, or a
 * page's HTML for the swap.
 *
 * @param {{waiting?: string, answers: Array<object|string|Error>, attributes?: object, parser?: boolean, now?: () => number}} options
 */
function run({ waiting, answers, attributes = {}, parser = true, now = () => 0, examples = [], before = [], clipboard = null, pfChat = undefined, states = null, pageClass = '', pfVoice = undefined, mic = false, speak = null, sanitizer = undefined, model = false, clipboardItem = undefined, narrow = undefined, dock = null }) {
    const page = element('div', { 'data-pf-chat': '', 'data-asked': '/chat/asked/', 'data-question-class': 'bubble', ...attributes });
    page.className = pageClass;
    examples.forEach((text) => page.appendChild(element('button', { type: 'button', 'data-pf-chat-suggestion': text })));
    before.forEach((one) => page.appendChild(one));
    const messages = page.appendChild(element('div', { 'data-pf-chat-messages': '' }));
    if (waiting) {
        messages.appendChild(element('p', { 'data-pf-chat-waiting': waiting }));
    }
    const form = page.appendChild(element('form', { 'data-pf-chat-form': '' }));
    form.action = '/chat/ask';
    form.submitted = 0;
    form.submit = () => { form.submitted++; };
    form.requestSubmit = () => form.dispatch('submit');
    const box = form.appendChild(element('textarea'));
    const picker = form.appendChild(element('input', { 'data-pf-chat-files': '' }));
    const attach = form.appendChild(element('button', { 'data-pf-chat-attach': '' }));
    const chips = form.appendChild(element('span', { 'data-pf-chat-chips': '' }));
    // As the themes draw it: an arrow, its word as its label.
    const button = form.appendChild(element('button', { type: 'submit', 'aria-label': 'Ask', title: 'Ask' }));
    button.textContent = '↑';
    const micButton = mic ? form.appendChild(element('button', { 'data-pf-chat-mic': '' })) : null;
    const modelPick = model ? form.appendChild(element('select', { 'data-pf-chat-model': '', 'data-pf-chat-model-url': '/chat/modelchoice' })) : null;
    const speakButton = speak ? page.appendChild(element('button', { 'data-pf-chat-speak': speak.text, 'data-pf-chat-speak-id': speak.id })) : null;

    const requests = [];
    const timers = [];
    const delays = [];
    const intervals = [];
    const sent = [];
    const replaced = [];
    const window = {
        PfChat: pfChat,
        PfVoice: pfVoice,
        PfSpeechSanitizer: sanitizer,
        navigator: clipboard ? { clipboard } : {},
        ClipboardItem: clipboardItem,
        Blob: clipboardItem ? Blob : undefined,
        location: { href: '/chat' },
        setTimeout: (fn, ms) => { delays.push(ms); return timers.push(fn); },
        setInterval: (fn) => { intervals.push(fn); return intervals.length; },
        clearInterval: () => {},
        clearTimeout: () => {},
        history: { replaceState: (s, t, url) => replaced.push(url) },
    };
    if (narrow !== undefined) {
        window.matchMedia = (query) => ({ matches: narrow && query === '(max-width: 767.98px)' });
    }
    if (states) {
        window.pfAssistant = { state: (state) => states.push(state) };
        window.clearTimeout = () => {};
    }
    if (parser) {
        window.DOMParser = function DOMParser() {
            this.parseFromString = (html) => ({ querySelector: () => (html.includes('data-pf-chat') ? { innerHTML: html } : null) });
        };
    }
    const queue = [...answers];
    const context = {
        window,
        Date: class extends Date { static now() { return now(); } },
        Math,
        JSON,
        document: { querySelector: (s) => (s === '[data-pf-chat]' ? page : (s === '[data-pf-conversations-dock]' ? dock : null)), createElement: (t) => element(t), createElementNS: (ns, t) => element(t) },
        FormData: function FormData(f) { this.form = f; this.fields = []; this.append = (k, v, n) => { sent.push(n); this.fields.push([k, v]); }; this.delete = () => {}; },
        fetch: (url, init = {}) => {
            requests.push({ url, method: init.method || 'GET', body: init.body, headers: init.headers });
            const next = queue.shift();
            if (next instanceof Error) {
                return Promise.reject(next);
            }
            // An answer with `audio` is the speech server's: OK, under its type, read as a Blob.
            const audio = next && typeof next === 'object' && 'audio' in next;
            return Promise.resolve({
                ok: !audio || next.status === undefined || next.status === 200,
                status: audio && next.status !== undefined ? next.status : 200,
                headers: { get: () => (audio ? next.type : 'application/json') },
                blob: () => Promise.resolve(audio ? next.audio : null),
                json: () => Promise.resolve(next),
                text: () => Promise.resolve(next),
            });
        },
    };
    vm.runInNewContext(SOURCE, context);

    const suggestions = page.querySelectorAll('[data-pf-chat-suggestion]');

    return { page, messages, form, box, picker, attach, chips, button, requests, timers, delays, intervals, window, sent, replaced, suggestions, micButton, speakButton, modelPick };
}

/** Let every pending promise settle: a few turns, for a fetch that leads to another. */
const settle = async () => {
    for (let i = 0; i < 8; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};

/**
 * While the worker writes the answer, the ask carries its text so far: it replaces the thinking
 * line as it grows, is looked at more often than a silent wait, and is marked busy so a screen
 * reader reads it once it is whole. Answered, the page swaps in as before.
 */
test('the answer shows while it is written, and is looked at more often', async () => {
    // Arrange — a page already following question 5
    const ui = run({ waiting: '5', answers: [{ data: { status: 'waiting', partial: 'The first' } }, { data: { status: 'waiting', partial: 'The first half' } }, { data: { status: 'answered', conversation_id: 9 } }, '<div data-pf-chat>answered</div>'] });
    await settle();
    const line = ui.messages.children[0];
    const first = line.textContent;

    // Act — the next look
    ui.timers.shift()();
    await settle();
    const grown = line.textContent;
    ui.timers.shift()();
    await settle();

    // Assert
    assert.equal(first, 'The first');
    assert.equal(grown, 'The first half', 'the same line grows; no second one');
    assert.equal(line.getAttribute('aria-busy'), 'true');
    assert.equal(line.getAttribute('data-pf-chat-waiting'), '5', 'still the line a failure would be said in');
    assert.deepEqual(ui.delays.slice(0, 2), [700, 700], 'looked at again sooner than the silent 2 seconds');
    assert.equal(ui.page.innerHTML, '<div data-pf-chat>answered</div>');
});

/**
 * While a question is answered, the send button is Stop (FW-399, as Claude's): the same button,
 * a square for its arrow, its word as its label — and it posts to the page's `cancel/` address,
 * the `asked/` one with its last word changed, so the analyst's page under /admin and the
 * conversations page both work without a template naming it. Meanwhile Enter sends nothing more.
 * Once the worker has stopped, the waiting line says so and the button sends again, as it was.
 */
test('a question being answered can be stopped from the send button', async () => {
    // Arrange — a page following question 5, still waiting
    const ui = run({ waiting: '5', answers: [{ data: { status: 'waiting' } }, { data: { cancelled: true } }, { data: { status: 'cancelled' } }] });
    await settle();
    const stop = ui.page.querySelector('[data-pf-chat-stop]');
    const look = [stop.getAttribute('type'), stop.textContent, stop.getAttribute('aria-label'), stop.getAttribute('title')];
    ui.box.value = 'Another question';
    const entered = ui.box.dispatch('keydown', { key: 'Enter', shiftKey: false });
    const askedBefore = ui.requests.length;

    // Act — Stop, then the next look
    stop.dispatch('click');
    await settle();
    ui.timers.shift()();
    await settle();

    // Assert
    assert.equal(stop, ui.button, 'the send button itself, in its place — nothing under the bubble');
    assert.deepEqual(look, ['button', '■', 'Stop', 'Stop']);
    assert.equal(entered.prevented, true);
    assert.equal(askedBefore, 1, 'Enter while it answers sends nothing more');
    assert.equal(ui.requests[1].url, '/chat/cancel/5', 'the cancel address beside the asked one');
    assert.equal(ui.requests[1].method, 'POST');
    assert.equal(ui.page.querySelector('[data-pf-chat-stop]'), null, 'no longer Stop once stopped');
    assert.deepEqual([ui.button.getAttribute('type'), ui.button.textContent, ui.button.getAttribute('aria-label'), ui.button.getAttribute('title'), ui.button.disabled],
        ['submit', '↑', 'Ask', 'Ask', false], 'it sends again, as it was');
    assert.equal(ui.messages.children[0].textContent, 'Stopped.');
    assert.equal(ui.messages.children[0].getAttribute('data-pf-chat-waiting'), null, 'no longer a line a later failure would be said in');
});

/** An answer's 👍 and 👎 as RatingView draws them, 👎 pressed or not. */
function rating(pressed = false) {
    const span = element('span', { class: 'pf-rating', 'data-pf-rating': '5' });
    const form = (value, isPressed) => {
        const one = span.appendChild(element('form', { action: '/chat/rate/5', 'data-pf-rating-value': String(value) }));
        one.action = '/chat/rate/5';
        one.submitted = 0;
        one.submit = () => { one.submitted++; };
        one.appendChild(element('input', { type: 'hidden', name: 'rating' })).value = isPressed ? '0' : String(value);
        one.appendChild(element('button', { type: 'submit', 'aria-pressed': isPressed ? 'true' : 'false' }));

        return one;
    };
    const good = form(1, false);
    const bad = form(-1, pressed);
    const note = bad.appendChild(element('input', { type: 'text', name: 'note' }));
    const value = (one) => one.querySelector('input[name="rating"]').value;
    const pressedOf = (one) => one.querySelector('button').getAttribute('aria-pressed');

    return { span, good, bad, note, value, pressedOf };
}

/**
 * The note pf-chat.js hides stays hidden on every theme (FW-399): a stylesheet rule that gives the
 * rating's text field a display of its own wins over the browser's `[hidden]`, so the field showed
 * from the start — cut off in a narrow panel, the line under the answer looking broken. Every such
 * rule must leave a hidden field alone, and a hidden field must stay hidden over the host's own
 * classes too: the Bootstrap template gives it `form-control`, which Bootstrap 3 shows as a block.
 */
test('no theme shows the rating\'s note while it is hidden', () => {
    // Arrange
    const themes = ['plain-css', 'bootstrap', 'tailwind'];

    for (const theme of themes) {
        // Act — every rule naming the rating's input that sets a display
        const css   = fs.readFileSync(path.join(__dirname, '..', '..', 'scaffolding', 'themes', theme, 'components.css'), 'utf8');
        const rules = [...css.matchAll(/([^{}]*\.pf-rating[^{}]*input[^{}]*)\{([^}]*)\}/g)]
            .filter((m) => /display\s*:(?!\s*none)/.test(m[2]));

        // Assert
        assert.ok(rules.length > 0, theme + ': the rule is there to check');
        rules.forEach((m) => assert.match(m[1], /:not\(\[hidden\]\)/, theme + ': ' + m[1].trim()));
        // And over the host's own classes: Bootstrap 3's `.form-control { display: block }` on the
        // field beats a `[hidden]` reset without !important, whatever this stylesheet's own rule says.
        assert.match(css, /\.pf-rating input\[hidden\]\s*\{\s*display:\s*none\s*!important;\s*\}/, theme + ': hidden over any class');
    }
});

/**
 * 👎 asks what was wrong before it sends: the note is hidden until the first press, which shows
 * and focuses it instead of sending; the next press sends, the note with it. 👍 sends at once, and
 * so does a 👎 already pressed, which only takes the rating back. A press is sent in the
 * background, not by posting the page.
 *
 * A note always on view between the buttons read as belonging to either, and nobody writes a
 * reason before deciding the answer was bad.
 */
test('👎 shows its note on the first press, and sends with the next', async () => {
    // Arrange
    const fresh = rating();
    const taken = rating(true);
    const ui = run({ answers: [{ ok: true, rating: -1, message: 'Noted' }, { ok: true, rating: 1, message: 'Noted' }, { ok: true, rating: 0, message: 'Noted' }], before: [fresh.span, taken.span] });
    const hiddenAtFirst = fresh.note.hidden;
    const takenNoteAtFirst = taken.note.hidden;

    // Act
    const first = fresh.bad.dispatch('submit');
    const asked = ui.requests.length;
    const second = fresh.bad.dispatch('submit');
    await settle();
    const good = fresh.good.dispatch('submit');
    await settle();
    const takeBack = taken.bad.dispatch('submit');
    await settle();

    // Assert
    assert.equal(hiddenAtFirst, true, 'no note until 👎');
    assert.equal(first.prevented, true, 'the first press asks, it does not send');
    assert.equal(asked, 0);
    assert.equal(fresh.note.focused, true);
    assert.equal(second.prevented, true, 'the second sends — in the background, not by posting the page');
    assert.equal(good.prevented, true, '👍 sends at once');
    assert.notEqual(takenNoteAtFirst, true, 'a pressed 👎 keeps its note as drawn');
    assert.equal(taken.note.hidden, true, 'taken back, the note folds with the rest');
    assert.equal(takeBack.prevented, true, 'and takes the rating back at once');
    assert.deepEqual(ui.requests.map((r) => [r.url, r.method]), [['/chat/rate/5', 'POST'], ['/chat/rate/5', 'POST'], ['/chat/rate/5', 'POST']]);
    assert.equal(fresh.bad.submitted + fresh.good.submitted + taken.bad.submitted, 0, 'no page was posted');
});

/**
 * What the server kept redraws both buttons in place: the chosen one pressed, and its hidden value
 * 0 so the next press takes it back; the other unpressed with its own value; the note folded and
 * emptied; and the server's words beside them, as a copy says ✓.
 */
test('a rating changes both buttons in place and says so', async () => {
    // Arrange
    const r = rating();
    const ui = run({ answers: [{ ok: true, rating: -1, message: 'Thank you — noted.' }, { ok: true, rating: 1, message: 'Thank you — noted.' }], before: [r.span] });

    // Act — 👎 with a note
    r.bad.dispatch('submit');
    r.note.value = 'Wrong year';
    r.bad.dispatch('submit');
    await settle();
    const afterBad = [r.pressedOf(r.good), r.value(r.good), r.pressedOf(r.bad), r.value(r.bad), r.note.hidden, r.note.value];
    const said = r.span.querySelector('[data-pf-rating-said]');
    const saidText = said.textContent;

    // …then 👍, which replaces it
    r.good.dispatch('submit');
    await settle();

    // Assert
    assert.deepEqual(afterBad, ['false', '1', 'true', '0', true, ''], '👎 pressed; pressing it again takes it back');
    assert.equal(saidText, '✓ Thank you — noted.');
    assert.equal(said.getAttribute('role'), 'status', 'read out by a screen reader');
    assert.deepEqual([r.pressedOf(r.good), r.value(r.good), r.pressedOf(r.bad), r.value(r.bad)], ['true', '0', 'false', '-1']);
    assert.equal(ui.requests[0].body.form, r.bad, 'the form itself is what is sent, token and note with it');
});

/**
 * A refusal the server words is said beside the buttons, which stay as they were; anything that
 * is not an answer — a lost connection, a page instead of JSON — posts the form as it would have
 * without the script.
 */
test('a refusal is said, and anything else falls back to posting the form', async () => {
    // Arrange
    const refused = rating();
    const lost = rating();
    run({ answers: [{ ok: false, error: 'There is no such answer.' }, new Error('offline')], before: [refused.span, lost.span] });

    // Act
    refused.good.dispatch('submit');
    await settle();
    lost.good.dispatch('submit');
    await settle();

    // Assert
    assert.equal(refused.span.querySelector('[data-pf-rating-said]').textContent, 'There is no such answer.');
    assert.equal(refused.pressedOf(refused.good), 'false', 'nothing changed');
    assert.equal(refused.good.submitted, 0);
    assert.equal(lost.good.submitted, 1, 'posted the old way');
    assert.equal(lost.good.querySelector('button').disabled, false);
});

/** The page's `/` commands, as ChatLook::commands() writes them. */
const COMMANDS = JSON.stringify([
    { name: 'new', says: 'Start a new conversation', url: '/chat' },
    { name: 'scheduled', says: 'Your scheduled tasks', url: '/chat/scheduled' },
    { name: 'attach', says: 'Attach a document', action: 'attach' },
    { name: 'memory', says: 'What it remembers', action: 'memory' },
    { name: 'week', says: 'This week', text: 'How did this week go?' },
]);

/** Type into the box as a person does: the value, then the input event. */
const type = (ui, value) => { ui.box.value = value; ui.box.dispatch('input'); };

/** Press a key in the box; the event says whether something took it. */
const press = (ui, key) => ui.box.dispatch('keydown', { key });

/**
 * `/` at the start of the box opens a menu of the page's commands over the composer, narrowed as
 * the name is typed; ↑↓ move the choice round, Enter or Tab runs it, Escape closes it, and while
 * it is open Enter runs the command rather than sending "/sc" as a question. A command goes to
 * its page, opens the file picker, opens what it remembers, or puts its text in the box.
 *
 * This is how a composer offers its tools without a row of buttons — and a person pressing Enter
 * on a half-typed command must never have it sent to the model.
 */
test('/ opens the commands, narrowed as typed, run from the keyboard', () => {
    // Arrange
    const memory = element('details', { 'data-pf-chat-memory': '' });
    const ui = run({ answers: [], attributes: { 'data-commands': COMMANDS }, before: [memory] });
    const menu = ui.form.querySelector('[role]');

    // Act / Assert — everything on "/", narrowed on "/s"
    type(ui, '/');
    assert.equal(menu.hidden, false);
    assert.equal(menu.children.length, 5);
    assert.equal(ui.box.getAttribute('aria-expanded'), 'true');
    type(ui, '/s');
    assert.deepEqual(menu.children.map((li) => li.children[0].textContent), ['/scheduled']);

    // ↓ wraps round; Enter runs the chosen one, and is not a question sent
    type(ui, '/');
    press(ui, 'ArrowDown');
    press(ui, 'ArrowUp');
    press(ui, 'ArrowUp');
    assert.equal(ui.box.getAttribute('aria-activedescendant'), menu.attributes.id + '-4', 'up from the first is the last');
    const enter = press(ui, 'Enter');
    assert.equal(enter.prevented, true);
    assert.equal(ui.box.value, 'How did this week go?', 'its text, ready to send or change');
    assert.equal(menu.hidden, true);
    assert.equal(ui.requests.length, 0, 'nothing was sent');

    // Tab runs too; a page command goes there, attach opens the picker, memory opens the panel
    type(ui, '/sch');
    press(ui, 'Tab');
    assert.equal(ui.window.location.href, '/chat/scheduled');
    type(ui, '/at');
    press(ui, 'Enter');
    assert.equal(ui.picker.clicked, 1);
    type(ui, '/memory');
    menu.children[0].dispatch('mousedown');
    assert.equal(memory.open, true);

    // Escape closes; a word that is no command closes it; so does a space after one
    type(ui, '/n');
    press(ui, 'Escape');
    assert.equal(menu.hidden, true);
    assert.equal(press(ui, 'ArrowDown').prevented, undefined, 'closed, the keys are the box\'s own');
    type(ui, '/nothing');
    assert.equal(menu.hidden, true);
    type(ui, '/new please');
    assert.equal(menu.hidden, true);
});

/**
 * A page without commands has no menu, and `/` is just a character.
 */
test('without commands, / is only a character', () => {
    // Arrange
    const ui = run({ answers: [] });

    // Act
    type(ui, '/');

    // Assert
    assert.equal(ui.form.querySelector('[role]'), null);
});

/**
 * An empty conversation is a greeting over the composer. Asked, the greeting goes and the page is
 * no longer `pf-chat-empty`, so the composer moves under the conversation; refused, it is empty
 * again, as the question goes back to the box.
 */
test('the greeting goes with the first question, and comes back with a refused one', async () => {
    // Arrange
    const hero = element('div', { 'data-pf-chat-hero': '' });
    const ui = run({ pageClass: 'pf-chat pf-chat-empty px-4', before: [hero], answers: [{ status: 403, error: 'Agree first.' }] });
    ui.box.value = 'Hi';

    // Act
    ui.form.dispatch('submit');
    const during = ui.page.className;
    const heroGone = hero.parentNode === null;
    await settle();

    // Assert
    assert.equal(heroGone, true);
    assert.equal(during, 'pf-chat px-4');
    assert.equal(ui.page.className, 'pf-chat px-4 pf-chat-empty');
});

test('asking shows the question, follows it, and swaps the answered page in', async () => {
    // Arrange
    const ui = run({ answers: [{ status: 202, data: { ask_id: 5 } }, { data: { status: 'waiting' } }, { data: { status: 'answered', conversation_id: 9 } }, '<div data-pf-chat>answered</div>'] });
    ui.box.value = 'How did it go?';

    // Act
    const submitted = ui.form.dispatch('submit');
    await settle();
    const shown = ui.messages.children[0].children[1].textContent;
    const said = ui.messages.children[0].children[0].textContent;
    // Still waiting: followed again a moment later
    ui.timers.shift()();
    await settle();

    // Assert
    assert.equal(submitted.prevented, true, 'the page is not left');
    assert.deepEqual(ui.requests.map((r) => [r.method, r.url]), [['POST', '/chat/ask'], ['GET', '/chat/asked/5'], ['GET', '/chat/asked/5'], ['GET', '/chat?c=9']]);
    assert.equal(ui.page.innerHTML, '<div data-pf-chat>answered</div>', 'the answered page, swapped in');
    assert.deepEqual(ui.replaced, ['/chat?c=9'], 'the address follows the conversation');
    assert.equal(ui.window.location.href, '/chat', 'without a reload');
    assert.equal(ui.box.value, '', 'the question box is cleared');
    assert.equal(shown, 'How did it go?', 'the question shows at once');
    assert.match(said, /^You · today \d{1,2}:\d\d/, 'as the page draws one: you, and now');
    assert.equal(ui.messages.children[0].children[1].className, 'bubble', 'in the theme\'s bubble');
});

test('a page at its own address opens the conversation there; without a parser, by loading it', async () => {
    // Arrange — the analyst: its page is not /chat, and its follow address is not /chat/asked
    const ui = run({
        parser: false,
        attributes: { 'data-page': '/admin/Ai', 'data-asked': '/admin/Ai/asked/' },
        answers: [{ status: 202, data: { ask_id: 4 } }, { data: { status: 'answered', conversation_id: 6 } }],
    });
    ui.box.value = 'How many accounts?';

    // Act
    ui.form.dispatch('submit');
    await settle();

    // Assert
    assert.equal(ui.requests[1].url, '/admin/Ai/asked/4');
    assert.equal(ui.window.location.href, '/admin/Ai?c=6');
});

test('a page that cannot be read is opened the ordinary way', async () => {
    // Arrange / Act — answered in the request, and the page has no conversation in it
    const ui = run({ answers: [{ status: 200, data: { conversation_id: 3, message: {} } }, '<p>signed out</p>'] });
    ui.box.value = 'Hi';
    ui.form.dispatch('submit');
    await settle();

    // Assert
    assert.equal(ui.window.location.href, '/chat?c=3');
});

test('a refusal is said in place and gives the question and files back', async () => {
    // Arrange
    const refused = run({ answers: [{ status: 403, error: 'Agree first.' }] });
    refused.box.value = 'Hi';
    refused.picker.files = [file('brief.md')];
    refused.picker.dispatch('change');

    // Act
    refused.form.dispatch('submit');
    await settle();

    // Assert
    const line = refused.messages.children.at(-1);
    assert.equal(line.textContent, 'Agree first.');
    assert.equal(line.getAttribute('role'), 'alert');
    assert.equal(refused.button.disabled, false);
    assert.equal(refused.box.value, 'Hi', 'a retry is one press');
    assert.equal(refused.chips.children.length, 1, 'the file is held again');
    assert.equal(refused.messages.children.length, 1, 'the question shown at once is taken back');

    // Arrange / Act — failed in the worker, said in the page's own words
    const failed = run({ waiting: '7', attributes: { 'data-say-failed': 'Δεν απάντησε.' }, answers: [{ data: { status: 'failed', says: '' } }] });
    await settle();
    assert.equal(failed.messages.children[0].textContent, 'Δεν απάντησε.');
});

test('a network failure posts the form; a lost question is said; nothing asked sends nothing', async () => {
    // Arrange / Act
    const offline = run({ answers: [new Error('offline')] });
    offline.box.value = 'Hi';
    offline.form.dispatch('submit');
    await settle();
    const lost = run({ waiting: '2', answers: [new Error('offline'), { error: 'There is no such question.' }] });
    await settle();
    lost.timers.shift()();
    await settle();
    const empty = run({ answers: [] });
    empty.form.dispatch('submit');

    // Assert
    assert.equal(offline.form.submitted, 1);
    assert.equal(lost.messages.children[0].textContent, 'There is no such question.');
    assert.equal(empty.requests.length, 0, 'an empty box and no files ask nothing');
});

test('files are picked, dropped or pasted, held as chips, and sent with the question', async () => {
    // Arrange
    const ui = run({ answers: [{ status: 202, data: { ask_id: 1 } }] });

    // Act — 📎 opens the picker; picked, dropped, and a pasted picture with no name, twice
    ui.attach.click();
    ui.picker.files = [file('brief.md')];
    ui.picker.dispatch('change');
    const dropped = ui.form.dispatch('drop', { dataTransfer: { files: [file('notes.txt')] } });
    ui.form.dispatch('dragover');
    const pasted = ui.box.dispatch('paste', { clipboardData: { files: [file('image', 5, 'image/png')] } });
    ui.box.dispatch('paste', { clipboardData: { files: [file('image', 5, 'image/png')] } });
    const words = ui.box.dispatch('paste', { clipboardData: { files: [] } });
    // ✕ on the second chip lets it go
    ui.chips.children[1].children[0].click();
    ui.form.dispatch('submit');
    await settle();

    // Assert
    assert.equal(ui.picker.clicked, 1);
    assert.equal(dropped.prevented, true);
    assert.equal(pasted.prevented, true);
    assert.equal(words.prevented, undefined, 'pasted text is the box\'s');
    assert.deepEqual(ui.sent, ['brief.md', 'pasted.png', 'pasted-2.png'], 'every file held, renamed apart');
    assert.equal(ui.chips.children.length, 0, 'sent, so no longer held');
    assert.match(ui.messages.children[0].textContent, /📎 brief\.md, pasted\.png, pasted-2\.png/);
});

test('a file the server cannot read, too many, or too large is refused', () => {
    // Arrange
    const ui = run({ answers: [], attributes: { 'data-say-too-many': 'Too many.' } });

    // Act / Assert — not a kind it reads
    ui.picker.files = [file('report.pdf')];
    ui.picker.dispatch('change');
    assert.match(ui.messages.children.at(-1).textContent, /Attach a picture/);

    // Larger than 5 MB together
    ui.picker.files = [file('a.txt', 4000000), file('b.txt', 2000000)];
    ui.picker.dispatch('change');
    assert.match(ui.messages.children.at(-1).textContent, /too large/);

    // More than ten
    ui.picker.files = Array.from({ length: 11 }, (_, i) => file(`n${i}.txt`));
    ui.picker.dispatch('change');
    assert.equal(ui.messages.children.at(-1).textContent, 'Too many.');
    assert.equal(ui.chips.children.length, 10);
});

test('while waiting: thinking at once, the application\'s lines after a few seconds, a promise after a minute', async () => {
    // Arrange
    let clock = 0;
    const ui = run({ now: () => clock, attributes: { 'data-waiting-lines': '["Counting the clicks…"]', 'data-say-long': 'Still going.' }, answers: [{ status: 202, data: { ask_id: 3 } }, { data: { status: 'waiting' } }] });
    ui.box.value = 'Hi';

    // Act
    ui.form.dispatch('submit');
    const line = ui.messages.children.at(-1);
    const first = line.textContent;
    const firstClass = line.className;
    clock = 9000;
    ui.intervals[0]();
    const later = line.textContent;
    const laterClass = line.className;
    clock = 61000;
    ui.intervals[0]();

    // Assert
    assert.equal(first, 'Thinking…', 'the word, for a screen reader');
    // At first the dots alone, the word out of sight; a waiting line is shown beside them.
    assert.equal(firstClass, 'pf-chat-thinking pf-chat-thinking-quiet pf-muted');
    assert.equal(later, 'Counting the clicks…');
    assert.equal(laterClass, 'pf-chat-thinking pf-muted');
    assert.equal(line.textContent, 'Still going.');
});

test('Enter sends, Shift+Enter is a new line', () => {
    // Arrange
    const ui = run({ answers: [{ status: 202, data: { ask_id: 1 } }] });
    ui.box.value = 'Hi';

    // Act
    const newLine = ui.box.dispatch('keydown', { key: 'Enter', shiftKey: true });
    const sent = ui.box.dispatch('keydown', { key: 'Enter', shiftKey: false });

    // Assert
    assert.equal(newLine.prevented, undefined);
    assert.equal(sent.prevented, true);
    assert.equal(ui.requests.length, 1);
});

test('an example question fills the box, ready to send or to change first', () => {
    // Arrange
    const ui = run({ answers: [], examples: ['How many signed up this week?', 'What failed in the queue?'] });

    // Act
    ui.suggestions[1].click();

    // Assert
    assert.equal(ui.box.value, 'What failed in the queue?');
    assert.equal(ui.box.focused, true, 'the cursor is in the box');
    assert.equal(ui.requests.length, 0, 'nothing is sent until asked');
});

test('on a narrow screen the list of conversations is closed, on a wide one it stays open', () => {
    // Arrange — the page draws it open, for a browser without script
    const onPhone = element('details', { 'data-pf-chat-list': '' });
    const onDesk = element('details', { 'data-pf-chat-list': '' });
    onPhone.open = true;
    onDesk.open = true;

    // Act
    run({ answers: [], narrow: true, before: [onPhone] });
    run({ answers: [], narrow: false, before: [onDesk] });

    // Assert — the conversation and its composer come first on a phone
    assert.equal(onPhone.open, false);
    assert.equal(onDesk.open, true);
});

test('where the chat dock is, the page says so for the composer to leave its corner', () => {
    // Act
    const withDock = run({ answers: [], dock: element('div', { 'data-pf-conversations-dock': '' }) });
    const without = run({ answers: [] });

    // Assert
    assert.ok('data-pf-chat-docked' in withDock.page.attributes);
    assert.ok(!('data-pf-chat-docked' in without.page.attributes), 'no dock, no room kept');
});

test('a message\'s time is the reader\'s: today with the time, another day with the date', () => {
    // Arrange
    const now = Date.parse('2026-10-13T20:00:00Z');
    const today = element('time', { 'data-pf-chat-time': '', datetime: '2026-10-13T19:50:00Z' });
    const before = element('time', { 'data-pf-chat-time': '', datetime: '2026-09-01T08:00:00Z' });
    const broken = element('time', { 'data-pf-chat-time': '', datetime: 'never' });
    broken.textContent = '1 Sep 2026 08:00 UTC';

    // Act
    run({ answers: [], now: () => now, before: [today, before, broken] });

    // Assert
    assert.match(today.textContent, /^today \d{1,2}:\d\d/);
    assert.match(before.textContent, /2026/, 'another day carries its date');
    assert.equal(broken.textContent, '1 Sep 2026 08:00 UTC', 'what is not a time keeps the server\'s words');
});

test('copy puts the answer\'s Markdown on the clipboard, and says so', async () => {
    // Arrange
    const copied = [];
    const copy = element('button', { 'data-pf-chat-copy': '**Total**: 12' });
    copy.textContent = 'Copy';
    const ui = run({ answers: [], before: [copy], clipboard: { writeText: (text) => { copied.push(text); return Promise.resolve(); } } });

    // Act
    copy.click();
    await settle();
    const said = copy.textContent;
    ui.timers.shift()();

    // Assert
    assert.deepEqual(copied, ['**Total**: 12'], 'the Markdown, not the HTML');
    assert.equal(said, '✓ Copied');
    assert.equal(copy.textContent, 'Copy', 'and back after a moment');
});

/**
 * The answer copied as it is drawn (FW-477): its HTML and its Markdown, both, where the browser
 * can write more than text — so a mail or a document pastes headings, lists and tables, and a
 * plain field the text. Where it cannot, or writing both fails, the text alone.
 */
test('copy puts the drawn answer on the clipboard as HTML, with its text beside it', async () => {
    // Arrange
    const items = [];
    const message = element('div');
    const box = message.appendChild(element('div'));
    const answer = box.appendChild(element('div'));
    answer.className = 'pf-chat-answer';
    answer.innerHTML = '<p><strong>Total</strong>: 12</p><button>Copy table</button>';
    // The page's own buttons are left out of what is copied: a clone, its buttons taken away.
    answer.cloneNode = () => {
        const clone = element('div');
        clone.appendChild(element('button'));
        Object.defineProperty(clone, 'innerHTML', { get: () => (clone.children.length ? '<p><strong>Total</strong>: 12</p><button>Copy table</button>' : '<p><strong>Total</strong>: 12</p>') });
        return clone;
    };
    const copy = message.appendChild(element('button', { 'data-pf-chat-copy': '**Total**: 12' }));
    copy.textContent = 'Copy';
    class Item { constructor(parts) { this.parts = parts; } }
    let fail = false;
    const plain = [];
    run({ answers: [], before: [message], clipboardItem: Item, clipboard: {
        write: (list) => { items.push(...list); return fail ? Promise.reject(new Error('denied')) : Promise.resolve(); },
        writeText: (text) => { plain.push(text); return Promise.resolve(); },
    } });

    // Act
    copy.click();
    await settle();
    const said = copy.textContent;
    fail = true;
    copy.click();
    await settle();

    // Assert
    assert.deepEqual(Object.keys(items[0].parts), ['text/html', 'text/plain'], 'both kinds');
    assert.equal(await items[0].parts['text/html'].text(), '<p><strong>Total</strong>: 12</p>', 'the answer as drawn, without the table\'s copy button');
    assert.equal(await items[0].parts['text/plain'].text(), '**Total**: 12', 'its Markdown for a plain field');
    assert.equal(said, '✓ Copied');
    assert.deepEqual(plain, ['**Total**: 12'], 'where writing both is refused, the text alone');
});

/**
 * The copied HTML has a table bare (FW-477): the box that scrolls it on the page is left behind,
 * since a word processor in the browser may drop a table it finds inside one.
 */
test('a copied table is bare, without the box that scrolls it', async () => {
    // Arrange
    const items = [];
    const serialise = (node) => node.tagName === 'TEXT' ? node.text : '<' + node.tagName.toLowerCase() + '>' + node.children.map(serialise).join('') + '</' + node.tagName.toLowerCase() + '>';
    const message = element('div');
    const answer = message.appendChild(element('div'));
    answer.className = 'pf-chat-answer';
    answer.innerHTML = 'drawn';
    answer.cloneNode = () => {
        const clone = element('div');
        const box = clone.appendChild(element('div'));
        const table = box.appendChild(element('table'));
        table.appendChild(element('tr'));
        clone.replaceChild = (child, old) => { clone.children[clone.children.indexOf(old)] = child; child.parentNode = clone; };
        Object.defineProperty(clone, 'innerHTML', { get: () => clone.children.map(serialise).join('') });
        return clone;
    };
    const copy = message.appendChild(element('button', { 'data-pf-chat-copy': 'md' }));
    class Item { constructor(parts) { this.parts = parts; } }
    run({ answers: [], before: [message], clipboardItem: Item, clipboard: { write: (list) => { items.push(...list); return Promise.resolve(); }, writeText: () => Promise.resolve() } });

    // Act
    copy.click();
    await settle();

    // Assert
    assert.equal(await items[0].parts['text/html'].text(), '<table><tr></tr></table>', 'the table, not its box');
});

test('a table in an answer is copied as tab-separated rows, which a spreadsheet pastes as cells', async () => {
    // Arrange
    const copied = [];
    const answer = element('div');
    answer.className = 'pf-chat-answer';
    const wrapper = answer.appendChild(element('div'));
    const table = wrapper.appendChild(element('table'));
    [['Name', 'Town'], ['Μαρία', 'Athens\nnorth'], ['Nikos', 'Patras']].forEach((cells, at) => {
        const row = table.appendChild(element('tr'));
        cells.forEach((text) => { row.appendChild(element(at === 0 ? 'th' : 'td')).textContent = text; });
    });
    const ui = run({ answers: [], before: [answer], clipboard: { writeText: (text) => { copied.push(text); return Promise.resolve(); } } });
    const button = answer.children[0];

    // Act
    button.click();
    await settle();

    // Assert
    assert.equal(button.className, 'pf-chat-copy-table', 'a button over the table');
    assert.equal(answer.children[1], wrapper, 'placed before the table\'s own scroll');
    assert.deepEqual(copied, ['Name\tTown\nΜαρία\tAthens north\nNikos\tPatras'], 'a line break in a cell does not split the row');
    assert.equal(ui.timers.length, 1, 'and says so for a moment');
});

test('a question asked in place falls back on the theme\'s inline style', async () => {
    // Arrange
    const ui = run({ answers: [{ status: 202, data: { ask_id: 5 } }], attributes: { 'data-question-style': 'background-color:rgba(128,128,128,.12);border-radius:1rem' } });
    ui.box.value = 'Hi';

    // Act
    ui.form.dispatch('submit');
    await settle();
    const bubble = ui.messages.children[0].children[1];

    // Assert
    assert.equal(bubble.style['background-color'], 'rgba(128,128,128,.12)');
    assert.equal(bubble.style['border-radius'], '1rem');
});

/** A chart's holder, as Markdown::toHtml() draws one, with the code inside it. */
function chartOf(spec) {
    const holder = element('div', { 'data-pf-chart': typeof spec === 'string' ? spec : JSON.stringify(spec) });
    holder.appendChild(element('pre')).textContent = 'the code';

    return holder;
}

/** Every descendant with this tag name. */
const all = (root, tag) => findAll(root, tag);

test('a chart is drawn as SVG over its code: bars, a line, a pie, with a key and the figures in tooltips', () => {
    // Arrange
    const bars = chartOf({ type: 'bar', title: 'Sign-ups', labels: ['Jan', 'Feb', 'Mar'], series: [{ name: '2025', data: [3, 5, 2] }, { name: '2026', data: [4, 1, 6] }] });
    const line = chartOf({ type: 'area', stacked: true, labels: ['Q1', 'Q2'], series: [{ name: 'A', data: [1, 2] }, { name: 'B', data: [3, 4] }] });
    const round = chartOf({ type: 'doughnut', labels: ['Yes', 'No', 'None'], series: [{ data: [70, 30, 0] }] });
    const whole = chartOf({ type: 'pie', labels: ['All'], series: [{ data: [5] }] });
    const sideways = chartOf({ type: 'hbar', labels: ['A'], series: [{ name: 'x', data: [-2] }], x: 'count', y: 'kind' });

    // Act
    run({ answers: [], before: [bars, line, round, whole, sideways] });

    // Assert
    assert.equal(all(bars, 'pre').length, 0, 'the code is replaced');
    assert.equal(all(bars, 'rect').length, 6, 'one bar per label and series');
    assert.match(all(bars, 'title')[0].textContent, /^Jan · 2025: 3$/, 'each shape says its figure');
    assert.equal(bars.children[0].textContent, 'Sign-ups', 'the title over it');
    assert.equal(bars.children[bars.children.length - 1].children.length, 2, 'a key, one entry per series');
    assert.equal(all(line, 'polygon').length, 2, 'two stacked areas');
    assert.equal(all(line, 'circle').length, 4, 'a point per label and series');
    assert.equal(all(round, 'path').length, 2, 'an empty slice draws nothing');
    assert.match(all(round, 'title')[0].textContent, /Yes: 70 \(70%\)/);
    assert.equal(all(whole, 'circle').length, 1, 'a whole pie is a circle: an arc to itself draws nothing');
    assert.equal(all(sideways, 'rect').length, 1);
});

test('a chart that is not one stays as its code; the application\'s own library draws instead', () => {
    // Arrange
    const broken = chartOf('{not json');
    const empty = chartOf({ type: 'bar', labels: [], series: [] });
    const theirs = chartOf({ type: 'line', labels: ['a'], series: [{ data: [1] }] });
    const drawn = [];

    // Act
    run({ answers: [], before: [broken, empty, theirs], pfChat: { chart: (el, spec) => { drawn.push(spec.type); return true; } } });

    // Assert
    assert.equal(all(broken, 'pre').length, 1, 'not JSON: the code stays');
    assert.equal(all(empty, 'pre').length, 1, 'no series: the code stays');
    assert.deepEqual(drawn, ['line'], 'handed to the application\'s library');
    assert.equal(all(theirs, 'svg').length, 0, 'and not drawn twice');
});

/**
 * A category's name under a bar is cut to the room its bar has, so long names side by side do not
 * run into each other, and the whole name is in its tooltip; a short one is left whole.
 */
test('long category names under bars are cut to their room, whole in a tooltip', () => {
    // Arrange
    const names = ['Φύλαξη παιδιών', 'Φροντίδα ηλικιωμένων και ατόμων με αναπηρία', 'Κατοικίδια', 'Καθαριότητα σπιτιού', 'Ιδιαίτερα μαθήματα', 'Ψυχική υγεία', 'Άλλο', 'Και άλλο'];
    const bars = chartOf({ type: 'bar', labels: names, series: [{ name: 'x', data: names.map((n, i) => i + 1) }] });

    // Act
    run({ answers: [], before: [bars] });
    const shown = all(bars, 'text').map((t) => t.textContent).filter((t) => names.some((n) => n === t || (t.endsWith('…') && n.startsWith(t.slice(0, -1)))));
    const cut = all(bars, 'g').map((g) => g.children.find((c) => c.tagName === 'TITLE')?.textContent);

    // Assert
    assert.equal(shown.length, 8, 'every name under its bar');
    assert.ok(shown.every((t) => t.length <= 11), 'eight bars in 640 units: each name within its share — ' + shown.join(' / '));
    assert.ok(shown.includes('Φροντίδα η…'), 'a long one cut, marked');
    assert.ok(cut.includes('Φροντίδα ηλικιωμένων και ατόμων με αναπηρία'), 'whole in its tooltip');
    assert.ok(shown.includes('Άλλο'), 'a short one whole');
});

/**
 * A page that places answers itself — the conversations — has their charts drawn on demand:
 * each once, however often it asks, and what is not a chart left as code.
 */
test('drawCharts draws the charts under an element, each once', () => {
    // Arrange
    const ui = run({ answers: [] });
    const message = element('div');
    const bars = message.appendChild(chartOf({ type: 'bar', labels: ['a', 'b'], series: [{ name: 'x', data: [1, 2] }] }));
    const broken = message.appendChild(chartOf('{not json'));

    // Act
    vm.runInNewContext('window.PfChat.drawCharts(message); window.PfChat.drawCharts(message)', { window: ui.window, message });

    // Assert
    assert.equal(all(bars, 'svg').length, 1, 'drawn, and not twice');
    assert.equal(all(broken, 'pre').length, 1, 'not a chart: its code stays');
});

test('the examples go the moment a question is sent, and come back with a refused one', async () => {
    // Arrange
    const sent = run({ answers: [{ status: 202, data: { ask_id: 1 } }], examples: ['One?', 'Two?'] });
    const refused = run({ answers: [{ status: 403, error: 'No.' }], examples: ['One?'] });
    sent.box.value = 'Hi';
    refused.box.value = 'Hi';

    // Act
    sent.box.dispatch('keydown', { key: 'Enter', shiftKey: false });
    const atOnce = sent.page.style.display;
    refused.form.dispatch('submit');
    await settle();

    // Assert
    assert.equal(atOnce, 'none', 'hidden on Enter, before any answer — by display, which an inline display:flex cannot win over');
    assert.equal(refused.page.style.display, '', 'the question is back in the box, and so are they');
});

test('a conversation is run once however often it is asked: no button or listener twice', async () => {
    // Arrange — a table in an answer, which gets one copy button per run
    const answer = element('div');
    answer.className = 'pf-chat-answer';
    answer.appendChild(element('div')).appendChild(element('table'));
    const ui = run({ answers: [{ status: 202, data: { ask_id: 1 } }], before: [answer] });

    // Act — what the side panel does after this script's own start found the same element
    vm.runInNewContext('window.PfChat.init(page)', { window: ui.window, page: ui.page });
    ui.box.value = 'Hi';
    ui.form.dispatch('submit');
    await settle();

    // Assert
    assert.equal(answer.children.filter((c) => c.className === 'pf-chat-copy-table').length, 1, 'one copy button');
    assert.equal(ui.requests.filter((r) => r.method === 'POST').length, 1, 'the question sent once');
});

test('a page without the conversation does nothing', () => {
    // Act / Assert
    assert.doesNotThrow(() => vm.runInNewContext(SOURCE, { window: {}, document: { querySelector: () => null } }));
});

test('the analyst\'s picture follows the question: listening, thinking, talking, then pleased — or troubled', async () => {
    // Arrange
    const states = [];
    const ui = run({ states, answers: [{ status: 202, data: { ask_id: 5 } }, { data: { status: 'answered', conversation_id: 9 } }, '<div data-pf-chat>answered</div>'] });
    const failing = [];
    const bad = run({ states: failing, answers: [{ status: 202, data: { ask_id: 6 } }, { data: { status: 'failed', says: 'No.' } }] });

    // Act
    ui.box.value = 'How did it go?';
    ui.box.dispatch('input');
    ui.form.dispatch('submit');
    await settle();
    ui.timers.splice(0).forEach((fn) => fn());
    await settle();
    bad.box.value = 'Again?';
    bad.form.dispatch('submit');
    await settle();

    // Assert
    assert.deepEqual(states.slice(0, 3), ['listening', 'thinking', 'talking'], 'writing, asked, answered');
    assert.ok(states.includes('success'), 'and pleased a moment later');
    assert.deepEqual(failing, ['thinking', 'error'], 'a failure troubles it');
});

/**
 * The mic button (data-pf-chat-mic) dictates into the box, through whatever window.PfVoice
 * provides — wired only when data-pf-chat-voice is present and window.PfVoice exists, so a page
 * without voice turned on, or without the script loaded, has a mic button that does nothing.
 */
test('the mic button dictates into the box, through PfVoice', () => {
    // Arrange
    let onTranscript;
    const voice = {
        dictating: false,
        dictationError: null,
        startDictation(options) {
            onTranscript = options.onTranscript;
            this.dictating = true;
            return true;
        },
        stopDictation() { this.dictating = false; },
    };
    const ui = run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, mic: true, pfVoice: { createVoiceState: () => voice } });

    // Act — starts dictation
    ui.micButton.click();

    // Assert
    assert.equal(ui.micButton.getAttribute('aria-pressed'), 'true');
    assert.equal(voice.dictating, true);

    // Act — a transcript fills the box
    onTranscript({ text: 'ποια είναι τα κλικ μου' });
    assert.equal(ui.box.value, 'ποια είναι τα κλικ μου');

    // Act — pressed again, stops
    ui.micButton.click();
    assert.equal(ui.micButton.getAttribute('aria-pressed'), 'false');
    assert.equal(voice.dictating, false);
});

/**
 * Dictation sends the question by itself when the speaker falls silent (FW-411) — once, as Enter
 * would; a silence with nothing said sends nothing, and the mic pressed again before the silence
 * stops without sending.
 */
test('a silence after dictating sends the question; nothing said or the mic pressed sends nothing', () => {
    // Arrange
    let options;
    const voice = {
        dictating: false,
        startDictation(o) { options = o; this.dictating = true; return true; },
        stopDictation() { this.dictating = false; },
    };
    const ui = run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, mic: true, pfVoice: { createVoiceState: () => voice } });
    let submitted = 0;
    ui.form.requestSubmit = () => { submitted++; };

    // Act — said something, then silence
    ui.micButton.click();
    options.onTranscript({ text: 'πόσες εγγραφές χθες' });
    voice.dictating = false;
    options.onSilence();
    const afterSilence = submitted;
    // Act — silence with nothing said
    ui.box.value = '';
    ui.micButton.click();
    voice.dictating = false;
    options.onSilence();
    const afterEmpty = submitted;
    // Act — said something, then the mic pressed again
    ui.micButton.click();
    options.onTranscript({ text: 'άλλη ερώτηση' });
    ui.micButton.click();

    // Assert
    assert.equal(afterSilence, 1, 'sent once, as Enter does');
    assert.equal(ui.micButton.getAttribute('aria-pressed'), 'false');
    assert.equal(afterEmpty, 1, 'nothing said: nothing sent');
    assert.equal(submitted, 1, 'stopped by hand: not sent');
    assert.equal(ui.box.value, 'άλλη ερώτηση', 'left in the box to send or change');
});

/**
 * A question dictated is sent with `voice=1` — the assistant then opens its answer with what can
 * be said — and, the person's "answer aloud" choice on, the page marks the answer to be read.
 * With the choice off, it is sent the same way and nothing is marked.
 */
/**
 * The "answer aloud" choice lives in ⚙, outside the composer: changing it keeps it with the
 * person's account, posted with the form's token to where the page says.
 */
test('the answer-aloud choice in the gear is kept with the account', () => {
    // Arrange — drawn in the gear menu, so present before the script starts
    const toggle = element('input', { type: 'checkbox', 'data-pf-chat-voice-reply': '' });
    toggle.checked = true;
    const ui = run({ answers: [{}], attributes: { 'data-pf-chat-voice': '', 'data-pf-chat-voice-reply-url': '/chat/voicereply' }, before: [toggle] });

    // Act — turned off
    toggle.checked = false;
    toggle.dispatch('change');

    // Assert
    const kept = ui.requests.find((r) => r.url === '/chat/voicereply');
    assert.ok(kept, 'posted to the page\'s address');
    assert.equal(kept.method, 'POST');
    assert.deepEqual(kept.body.fields.find((f) => f[0] === 'on'), ['on', '0']);
});

test('a dictated question is sent as asked aloud, its answer marked to be read', () => {
    // Arrange
    let options;
    const voice = { dictating: false, startDictation(o) { options = o; this.dictating = true; return true; }, stopDictation() {} };
    const ui = run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, mic: true, pfVoice: { createVoiceState: () => voice } });
    // In ⚙, outside the composer's form: the page's choice, not the question's.
    const toggle = ui.page.appendChild(element('input', { type: 'checkbox', 'data-pf-chat-voice-reply': '' }));
    toggle.checked = true;
    const sentFields = [];
    const voiceFields = () => ui.form.children.filter((c) => c.getAttribute('name') === 'voice' && c.getAttribute('value') === '1').length;
    ui.form.requestSubmit = () => { sentFields.push(voiceFields()); };

    // Act — on, then off
    ui.micButton.click();
    options.onTranscript({ text: 'πόσες εγγραφές χθες' });
    options.onSilence();
    const marked = ui.page.getAttribute('data-pf-chat-reply-aloud');
    ui.page.removeAttribute('data-pf-chat-reply-aloud');
    toggle.checked = false;
    ui.micButton.click();
    options.onTranscript({ text: 'και σήμερα' });
    options.onSilence();

    // Assert
    assert.deepEqual(sentFields, [1, 1], 'sent with voice=1 both times');
    assert.equal(voiceFields(), 0, 'and gone after: a typed question is not one asked aloud');
    assert.equal(marked, '', 'the choice on: the answer is to be read');
    assert.equal(ui.page.getAttribute('data-pf-chat-reply-aloud'), null, 'off: not');
});

/**
 * The answer to a question asked aloud is read aloud: a short one whole; a long one, its opening
 * paragraph and that the rest is on the screen — or, with a report made, to see the report.
 */
test('the answer to a question asked aloud is read: whole, or its opening and where the rest is', () => {
    // Arrange — three pages drawn after an answer asked aloud
    const read = [];
    const pfVoice = { createVoiceState: () => ({ speaking: false, speak: (id, text) => { read.push([id, text]); return true; } }) };
    const long = 'Χθες γράφτηκαν 212 γονείς.\n\n' + 'Ανά περιοχή: '.repeat(60);
    const draw = (text, artifacts) => {
        const answer = element('button', { 'data-pf-chat-speak': text, 'data-pf-chat-speak-id': '9', 'data-pf-chat-speak-artifacts': String(artifacts) });
        run({ answers: [], attributes: { 'data-pf-chat-voice': '', 'data-pf-chat-reply-aloud': '', 'data-say-spoken-rest': 'Τα υπόλοιπα στην οθόνη.', 'data-say-spoken-report': 'Δες την αναφορά.' }, before: [answer], pfVoice });
    };

    // Act
    draw('Χθες γράφτηκαν 212 γονείς.', 0);
    draw(long, 0);
    draw('Η λίστα είναι έτοιμη.', 1);
    run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, before: [element('button', { 'data-pf-chat-speak': 'x', 'data-pf-chat-speak-id': '1' })], pfVoice });

    // Assert
    assert.deepEqual(read, [
        ['9', 'Χθες γράφτηκαν 212 γονείς.'],
        ['9', 'Χθες γράφτηκαν 212 γονείς. Τα υπόλοιπα στην οθόνη.'],
        ['9', 'Η λίστα είναι έτοιμη. Δες την αναφορά.'],
    ], 'and nothing read where the question was not asked aloud');
});

/**
 * An answer's 🔊 button (data-pf-chat-speak) speaks that answer's text through PfVoice, by its
 * own id — so one page can have several answers, each read independently.
 */
test('an answer\'s speak button reads it aloud through PfVoice, by its own id', () => {
    // Arrange
    const calls = [];
    const voice = {
        speaking: false,
        toggleSpeech(id, text, options) {
            calls.push([id, text]);
            this.speaking = true;
            options.onStart();
        },
    };
    const ui = run({
        answers: [],
        attributes: { 'data-pf-chat-voice': '' },
        speak: { id: '42', text: 'Η απάντηση σου.' },
        pfVoice: { createVoiceState: () => voice },
    });

    // Act
    ui.speakButton.click();

    // Assert
    assert.deepEqual(calls, [['42', 'Η απάντηση σου.']]);
    assert.equal(ui.speakButton.getAttribute('aria-pressed'), 'true');
});

/**
 * Where the page names a speech server (data-pf-chat-speak-server), the voice reads through it:
 * each sentence is POSTed as `text` with the session's token in X-CSRF-Token, and audio comes back
 * as a Blob; an answer that is not audio — the JSON of a 501 — is a failure, so pf-voice.js falls
 * back to the browser's voice. Without the attribute, the voice is the browser's, as before.
 */
test('with a speech server named, the voice reads through it with the session\'s token', async () => {
    // Arrange
    const given = [];
    const pfVoice = { createVoiceState: (options) => { given.push(options); return { speaking: false }; } };
    const ui = run({
        answers: [{ audio: 'MP3', type: 'audio/mpeg' }, { audio: '', type: 'application/json', status: 501 }],
        attributes: { 'data-pf-chat-voice': '', 'data-pf-chat-speak-server': '/chat/speak', 'data-pf-chat-csrf': 'tok' },
        pfVoice,
    });
    const plain = run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, pfVoice });

    // Act
    const heard = await given[0].server('Μια πρόταση.');
    const refused = await given[0].server('Άλλη μία.').then(() => 'played', (err) => err.message);

    // Assert
    assert.equal(heard, 'MP3', 'the audio, as a Blob');
    assert.equal(ui.requests[0].url, '/chat/speak');
    assert.equal(ui.requests[0].method, 'POST');
    assert.equal(ui.requests[0].headers['X-CSRF-Token'], 'tok');
    assert.ok(ui.requests[0].body, 'the sentence posted as a form');
    assert.equal(refused, 'speak 501', 'not audio: a failure, for the browser\'s voice to take over');
    assert.equal(given[1], undefined, 'no server named: the browser\'s voice');
    assert.equal(plain.requests.length, 0);
});

/**
 * The application's own words (data-pf-chat-pronounce) are handed to the speech sanitizer, as
 * whole words in any case and the longest first, so the browser's voice says them as the speech
 * server does.
 */
test('the application\'s own words are handed to the speech sanitizer', () => {
    // Arrange
    const added = [];
    run({
        answers: [],
        attributes: { 'data-pf-chat-voice': '', 'data-pf-chat-pronounce': JSON.stringify({ Ava: 'Έιβα', 'Acme Plus': 'άκμε πλας' }) },
        pfVoice: { createVoiceState: () => ({ speaking: false }) },
        sanitizer: { addTransliteration: (pattern, said) => added.push([pattern, said]) },
    });

    // Assert
    assert.deepEqual(added.map((a) => a[1]), ['άκμε πλας', 'Έιβα'], 'the longer first');
    const ava = added[1][0];
    assert.equal('Η Ava, η AVA, η Avalon'.replace(ava, 'X'), 'Η X, η X, η Avalon', 'whole words, any case');
});

/**
 * Without data-pf-chat-voice (voice turned off), the mic button — even if a theme always drew
 * one — is never wired: no PfVoice call happens on click.
 */
test('the mic button is not wired when data-pf-chat-voice is absent', () => {
    // Arrange
    let called = false;
    const voice = { startDictation: () => { called = true; return true; } };
    const ui = run({ answers: [], mic: true, pfVoice: { createVoiceState: () => voice } });

    // Act
    ui.micButton.click();

    // Assert
    assert.equal(called, false);
});

/**
 * llm.voice_conversation reaches pf-voice.js as one flag, data-pf-chat-voice-conversation: on
 * sets voice.conversationMode, off (the default) leaves it as createVoiceState() made it.
 */
test('data-pf-chat-voice-conversation turns on voice.conversationMode; absent leaves it alone', () => {
    const on = { conversationMode: false };
    run({ answers: [], attributes: { 'data-pf-chat-voice': '', 'data-pf-chat-voice-conversation': '' }, pfVoice: { createVoiceState: () => on } });
    assert.equal(on.conversationMode, true);

    const off = { conversationMode: false };
    run({ answers: [], attributes: { 'data-pf-chat-voice': '' }, pfVoice: { createVoiceState: () => off } });
    assert.equal(off.conversationMode, false);
});

/**
 * The composer's model picker: a change is kept with the person's account — POSTed as `choice`
 * to its own address, '' for Automatic — and the question itself carries nothing about it, since
 * the server reads the kept choice and checks it again.
 */
test('the model picker keeps the choice at its address', () => {
    // Arrange
    const ui = run({ answers: [{ status: 200 }, { status: 200 }], model: true });

    // Act
    ui.modelPick.value = 'strong';
    ui.modelPick.dispatch('change');
    ui.modelPick.value = '';
    ui.modelPick.dispatch('change');

    // Assert
    assert.deepEqual(ui.requests.map((r) => [r.url, r.method]), [['/chat/modelchoice', 'POST'], ['/chat/modelchoice', 'POST']]);
    assert.deepEqual(ui.requests[0].body.fields, [['choice', 'strong']]);
    assert.deepEqual(ui.requests[1].body.fields, [['choice', '']], 'Automatic is the empty choice');
    assert.equal(ui.modelPick.getAttribute('name'), null, 'no name: not sent with the question');
});

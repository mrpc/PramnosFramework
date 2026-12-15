/**
 * The conversation page — /chat, and the administrators' Ask at /admin/Ai — asking in place.
 *
 * Without it the page works: the form posts, the question is queued, and the page refreshes
 * itself until the answer is there. With it the question shows at once with a thinking bubble,
 * files can be picked, dropped or pasted, the queued question is followed, and when it is
 * answered the page's own HTML is fetched and swapped in — the answer, the list, what it
 * remembers and the context bar, all drawn by the server, which also escapes the Markdown. One
 * renderer, so this page cannot drift from itself.
 *
 * Attributes handled:
 *   data-pf-chat                 — the page; data-page its address, data-asked where a question
 *                                  is followed; data-say-* and data-waiting-lines its words
 *   data-pf-chat-messages        — the conversation
 *   data-pf-chat-form            — the question form; data-pf-chat-files its file input,
 *                                  data-pf-chat-attach the 📎, data-pf-chat-chips the files held
 *   data-pf-chat-waiting="id"    — a question already waiting when the page was drawn
 *   data-pf-chat-suggestion="…"  — an example question: a click puts it in the box
 *   data-pf-chat-time            — a <time datetime="…Z">, shown in the reader's zone
 *   data-pf-chat-list            — the <details> of conversations, closed on a narrow screen
 *   data-pf-chat-docked          — set on the page where the chat dock is, for the composer to leave it room
 *   data-pf-chat-copy="…"        — copies the answer's Markdown, not its HTML; and over each
 *                                  table in an answer, a button copying it as tab-separated
 *                                  rows, which a spreadsheet pastes as cells
 *   data-pf-chart="{…}"          — a chart in an answer (Markdown::toHtml() from a ```chart
 *                                  block): drawn as SVG over the code it holds, which stays for a
 *                                  page without script. `window.PfChat.chart = function (el, spec)`
 *                                  draws with the application's own library instead, returning true
 *   data-question-class          — on the page: the classes of a question's bubble, and
 *   data-question-style            the inline style it falls back on
 *   data-pf-chat-embedded        — on the page: inside another page (the side panel), so the
 *                                  address bar is that page's and is left alone
 *   data-commands="[…]"          — on the page: the `/` commands (ChatLook::commands()); typed
 *                                  at the start of the box they open a menu over the composer
 *   data-pf-chat-hero            — the greeting of an empty conversation, gone once one is asked;
 *                                  the page's `pf-chat-empty` class goes with it
 *   data-pf-chat-memory          — the <details> the `/memory` command opens
 *   data-pf-rating               — an answer's 👍 and 👎 (RatingView): the note 👎 carries is shown
 *                                  on its first press, and sent with the next
 *   data-pf-chat-speak-server="…" — on the page: where the speech server reads answers aloud
 *   data-pf-chat-csrf="…"          (POST `text`, the token in X-CSRF-Token), when one is set up
 *   data-pf-chat-pronounce="{…}" — on the page: the application's words as they are said
 *                                  (`speech.pronounce`), given to pf-speech-sanitizer.js so the
 *                                  browser's voice says them as the speech server does
 *   data-pf-chat-voice-reply-url — on the page: where the person's "answer aloud" choice is kept;
 *                                  the composer's [data-pf-chat-voice-reply] checkbox is it. A
 *                                  question dictated is sent with `voice=1` and, the choice on,
 *                                  its answer read aloud — the opening of a long one
 *   [data-pf-chat-model]         — in the composer: a <select> of the models this person may
 *                                  choose, '' Automatic; a change is POSTed as `choice` to its
 *                                  data-pf-chat-model-url and kept with their account
 *   data-pf-chat-voice           — on the page: voice is on (the llm.voice setting); the mic
 *                                  and 🔊 buttons only do anything when this is present AND
 *                                  pf-voice.js (with pf-speech-sanitizer.js) is also loaded
 *   data-pf-chat-mic             — the mic button: dictates into the box
 *   data-pf-chat-speak="…"       — an answer's 🔊: speaks that text; data-pf-chat-speak-id tells
 *                                  it apart from every other answer's button so only one speaks
 *
 * `window.PfChat.init(element)` runs it over a conversation placed later — the side panel's
 * `pf-assist.js` does — and each run ends with a `pf-chat:ready` event on the element. It runs once
 * per drawing (`data-pf-chat-ready`), so a second call is nothing.
 *
 * Enter sends, Shift+Enter is a new line. No inline handlers: the framework's CSP blocks them.
 */
(function () {
    'use strict';

    /** The words already handed to the speech sanitizer, so a second conversation on the page adds none twice. */
    var pronounced = {};

    /**
     * The application's own words as they are said (data-pf-chat-pronounce, a JSON object), each a
     * whole word in any case, handed to pf-speech-sanitizer.js before its own transliteration.
     *
     * @param {string|null} json
     */
    function pronounce(json) {
        var words = {};
        try {
            words = json ? JSON.parse(json) : {};
        } catch (e) {
            return;
        }
        if (!window.PfSpeechSanitizer || !words || typeof words !== 'object') {
            return;
        }
        Object.keys(words).sort(function (a, b) { return b.length - a.length; }).forEach(function (word) {
            if (pronounced[word.toLowerCase()] || !word.trim()) {
                return;
            }
            pronounced[word.toLowerCase()] = true;
            var escaped = word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            window.PfSpeechSanitizer.addTransliteration(new RegExp('(?<!\\p{L})' + escaped + '(?!\\p{L})', 'giu'), String(words[word]));
        });
    }

    /** What the server reads: documents and pictures, ten at most, 5 MB together. */
    var TYPES = ['.docx', '.odt', '.txt', '.md', '.eml', '.jpg', '.jpeg', '.png', '.gif', '.webp'];
    var FILES = 10;
    var BYTES = 5000000;
    /** An answer read aloud whole up to this many characters; a longer one, its opening. */
    var SPOKEN_WHOLE = 400;
    /** Nothing for the first seconds, which most answers take; then a line every few. */
    var QUIET_MS = 8000;
    var PHRASE_MS = 4000;
    var LONG_MS = 60000;
    /** How many `/` menus are on the page, for their ids: the side panel's and the page's own. */
    var menus = 0;
    /** How often a question being answered is looked at while its text arrives. */
    var PARTIAL_MS = 700;

    /** Series colours, in order: told apart, and readable on light and dark. */
    var COLOURS = ['#4e79a7', '#f28e2b', '#e15759', '#59a14f', '#76b7b2', '#edc948', '#b07aa1', '#ff9da7', '#9c755f', '#bab0ac'];
    var SVG = 'http://www.w3.org/2000/svg';
    var W = 640;
    var H = 320;

    function node(tag, attributes, parent) {
        var el = document.createElementNS(SVG, tag);

        Object.keys(attributes).forEach(function (name) { el.setAttribute(name, String(attributes[name])); });
        if (parent) {
            parent.appendChild(el);
        }

        return el;
    }

    /** A shape's tooltip: the label, the series and the value. */
    function tip(shape, text) {
        node('title', {}, shape).textContent = text;
    }

    function figure(value) {
        return typeof value === 'number' && isFinite(value) ? value.toLocaleString() : '';
    }

    /** A round top for an axis: 1, 2 or 5 times a power of ten. */
    function nice(value) {
        if (!(value > 0)) {
            return 1;
        }
        var power = Math.pow(10, Math.floor(Math.log(value) / Math.LN10));
        var n = value / power;

        return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * power;
    }

    function small(attributes) {
        attributes['font-size'] = 11;
        attributes.fill = 'currentColor';

        return attributes;
    }

    /** Bars, horizontal bars, lines and areas: on axes. */
    function axes(svg, spec) {
        var labels = spec.labels;
        var series = spec.series;
        var horizontal = spec.type === 'hbar';
        var lines = spec.type === 'line' || spec.type === 'area';
        var stacked = !!spec.stacked && spec.type !== 'line';
        var values = [0];
        labels.forEach(function (label, at) {
            var sum = 0;
            series.forEach(function (one) {
                var v = Number(one.data[at]) || 0;
                sum += v;
                values.push(stacked ? sum : v);
            });
        });
        var low = typeof spec.min === 'number' ? spec.min : Math.min.apply(null, values);
        // Four steps of a round size, so the figures on the axis are round too.
        var high = low + 4 * nice((Math.max.apply(null, values.concat([low + 1])) - low) / 4);
        var left = horizontal ? 120 : 56;
        var top = spec.y ? 28 : 12;
        var width = W - left - 12;
        var height = H - top - 44;
        var scale = function (v) { return (Math.min(high, Math.max(low, v)) - low) / (high - low); };
        var along = function (at) { return left + (labels.length === 1 ? width / 2 : width * at / (labels.length - 1)); };
        var step = Math.max(1, Math.ceil(labels.length / 12));
        var band = (horizontal ? height : width) / labels.length;

        // The value axis: five lines, and their figures.
        for (var k = 0; k <= 4; k++) {
            var tick = horizontal ? left + width * k / 4 : top + height * (1 - k / 4);
            node('line', horizontal ? { x1: tick, x2: tick, y1: top, y2: top + height } : { x1: left, x2: left + width, y1: tick, y2: tick }, svg)
                .setAttribute('stroke', 'rgba(128,128,128,.3)');
            node('text', small(horizontal
                ? { x: tick, y: top + height + 16, 'text-anchor': 'middle' }
                : { x: left - 6, y: tick + 4, 'text-anchor': 'end' }), svg).textContent = figure(low + (high - low) * k / 4);
        }

        // The categories: at most twelve of their names, each cut to the room it has — under a bar,
        // its share of the width; beside one, the margin — whole in its tooltip.
        var room = horizontal ? 18 : Math.max(3, Math.floor(band * step / 6.5));
        labels.forEach(function (label, at) {
            if (at % step !== 0) {
                return;
            }
            var middle = (horizontal ? top : left) + band * (at + 0.5);
            var whole = String(label);
            var text = whole.length > room ? whole.slice(0, room - 1) + '…' : whole;
            // A cut name sits in a group that carries the whole one, as its tooltip.
            var holder = text === whole ? svg : node('g', {}, svg);
            if (holder !== svg) {
                tip(holder, whole);
            }
            node('text', small(horizontal
                ? { x: left - 6, y: middle + 4, 'text-anchor': 'end' }
                : { x: lines ? along(at) : middle, y: top + height + 16, 'text-anchor': 'middle' }), holder).textContent = text;
        });
        if (spec.y) {
            node('text', small({ x: 4, y: 12, opacity: 0.7 }), svg).textContent = String(spec.y);
        }
        if (spec.x) {
            node('text', small({ x: left + width, y: H - 6, 'text-anchor': 'end', opacity: 0.7 }), svg).textContent = String(spec.x);
        }

        var below = labels.map(function () { return 0; });

        if (lines) {
            series.forEach(function (one, index) {
                var colour = COLOURS[index % COLOURS.length];
                var points = labels.map(function (label, at) {
                    return [along(at), top + height * (1 - scale((Number(one.data[at]) || 0) + (stacked ? below[at] : 0)))];
                });
                if (spec.type === 'area') {
                    var floor = labels.map(function (label, at) {
                        return [along(at), top + height * (1 - scale(stacked ? below[at] : Math.max(low, 0)))];
                    }).reverse();
                    node('polygon', { points: points.concat(floor).map(function (p) { return p.join(','); }).join(' '), fill: colour, 'fill-opacity': 0.35 }, svg);
                }
                node('polyline', { points: points.map(function (p) { return p.join(','); }).join(' '), fill: 'none', stroke: colour, 'stroke-width': 2 }, svg);
                points.forEach(function (p, at) {
                    tip(node('circle', { cx: p[0], cy: p[1], r: 3.5, fill: colour }, svg), labels[at] + ' · ' + (one.name || '') + ': ' + figure(one.data[at]));
                    below[at] += stacked ? Number(one.data[at]) || 0 : 0;
                });
            });

            return;
        }

        // Bars: side by side, or one on another.
        var thick = stacked ? band * 0.6 : band * 0.8 / series.length;
        labels.forEach(function (label, at) {
            series.forEach(function (one, index) {
                var v = Number(one.data[at]) || 0;
                var from = scale(stacked ? below[at] : Math.max(low, 0));
                var to = scale(stacked ? below[at] + v : v);
                var offset = band * at + (stacked ? band * 0.2 : band * 0.1 + thick * index);
                var bar = horizontal
                    ? { x: left + width * Math.min(from, to), y: top + offset, width: Math.abs(to - from) * width, height: thick }
                    : { x: left + offset, y: top + height * (1 - Math.max(from, to)), width: thick, height: Math.abs(to - from) * height };
                bar.fill = COLOURS[index % COLOURS.length];
                tip(node('rect', bar, svg), label + ' · ' + (one.name || '') + ': ' + figure(v));
                below[at] += v;
            });
        });
    }

    /** Pies and doughnuts: one series, parts of a whole. */
    function pie(svg, spec) {
        var data = spec.series[0].data.map(function (v) { return Math.max(0, Number(v) || 0); });
        var total = data.reduce(function (a, b) { return a + b; }, 0) || 1;
        var cx = W / 2;
        var cy = H / 2;
        var r = H / 2 - 12;
        var inner = spec.type === 'doughnut' ? r * 0.55 : 0;
        var angle = -Math.PI / 2;
        var point = function (radius, a) { return (cx + radius * Math.cos(a)) + ' ' + (cy + radius * Math.sin(a)); };

        data.forEach(function (v, at) {
            var part = v / total;
            var colour = COLOURS[at % COLOURS.length];
            var label = spec.labels[at] + ': ' + figure(v) + ' (' + Math.round(part * 100) + '%)';

            if (part >= 0.9999) {
                // A whole circle: an arc from a point to itself draws nothing.
                tip(node('circle', { cx: cx, cy: cy, r: inner ? (r + inner) / 2 : r / 2, fill: 'none', stroke: colour, 'stroke-width': inner ? r - inner : r }, svg), label);
            } else if (part > 0) {
                var end = angle + part * 2 * Math.PI;
                var large = part > 0.5 ? 1 : 0;
                var d = 'M ' + point(r, angle) + ' A ' + r + ' ' + r + ' 0 ' + large + ' 1 ' + point(r, end)
                    + (inner ? ' L ' + point(inner, end) + ' A ' + inner + ' ' + inner + ' 0 ' + large + ' 0 ' + point(inner, angle) : ' L ' + cx + ' ' + cy) + ' Z';
                tip(node('path', { d: d, fill: colour, stroke: 'Canvas', 'stroke-width': 1 }, svg), label);
                angle = end;
            }
        });
    }

    /** Draw one chart over the code it holds — the application's way, or the built-in SVG. */
    function chart(holder) {
        var spec;

        try {
            spec = JSON.parse(holder.getAttribute('data-pf-chart') || '');
        } catch (e) {
            return;
        }
        if (!spec || !Array.isArray(spec.labels) || !Array.isArray(spec.series) || !spec.series.length) {
            return;
        }
        if (typeof window.PfChat.chart === 'function' && window.PfChat.chart(holder, spec) === true) {
            return;
        }

        holder.textContent = '';
        holder.style.margin = '12px 0 16px';
        [[spec.title, '600', '1'], [spec.subtitle, '400', '0.7']].forEach(function (line) {
            if (line[0]) {
                var div = document.createElement('div');
                div.style.fontWeight = line[1];
                div.style.opacity = line[2];
                div.textContent = String(line[0]);
                holder.appendChild(div);
            }
        });

        var round = spec.type === 'pie' || spec.type === 'doughnut';
        var svg = node('svg', { viewBox: '0 0 ' + W + ' ' + H, width: '100%', role: 'img', 'aria-label': spec.title || '' }, holder);
        svg.style.maxWidth = W + 'px';
        svg.style.height = 'auto';
        (round ? pie : axes)(svg, spec);

        // The key: each series, or each slice of a pie.
        var names = round ? spec.labels : spec.series.map(function (one) { return one.name || ''; });
        var key = document.createElement('div');
        key.style.display = 'flex';
        key.style.flexWrap = 'wrap';
        key.style.gap = '4px 12px';
        key.style.fontSize = '0.85em';
        names.forEach(function (name, at) {
            if (name !== '') {
                var item = document.createElement('span');
                item.textContent = '■ ' + name;
                item.style.color = COLOURS[at % COLOURS.length];
                key.appendChild(item);
            }
        });
        holder.appendChild(key);
    }

    /** Say a conversation is drawn and running, for a page that holds it. */
    function ready(root) {
        if (typeof window.CustomEvent === 'function' && typeof root.dispatchEvent === 'function') {
            root.dispatchEvent(new window.CustomEvent('pf-chat:ready', { bubbles: true }));
        }
    }

    /**
     * The analyst's picture follows the question (pfAssistant, in pf-utils.js): thinking from the
     * question to the answer, talking as it arrives, then success; error when it fails.
     */
    function assistant(state) {
        if (window.pfAssistant && typeof window.pfAssistant.state === 'function') {
            window.pfAssistant.state(state);
        }
    }

    /** An answer arrived: the analyst talks for a moment, then is pleased. */
    function answered() {
        assistant('talking');
        window.setTimeout(function () { assistant('success'); }, 1200);
    }

    function init(root) {
        // Once per drawing: the page that loads this script after placing a conversation (the side
        // panel) and this script's own start would otherwise both run it, and every button and
        // listener would be there twice. A conversation swapped in is a new drawing: see open().
        if (root.getAttribute('data-pf-chat-ready') !== null) {
            return;
        }
        root.setAttribute('data-pf-chat-ready', '');

        var asked = root.getAttribute('data-asked') || '';
        var form = root.querySelector('[data-pf-chat-form]');
        var messages = root.querySelector('[data-pf-chat-messages]');
        // The send button, which is Stop while an answer is written (stopButton()).
        var sendButton = form ? form.querySelector('button[type="submit"]') : null;
        var sendLook = { text: '', label: null, title: null };
        var stopping = null;
        if (sendButton) {
            sendButton.addEventListener('click', function (event) {
                if (sendButton.getAttribute('data-pf-chat-stop') !== null) {
                    event.preventDefault();
                    cancel();
                }
            });
        }
        var held = [];
        var clock = null;
        // Dictation + read-aloud (pf-voice.js), one controller shared by the mic button and
        // every answer's 🔊 button. Declared here, ahead of the composer-only block below,
        // because 🔊 also has to work on a page with no composer — a shared, read-only
        // conversation still has answers to listen to.
        // Where the page names a speech server (data-pf-chat-speak-server), 🔊 reads through it a
        // sentence at a time, the session's token in a header; a sentence that fails falls back to
        // the browser's own voice (pf-voice.js).
        var speakServer = root.getAttribute('data-pf-chat-speak-server');
        pronounce(root.getAttribute('data-pf-chat-pronounce'));
        var voice = (window.PfVoice && root.getAttribute('data-pf-chat-voice') !== null)
            ? window.PfVoice.createVoiceState(speakServer ? { server: function (sentence) {
                var body = new FormData();
                body.append('text', sentence);
                return fetch(speakServer, {
                    method: 'POST',
                    body: body,
                    headers: { 'X-CSRF-Token': root.getAttribute('data-pf-chat-csrf') || '' },
                    credentials: 'same-origin'
                }).then(function (r) {
                    return r.ok && /^audio\//.test(r.headers.get('Content-Type') || '') ? r.blob() : Promise.reject(new Error('speak ' + r.status));
                });
            } } : undefined)
            : null;
        // llm.voice_conversation: speak() reopens dictation on its own once this is on.
        if (voice && root.getAttribute('data-pf-chat-voice-conversation') !== null) {
            voice.conversationMode = true;
        }

        function words(name, fallback) {
            return root.getAttribute('data-say-' + name) || fallback;
        }

        function address(conversationId) {
            var base = root.getAttribute('data-page') || asked.replace(/chat\/asked\/?$/, 'chat');

            return base + (conversationId ? (base.indexOf('?') === -1 ? '?' : '&') + 'c=' + conversationId : '');
        }

        /**
         * Show the conversation an answer went into: its page, fetched and swapped in. A page
         * that cannot be fetched or read is opened the ordinary way.
         */
        function open(conversationId) {
            var url = address(conversationId);

            if (typeof window.DOMParser !== 'function') {
                window.location.href = url;

                return;
            }

            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    var fresh = new window.DOMParser().parseFromString(html, 'text/html').querySelector('[data-pf-chat]');

                    if (!fresh) {
                        throw new Error('no conversation in the page');
                    }

                    root.innerHTML = fresh.innerHTML;
                    root.removeAttribute('data-pf-chat-ready');
                    if (window.history && window.history.replaceState && root.getAttribute('data-pf-chat-embedded') === null) {
                        window.history.replaceState(null, '', url);
                    }
                    init(root);
                    answered();
                })
                .catch(function () { window.location.href = url; });
        }

        /** The line in the thinking bubble, or the reason it stopped. */
        function say(text, isError) {
            stop();
            if (isError) {
                assistant('error');
            }
            var line = root.querySelector('[data-pf-chat-waiting]') || document.createElement('p');
            line.textContent = text;
            line.setAttribute('role', isError ? 'alert' : 'status');
            line.className = isError ? 'pf-bad text-error' : 'pf-muted';

            if (!line.parentNode && messages) {
                messages.appendChild(line);
            }

            return line;
        }

        /** Thinking: at once; past a few seconds a changing line; past a minute, a promise. */
        function thinking() {
            var line = say(words('thinking', 'Thinking') + '…', false);
            var lines = [];
            var started = Date.now();
            line.setAttribute('data-pf-chat-waiting', '');
            // Dots that move, drawn by the stylesheet; the word stays for a screen reader, out of sight
            // until a waiting line has something to say.
            line.className = 'pf-chat-thinking pf-chat-thinking-quiet pf-muted';

            try {
                lines = JSON.parse(root.getAttribute('data-waiting-lines') || '[]');
            } catch (e) {
                lines = [];
            }
            // A fresh order each wait, so the same line does not always open.
            lines = lines.slice().sort(function () { return Math.random() - 0.5; });

            clock = window.setInterval(function () {
                var waited = Date.now() - started;

                if (waited >= LONG_MS) {
                    line.textContent = words('long', 'Still working on a long answer — it will appear here.');
                    line.className = 'pf-chat-thinking pf-muted';
                } else if (waited >= QUIET_MS && lines.length) {
                    line.textContent = lines[Math.floor((waited - QUIET_MS) / PHRASE_MS) % lines.length];
                    line.className = 'pf-chat-thinking pf-muted';
                }
            }, 1000);
        }

        function stop() {
            if (clock !== null) {
                window.clearInterval(clock);
                clock = null;
            }
        }

        /**
         * While the answer is written, the send button is Stop — the same place and size, a square
         * for its arrow, its word as its label and tooltip — and posts the cancel; once it is not,
         * the button sends again. As Claude's and ChatGPT's do: nothing to look for under the
         * bubble, and the box stays open to write the next question in.
         */
        function stopButton(askId) {
            var button = sendButton;
            if (!button) {
                return;
            }
            if (askId === null) {
                if (button.getAttribute('data-pf-chat-stop') !== null) {
                    button.removeAttribute('data-pf-chat-stop');
                    button.setAttribute('type', 'submit');
                    button.textContent = sendLook.text;
                    sendLook.label === null ? button.removeAttribute('aria-label') : button.setAttribute('aria-label', sendLook.label);
                    sendLook.title === null ? button.removeAttribute('title') : button.setAttribute('title', sendLook.title);
                    button.disabled = false;
                }

                return;
            }
            stopping = askId;
            if (button.getAttribute('data-pf-chat-stop') === null) {
                sendLook = { text: button.textContent, label: button.getAttribute('aria-label'), title: button.getAttribute('title') };
                button.setAttribute('data-pf-chat-stop', '');
                button.setAttribute('type', 'button');
                button.setAttribute('aria-label', words('stop', 'Stop'));
                button.setAttribute('title', words('stop', 'Stop'));
                button.textContent = '■';
            }
            button.disabled = false;
        }

        /** Stop pressed: the cancel posted, with the form's hidden fields — the session's token, as the question had. */
        function cancel() {
            var body = new FormData();
            Array.prototype.forEach.call(form.querySelectorAll('input[type="hidden"]'), function (field) {
                body.append(field.name, field.value);
            });
            sendButton.disabled = true;
            fetch(asked.replace(/asked\/?$/, 'cancel/') + stopping, {
                method: 'POST',
                body: body,
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            }).catch(function () { sendButton.disabled = false; });
        }

        /** Follow a queued question until it is answered, fails or is stopped. */
        function follow(askId) {
            stopButton(askId);
            fetch(asked + askId, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (body) {
                    var data = body && body.data;

                    if (!data || data.status !== 'waiting') {
                        stopButton(null);
                    }
                    if (!data) {
                        say((body && body.error) || words('failed', 'The AI could not answer.'), true);
                    } else if (data.status === 'answered') {
                        stop();
                        open(data.conversation_id);
                    } else if (data.status === 'cancelled') {
                        var line = say(words('stopped', 'Stopped.'), false);
                        line.removeAttribute('data-pf-chat-waiting');
                        line.removeAttribute('aria-busy');
                        assistant('idle');
                    } else if (data.status === 'failed') {
                        say(data.says || words('failed', 'The AI could not answer.'), true);
                    } else if (data.partial) {
                        // The answer as far as it is written: shown as it arrives, looked at more often.
                        var line = say(data.partial, false);
                        line.setAttribute('data-pf-chat-waiting', askId);
                        line.className = 'pf-chat-answer pf-chat-partial';
                        line.style.whiteSpace = 'pre-wrap';
                        // Read once it is whole, not at every piece.
                        line.setAttribute('aria-busy', 'true');
                        assistant('talking');
                        window.setTimeout(function () { follow(askId); }, PARTIAL_MS);
                    } else {
                        window.setTimeout(function () { follow(askId); }, 2000);
                    }
                })
                .catch(function () { window.setTimeout(function () { follow(askId); }, 5000); });
        }

        /** "today 22:50", or "13 Oct 2026 22:50", in the reader's zone. */
        function when(at) {
            var time = at.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

            return at.toDateString() === new Date(Date.now()).toDateString()
                ? words('today', 'today') + ' ' + time
                : at.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' }) + ' ' + time;
        }

        // A narrow screen: the list of conversations closed, so the open one and its composer
        // come first rather than under the whole list (the page draws it open, for no script).
        var list = root.querySelector('[data-pf-chat-list]');
        if (list && window.matchMedia && window.matchMedia('(max-width: 767.98px)').matches) {
            list.open = false;
        }

        // The chat dock's button sits in the corner the composer reaches on a narrow screen:
        // say it is there, for components.css to leave it room — now, and once the page has
        // loaded, for a dock drawn after this script.
        var docked = function () {
            if (document.querySelector('[data-pf-conversations-dock]')) {
                root.setAttribute('data-pf-chat-docked', '');
            }
        };
        docked();
        if (window.addEventListener) {
            window.addEventListener('load', docked);
        }

        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chat-time]'), function (stamp) {
            var at = new Date(stamp.getAttribute('datetime') || '');

            if (!isNaN(at.getTime())) {
                stamp.textContent = when(at);
            }
        });

        /**
         * Put text on the clipboard, and say so on the button for a moment. With `html` too, both:
         * an editor or a mail pastes the formatted answer, a plain field the text.
         */
        function copy(button, text, html) {
            var clipboard = window.navigator && window.navigator.clipboard;
            var done = function () {
                var was = button.textContent;
                button.textContent = '✓ ' + words('copied', 'Copied');
                window.setTimeout(function () { button.textContent = was; }, 2000);
            };

            if (!clipboard) {
                return;
            }
            if (html && clipboard.write && window.ClipboardItem && window.Blob) {
                clipboard.write([new window.ClipboardItem({
                    'text/html': new window.Blob([html], { type: 'text/html' }),
                    'text/plain': new window.Blob([text], { type: 'text/plain' })
                })]).then(done, function () { clipboard.writeText(text).then(done); });
                return;
            }
            clipboard.writeText(text).then(done);
        }

        /** An answer's HTML without the page's own buttons in it — a table's copy button among them. */
        function drawnHtml(answer) {
            var clone = answer.cloneNode ? answer.cloneNode(true) : null;

            if (!clone || !clone.querySelectorAll) {
                return answer.innerHTML;
            }
            Array.prototype.forEach.call(clone.querySelectorAll('button'), function (one) {
                one.parentNode.removeChild(one);
            });
            // A table bare, without the box that scrolls it on the page: an editor that pastes
            // HTML (a word processor in the browser) may drop a table it finds inside one.
            Array.prototype.forEach.call(clone.querySelectorAll('table'), function (table) {
                var box = table.parentNode;

                if (box && box !== clone && box.tagName === 'DIV' && box.children.length === 1 && box.parentNode && box.parentNode.replaceChild) {
                    box.parentNode.replaceChild(table, box);
                }
            });

            return clone.innerHTML;
        }

        /** The drawn answer a copy button stands under: the nearest `.pf-chat-answer` before it. */
        function answerOf(button) {
            var siblings = button.parentNode ? button.parentNode.children : [];
            var i;
            var inner;

            for (i = Array.prototype.indexOf.call(siblings, button) - 1; i >= 0; i--) {
                inner = siblings[i].querySelectorAll ? siblings[i].querySelectorAll('.pf-chat-answer')[0] : null;
                if (inner) {
                    return inner;
                }
                if ((' ' + (siblings[i].className || '') + ' ').indexOf(' pf-chat-answer ') !== -1) {
                    return siblings[i];
                }
            }

            return null;
        }

        /** A rating's outcome beside its buttons, for a moment, as a copy says ✓. */
        function rated(group, text, failed) {
            var said = group.querySelector('[data-pf-rating-said]');

            if (!said) {
                said = document.createElement('span');
                said.setAttribute('data-pf-rating-said', '');
                said.setAttribute('role', 'status');
                said.className = 'pf-rating-said';
                group.appendChild(said);
            }
            said.textContent = (failed ? '' : '✓ ') + text;
            window.setTimeout(function () { said.textContent = ''; }, 3000);
        }

        /**
         * Send one of an answer's ratings without leaving the page, and redraw both buttons from
         * what the server kept. Anything other than a JSON answer — a refusal page, a lost
         * connection — posts the form as it would have without the script.
         */
        function rate(rating, group) {
            var press = rating.querySelector('button');

            press.disabled = true;
            fetch(rating.action || rating.getAttribute('action'), {
                method: 'POST',
                body: new FormData(rating),
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then(function (response) { return response.json(); })
                .then(function (answer) {
                    press.disabled = false;
                    if (!answer || typeof answer.ok !== 'boolean') {
                        throw new Error('not an answer');
                    }
                    if (!answer.ok) {
                        rated(group, answer.error || '', true);

                        return;
                    }
                    var now = parseInt(answer.rating, 10) || 0;

                    Array.prototype.forEach.call(group.querySelectorAll('form'), function (one) {
                        var value = parseInt(one.getAttribute('data-pf-rating-value'), 10);
                        var pressed = now !== 0 && value === now;
                        var button = one.querySelector('button');
                        var hidden = one.querySelector('input[name="rating"]');
                        var note = one.querySelector('input[name="note"]');

                        if (button) {
                            button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
                        }
                        if (hidden && !isNaN(value)) {
                            hidden.value = pressed ? '0' : String(value);
                        }
                        if (note) {
                            note.hidden = true;
                            note.value = '';
                        }
                    });
                    rated(group, answer.message || '', false);
                })
                .catch(function () {
                    press.disabled = false;
                    rating.submit();
                });
        }

        // 👎 asks what was wrong first: its note shows on the first press, and the next press (or
        // Enter in the note) sends. 👍, and a 👎 already pressed (which takes the rating back), send
        // at once. Without the script the note is there from the start, and every press posts the
        // page; with it, a rating is sent in the background and the buttons change in place.
        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-rating] form'), function (rating) {
            var note = rating.querySelector('input[name="note"]');
            var press = rating.querySelector('button');
            var group = rating.parentNode;

            if (note && press && press.getAttribute('aria-pressed') !== 'true') {
                note.hidden = true;
            }
            rating.addEventListener('submit', function (event) {
                // Asked at the press, not at load: a rating changed in place changes the answer.
                if (note && note.hidden && press && press.getAttribute('aria-pressed') !== 'true') {
                    event.preventDefault();
                    note.hidden = false;
                    note.focus();

                    return;
                }
                if (typeof fetch === 'undefined' || typeof FormData === 'undefined' || !group) {
                    return;
                }
                event.preventDefault();
                rate(rating, group);
            });
        });

        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chat-copy]'), function (button) {
            button.addEventListener('click', function () {
                var answer = answerOf(button);

                copy(button, button.getAttribute('data-pf-chat-copy') || '', answer ? drawnHtml(answer) : '');
            });
        });

        // A question asked aloud is answered aloud, where the person has not turned that off: the
        // newest answer, or its opening and a word about the rest when it is long.
        if (voice && root.getAttribute('data-pf-chat-reply-aloud') !== null) {
            root.removeAttribute('data-pf-chat-reply-aloud');
            var answers = root.querySelectorAll('[data-pf-chat-speak]');
            var newest = answers.length ? answers[answers.length - 1] : null;
            if (newest) {
                voice.speak(newest.getAttribute('data-pf-chat-speak-id') || 'reply', spoken(
                    newest.getAttribute('data-pf-chat-speak') || '',
                    parseInt(newest.getAttribute('data-pf-chat-speak-artifacts') || '0', 10) > 0
                ));
            }
        }

        /**
         * What of an answer is read aloud: all of a short one; of a long one, its opening paragraph —
         * which the assistant, told the question was asked aloud, writes to stand by itself — and
         * where the rest is: the report it made, or the screen.
         */
        function spoken(text, hasReport) {
            var whole = String(text).trim();
            var first = whole.split(/\n\s*\n/)[0].trim();
            if (whole.length <= SPOKEN_WHOLE && !hasReport) {
                return whole;
            }
            return first + ' ' + (hasReport ? words('spoken-report', 'See the report I prepared for you.') : words('spoken-rest', 'The rest is written on the screen.'));
        }

        // Whether a question asked aloud is answered aloud: kept with the person's account.
        var replyToggle = form ? form.querySelector('[data-pf-chat-voice-reply]') : null;
        var replyUrl = root.getAttribute('data-pf-chat-voice-reply-url');
        if (replyToggle && replyUrl) {
            replyToggle.addEventListener('change', function () {
                var body = new FormData();
                Array.prototype.forEach.call(form.querySelectorAll('input[type="hidden"]'), function (field) {
                    body.append(field.name, field.value);
                });
                body.append('on', replyToggle.checked ? '1' : '0');
                fetch(replyUrl, { method: 'POST', body: body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    .catch(function () {});
            });
        }

        // The model that answers, Automatic by default: kept with the person's account, and checked
        // again by the server on every question.
        var modelPick = form ? form.querySelector('[data-pf-chat-model]') : null;
        if (modelPick) {
            modelPick.addEventListener('change', function () {
                var body = new FormData();
                Array.prototype.forEach.call(form.querySelectorAll('input[type="hidden"]'), function (field) {
                    body.append(field.name, field.value);
                });
                body.append('choice', modelPick.value);
                fetch(modelPick.getAttribute('data-pf-chat-model-url'), { method: 'POST', body: body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    .catch(function () {});
            });
        }

        // 🔊 reads one answer aloud; pressing it again, or another answer's button, stops it —
        // voice.toggleSpeech() already treats "speaking this id again" as stop.
        if (voice) {
            Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chat-speak]'), function (button) {
                var id = button.getAttribute('data-pf-chat-speak-id') || '';
                var text = button.getAttribute('data-pf-chat-speak') || '';

                button.addEventListener('click', function () {
                    voice.toggleSpeech(id, text, {
                        onStart: function () { button.setAttribute('aria-pressed', 'true'); },
                        onEnd: function () { button.setAttribute('aria-pressed', 'false'); },
                        onError: function () { button.setAttribute('aria-pressed', 'false'); },
                    });
                    if (!voice.speaking) {
                        button.setAttribute('aria-pressed', 'false');
                    }
                });
            });
        }

        // Over each table in an answer: its cells, tab-separated, which a spreadsheet pastes as cells.
        Array.prototype.forEach.call(root.querySelectorAll('.pf-chat-answer table'), function (table) {
            var button = document.createElement('button');
            var holder = table.parentNode;
            button.setAttribute('type', 'button');
            button.className = 'pf-chat-copy-table';
            button.textContent = '⧉ ' + words('copy-table', 'Copy table');
            button.addEventListener('click', function () {
                copy(button, Array.prototype.map.call(table.querySelectorAll('tr'), function (row) {
                    return Array.prototype.map.call(row.querySelectorAll('th, td'), function (cell) {
                        return String(cell.textContent).replace(/[\t\r\n]+/g, ' ').trim();
                    }).join('\t');
                }).join('\n'));
            });
            holder.parentNode.insertBefore(button, holder);
        });

        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chart]'), chart);

        var waiting = root.querySelector('[data-pf-chat-waiting]');

        if (waiting && waiting.getAttribute('data-pf-chat-waiting')) {
            follow(waiting.getAttribute('data-pf-chat-waiting'));
        }

        if (!form) {
            ready(root);

            return;
        }

        var box = form.querySelector('textarea');
        var commands = [];

        try {
            commands = JSON.parse(root.getAttribute('data-commands') || '[]');
        } catch (e) {
            commands = [];
        }

        /** The box grows with what is written, up to the height the stylesheet allows. */
        function fit() {
            if (box && box.scrollHeight) {
                box.style.height = 'auto';
                box.style.height = box.scrollHeight + 'px';
            }
        }

        /**
         * The `/` commands: typed at the start of the box, a menu of them over the composer,
         * narrowed as the name is typed. ↑ and ↓ choose, Enter or Tab runs, Escape closes. Returns
         * the keydown handler, which says whether it took the key.
         */
        function slashMenu() {
            var menu = document.createElement('ul');
            var id = 'pf-chat-commands-' + (++menus);
            var shown = [];
            var at = 0;
            menu.className = 'pf-chat-commands';
            menu.setAttribute('role', 'listbox');
            menu.setAttribute('id', id);
            menu.hidden = true;
            form.appendChild(menu);
            box.setAttribute('aria-controls', id);
            box.setAttribute('aria-autocomplete', 'list');
            box.setAttribute('aria-expanded', 'false');

            function close() {
                shown = [];
                menu.hidden = true;
                box.setAttribute('aria-expanded', 'false');
                box.removeAttribute('aria-activedescendant');
            }

            function show() {
                var typed = /^\/([\w-]*)$/.exec(box.value || '');
                shown = typed ? commands.filter(function (one) {
                    return String(one.name).toLowerCase().indexOf(typed[1].toLowerCase()) === 0;
                }) : [];
                if (!shown.length) {
                    close();

                    return;
                }
                at = Math.min(at, shown.length - 1);
                menu.textContent = '';
                shown.forEach(function (one, i) {
                    var item = document.createElement('li');
                    var name = document.createElement('b');
                    var says = document.createElement('span');
                    item.setAttribute('role', 'option');
                    item.setAttribute('id', id + '-' + i);
                    item.setAttribute('aria-selected', i === at ? 'true' : 'false');
                    name.textContent = '/' + one.name;
                    says.textContent = one.says || '';
                    item.appendChild(name);
                    item.appendChild(says);
                    // On mousedown, not click: the box keeps its focus.
                    item.addEventListener('mousedown', function (event) {
                        event.preventDefault();
                        run(one);
                    });
                    menu.appendChild(item);
                });
                menu.hidden = false;
                box.setAttribute('aria-expanded', 'true');
                box.setAttribute('aria-activedescendant', id + '-' + at);
            }

            function run(one) {
                close();
                box.value = one.text || '';
                fit();
                if (one.url) {
                    window.location.href = one.url;
                } else if (one.action === 'attach' && picker) {
                    picker.click();
                } else if (one.action === 'memory') {
                    var panel = root.querySelector('[data-pf-chat-memory]');
                    if (panel) {
                        panel.open = true;
                    }
                }
                box.focus();
            }

            box.addEventListener('input', function () {
                at = 0;
                show();
            });

            return function (event) {
                if (!shown.length) {
                    return false;
                }
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    at = (at + (event.key === 'ArrowDown' ? 1 : shown.length - 1)) % shown.length;
                    show();
                } else if (event.key === 'Enter' || event.key === 'Tab') {
                    run(shown[at]);
                } else if (event.key === 'Escape') {
                    close();
                } else {
                    return false;
                }
                event.preventDefault();

                return true;
            };
        }

        // An example question fills the box, ready to send or to change first.
        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chat-suggestion]'), function (example) {
            example.addEventListener('click', function () {
                if (box) {
                    box.value = example.getAttribute('data-pf-chat-suggestion') || '';
                    box.focus();
                }
            });
        });
        var picker = form.querySelector('[data-pf-chat-files]');
        var slash = box && commands.length ? slashMenu() : null;
        var attach = form.querySelector('[data-pf-chat-attach]');
        var chips = form.querySelector('[data-pf-chat-chips]');

        /** The files held, as chips with ✕. */
        function draw() {
            if (!chips) {
                return;
            }
            chips.textContent = '';
            held.forEach(function (file, at) {
                var chip = document.createElement('span');
                var remove = document.createElement('button');
                chip.className = 'pf-chat-chip';
                chip.textContent = file.name + ' ';
                remove.setAttribute('type', 'button');
                remove.setAttribute('aria-label', words('remove', 'Remove') + ' ' + file.name);
                remove.textContent = '✕';
                remove.addEventListener('click', function () {
                    held.splice(at, 1);
                    draw();
                });
                chip.appendChild(remove);
                chips.appendChild(chip);
            });
        }

        /** The same file under another name: two pasted pictures are both "image.png". */
        function rename(file, name) {
            return typeof File === 'function' ? new File([file], name, { type: file.type }) : { name: name, size: file.size, type: file.type, file: file };
        }

        /** Hold a file, if the server can read it and it fits. */
        function take(file) {
            var name = String(file.name || '');
            var lower = name.toLowerCase();

            if (!TYPES.some(function (type) { return lower.slice(-type.length) === type; })) {
                say(words('unsupported', 'Attach a picture, or a Word (.docx), OpenDocument (.odt), text, Markdown or saved email (.eml) file.'), true);

                return;
            }
            if (held.length >= FILES) {
                say(words('too-many', 'Up to 10 files with one question.'), true);

                return;
            }
            if (held.reduce(function (sum, one) { return sum + (one.size || 0); }, 0) + (file.size || 0) > BYTES) {
                say(words('too-large', 'That is too large — up to 5 MB, all the files together.'), true);

                return;
            }

            var taken = held.filter(function (one) { return one.name === name; }).length;
            held.push(taken === 0 ? file : rename(file, name.replace(/(\.[^.]+)?$/, function (ext) { return '-' + (taken + 1) + ext; })));
            draw();
        }

        if (attach && picker) {
            attach.addEventListener('click', function () { picker.click(); });
        }
        if (picker) {
            picker.addEventListener('change', function () {
                Array.prototype.forEach.call(picker.files || [], take);
                picker.value = '';
            });
        }

        form.addEventListener('dragover', function (event) { event.preventDefault(); });
        form.addEventListener('drop', function (event) {
            event.preventDefault();
            Array.prototype.forEach.call((event.dataTransfer && event.dataTransfer.files) || [], take);
        });

        // Mic: dictates into the box. Absent without voice support — the markup is there
        // either way (data-pf-chat-voice), it simply does nothing without pf-voice.js.
        var mic = form.querySelector('[data-pf-chat-mic]');
        if (mic && voice) {
            var setMicState = function (on) {
                mic.setAttribute('aria-pressed', on ? 'true' : 'false');
            };

            mic.addEventListener('click', function () {
                if (voice.dictating) {
                    voice.stopDictation();
                    setMicState(false);

                    return;
                }
                setMicState(voice.startDictation({
                    onTranscript: function (result) {
                        if (box) {
                            box.value = result.text;
                        }
                    },
                    // A silence after something was said sends it, as Enter does; the mic pressed
                    // again before then stops without sending.
                    onSilence: function () {
                        setMicState(false);
                        if (box && box.value.trim() !== '') {
                            // Asked aloud: the assistant opens its answer with what can be said,
                            // and the answer is read aloud unless the person turned that off.
                            var aloud = document.createElement('input');
                            aloud.setAttribute('type', 'hidden');
                            aloud.setAttribute('name', 'voice');
                            aloud.setAttribute('value', '1');
                            form.appendChild(aloud);
                            var toggle = form.querySelector('[data-pf-chat-voice-reply]');
                            if (!toggle || toggle.checked) {
                                root.setAttribute('data-pf-chat-reply-aloud', '');
                            }
                            form.requestSubmit ? form.requestSubmit() : form.submit();
                            if (aloud.parentNode) {
                                aloud.parentNode.removeChild(aloud);
                            }
                        }
                    },
                    onEnd: function () { setMicState(false); },
                    onError: function () {
                        setMicState(false);
                        if (voice.dictationError) {
                            say(voice.dictationError, true);
                        }
                    },
                }));
            });
        }

        if (box) {
            box.addEventListener('paste', function (event) {
                var pictures = Array.prototype.filter.call((event.clipboardData && event.clipboardData.files) || [], function (one) {
                    return String(one.type || '').indexOf('image/') === 0;
                });

                if (!pictures.length) {
                    return;
                }
                event.preventDefault();
                pictures.forEach(function (one) {
                    take(/\.(jpe?g|png|gif|webp)$/i.test(one.name || '') ? one : rename(one, 'pasted.' + ((one.type || '').split('/')[1] || 'png')));
                });
            });

            box.addEventListener('input', fit);
            box.addEventListener('keydown', function (event) {
                if (slash && slash(event)) {
                    return;
                }
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                    event.preventDefault();
                    form.requestSubmit ? form.requestSubmit() : form.submit();
                }
            });
        }

        // Listening while the reader writes; back to idle when they stop for a moment.
        var quiet = null;
        if (box) {
            box.addEventListener('input', function () {
                assistant('listening');
                if (quiet !== null) {
                    window.clearTimeout(quiet);
                }
                quiet = window.setTimeout(function () { quiet = null; assistant('idle'); }, 2500);
            });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            // An answer is being written: Enter does not send another until it is done or stopped.
            if (sendButton && sendButton.getAttribute('data-pf-chat-stop') !== null) {
                return;
            }
            if (quiet !== null) {
                window.clearTimeout(quiet);
                quiet = null;
            }

            var button = sendButton;
            var question = box ? box.value : '';
            var sent = held.slice();

            if (question.trim() === '' && sent.length === 0) {
                return;
            }
            if (button) {
                button.disabled = true;
            }

            var body = new FormData(form);
            if (typeof body.delete === 'function') {
                body.delete('files[]');
            }
            sent.forEach(function (one) {
                body.append('files[]', one.file || one, one.name);
            });

            // The question shows at once, as the page draws one: "You", now, and the bubble.
            var mine = document.createElement('article');
            var head = document.createElement('header');
            var name = document.createElement('strong');
            var stamp = document.createElement('time');
            var bubble = document.createElement('div');
            mine.className = 'pf-chat-message pf-chat-question';
            mine.setAttribute('data-pf-chat-role', 'user');
            mine.style.display = 'flex';
            mine.style.flexDirection = 'column';
            mine.style.alignItems = 'flex-end';
            mine.style.marginBottom = '16px';
            name.textContent = words('you', 'You');
            stamp.setAttribute('datetime', new Date(Date.now()).toISOString());
            stamp.textContent = ' · ' + when(new Date(Date.now()));
            head.appendChild(name);
            head.appendChild(stamp);
            bubble.className = root.getAttribute('data-question-class') || '';
            // A theme whose classes may not exist (Bootstrap 3 under Bootstrap 5 names) gives a fallback.
            (root.getAttribute('data-question-style') || '').split(';').forEach(function (rule) {
                var at = rule.indexOf(':');

                if (at > 0 && typeof bubble.style.setProperty === 'function') {
                    bubble.style.setProperty(rule.slice(0, at).trim(), rule.slice(at + 1).trim());
                }
            });
            bubble.style.whiteSpace = 'pre-wrap';
            bubble.style.padding = '10px 14px';
            bubble.style.maxWidth = '80%';
            bubble.textContent = question + (sent.length ? '\n📎 ' + sent.map(function (one) { return one.name; }).join(', ') : '');
            mine.appendChild(head);
            mine.appendChild(bubble);
            if (messages) {
                messages.appendChild(mine);
            }
            thinking();

            // The examples were for an empty conversation: gone the moment it is not. Their own
            // display, not `hidden`: the theme lays their row out with an inline `display:flex`,
            // which `[hidden]` loses to.
            var examples = Array.prototype.map.call(root.querySelectorAll('[data-pf-chat-suggestion]'), function (one) { return one.parentNode; });
            examples.forEach(function (holder) { holder.style.display = 'none'; });
            // No longer empty: the greeting goes, and the composer moves under the conversation.
            var hero = root.querySelector('[data-pf-chat-hero]');
            var wasEmpty = /(^| )pf-chat-empty( |$)/.test(root.className || '');
            if (hero && hero.parentNode) {
                hero.parentNode.removeChild(hero);
            }
            root.className = String(root.className || '').replace(/(^| )pf-chat-empty(?= |$)/, '');

            if (box) {
                box.value = '';
            }
            held = [];
            draw();

            /** Back in the box, so a retry is one press. */
            function giveBack(reason) {
                if (mine.parentNode) {
                    mine.parentNode.removeChild(mine);
                }
                if (box) {
                    box.value = question;
                }
                held = sent;
                draw();
                if (button) {
                    button.disabled = false;
                }
                examples.forEach(function (holder) { holder.style.display = ''; });
                if (wasEmpty) {
                    root.className += ' pf-chat-empty';
                }
                say(reason, true);
            }

            assistant('thinking');
            fetch(form.action, {
                method: 'POST',
                body: body,
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json(); })
                .then(function (answer) {
                    if (answer && answer.data && answer.data.ask_id) {
                        if (button) {
                            button.disabled = false;
                        }
                        follow(answer.data.ask_id);
                    } else if (answer && answer.data && answer.data.conversation_id) {
                        stop();
                        open(answer.data.conversation_id);
                    } else {
                        giveBack((answer && answer.error) || words('failed', 'The AI could not answer.'));
                    }
                })
                .catch(function () {
                    // Sent the ordinary way instead: the page then follows the question itself.
                    stop();
                    form.submit();
                });
        });

        ready(root);
    }

    // Last, once everything above is defined: a `var` is hoisted without its value.
    var page = document.querySelector('[data-pf-chat]');

    window.PfChat = window.PfChat || {};
    window.PfChat.init = init;
    /** Draw the charts under `root` not drawn yet — for a page that places answers itself (the conversations). */
    window.PfChat.drawCharts = function (root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-pf-chart]'), function (holder) {
            if (holder.getAttribute('data-pf-chart-drawn') === null) {
                holder.setAttribute('data-pf-chart-drawn', '');
                chart(holder);
            }
        });
    };

    if (page) {
        init(page);
    }
}());

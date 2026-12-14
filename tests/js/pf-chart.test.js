/**
 * Charts in `pf-utils.js`, drawn over the markup `Html\Chart` renders.
 *
 * What has to hold: a chart is drawn from the JSON in its figure, with no inline script; its
 * colours are the theme's tokens — daisyUI's, Bootstrap's or the plain theme's names — read when
 * it is drawn, so a theme change draws it again in the new ones; numbers are formatted in the
 * page's language; and without Chart.js nothing is drawn and the table of the numbers stays, until
 * Chart.js arrives with the page's load event.
 *
 * Run:
 *   node --test tests/js/pf-chart.test.js
 */
'use strict';

const { test } = require('node:test');
const assert   = require('node:assert/strict');
const path     = require('node:path');

const { createDom, loadScript, Event } = require('../../resources/js/pramnos-testing');

const SOURCE = path.join(__dirname, '..', '..', 'scaffolding', 'assets', 'js', 'pf-utils.js');

/** A stand-in for Chart.js: records what it was asked to draw, and whether it was destroyed. */
function fakeChartJs() {
    const drawn = [];
    class Chart {
        /** Record one chart. */
        constructor(canvas, config) {
            this.canvas = canvas;
            this.config = config;
            this.destroyed = false;
            drawn.push(this);
        }

        /** Mark it gone, as Chart.js does before a redraw. */
        destroy() {
            this.destroyed = true;
        }
    }

    return { Chart, drawn };
}

/**
 * A page with one chart figure, as Chart::render() draws it, and its theme's tokens.
 *
 * @param {object} config  What the figure's JSON holds
 * @param {object} tokens  Custom properties getComputedStyle answers with
 * @param {object} opts    `chart` false for a page without Chart.js; `lang` for <html lang>
 */
function page(config, tokens, { chart = true, lang = 'en', timers = null } = {}) {
    const { window, document } = createDom();
    document.documentElement.setAttribute('lang', lang);
    const el = (tag, attrs = {}, parent = null) => {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([k, v]) => node.setAttribute(k, v));
        (parent || document.body).appendChild(node);
        return node;
    };
    const figure = el('figure', { class: 'pf-chart-figure', 'data-pf-chart-figure': '' });
    const box    = el('div', { class: 'pf-chart-canvas' }, figure);
    box.hidden   = true;
    el('canvas', {}, box);
    const json   = el('script', { type: 'application/json', 'data-pf-chart-config': '' }, figure);
    json.textContent = JSON.stringify(Object.assign({ format: { decimals: 2 }, stacked: false, height: 240, options: {} }, config));
    const table  = el('table', { class: 'pf-chart-data' }, figure);

    const theme = { values: tokens };
    window.getComputedStyle = () => ({
        color: 'rgb(1, 2, 3)',
        getPropertyValue: (name) => theme.values[name] || '',
    });
    const observers = [];
    window.MutationObserver = class {
        /** Keep the callback, so the test can play a theme change. */
        constructor(callback) { observers.push(callback); }
        /** Nothing to watch in a fake DOM. */
        observe() {}
    };
    const scheme = [];
    window.matchMedia = () => ({ addEventListener: (type, fn) => scheme.push(fn) });

    const charts = fakeChartJs();
    if (chart) { window.Chart = charts.Chart; }
    if (timers) {
        window.setInterval = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
        window.clearInterval = (id) => { timers[id - 1] = null; };
    }
    loadScript(SOURCE, window);

    return { window, figure, box, table, theme, observers, scheme, charts };
}

const BARS = {
    type: 'bar',
    labels: ['Jan', 'Feb'],
    datasets: [{ label: 'Revenue', data: [1200, 1850.5] }, { label: 'Target', data: [1500, 1500], color: 'warning', type: 'line' }],
};

/**
 * A figure is drawn from its JSON in the theme's colours: the first series in the primary, a
 * series that names a theme colour in that one; the canvas shown at its height, the table kept
 * for screen readers only.
 */
test('a chart is drawn from its JSON in the theme colours', () => {
    // Arrange & Act
    const { box, table, charts } = page(BARS, { '--color-primary': 'oklch(50% .2 260)', '--color-warning': 'orange', '--color-base-content': 'black' });

    // Assert
    assert.equal(charts.drawn.length, 1);
    const { config } = charts.drawn[0];
    assert.equal(config.type, 'bar');
    assert.deepEqual(config.data.labels, ['Jan', 'Feb']);
    assert.equal(config.data.datasets[0].borderColor, 'oklch(50% .2 260)', 'the theme token, as the theme wrote it');
    assert.equal(config.data.datasets[1].borderColor, 'orange', 'a named theme colour');
    assert.equal(config.data.datasets[1].type, 'line', 'a line mixed into the bars');
    assert.equal(config.options.scales.x.ticks.color, 'black', 'axes in the theme\'s text colour');
    assert.equal(box.hidden, false);
    assert.equal(box.style.height, '240px');
    assert.ok(table.classList.contains('pf-visually-hidden'), 'the table stays for screen readers');
});

/** On a Bootstrap page the same names resolve to Bootstrap's variables. */
test('a bootstrap page lends its own variables', () => {
    // Arrange & Act
    const { charts } = page(BARS, { '--bs-primary': '#0d6efd', '--bs-warning': '#ffc107', '--bs-body-color': '#212529' });

    // Assert
    const { datasets } = charts.drawn[0].config.data;
    assert.equal(datasets[0].borderColor, '#0d6efd');
    assert.equal(datasets[1].borderColor, '#ffc107');
});

/** A pie gives each slice the next theme colour, and has no axes. */
test('a pie colours each slice', () => {
    // Arrange & Act
    const { charts } = page({ type: 'pie', labels: ['A', 'B', 'C'], datasets: [{ label: 'Share', data: [1, 2, 3] }] }, { '--color-primary': 'p', '--color-secondary': 's', '--color-accent': 'a' });

    // Assert
    const { config } = charts.drawn[0];
    assert.deepEqual(config.data.datasets[0].backgroundColor, ['p', 's', 'a']);
    assert.equal(config.options.scales, undefined);
    assert.equal(config.options.plugins.legend.display, true);
});

/** The tooltip and the axis read numbers as the page's language writes them, in its currency. */
test('numbers are formatted in the page language', () => {
    // Arrange
    const cfg = Object.assign({}, BARS, { format: { style: 'currency', currency: 'EUR', decimals: 2 } });
    const { charts } = page(cfg, {}, { lang: 'el' });
    const { options } = charts.drawn[0].config;
    const expected = new Intl.NumberFormat('el', { style: 'currency', currency: 'EUR', maximumFractionDigits: 2 });

    // Act
    const tip  = options.plugins.tooltip.callbacks.label({ raw: 1850.5, parsed: { y: 1850.5 }, dataset: { label: 'Revenue' } });
    const tick = options.scales.y.ticks.callback(1500);

    // Assert
    assert.equal(tip, 'Revenue: ' + expected.format(1850.5));
    assert.equal(tick, expected.format(1500));
});

/**
 * A theme change draws the chart again in the new colours: the observer on data-theme, and the
 * OS colour scheme, each destroy the old chart first.
 */
test('a theme change draws it again in the new colours', () => {
    // Arrange
    const { charts, theme, observers, scheme } = page(BARS, { '--color-primary': 'blue' });

    // Act — the theme flips, then the OS scheme does
    theme.values = { '--color-primary': 'skyblue' };
    observers.forEach((fn) => fn([]));
    scheme.forEach((fn) => fn({ matches: true }));

    // Assert
    assert.equal(charts.drawn.length, 3);
    assert.equal(charts.drawn[0].destroyed, true, 'the old one is gone');
    assert.equal(charts.drawn[1].destroyed, true);
    assert.equal(charts.drawn[2].config.data.datasets[0].borderColor, 'skyblue');
});

/**
 * Without Chart.js nothing is drawn and the table is the chart; Chart.js loading after this
 * script is drawn with the page's load event.
 */
test('without Chart.js the table stays, until the library arrives', () => {
    // Arrange
    const { window, box, table, charts } = page(BARS, {}, { chart: false });

    // Assert — nothing drawn, the numbers visible
    assert.equal(box.hidden, true);
    assert.equal(table.classList.contains('pf-visually-hidden'), false);

    // Act — the library arrives after this script
    window.Chart = charts.Chart;
    window.dispatchEvent(new Event('load'));

    // Assert
    assert.equal(charts.drawn.length, 1);
    assert.equal(box.hidden, false);
});

/** Options passed through `chart` are merged over the drawn ones, nested keys included. */
test('the page\'s own Chart.js options win', () => {
    // Arrange & Act
    const { charts } = page(Object.assign({}, BARS, { options: { plugins: { legend: { position: 'bottom' } }, indexAxis: 'y' } }), {});

    // Assert
    const { options } = charts.drawn[0].config;
    assert.equal(options.indexAxis, 'y');
    assert.equal(options.plugins.legend.position, 'bottom');
    assert.equal(options.plugins.legend.display, true, 'the drawn keys beside it are kept');
});

/**
 * `merge()` walks the figure's own options into the drawn config key by key — a chart config
 * is server-rendered JSON today, but `merge()` is a general-purpose deep merge a scaffolded
 * app can call with anything. A `__proto__` key must never be assigned, which would reassign
 * the target's prototype rather than set an own property (CodeQL
 * js/prototype-pollution-utility).
 */
test('a __proto__ key in the figure\'s own options pollutes nothing', () => {
    // Arrange & Act — a computed key, not the `__proto__:` literal, so this really is an own
    // property named "__proto__" once stringified into the figure's JSON, same as a real
    // JSON.parse() would hand merge() — the literal form sets this object's own prototype
    // immediately, before it ever reaches JSON.stringify, and would prove nothing.
    const { charts, window } = page(Object.assign({}, BARS, { options: { ['__proto__']: { polluted: true } } }), {});

    // Assert — pf-utils.js runs inside this jsdom window, a separate vm context with its own
    // Object.prototype; a `{}` literal here is not a `{}` literal there, so pollution has to
    // be checked on *that* Object.prototype, read out through the same context (window.Object
    // is not itself reachable from outside a vm context — only what code run inside it hands
    // back is).
    loadScript('window.__objectProto = Object.prototype;', window, { source: true });
    assert.equal(window.__objectProto.polluted, undefined, "the window's Object.prototype was not polluted");
    assert.equal(charts.drawn[0].config.options.polluted, undefined, 'the drawn options carry no polluted key either');
});

/**
 * Notes (`cfg.annotations`) are a faint dashed line plus a small, always-visible marker — never
 * permanent text on the canvas, which is what let two close-together notes overlap. The full
 * label is a DOM card over the canvas, tied to its marker by `aria-describedby` and a native
 * `title` — the screen-reader and no-CSS fallback — revealed only on hover/focus by the themes'
 * CSS (`.pf-chart-note-marker:hover + .pf-chart-note-label`), not by this script.
 */
test('an annotation is a line and a marker, with its label tied on by aria-describedby and title', () => {
    // Arrange — a bar chart with one annotation; Chart.js itself is faked (see fakeChartJs()),
    // so the plugin it was handed is called by hand, the way Chart.js calls it after a render.
    const cfg = Object.assign({}, BARS, { annotations: [{ at: 'Jan', text: 'Deploy v2' }] });
    const { charts, box } = page(cfg, { '--color-base-content': 'black' });
    const marks = charts.drawn[0].config.plugins[0];
    assert.equal(marks.id, 'pfNotes');
    const strokes = [];
    const ctx = {
        save() {}, restore() {}, beginPath() {}, moveTo() {}, lineTo() {},
        stroke() { strokes.push(this.strokeStyle); },
        setLineDash() {},
    };

    // Act — Chart.js would call this once per render, with the scale it just laid out.
    marks.afterDatasetsDraw({
        ctx,
        chartArea: { top: 0, bottom: 200 },
        scales: { x: { getPixelForValue: () => 42 } },
    });

    // Assert — the line is drawn (faint, not the full text colour), and the overlay carries a
    // marker/label pair: the title is the no-hover/no-screen-reader fallback, aria-describedby
    // is what makes a screen reader read the label when the marker gets focus.
    assert.equal(strokes.length, 1, 'the dashed line is still drawn, once per note');
    const overlay = box.querySelector('.pf-chart-notes-overlay').innerHTML;
    assert.match(overlay, /class="pf-chart-note-marker"[^>]*title="Deploy v2"/, 'the native title is the fallback');
    const labelId = /aria-describedby="([^"]+)"/.exec(overlay)[1];
    assert.match(overlay, new RegExp('id="' + labelId + '"[^>]*role="tooltip">Deploy v2<'), 'the marker points at its own label');
});

/**
 * A figure inserted after the page loaded — a dashboard card fetched after a change — is drawn
 * as it arrives, and `pfCharts.draw(root)` draws one a page inserted itself; a figure already
 * drawn is not drawn twice.
 */
test('a figure inserted later is drawn as it arrives', () => {
    // Arrange — the page, then a second figure brought in by a fetch
    const { window, figure, observers, charts } = page(BARS, {});
    const doc = window.document;
    const later = doc.createElement('figure');
    later.setAttribute('data-pf-chart-figure', '');
    const box = doc.createElement('div');
    box.setAttribute('class', 'pf-chart-canvas');
    box.appendChild(doc.createElement('canvas'));
    later.appendChild(box);
    const json = doc.createElement('script');
    json.setAttribute('data-pf-chart-config', '');
    json.textContent = JSON.stringify(Object.assign({ format: { decimals: 2 }, stacked: false, height: 200, options: {} }, BARS));
    later.appendChild(json);
    doc.body.appendChild(later);

    // Act — the observer of the page's body sees it added (the last one registered; the other
    // watches the theme, and redraws everything by design)
    observers[observers.length - 1]([{ addedNodes: [later] }]);
    const afterObserver = charts.drawn.length;
    window.pfCharts.draw(doc.body);

    // Assert
    assert.equal(afterObserver, 2, 'drawn as it arrived');
    assert.equal(charts.drawn.length, 2, 'not drawn again');
    assert.equal(charts.drawn[1].canvas.parentNode, box);
    assert.equal(figure._pfChart, charts.drawn[0]);
});

/**
 * Chart.js arriving after `pf-utils.js` is picked up by a short poll, without waiting for the
 * page's `load` event, and the poll stops once it has drawn.
 *
 * `load` waits for every image and script on the page; the poll is what draws a chart the moment
 * Chart.js is there. A poll that kept running after the draw would wake the page for nothing.
 */
test('a chart is drawn as soon as Chart.js arrives, before the load event', () => {
    // Arrange — a figure on a page whose Chart.js has not arrived yet
    const timers = [];
    const { window, charts } = page(BARS, {}, { chart: false, timers });
    const poll = timers[0];

    // Act — one tick before Chart.js, then Chart.js arrives and the next tick runs
    poll.fn();
    const beforeChartJs = charts.drawn.length;
    window.Chart = charts.Chart;
    poll.fn();

    // Assert
    assert.equal(poll.ms, 20);
    assert.equal(beforeChartJs, 0, 'nothing to draw with yet');
    assert.equal(charts.drawn.length, 1, 'drawn on the tick after Chart.js arrived');
    assert.equal(timers[0], null, 'and the poll stopped');
});

/**
 * Nothing to wait for starts no timer: Chart.js already loaded, or a page with no figure at all.
 *
 * `pf-utils.js` runs on every page, and most have no chart; a poll there would wake the tab every
 * 20 ms for three seconds on each page view, and other components' tests that count timers would
 * see one they never started.
 */
test('no poll starts when Chart.js is already there or the page has no chart', () => {
    // Arrange
    const withChartJs = [];
    const noFigure = [];
    const { window: other } = createDom();
    other.setInterval = (fn, ms) => { noFigure.push({ fn, ms }); return noFigure.length; };

    // Act
    page(BARS, {}, { timers: withChartJs });
    loadScript(SOURCE, other);

    // Assert
    assert.equal(withChartJs.length, 0, 'Chart.js loaded: drawn at once, nothing to poll for');
    assert.equal(noFigure.length, 0, 'no figure: nothing to draw');
});

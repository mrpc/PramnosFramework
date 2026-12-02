/**
 * `pf-conversations.js`: the conversations' dock drawn into `[data-pf-conversations-dock]`, which
 * carries what `Client::props()` gives it as `data-props`. Built by `npm run build:conversations`
 * into `scaffolding/assets/js/`, so an application serves it without a build of its own.
 */
import { mount } from 'svelte';
import DockApp from './DockApp.svelte';
import CanvasEditor from './CanvasEditor.svelte';
import { createApi } from './api.js';
import { setStrings } from './t.js';
import { configure } from './extras.js';
import { dockPrefs, keepDockPrefs } from './logic.js';

/** Draw the dock into an element, once, from what its `data-props` carries. */
function dock(element) {
    if (element.dataset.pfConversationsReady) {
        return;
    }
    element.dataset.pfConversationsReady = '1';
    let props = {};
    try {
        props = JSON.parse(element.dataset.props || '{}');
    } catch {
        return;
    }
    setStrings(props.strings);
    configure(props);
    element.textContent = '';
    mount(DockApp, { target: element, props: { api: createApi(props.base), props } });
}

function all() {
    document.querySelectorAll('[data-pf-conversations-dock]').forEach(dock);
}

/**
 * A canvas drawn into an element: `{base, canvasId, conversationId, me, strings}` — for an
 * application's own chat page, beside the dock. The page loads `pf-rich-editor.js` for editing.
 */
function canvas(element, props) {
    setStrings(props.strings);
    element.textContent = '';

    return mount(CanvasEditor, { target: element, props: { api: createApi(props.base), canvasId: props.canvasId, conversationId: props.conversationId, me: props.me, onclose: props.onclose || null, ondelete: props.ondelete || null } });
}

/**
 * `window.PfConversationsDock.prefs()`/`.set()`, without the dock itself — for a page the dock is
 * deliberately not drawn on (its own `pf-conv-page`, excluded in `Dock::render()`), that still
 * wants to reach a reader's three choices from a settings screen of its own (FW-607). `props` is
 * the same shape `Client::props()` gives: `{me: {id}, base, dockPrefs}`. Where the dock did mount
 * first, its own live copy is left in place rather than replaced by a second, disconnected one.
 */
function initDock(props) {
    if (window.PfConversationsDock) {
        return window.PfConversationsDock;
    }
    const me = props.me.id;
    let prefs = props.dockPrefs || dockPrefs(me);
    const api = createApi(props.base);
    window.PfConversationsDock = {
        prefs: () => ({ ...prefs }),
        set: (patch) => {
            prefs = { ...prefs, ...patch };
            keepDockPrefs(me, prefs);
            api.post('dockprefs', patch).catch(() => {});
        },
    };

    return window.PfConversationsDock;
}

window.PfConversations = { dock, canvas, initDock };
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', all);
} else {
    all();
}

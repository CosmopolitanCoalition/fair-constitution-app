/**
 * The buttons of a remote that was made for Windows (an air mouse with Settings, Search, Desktop, Tasks ...).
 * Such a remote sends the shortcuts of Windows. The screen of a box has no Windows, so each shortcut gets the
 * part of Statecraft that does the same job. Used on the screen of a box only: on a computer these keys
 * belong to its own system. The volume keys are not here: the box itself hears them (scripts/ops/box_control.py).
 */
const WITH_META = {
    d: 'home', s: 'search', q: 'search', i: 'settings', a: 'assistant', c: 'assistant', b: 'notices', n: 'notices',
    e: 'files', Tab: 'tasks', ArrowUp: 'large', ArrowDown: 'small', ArrowLeft: 'small', ArrowRight: 'small',
};
const ALONE = { BrowserHome: 'home', LaunchWebBrowser: 'home', BrowserSearch: 'search', LaunchMyComputer: 'files' };

/** What one key press of such a remote means, or null. */
export function remoteButton(e) {
    if (!e || e.defaultPrevented) return null;
    const key = String(e.key || '').length === 1 ? e.key.toLowerCase() : e.key;
    if (e.metaKey && !e.ctrlKey && !e.altKey) return WITH_META[key] ?? null;
    if (e.altKey && !e.ctrlKey && !e.metaKey) return { F4: 'close', ArrowLeft: 'back', ArrowUp: 'top', Tab: 'tasks' }[key] ?? null;
    if (e.ctrlKey && e.shiftKey && !e.altKey && !e.metaKey && key === 'Escape') return 'health';
    return e.ctrlKey || e.altKey || e.metaKey ? null : ALONE[key] ?? null;
}

/**
 * The Windows key alone (the "Main M" button) counts when it comes up and no other key came with it.
 * Give it every keydown and keyup. It returns 'menu' or null.
 */
export function metaAlone() {
    let alone = false;
    return e => {
        if (e.type === 'keydown') { alone = e.key === 'Meta' && !e.ctrlKey && !e.altKey && !e.shiftKey; return null; }
        const hit = alone && e.key === 'Meta';
        if (e.key === 'Meta') alone = false;
        return hit ? 'menu' : null;
    };
}

/** The pages that a button opens. */
export const BUTTON_PAGES = { home: '/workspace', settings: '/settings', tasks: '/workspace/tasks', files: '/workspace/media', health: '/node/health' };

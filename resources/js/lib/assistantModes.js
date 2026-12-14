/* Lane assistant-modes (W-0733): what a display does with its mode.
   The node says which mode the display is in, with a change id. The display applies each change once:
   it opens the page of the mode's layout. Dictated words are typed into the field that has the focus. */

const SEEN = 'amd_change';

/* True when this change should be applied now. The first answer after a page load is only remembered:
   a display never jumps to another page just because it loaded. */
export function takeChange(mode, store = sessionStorage) {
    if (!mode || !mode.change_id) return false;
    const last = store.getItem(SEEN);
    store.setItem(SEEN, mode.change_id);
    return last !== null && last !== mode.change_id;
}

/* The page a change opens, or null when the mode keeps the page in front. */
export function pageFor(mode, here) {
    const open = mode?.layout?.open;
    if (!open || typeof open !== 'string' || !open.startsWith('/') || open.startsWith('//')) return null;
    return open.split('?')[0] === String(here || '').split('?')[0] ? null : open;
}

const TYPABLE = /^(text|search|email|url|tel|)$/i;

/* Types the words into the focused field. Returns false when no field has the focus. */
export function typeIntoFocus(text, doc = document) {
    const el = doc.activeElement;
    if (!el || !text) return false;
    const gap = before => (before && !/\s$/.test(before) && !/^[\s.,?!]/.test(text) ? ' ' : '');
    if (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && TYPABLE.test(el.type || ''))) {
        const start = el.selectionStart ?? el.value.length, end = el.selectionEnd ?? start;
        el.setRangeText(gap(el.value.slice(0, start)) + text, start, end, 'end');
        el.dispatchEvent(new Event('input', { bubbles: true }));
        return true;
    }
    if (el.isContentEditable) {
        doc.execCommand('insertText', false, gap(el.textContent) + text);
        return true;
    }
    return false;
}

/* Alt and a digit picks the mode in that place of the list. Alt and 0 goes back to the default. */
export function modeForKey(e, mode) {
    if (!e.altKey || e.ctrlKey || e.metaKey || !/^[0-9]$/.test(e.key) || !mode) return null;
    if (e.key === '0') return mode.default || null;
    return mode.modes?.[Number(e.key) - 1]?.key ?? null;
}

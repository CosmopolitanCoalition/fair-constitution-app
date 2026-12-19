/* The focus trap of a layer (lane F29-W3).
 *
 * A layer over the page (a picture viewer, a full-screen alert, a ringing timer) keeps the focus
 * inside it while it is open: Tab after the last control goes to the first, Shift+Tab before the
 * first goes to the last. Escape (and the Back key of a TV remote, which lib/tvInput.js turns into
 * Escape) is the page's own handler. The arrows of a TV remote stay in the layer by themselves:
 * tvInput reads [aria-modal="true"] and [data-tv-layer] as a layer.
 *
 *   <div role="dialog" aria-modal="true" @keydown="trapFocus($event, $el)" @keydown.esc="close">
 */
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

/** The controls inside `box` a person can reach with Tab. */
export function focusablesIn(box) {
    if (!box?.querySelectorAll) return [];
    return [...box.querySelectorAll(FOCUSABLE)].filter((el) => !el.closest('[hidden], [inert]'));
}

/**
 * One keydown inside the layer. Returns true when it moved the focus (a Tab at an end of the layer).
 * @param {KeyboardEvent} e
 * @param {Element} box  the layer
 */
export function trapFocus(e, box) {
    if (!e || e.key !== 'Tab' || !box) return false;
    const list = focusablesIn(box);
    if (!list.length) { e.preventDefault(); box.focus?.(); return true; }
    const first = list[0], last = list[list.length - 1];
    const active = box.ownerDocument?.activeElement;
    if (e.shiftKey && (active === first || active === box)) { e.preventDefault(); last.focus(); return true; }
    if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); return true; }
    return false;
}

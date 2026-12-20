/**
 * helpBox — the open and closed state of one help box (W-0933).
 *
 * A help box was open under a mouse pointer only. This state gives it three more paths:
 *   - a tap on its "?" button opens it, and the next tap closes it;
 *   - the focus on its "?" button (Tab, the arrows of a TV remote) opens it, and it closes when the focus leaves;
 *   - Escape (and the Back key of a remote, which sends Escape) closes it.
 *
 * A tap gives the button the focus first and the click after. So the click reads what the box was
 * when the finger came down, not what the focus made of it: one tap never opens and closes at once.
 * No DOM: the component gives the events, the test reads the state.
 */
export function createHelpBox() {
    return { open: false, before: null };
}

/** The finger or the pointer comes down on the button: keep what the box was. */
export function helpBoxDown(state) {
    return { ...state, before: state.open };
}

/** The button takes the focus. */
export function helpBoxFocus(state) {
    return { ...state, open: true };
}

/** The focus leaves the button, or a tap lands outside the box. */
export function helpBoxLeave(state) {
    return { open: false, before: null };
}

/** A click: from a tap (a "down" came first) or from Enter or OK (no "down"). */
export function helpBoxClick(state) {
    const was = state.before === null ? state.open : state.before;
    return { open: !was, before: null };
}

/** Escape. `handled` is true when the key closed a box, so the page behind does not also act on it. */
export function helpBoxEscape(state) {
    return { state: { open: false, before: null }, handled: state.open };
}

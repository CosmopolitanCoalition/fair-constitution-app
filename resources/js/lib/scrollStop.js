/* A scrolling box that a person with no pointer can read to its end (row W-1110).
   A box that holds a control scrolls when the control takes the focus. A box with only words has nothing to
   take the focus, so the keyboard cannot scroll it. Such a box must itself be a stop (tabindex 0). */
import { onBeforeUnmount, onMounted, ref } from 'vue';

const CONTROL = 'a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), summary, [tabindex="0"]';

/** True when `el` holds more than it shows and holds no control. `skip` names controls that do not count. */
export function needsScrollStop(el, skip = '') {
    if (!el || !(el.scrollHeight > el.clientHeight + 1)) return false;
    return ![...(el.querySelectorAll?.(CONTROL) || [])].some((c) => c.getClientRects().length > 0 && !(skip && c.matches(skip)) && !c.closest?.('[inert]'));
}

/** Calls `fn` when the size of the box or of the window changes. Returns the function that ends it. */
export function onSize(el, fn) {
    const watcher = typeof ResizeObserver === 'function' && el ? new ResizeObserver(fn) : null;
    watcher?.observe(el);
    window.addEventListener('resize', fn);
    return () => { watcher?.disconnect(); window.removeEventListener('resize', fn); };
}

/** needsScrollStop for a box that stays on the screen while its content changes: `[boxRef, isStop]`. Read at most once per 200 ms. */
export function useScrollStop() {
    const box = ref(null), stop = ref(false);
    let watcher = null, sizeOff = null, timer = 0;
    const read = () => { timer = 0; stop.value = needsScrollStop(box.value); };
    const later = () => { timer ||= setTimeout(read, 200); };
    onMounted(() => {
        read();
        sizeOff = onSize(box.value, later);
        if (typeof MutationObserver === 'function' && box.value) (watcher = new MutationObserver(later)).observe(box.value, { childList: true, subtree: true });
    });
    onBeforeUnmount(() => { clearTimeout(timer); watcher?.disconnect(); sizeOff?.(); });
    return [box, stop];
}

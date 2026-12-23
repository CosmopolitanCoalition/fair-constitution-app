/* Lane tv (W-0628, W-0623) - the parts that stand in the bottom start corner of every page.
   The microphone line (VoiceLoopChip) and the count downs (TimerStrip) share that corner. Each part
   writes its own height on the root element, so the next part stands above it, and the page keeps
   that much room at its end (cga/frame.css). A part that is not shown takes no room. */
import { onBeforeUnmount, onMounted, watch } from 'vue';

export const VOICE_CHIP = '--voice-chip-h';
export const TIMER_STRIP = '--timer-strip-h';

/** The room a part takes: its height and the gap to the next one. No part, no room. */
export function roomOf(height) {
    const h = Math.ceil(Number(height) || 0);
    return h > 0 ? `calc(${h}px + var(--space-2))` : '0rem';
}

/** Keeps the room of one part true. `el` is a template ref; it is null while the part is not shown. */
export function useCornerStack(el, name) {
    let watcher = null;
    const write = height => document.documentElement.style.setProperty(name, roomOf(height));
    function follow(node) {
        watcher?.disconnect(); watcher = null;
        write(node ? node.offsetHeight : 0);
        if (!node || typeof ResizeObserver === 'undefined') return;
        watcher = new ResizeObserver(() => write(node.offsetHeight));
        watcher.observe(node);
    }
    onMounted(() => follow(el.value));
    watch(el, follow, { flush: 'post' });
    onBeforeUnmount(() => { watcher?.disconnect(); document.documentElement.style.removeProperty(name); });
}

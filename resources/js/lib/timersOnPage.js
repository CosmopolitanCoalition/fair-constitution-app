/* Lane tv (W-0628) - timers the page in front shows itself, large. The small strip of count downs
   (Components/Timers/TimerStrip.vue) leaves these out, so one count down is not on the screen twice
   and the strip does not stand on the page's own card. The ring at the end is not changed: it
   shows on every page. */
import { ref } from 'vue';

export const shownByPage = ref([]);

/** The page names the timers it shows. No list takes them all back. */
export function pageShows(ids = []) {
    const next = ids.filter(Boolean).map(String);
    if (next.join() !== shownByPage.value.join()) shownByPage.value = next;
}

/** The timers the strip shows: the ones that count and that the page does not show itself. */
export function stripTimers(timers, onPage = shownByPage.value) {
    return timers.filter(x => !onPage.includes(String(x.id)));
}

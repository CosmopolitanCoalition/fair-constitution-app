/* Lane tv (W-0628) - timers the page in front shows itself, large. The small strip of count downs
   (Components/Timers/TimerStrip.vue) leaves these out, so one count down is not on the screen twice
   and the strip does not stand on the page's own card. When such a timer ends, the page says so
   itself: the ring over the whole screen would cover the page a person is using. The end then makes
   a few sounds and no ring. On every other page the ring shows. */
import { ref } from 'vue';

export const shownByPage = ref([]);

/** The page names the timers it shows. No list takes them all back. */
export function pageShows(ids = []) {
    const next = ids.filter(Boolean).map(String);
    if (next.join() !== shownByPage.value.join()) shownByPage.value = next;
}

/** How many sounds the end of a timer makes when the page shows that timer itself. */
export const PAGE_BEEPS = 3;

/** The timers that ring over the whole screen: the ones at their end that the page does not show itself. */
export const ringTimers = stripTimers;

/** The timers the strip shows: the ones that count and that the page does not show itself. */
export function stripTimers(timers, onPage = shownByPage.value) {
    return timers.filter(x => !onPage.includes(String(x.id)));
}

<script setup>
/* The alerts of a display (W-0555). The node keeps one queue for each person. This shows it:
   small alerts as banners at the top, and one alert at a time over the whole screen.
   A dismissal is saved for the person, so the person's other devices hide the alert at their
   next read (W-0594). A guest display saves nothing: it hides the alert on this screen only,
   until the guest leaves.
   The read waits longer when nothing changes or the node is slow. A page that is out of view
   asks nothing, and asks at once when the person looks at it again. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { trapFocus } from '@/lib/focusTrap.js'; // lane F29-W3: Tab stays in the open layer
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { splitAlerts } from '@/lib/displayShell';
import { nextPollDelay } from '@/lib/pollBackoff';
import TimerStrip from '@/Components/Timers/TimerStrip.vue'; // Lane timers (W-0623): the count down and the ring of timers, on every page.
// Lane notifier-join: a new P1 or P2 alert of the notifier plays the notice sound once (lib/voiceSounds.js).
import { playSound } from '@/lib/voiceSounds.js';
import { loadPlayed, savePlayed, soundsToPlay } from '@/lib/notifierJoin.js';
const played = loadPlayed();
function playNew(list) {
    const sounds = soundsToPlay(list, played, Date.now());
    if (sounds.length) { savePlayed(played); playSound(sounds[0]); }
}

const props = defineProps({ every: { type: Number, default: 20000 } });
const { t } = useI18n();
const alerts = ref([]), guest = ref(false), hidden = ref([]);
const view = computed(() => splitAlerts(alerts.value, hidden.value));
let timer = null, wait = props.every, busy = false, gone = false;
const idsOf = list => list.map(a => a.id).join(',');

/* One read of the queue. The answer says whether it came, whether the queue changed and how long it took. */
async function load() {
    const began = Date.now();
    let ok = false, changed = false;
    try {
        const r = await fetch('/display/shell/alerts', { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout?.(8000) });
        if (r.ok) {
            const j = await r.json();
            const before = idsOf(alerts.value);
            alerts.value = j.alerts || []; guest.value = !!j.guest;
            playNew(alerts.value); // Lane notifier-join
            ok = true; changed = before !== idsOf(alerts.value);
        }
    } catch { /* With no answer the display keeps what it shows. */ }
    return { ok, changed, tookMs: Date.now() - began };
}
/* One read, then the wait before the next one. */
async function turn() {
    clearTimeout(timer);
    if (busy || gone || document.visibilityState === 'hidden') return;
    busy = true;
    const answer = await load();
    busy = false;
    if (gone) return;
    wait = nextPollDelay(props.every, wait, answer);
    timer = setTimeout(turn, wait);
}
const onSeen = () => { if (document.visibilityState === 'visible') { wait = props.every; turn(); } };
async function dismiss(a) {
    hidden.value = [...hidden.value, a.id];
    if (guest.value) return;
    try {
        const r = await csrfFetch(`/display/shell/alerts/${a.id}/dismiss`, { method: 'POST', headers: { Accept: 'application/json' } });
        if (r.ok) alerts.value = (await r.json()).alerts || [];
    } catch { /* It stays hidden on this screen. The next read asks the node again. */ }
}
onMounted(() => { turn(); document.addEventListener('visibilitychange', onSeen); });
onBeforeUnmount(() => { gone = true; clearTimeout(timer); document.removeEventListener('visibilitychange', onSeen); });
const levelName = a => t(`c_personal.scp_level_${['info', 'warning', 'urgent'].includes(a.level) ? a.level : 'info'}`);
</script>

<template>
    <!-- Lane timers (W-0623) -->
    <TimerStrip />
    <div v-if="view.banners.length" class="dal-banners">
        <div v-for="a in view.banners" :key="a.id" class="dal-banner" :class="`dal-${a.level}`" :role="a.level === 'info' ? 'status' : 'alert'">
            <!-- The title and the text are two lines, so they never run together. -->
            <div class="dal-text">
                <p><strong>{{ levelName(a) }}.</strong> {{ a.title }}</p>
                <p v-if="a.body" class="dal-body">{{ a.body }}</p>
            </div>
            <button type="button" class="dal-btn" @click="dismiss(a)">{{ t('c_personal.scp_alert_dismiss') }}</button>
        </div>
        <p v-if="view.waiting" class="dal-more">{{ t('c_personal.scp_alert_more', { n: view.waiting }) }}</p>
    </div>
    <div v-if="view.full" class="dal-full" :class="`dal-${view.full.level}`" role="alertdialog" aria-modal="true" aria-labelledby="dal-full-title"
         @keydown="trapFocus($event, $event.currentTarget)" @keydown.esc="dismiss(view.full)">
        <p class="dal-level">{{ levelName(view.full) }}</p>
        <h2 id="dal-full-title">{{ view.full.title }}</h2>
        <p v-if="view.full.body" class="dal-full-body">{{ view.full.body }}</p>
        <button type="button" class="dal-btn dal-big" @click="dismiss(view.full)">{{ t('c_personal.scp_alert_dismiss') }}</button>
    </div>
</template>

<style scoped>
.dal-banners { display: grid; gap: 0.35rem; padding: 0.4rem 0.75rem; }
/* On a narrow phone with a large text the button goes under the words, so a word is not broken to make room for it. */
.dal-banner { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; padding: 0.6rem 0.9rem; border-radius: 0.75rem; border: 2px solid var(--gov-border-strong, currentColor);
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); font-size: 1.05rem; }
.dal-text { flex: 1 1 11rem; min-width: 0; overflow-wrap: anywhere; }
.dal-text p { margin: 0; }
.dal-body { opacity: 0.85; }
.dal-warning { border-style: dashed; }
.dal-urgent { border-width: 4px; }
.dal-more { margin: 0; opacity: 0.8; }
.dal-btn { min-height: 3rem; padding: 0.5rem 1.1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border-strong, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; white-space: nowrap; }
.dal-btn:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.dal-full { position: fixed; inset: 0; z-index: 950; display: grid; place-content: center; justify-items: center; gap: 1rem; padding: 2rem; text-align: center;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 0.75rem solid var(--gov-primary, Highlight); }
.dal-full h2 { font-size: clamp(2rem, 6vw, 4.5rem); margin: 0; }
.dal-level { margin: 0; font-size: 1.4rem; letter-spacing: 0.08em; text-transform: uppercase; }
.dal-full-body { font-size: clamp(1.2rem, 3vw, 2rem); max-width: 60ch; margin: 0; white-space: pre-line; }
.dal-big { font-size: 1.4rem; padding: 0.9rem 2.2rem; }
</style>

<script setup>
/* Lane timers (W-0623). The timers of the signed-in person on every page and every screen:
   a small count down in the corner, and a ring over the whole screen when a timer ends.
   The count down runs from the node's end time and the node's clock (lib/timerClock.js).
   On a shared display it also shows the timers that other members chose to show to the room.
   Such a timer can be silenced on this screen only: only its owner stops it everywhere.
   A page that is out of view reads nothing, and reads at once when the person looks again.
   A guest or a locked display gets a refusal, and the strip then stays empty. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { trapFocus } from '@/lib/focusTrap.js'; // lane F29-W3: Tab stays in the open layer
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { PAGE_BEEPS, ringTimers, stripTimers } from '@/lib/timersOnPage.js';
import { TIMER_STRIP, useCornerStack } from '@/composables/useCornerStack.js';
import { clockOffset, formatLeft, isRinging, nextRead, secondsLeft } from '@/lib/timerClock.js';

const { t } = useI18n();
const mine = ref([]), room = ref([]), offset = ref(0), now = ref(Date.now()), silenced = ref([]);
let readTimer = null, tickTimer = null, beepTimer = null, gone = false, busy = false, refused = false, audio = null, pageBeeps = { id: null, n: 0 };

const onTimersPage = () => typeof window !== 'undefined' && window.location.pathname.startsWith('/workspace/timers');
const all = computed(() => [...mine.value.map(x => ({ ...x, own: true })), ...room.value.map(x => ({ ...x, own: false }))]);
const ended = computed(() => all.value.filter(x => isRinging(x, now.value, offset.value) && (x.own || !silenced.value.includes(x.id))));
const ringing = computed(() => ringTimers(ended.value)); // a page that shows a timer itself also shows its end
const counting = computed(() => stripTimers(all.value.filter(x => !isRinging(x, now.value, offset.value))));
const strip = ref(null);
useCornerStack(strip, TIMER_STRIP); // the strip stands above the microphone line, never on it

function lengthWords(seconds) {
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
    const parts = [];
    if (h) parts.push(t('c_personal.tmr_len_h', { n: h }));
    if (m) parts.push(t('c_personal.tmr_len_min', { n: m }));
    if (s || !parts.length) parts.push(t('c_personal.tmr_len_s', { n: s }));
    return parts.join(' ');
}
const label = x => x.name || (x.kind === 'alarm' ? t('c_personal.tmr_alarm') : t('c_personal.tmr_timer_of', { length: lengthWords(x.duration_seconds || 0) }));
const owner = x => (x.own ? '' : t('c_personal.tmr_of_person', { name: x.owner || '' }));

function take(j, sentAt) {
    offset.value = clockOffset(j.server_now, sentAt, Date.now());
    mine.value = j.mine || [];
    room.value = j.room || [];
    // A room timer that stopped ringing no longer needs its silence mark.
    // The mark stays while the timer rings on this screen, also in the seconds before the node says it rings.
    silenced.value = silenced.value.filter(id => room.value.some(x => x.id === id && isRinging(x, Date.now(), offset.value)));
    if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent('cga:timers', { detail: j }));
}

async function read() {
    if (busy || gone || refused) return;
    busy = true;
    const sentAt = Date.now();
    try {
        const r = await fetch('/workspace/timers/data', { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout?.(8000) });
        if (r.status === 401 || r.status === 403 || r.status === 404) { refused = true; mine.value = []; room.value = []; }
        else if (r.ok) take(await r.json(), sentAt);
    } catch { /* With no answer the screen keeps counting from what it had. */ }
    busy = false;
}

function plan() {
    clearTimeout(readTimer);
    if (gone || refused || document.visibilityState === 'hidden') return;
    readTimer = setTimeout(async () => { await read(); plan(); }, nextRead(all.value, Date.now(), offset.value, 15000));
}

function beep() {
    try {
        audio ??= new (window.AudioContext || window.webkitAudioContext)();
        const o = audio.createOscillator(), g = audio.createGain();
        o.type = 'sine'; o.frequency.value = 880;
        g.gain.setValueAtTime(0.0001, audio.currentTime);
        g.gain.exponentialRampToValueAtTime(0.3, audio.currentTime + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + 0.6);
        o.connect(g); g.connect(audio.destination); o.start(); o.stop(audio.currentTime + 0.65);
    } catch { /* A screen with no sound still shows the ring. */ }
}

function tick() {
    now.value = Date.now();
    const loud = ringing.value.length > 0;
    if (loud && !beepTimer) { beep(); beepTimer = setInterval(beep, 2000); }
    if (!loud && beepTimer) { clearInterval(beepTimer); beepTimer = null; }
    // The end of a timer that the page shows: a few sounds, one a second, and no ring.
    const quiet = ended.value.find(x => !ringing.value.includes(x));
    if (!quiet) pageBeeps = { id: null, n: 0 };
    else if (pageBeeps.id !== quiet.id) pageBeeps = { id: quiet.id, n: 0 };
    if (quiet && !loud && pageBeeps.n < PAGE_BEEPS) { pageBeeps.n += 1; beep(); }
}

async function act(x, body) {
    try {
        const r = await csrfFetch(`/workspace/timers/${x.id}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => null);
        if (j && j.mine) take(j, Date.now());
    } catch { /* The next read shows the node's state. */ }
    tick(); plan();
}
// Stop works on a timer that rings and on one whose time just ran out on this screen.
const stop = x => (x.own ? act(x, { act: 'cancel' }) : (silenced.value = [...silenced.value, x.id], tick()));
const more = x => act(x, { act: 'add', seconds: 60 });

const onSeen = () => { if (document.visibilityState === 'visible') { read().then(plan); } };
const onChanged = () => { refused = false; read().then(plan); };
onMounted(() => {
    read().then(plan);
    tickTimer = setInterval(tick, 1000);
    document.addEventListener('visibilitychange', onSeen);
    window.addEventListener('cga:timers-changed', onChanged);
});
onBeforeUnmount(() => {
    gone = true;
    clearTimeout(readTimer); clearInterval(tickTimer); clearInterval(beepTimer);
    document.removeEventListener('visibilitychange', onSeen);
    window.removeEventListener('cga:timers-changed', onChanged);
    try { audio?.close(); } catch { /* nothing to close */ }
});
</script>

<template>
    <div v-if="counting.length && !onTimersPage()" ref="strip" class="tmr-strip" role="status" :aria-label="t('c_personal.tmr_strip_label')">
        <a v-for="x in counting.slice(0, 4)" :key="x.id" href="/workspace/timers" class="tmr-chip" :class="{ 'tmr-paused': x.status === 'paused' }">
            <span class="tmr-chip-name">{{ label(x) }}<template v-if="!x.own"> · {{ x.owner }}</template></span>
            <span class="tmr-chip-left">{{ formatLeft(secondsLeft(x, now, offset)) }}</span>
        </a>
        <a v-if="counting.length > 4" href="/workspace/timers" class="tmr-chip">{{ t('c_personal.tmr_more', { n: counting.length - 4 }) }}</a>
    </div>
    <div v-if="ringing.length" class="tmr-ring" role="alertdialog" aria-modal="true" aria-labelledby="tmr-ring-title"
         @keydown="trapFocus($event, $event.currentTarget)" @keydown.esc="stop(ringing[0])">
        <p id="tmr-ring-title" class="tmr-ring-kind">{{ t('c_personal.tmr_ringing') }}</p>
        <div v-for="x in ringing" :key="x.id" class="tmr-ring-one">
            <h2>{{ label(x) }}</h2>
            <p v-if="!x.own" class="tmr-ring-owner">{{ owner(x) }}</p>
            <div class="tmr-ring-actions">
                <button type="button" class="tmr-btn tmr-big" @click="stop(x)">{{ x.own ? t('c_personal.tmr_stop') : t('c_personal.tmr_silence_here') }}</button>
                <button v-if="x.own && x.kind === 'timer'" type="button" class="tmr-btn" @click="more(x)">{{ t('c_personal.tmr_add_minute') }}</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.tmr-strip { position: fixed; inset-inline-start: calc(var(--shell-rail-w, 0rem) + 0.75rem); bottom: calc(var(--frame-foot-h, 0rem) + 0.75rem + var(--voice-chip-h, 0rem)); z-index: 900; display: grid; gap: 0.35rem; }
.tmr-chip { display: flex; gap: 0.75rem; align-items: center; justify-content: space-between; min-height: 2.75rem; padding: 0.4rem 0.9rem; border-radius: 0.75rem;
    border: 2px solid var(--gov-bg, Canvas); background: var(--status-danger, CanvasText); color: var(--gov-bg, Canvas); text-decoration: none; font-size: 1.15rem; font-weight: 600; box-shadow: 0 0 0 2px var(--status-danger, CanvasText); } /* stands out from every page */
.tmr-chip:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.tmr-chip-left { font-variant-numeric: tabular-nums; font-weight: 700; font-size: 1.6rem; }
.tmr-paused { border-style: dashed; opacity: 0.85; }
.tmr-ring { position: fixed; inset: 0; z-index: 960; display: grid; place-content: center; justify-items: center; gap: 1.5rem; padding: 2rem; text-align: center;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 0.75rem solid var(--gov-primary, Highlight); }
.tmr-ring-kind { margin: 0; font-size: 1.4rem; letter-spacing: 0.08em; text-transform: uppercase; }
.tmr-ring-one { display: grid; gap: 0.75rem; justify-items: center; }
.tmr-ring-one h2 { margin: 0; font-size: clamp(2rem, 6vw, 4.5rem); }
.tmr-ring-owner { margin: 0; font-size: 1.3rem; }
.tmr-ring-actions { display: flex; gap: 1rem; flex-wrap: wrap; justify-content: center; }
.tmr-btn { min-height: 3rem; padding: 0.5rem 1.1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border-strong, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.tmr-btn:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.tmr-big { font-size: 1.4rem; padding: 0.9rem 2.2rem; }
</style>

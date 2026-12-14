<script setup>
/**
 * Lane workout-mode (W-0628, W-0629). Workout mode for the TV and the phone.
 *
 * The live workout is kept on the node: the current exercise and set, a pause, and the rest with
 * its server end time. This page only reads it and sends steps, so the TV and the phone show the
 * same workout. A step on one screen writes a row to the person's change feed, and the other
 * screen loads again within a few seconds. The rest counts down from the node's end time.
 * The sound at the end of the rest is the ring of the person's timers (Components/Timers).
 *
 * Remote keys: OK is "set done", right is "next", left is "back", play or pause pauses.
 * The words "done", "next" and "pause" act on the node while a workout runs.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import { clockOffset, formatLeft } from '@/lib/timerClock.js';
import { keyStep, restLeft, setsOf } from '@/lib/workoutMode.js';
import { useChangeFeed } from '@/composables/useChangeFeed.js';

const { t } = useI18n();
const st = ref({ ready: true, live: null, programs: [], can_change: true });
const offset = ref(0), now = ref(Date.now());
const error = ref(''), notice = ref(''), busy = ref(false), loaded = ref(false);
const blocked = ref(null); // the running workout that stopped a new start
const doneBtn = ref(null);
const form = ref({ reps: '', weight_kg: '', name: '' });
const live = computed(() => st.value.live);
const canChange = computed(() => st.value.can_change !== false);
const rest = computed(() => (live.value ? restLeft(live.value.rest, now.value, offset.value) : 0));
const resting = computed(() => !!live.value?.rest && (live.value.rest.paused || rest.value > 0));
const doneSets = computed(() => setsOf(live.value));
const freeWorkout = computed(() => !!live.value && !live.value.plan.length);
let tick = null, lastRev = -1;

const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };
async function load() {
    const sentAt = Date.now();
    const r = await fetch('/workspace/workouts/live/state', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!r.ok) throw new Error(t('c_personal.wkt_failed'));
    const j = await r.json();
    offset.value = clockOffset(j.server_now, sentAt, Date.now());
    take(j.live);
    st.value = { ...st.value, ready: j.ready, programs: j.programs || [], can_change: j.can_change };
    loaded.value = true;
}
/* A new place in the workout fills the fields with the plan of the exercise now. */
function take(next) {
    st.value = { ...st.value, live: next };
    if (!next) { lastRev = -1; return; }
    if (next.rev !== lastRev) {
        lastRev = next.rev;
        const c = next.current || {};
        form.value = { reps: c.reps ?? '', weight_kg: c.weight_kg ?? '', name: freeWorkout.value ? (c.name || form.value.name) : '' };
    }
}
async function quiet(fn) {
    if (busy.value) return;
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); } catch (e) { error.value = e.message || t('c_personal.wkt_failed'); } finally { busy.value = false; }
}
const num = v => (v === '' || v === null || v === undefined ? null : Number(v));

/* One step. The revision the screen saw goes with it, so a step on an older view is refused. */
const step = s => quiet(async () => {
    if (!live.value) return;
    const body = { act: s, rev: live.value.rev };
    if (s === 'done') Object.assign(body, { reps: num(form.value.reps), weight_kg: num(form.value.weight_kg), name: freeWorkout.value ? form.value.name : null });
    const r = await csrfFetch('/workspace/workouts/live/act', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify(body) }, t);
    const j = await r.json().catch(() => ({}));
    if ('live' in j) take(j.live);
    if (!r.ok) throw new Error(j.message || t('c_personal.wkt_failed'));
    notice.value = j.said || '';
    if (s === 'end') await load();
});

/* Starting: a program, then a day. A free workout needs only a name. */
const program = ref(null);
const openProgram = id => quiet(async () => {
    const r = await fetch(`/workspace/workouts/programs/${id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.wkt_failed'));
    program.value = j.program;
});
const freeName = ref('');
const start = body => quiet(async () => {
    blocked.value = null;
    const r = await csrfFetch('/workspace/workouts/live/start', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify(body) }, t);
    const j = await r.json().catch(() => ({}));
    if (r.status === 409) { blocked.value = j.live; return; }
    if (!r.ok) throw new Error(j.message || t('c_personal.wkt_failed'));
    program.value = null;
    take(j.live);
    await nextTick();
    doneBtn.value?.focus();
});
const resumeBlocked = () => { take(blocked.value); blocked.value = null; nextTick(() => doneBtn.value?.focus()); };
const endBlocked = () => quiet(async () => {
    const r = await csrfFetch('/workspace/workouts/live/act', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ act: 'end' }) }, t);
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.wkt_failed'));
    blocked.value = null;
    await load();
});

/* The remote keys of a display. They act before the focus keys of the TV menus. */
function onKey(e) {
    if (!live.value || !canChange.value || document.querySelector('[data-jarvis-card]')) return;
    const el = document.activeElement;
    const typing = !!el?.closest?.('input, textarea, select, [contenteditable="true"]');
    const onOtherControl = !!el && el !== document.body && el !== doneBtn.value && !!el.closest?.('a, button, summary');
    const s = keyStep(e, { typing, onOtherControl });
    if (!s) return;
    e.preventDefault();
    e.stopPropagation();
    step(s);
}

/* The other screens of the person write to the change feed. This page loads again on a change. */
useChangeFeed(['workout'], () => { load().catch(() => {}); });
let endedRest = false;
function everySecond() {
    now.value = Date.now();
    // When the rest runs out on this screen, one read shows the node's state.
    const out = !!live.value?.rest && !live.value.rest.paused && rest.value === 0;
    if (out && !endedRest) { endedRest = true; load().catch(() => {}); }
    if (!out) endedRest = false;
}
const onSeen = () => { if (document.visibilityState === 'visible') load().catch(() => {}); };
onMounted(() => {
    quiet(load).then(() => nextTick(() => doneBtn.value?.focus()));
    tick = setInterval(everySecond, 250);
    window.addEventListener('keydown', onKey, true);
    document.addEventListener('visibilitychange', onSeen);
});
onBeforeUnmount(() => {
    clearInterval(tick);
    window.removeEventListener('keydown', onKey, true);
    document.removeEventListener('visibilitychange', onSeen);
});

const target = c => {
    if (!c) return '';
    const parts = [];
    if (c.reps !== null && c.reps !== undefined) parts.push(t('c_personal.wkt_reps_n', { n: c.reps }));
    if (c.weight_kg !== null && c.weight_kg !== undefined) parts.push(t('c_personal.wkt_kg_n', { n: c.weight_kg }));
    if (c.seconds !== null && c.seconds !== undefined) parts.push(t('c_personal.wkt_seconds_n', { n: c.seconds }));
    return parts.join(' · ');
};
const setLine = s => [s.reps !== null ? t('c_personal.wkt_reps_n', { n: s.reps }) : '', s.weight_kg !== null ? t('c_personal.wkt_kg_n', { n: s.weight_kg }) : '',
    s.seconds !== null ? t('c_personal.wkt_seconds_n', { n: s.seconds }) : ''].filter(Boolean).join(' · ');
</script>

<template>
    <PageScaffold :title="t('c_personal.wkt_title')">
        <p v-if="error" class="wkt-msg wkt-error" role="alert">{{ error }}</p>
        <p v-if="notice" class="wkt-msg" role="status">{{ notice }}</p>
        <p v-if="!canChange" class="muted">{{ t('c_personal.wkt_guest') }}</p>
        <p v-if="loaded && !st.ready" class="muted">{{ t('c_personal.wkt_not_ready') }}</p>

        <!-- A workout runs already: resume it or end it. -->
        <section v-if="blocked" class="app-setting-card wkt-blocked" role="alertdialog" aria-labelledby="wkt-blocked-title">
            <h2 id="wkt-blocked-title">{{ t('c_personal.wkt_one_live') }}</h2>
            <p>{{ blocked.session.day_name }}<span v-if="blocked.session.program_name" class="muted"> · {{ blocked.session.program_name }}</span></p>
            <div class="cluster">
                <button type="button" class="btn btn--primary wkt-btn" @click="resumeBlocked">{{ t('c_personal.wkt_resume_it') }}</button>
                <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy" @click="endBlocked">{{ t('c_personal.wkt_end_it') }}</button>
            </div>
        </section>

        <!-- The live workout -->
        <section v-if="live" class="wkt-live" aria-live="polite">
            <p class="wkt-day">{{ live.session.day_name }}<span v-if="live.session.program_name"> · {{ live.session.program_name }}</span></p>
            <p v-if="live.paused" class="wkt-paused" role="status">{{ t('c_personal.wkt_paused') }}</p>

            <div v-if="resting" class="wkt-rest" role="timer" :aria-label="t('c_personal.wkt_rest_label')">
                <p class="wkt-rest-word">{{ t('c_personal.wkt_rest') }}</p>
                <p class="wkt-rest-left">{{ formatLeft(rest) }}</p>
                <p v-if="live.current" class="wkt-up-next">{{ t('c_personal.wkt_then', { name: live.current.name }) }}</p>
            </div>

            <template v-if="live.plan_done">
                <h2 class="wkt-name">{{ t('c_personal.wkt_all_done') }}</h2>
                <p class="wkt-target">{{ t('c_personal.wkt_all_done_hint') }}</p>
            </template>
            <template v-else-if="live.current">
                <h2 class="wkt-name">{{ live.current.name }}</h2>
                <p v-if="live.current.sets" class="wkt-set">{{ t('c_personal.wkt_set_of', { n: live.set, of: live.current.sets }) }}</p>
                <p v-else class="wkt-set">{{ t('c_personal.wkt_set_n', { n: live.set }) }}</p>
                <p v-if="target(live.current)" class="wkt-target">{{ target(live.current) }}</p>
                <p v-if="live.current.note" class="muted">{{ live.current.note }}</p>
            </template>
            <p v-else class="wkt-target">{{ t('c_personal.wkt_free_hint') }}</p>

            <div v-if="canChange && !live.plan_done" class="cluster wkt-fields">
                <label v-if="freeWorkout" class="wkt-field">{{ t('c_personal.wkt_exercise') }}
                    <input v-model="form.name" class="field-input" maxlength="120">
                </label>
                <label class="wkt-field">{{ t('c_personal.wkt_reps_done') }}
                    <input v-model="form.reps" type="number" min="0" max="1000" inputmode="numeric" class="field-input">
                </label>
                <label class="wkt-field">{{ t('c_personal.wkt_weight') }}
                    <input v-model="form.weight_kg" type="number" min="0" max="1000" step="0.5" inputmode="decimal" class="field-input">
                </label>
            </div>

            <div v-if="canChange" class="wkt-actions">
                <button v-if="!live.plan_done" ref="doneBtn" type="button" class="btn btn--primary wkt-btn wkt-done" :disabled="busy || live.paused" @click="step('done')">
                    {{ t('c_personal.wkt_set_done') }}
                </button>
                <div class="cluster">
                    <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy || freeWorkout || (live.index === 0)" @click="step('back')">{{ t('c_personal.wkt_back') }}</button>
                    <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy || freeWorkout || live.plan_done" @click="step('next')">{{ t('c_personal.wkt_next') }}</button>
                    <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy" @click="step('toggle')">{{ live.paused ? t('c_personal.wkt_resume') : t('c_personal.wkt_pause') }}</button>
                    <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy" @click="step('end')">{{ t('c_personal.wkt_end') }}</button>
                </div>
                <p class="muted wkt-keys">{{ t('c_personal.wkt_keys_hint') }}</p>
            </div>

            <p v-if="live.next_name && !live.plan_done" class="wkt-up-next">{{ t('c_personal.wkt_next_up', { name: live.next_name }) }}</p>
            <section v-if="doneSets.length" :aria-label="t('c_personal.wkt_sets_done')">
                <h3>{{ t('c_personal.wkt_sets_done') }}</h3>
                <ol class="ws-list">
                    <li v-for="s in doneSets" :key="s.id">{{ t('c_personal.wkt_set_n', { n: s.set_number }) }}<span v-if="setLine(s)"> · {{ setLine(s) }}</span></li>
                </ol>
            </section>
        </section>

        <!-- No workout runs: start one. -->
        <section v-else-if="loaded && st.ready && !blocked" class="app-setting-card" aria-labelledby="wkt-start">
            <h2 id="wkt-start">{{ t('c_personal.wkt_start_title') }}</h2>
            <p class="muted">{{ t('c_personal.wkt_private') }}</p>
            <template v-if="program">
                <h3>{{ program.name }}</h3>
                <div class="cluster">
                    <button v-for="d in program.days" :key="d.id" type="button" class="btn btn--primary wkt-btn" :disabled="busy || !canChange"
                        @click="start({ program_id: program.id, day_id: d.id })">{{ t('c_personal.wkt_start_day', { name: d.name }) }}</button>
                    <button type="button" class="btn btn--secondary wkt-btn" @click="program = null">{{ t('c_personal.wkt_other_program') }}</button>
                </div>
            </template>
            <template v-else>
                <p v-if="!st.programs.length" class="muted">{{ t('c_personal.wkt_no_programs') }}</p>
                <div class="cluster">
                    <button v-for="p in st.programs" :key="p.id" type="button" class="btn btn--secondary wkt-btn" :disabled="busy" @click="openProgram(p.id)">{{ p.name }}</button>
                </div>
                <div class="cluster wkt-fields">
                    <label class="wkt-field">{{ t('c_personal.wkt_free_name') }}
                        <input v-model="freeName" class="field-input" maxlength="80">
                    </label>
                    <button type="button" class="btn btn--secondary wkt-btn" :disabled="busy || !canChange" @click="start({ name: freeName })">{{ t('c_personal.wkt_start_free') }}</button>
                </div>
            </template>
            <p><a href="/workspace/workouts">{{ t('c_personal.wkt_to_workouts') }}</a></p>
        </section>
    </PageScaffold>
</template>

<style scoped>
.wkt-live { display: grid; gap: 1rem; justify-items: center; text-align: center; padding: 1rem 0; }
.wkt-day { margin: 0; font-size: clamp(1.1rem, 2.5vw, 1.8rem); }
.wkt-name { margin: 0; font-size: clamp(2.2rem, 7vw, 5.5rem); line-height: 1.1; }
.wkt-set { margin: 0; font-size: clamp(1.6rem, 4.5vw, 3.5rem); font-weight: 700; }
.wkt-target { margin: 0; font-size: clamp(1.3rem, 3.5vw, 2.6rem); }
.wkt-paused { margin: 0; padding: 0.4rem 1.2rem; border: 3px dashed currentColor; border-radius: 0.75rem; font-size: clamp(1.4rem, 3.5vw, 2.4rem); font-weight: 700; }
.wkt-rest { display: grid; gap: 0.25rem; justify-items: center; padding: 1rem 2rem; border: 0.4rem solid var(--gov-primary, Highlight); border-radius: 1rem; }
.wkt-rest-word { margin: 0; font-size: clamp(1.4rem, 3.5vw, 2.6rem); letter-spacing: 0.06em; text-transform: uppercase; }
.wkt-rest-left { margin: 0; font-size: clamp(4rem, 16vw, 12rem); font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1; }
.wkt-up-next { margin: 0; font-size: clamp(1.1rem, 2.8vw, 2rem); }
.wkt-actions { display: grid; gap: 0.75rem; justify-items: center; }
.wkt-btn { min-height: 3rem; font-size: clamp(1rem, 2.2vw, 1.5rem); padding: 0.5rem 1.2rem; }
.wkt-done { min-height: 4.5rem; font-size: clamp(1.5rem, 4vw, 3rem); padding: 0.8rem 3rem; }
.wkt-btn:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 3px; }
.wkt-fields { justify-content: center; }
.wkt-field { display: grid; gap: 0.25rem; font-size: 1.1rem; text-align: left; }
.wkt-field .field-input { font-size: 1.3rem; max-width: 10rem; }
.wkt-keys { font-size: 1rem; }
.wkt-msg { font-size: 1.2rem; }
.wkt-error { font-weight: 700; }
.wkt-blocked { display: grid; gap: 0.75rem; }
</style>

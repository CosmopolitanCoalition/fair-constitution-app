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
 * On the row of the other buttons, left and right move the focus between the buttons (W-0628).
 * The words "done", "next" and "pause" act on the node while a workout runs.
 *
 * Workout routines: an exercise with a time is a timed step. The main button starts it, the work
 * counts down from the node's end time, and at its end the node records the set, starts the rest
 * and then the next timed step with no press. A day with rounds repeats its list. This screen
 * says each change aloud (the box voice first, lib/workoutMode.js cueFor), unless the person
 * switched that off on this device. A phone stays quiet until the person switches it on.
 *
 * Lane R1c: the page is read at arm's length on a phone and across a room on a TV. Very large
 * type, ONE main action on the screen (the step that comes next), the other steps as large
 * buttons below it, and the reps and weight behind one "Change" button so the screen stays calm.
 * Lane tv (W-0628): while a workout runs on a phone the head of the page is its name only, so the
 * countdown and the main button stand on the first screen. The link to the workouts page goes below.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import WeightInput from '@/Components/Ui/WeightInput.vue';
import { isImperial, weightShown } from '@/lib/units.js';
import Field from '@/Components/Ui/Field.vue';
import { listText } from '@/lib/listText.js';
import MuscleMap from '@/Components/Workouts/MuscleMap.vue';
import ExerciseMotion from '@/Components/Workouts/ExerciseMotion.vue';
import SoundNow from '@/Components/Music/SoundNow.vue';
import { motionOf } from '@/lib/exerciseMotion.js';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { clockOffset, formatLeft } from '@/lib/timerClock.js';
import { CUES_KEY, cueFor, groupSets, keyStep, lastSeconds, phaseOf, restLeft, rowTarget, sessionList, speaksCues, viewOf } from '@/lib/workoutMode.js';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useDeviceMode } from '@/lib/deviceMode.js';
import { pageShows } from '@/lib/timersOnPage.js';
import { SPEAK_URL } from '@/lib/readAloud.js';
import { blip, speak } from '@/firstStart/sound.js';
import { useChangeFeed } from '@/composables/useChangeFeed.js';

const { t, locale } = useI18n();
const { mode: deviceMode } = useDeviceMode();
const st = ref({ ready: true, live: null, programs: [], can_change: true });
const offset = ref(0), now = ref(Date.now());
const error = ref(''), notice = ref(''), busy = ref(false), loaded = ref(false);
const blocked = ref(null); // the running workout that stopped a new start
const doneBtn = ref(null);
const form = ref({ reps: '', weight_kg: '', name: '' });
const editing = ref(false); // the reps and weight fields are open
const live = computed(() => st.value.live);
const canChange = computed(() => st.value.can_change !== false);
const rest = computed(() => (live.value ? restLeft(live.value.rest, now.value, offset.value) : 0));
/* Workout routines: the phase of the step, the work count down, and the spoken change. */
const phase = computed(() => phaseOf(live.value, now.value, offset.value));
const work = computed(() => (live.value?.work ? restLeft(live.value.work, now.value, offset.value) : 0));
/* The clock of the page: the work time, the rest, or the rest that is over and waits for the next set. */
const clock = computed(() => {
    const l = live.value;
    if (!l || l.plan_done) return null;
    if (l.work) return { kind: 'work', icon: 'play', title: t('c_me_workouts.work'), label: t('c_me_workouts.work_label'), left: work.value };
    if (!l.rest) return null;
    const over = !l.rest.paused && rest.value === 0 && !l.timed; // a timed step starts by itself, so its rest is never left over
    return { kind: over ? 'over' : 'rest', icon: over ? 'bell' : 'clock', title: over ? t('c_me_workouts.rest_over') : t('c_personal.wkt_rest'), label: t('c_personal.wkt_rest_label'), left: rest.value };
});
const cuesChoice = ref(null);
const cuesOn = computed({
    get: () => speaksCues(cuesChoice.value, deviceMode.value),
    set: (on) => {
        cuesChoice.value = on ? 'on' : 'off';
        try { window.localStorage.setItem(CUES_KEY, cuesChoice.value); } catch { /* the choice then lasts for this page only */ }
    },
});
let seen = null, leftBefore = -1;
/* Says the change from the view before to the view now. The first view says nothing. */
function sayChange() {
    const view = viewOf(live.value, now.value, offset.value);
    const cue = cueFor(seen, view);
    seen = view;
    if (cue && cuesOn.value) speak(t(`c_me_workouts.${cue.key}`, cue.values), { url: SPEAK_URL, lang: locale.value });
}
/* The list of the workout: done, now, and coming up, with what was done the last time. */
const list = computed(() => sessionList(live.value));
const setsToday = computed(() => live.value?.session.sets.length ?? 0);
const showsMuscles = computed(() => !!(live.value?.current?.muscles?.main.length || live.value?.current?.muscles?.help.length));
const pictures = computed(() => !!live.value?.current && !live.value.plan_done && (showsMuscles.value || !!motionOf(live.value.current.slug)));
const { isPhone } = useDeviceMode();
const shortHead = computed(() => (isPhone.value || deviceMode.value === 'tv') && !!live.value); // a phone and a TV keep their first screen for the workout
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
    if (loaded.value) sayChange(); else seen = viewOf(next, now.value, offset.value);
    if (!next) { lastRev = -1; return; }
    if (next.rev !== lastRev) {
        if (loaded.value && cuesOn.value && next.partner && lastRev !== -1) speak(next.partner.turn ? t('c_me_workouts.turn_of', { name: next.partner.name }) : t('c_me_workouts.turn_yours'), { url: SPEAK_URL, lang: locale.value });
        lastRev = next.rev;
        const c = next.current || {};
        form.value = { reps: c.fill?.reps ?? c.reps ?? '', weight_kg: c.fill?.weight_kg ?? c.weight_kg ?? '', name: freeWorkout.value ? (c.name || form.value.name) : '' };
        editing.value = false;
    }
}
async function quiet(fn) {
    if (busy.value) return;
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); } catch (e) { error.value = e.message || t('c_personal.wkt_failed'); } finally { busy.value = false; }
}
const num = v => (v === '' || v === null || v === undefined ? null : Number(v));
/* Two players take turns: a guest with no account does each set after the person. */
const partner = computed(() => live.value?.partner || null);
const asksPartner = ref(false), partnerName = ref('');
const setPartner = name => { asksPartner.value = false; return step('partner', { partner: name }); };

/* One step. The revision the screen saw goes with it, so a step on an older view is refused. */
const step = (s, more = {}) => quiet(async () => {
    if (!live.value) return;
    const body = { act: s, rev: live.value.rev, ...more };
    if (s === 'done') Object.assign(body, { reps: num(form.value.reps), weight_kg: num(form.value.weight_kg), name: freeWorkout.value ? form.value.name : null });
    const r = await csrfFetch('/workspace/workouts/live/act', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify(body) }, t);
    const j = await r.json().catch(() => ({}));
    if ('live' in j) take(j.live);
    if (!r.ok) throw new Error(j.message || t('c_personal.wkt_failed'));
    notice.value = j.said || '';
    if (s === 'end') await load();
    await nextTick();
    focusMain();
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
    focusMain();
});
const resumeBlocked = () => { take(blocked.value); blocked.value = null; nextTick(() => focusMain()); };
const endBlocked = () => quiet(async () => {
    const r = await csrfFetch('/workspace/workouts/live/act', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ act: 'end' }) }, t);
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.wkt_failed'));
    blocked.value = null;
    await load();
});

/* The one main action of the screen: resume a paused workout, end a finished plan, else "Set done". */
const mainAct = computed(() => {
    if (!live.value) return null;
    if (live.value.paused) return { step: 'resume', icon: 'play', label: t('c_personal.wkt_resume') };
    if (live.value.plan_done) return { step: 'end', icon: 'flag', label: t('c_personal.wkt_end') };
    if (phase.value === 'ready' || (phase.value === 'rest' && live.value.timed)) return { step: 'start', icon: 'play', label: t('c_me_workouts.start_step', { n: live.value.current?.seconds ?? 0 }) };
    if (phase.value === 'work') return { step: 'done', icon: 'check', label: t('c_me_workouts.done_early') };
    return { step: 'done', icon: 'check', label: t('c_personal.wkt_set_done') };
});
const mainBtn = () => doneBtn.value?.$el ?? doneBtn.value;
/* The main button takes the focus and the page shows the card from its top, so the name of the exercise,
   the set, the clock and the button are in view together. Only a button under the edge moves the page more. */
function focusMain() {
    const b = mainBtn();
    if (!b?.focus) return;
    b.focus({ preventScroll: true });
    const card = b.closest?.('.wm-stage');
    if (!card?.getBoundingClientRect || !globalThis.scrollBy) return;
    // The card goes to its own margin under the top. The page keeps more room there, for a head that a TV moves away.
    globalThis.scrollBy(0, card.getBoundingClientRect().top - (parseFloat(getComputedStyle(card).scrollMarginTop) || 0));
    const bar = [...document.querySelectorAll('.shell-menu')].map(m => m.getBoundingClientRect()).find(r => r.width > r.height && r.top > innerHeight / 2);
    const hidden = b.getBoundingClientRect().bottom + 8 - (bar ? bar.top : innerHeight);
    if (hidden > 0) globalThis.scrollBy(0, hidden);
}

/* The remote keys of a display. They act before the focus keys of the TV menus. */
function onKey(e) {
    if (!live.value || !canChange.value || document.querySelector('[data-jarvis-card]')) return;
    const el = document.activeElement;
    const typing = !!el?.closest?.('input, textarea, select, [contenteditable="true"]');
    const main = mainBtn();
    const onOtherControl = !!el && el !== document.body && el !== main && !!el.closest?.('a, button, summary');
    // W-0628: on the row of the other buttons, left and right move the focus between the buttons.
    // The key is taken here on every screen, so the TV focus engine does not move the focus a second time.
    const row = !typing && !e.ctrlKey && !e.altKey && !e.metaKey && !e.defaultPrevented ? el?.closest?.('[data-wm-row]') : null;
    if (row && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
        const buttons = [...row.querySelectorAll('button, a[href]')];
        const to = rowTarget(e.key, buttons.indexOf(el.closest('button, a[href]')), buttons.map(b => !b.disabled), getComputedStyle(row).direction === 'rtl');
        e.preventDefault();
        e.stopPropagation();
        if (to !== null) buttons[to].focus();
        return;
    }
    let s = keyStep(e, { typing, onOtherControl });
    if (!s) return;
    // OK on the main button does what the button says (resume a paused workout, end a finished plan).
    if (s === 'done' && mainAct.value && mainAct.value.step !== 'done') s = mainAct.value.step;
    e.preventDefault();
    e.stopPropagation();
    step(s);
}

/* The page shows the rest and its end, so the small count downs and the ring over the screen leave that timer out. */
watch(() => live.value?.rest?.timer_id ?? null, id => pageShows([id]), { immediate: true });
onBeforeUnmount(() => pageShows());

/* The other screens of the person write to the change feed. This page loads again on a change. */
useChangeFeed(['workout'], () => { load().catch(() => {}); });
let endedRest = false, askedAt = 0;
function everySecond() {
    now.value = Date.now();
    // When the rest runs out on this screen, one read shows the node's state.
    const out = !!live.value?.rest && !live.value.work && !live.value.rest.paused && rest.value === 0;
    if (out && !endedRest) { endedRest = true; load().catch(() => {}); }
    if (!out) endedRest = false;
    // A work timer, or a rest before a timed step, that ran out: the node makes the change. This
    // screen reads it at once, and again every two seconds until the node gives the next state.
    const due = !live.value?.paused && ((!!live.value?.work && work.value === 0) || (out && !!live.value?.timed));
    if (due && now.value - askedAt >= 2000) { askedAt = now.value; load().catch(() => {}); }
    // The last three seconds of a work timer or a rest make one short sound each.
    const left = phase.value === 'work' ? work.value : phase.value === 'rest' ? rest.value : -1;
    if (cuesOn.value && leftBefore !== -1 && lastSeconds(left, leftBefore)) blip();
    leftBefore = left;
}
const onSeen = () => { if (document.visibilityState === 'visible') load().catch(() => {}); };
onMounted(() => {
    try { cuesChoice.value = window.localStorage.getItem(CUES_KEY); } catch { /* no stored choice */ }
    quiet(load).then(() => nextTick(() => focusMain()));
    tick = setInterval(everySecond, 250);
    window.addEventListener('keydown', onKey, true);
    document.addEventListener('visibilitychange', onSeen);
});
onBeforeUnmount(() => {
    clearInterval(tick);
    window.removeEventListener('keydown', onKey, true);
    document.removeEventListener('visibilitychange', onSeen);
});

const kgText = kg => (isImperial() ? t('c_personal.wkt_lb_n', { n: weightShown(kg) }) : t('c_personal.wkt_kg_n', { n: kg }));
const target = c => {
    if (!c) return '';
    const parts = [];
    if (c.reps !== null && c.reps !== undefined) parts.push(t('c_personal.wkt_reps_n', { n: c.reps }));
    if (c.weight_kg !== null && c.weight_kg !== undefined) parts.push(kgText(c.weight_kg));
    if (c.seconds !== null && c.seconds !== undefined) parts.push(t('c_personal.wkt_seconds_n', { n: c.seconds }));
    return parts.join(' · ');
};
/* What the person will record with "Set done": the typed numbers, else the plan. */
const willRecord = computed(() => target({ reps: num(form.value.reps), weight_kg: num(form.value.weight_kg), seconds: live.value?.current?.seconds ?? null }));
/* Sets in words: equal sets one after the other are one part, for example "3 × 12 reps · 25 lb". */
const setsText = sets => listText(groupSets(sets).map(g => (g.n > 1 ? `${g.n} × ` : '') + (target(g.set) || t('c_me_workouts.set_recorded'))));
const dayText = date => new Date(String(date).replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00')).toLocaleDateString(locale.value, { month: 'short', day: 'numeric' });
const lastText = last => (last ? t('c_me_workouts.last_time', { date: dayText(last.date), what: setsText(last.sets) }) : '');
const PLACE = { done: 'check', now: 'play', next: 'clock' };
</script>

<template>
    <MePage page="workspace-workout-mode" compact>
        <template v-if="!shortHead" #intro>{{ t('c_me_workouts.mode_intro') }}</template>
        <template v-if="!shortHead" #actions>
            <a href="/workspace/workouts" class="btn btn--ghost btn--sm"><Icon name="list-checks" size="sm" />{{ t('c_personal.wkt_to_workouts') }}</a>
        </template>

        <p v-if="error" class="field-error wm-msg" role="alert"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="notice" class="frame-chip frame-chip--info wm-msg" role="status"><Icon name="info" size="sm" />{{ notice }}</p>
        <p v-if="!canChange" class="frame-chip frame-chip--muted wm-msg" role="status"><Icon name="lock" size="sm" />{{ t('c_personal.wkt_guest') }}</p>
        <p v-if="!loaded && busy" class="muted wm-msg" role="status">{{ t('c_me_workouts.loading') }}</p>

        <EmptyState v-if="loaded && !st.ready" icon="alert-triangle" :title="t('c_me_workouts.not_ready_title')" :body="t('c_personal.wkt_not_ready')" />

        <!-- A workout runs already: resume it or end it. -->
        <section v-if="blocked" class="frame-card wm-stage" role="group" aria-labelledby="wm-blocked-title">
            <h2 id="wm-blocked-title" class="wm-name">{{ t('c_personal.wkt_one_live') }}</h2>
            <p class="wm-line">{{ blocked.session.day_name }}<template v-if="blocked.session.program_name"> · {{ blocked.session.program_name }}</template></p>
            <Btn variant="primary" class="wm-main" @click="resumeBlocked"><Icon name="play" />{{ t('c_personal.wkt_resume_it') }}</Btn>
            <div class="wm-more">
                <Btn variant="secondary" class="wm-btn" :disabled="busy" @click="endBlocked"><Icon name="flag" />{{ t('c_personal.wkt_end_it') }}</Btn>
            </div>
        </section>

        <!-- The live workout -->
        <div v-if="live" class="wm-live">
            <!-- The one clock of the page. It stands in the top corner beside the exercise, stays there while the
                 page moves, and stays after the end of the rest until the next set is done. -->
            <div v-if="clock" class="wm-clock-line">
                <div class="wm-clock" :class="{ 'wm-work': clock.kind === 'work' }" :data-clock="clock.kind" role="timer" :aria-label="clock.label">
                    <p class="wm-clock-kind"><Icon :name="clock.icon" />{{ clock.title }}</p>
                    <p class="wm-clock-left">{{ formatLeft(clock.left) }}</p>
                    <p v-if="clock.kind !== 'work' && live.current" class="wm-clock-then">{{ t('c_personal.wkt_then', { name: live.current.name }) }}</p>
                </div>
            </div>
            <p class="sr-only" role="status">{{ clock?.kind === 'over' ? clock.title : '' }}</p>
            <section class="frame-card wm-stage" :class="{ 'wm-beside': clock }" aria-live="polite" aria-labelledby="wm-now">
                <p class="wm-line wm-day">{{ live.session.day_name }}<template v-if="live.session.program_name"> · {{ live.session.program_name }}</template></p>
                <p v-if="live.paused" class="frame-chip frame-chip--warn wm-state" role="status"><Icon name="clock" />{{ t('c_personal.wkt_paused') }}</p>

                <p v-if="partner && !live.plan_done" class="frame-chip wm-state wm-turn" :class="partner.turn ? 'frame-chip--info' : 'frame-chip--ok'" role="status"><Icon name="users" />{{ partner.turn ? t('c_me_workouts.turn_of', { name: partner.name }) : t('c_me_workouts.turn_yours') }}</p>
                <p v-if="live.rounds > 1 && !live.plan_done" class="wm-line wm-round">{{ t('c_me_workouts.round_of', { n: live.round, of: live.rounds }) }}</p>

                <template v-if="live.plan_done">
                    <h2 id="wm-now" class="wm-name">{{ t('c_personal.wkt_all_done') }}</h2>
                    <p class="wm-line">{{ t('c_personal.wkt_all_done_hint') }}</p>
                </template>
                <template v-else-if="live.current">
                    <h2 id="wm-now" class="wm-name">{{ live.current.name }}</h2>
                    <p class="wm-set">{{ live.current.sets ? t('c_personal.wkt_set_of', { n: live.set, of: live.current.sets }) : t('c_personal.wkt_set_n', { n: live.set }) }}<span v-if="target(live.current)" class="wm-set-of"> · {{ target(live.current) }}</span></p>
                    <p v-if="live.current.last" class="wm-line wm-last">{{ lastText(live.current.last) }}<template v-if="live.current.last.best_kg !== null"> · {{ t('c_me_workouts.best', { weight: kgText(live.current.last.best_kg) }) }}</template></p>
                    <p v-else class="wm-note wm-last">{{ t('c_me_workouts.first_time') }}</p>
                    <p v-if="live.current.note" class="wm-note wm-tip">{{ live.current.note }}</p>
                </template>
                <template v-else>
                    <h2 id="wm-now" class="wm-name">{{ t('c_me_workouts.free_title') }}</h2>
                    <p class="wm-line">{{ t('c_personal.wkt_free_hint') }}</p>
                </template>

                <!-- A free workout needs the name of the exercise before the first set. -->
                <div v-if="canChange && freeWorkout && !live.plan_done" class="wm-fields">
                    <Field :label="t('c_personal.wkt_exercise')">
                        <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input wm-input" maxlength="120"></template>
                    </Field>
                </div>

                <template v-if="canChange && mainAct">
                    <Btn ref="doneBtn" variant="primary" class="wm-main" :disabled="busy" @click="step(mainAct.step)">
                        <Icon :name="mainAct.icon" />{{ mainAct.label }}
                    </Btn>
                    <p v-if="mainAct.step === 'done' && phase !== 'work' && willRecord" class="wm-note">{{ t('c_me_workouts.will_record', { what: willRecord }) }}</p>
                    <p v-if="mainAct.step === 'start'" class="wm-note">{{ t('c_me_workouts.timed_hint') }}</p>
                </template>

                <!-- How the exercise goes, and the muscles it works. -->
                <div v-if="pictures" class="wm-pics" aria-live="off">
                    <ExerciseMotion :slug="live.current.slug" :name="live.current.name" />
                    <MuscleMap v-if="showsMuscles" :muscles="live.current.muscles" />
                </div>
                <p v-if="live.current?.how && !live.plan_done" class="wm-note">{{ live.current.how }}</p>

                <!-- The reps and weight of this set, behind one button so the screen keeps one action. -->
                <div v-if="canChange && !live.plan_done && !live.paused && !live.timed" class="wm-change">
                    <Btn v-if="!editing" variant="ghost" class="wm-btn" @click="editing = true"><Icon name="sliders" />{{ t('c_me_workouts.change_set') }}</Btn>
                    <div v-else class="wm-fields">
                        <Field :label="t('c_personal.wkt_reps_done')">
                            <template #control="{ id }"><input :id="id" v-model="form.reps" type="number" min="0" max="1000" inputmode="numeric" class="field-input wm-input"></template>
                        </Field>
                        <Field :label="isImperial() ? t('c_personal.wkt_weight_lb') : t('c_personal.wkt_weight')">
                            <template #control="{ id }"><WeightInput :id="id" :label="isImperial() ? t('c_personal.wkt_weight_lb') : t('c_personal.wkt_weight')" v-model="form.weight_kg" class="field-input wm-input" /></template>
                        </Field>
                        <Btn variant="secondary" class="wm-btn" @click="editing = false"><Icon name="check" />{{ t('c_me_workouts.change_done') }}</Btn>
                    </div>
                </div>

                <div v-if="canChange" class="wm-more" data-wm-row role="group" :aria-label="t('c_me_workouts.other_steps')">
                    <Btn variant="secondary" class="wm-btn" :disabled="busy || freeWorkout || live.index === 0" @click="step('back')"><Icon name="arrow-left" />{{ t('c_personal.wkt_back') }}</Btn>
                    <Btn variant="secondary" class="wm-btn" :disabled="busy || freeWorkout || live.plan_done" @click="step('next')">{{ t('c_personal.wkt_next') }}<Icon name="arrow-right" /></Btn>
                    <Btn v-if="!live.paused" variant="secondary" class="wm-btn" :disabled="busy" @click="step('pause')"><Icon name="clock" />{{ t('c_personal.wkt_pause') }}</Btn>
                    <Btn v-if="!live.plan_done" variant="secondary" class="wm-btn" :disabled="busy" @click="step('end')"><Icon name="flag" />{{ t('c_personal.wkt_end') }}</Btn>
                    <Btn v-if="partner" variant="secondary" class="wm-btn" :disabled="busy" @click="setPartner('')"><Icon name="user" />{{ t('c_me_workouts.one_player') }}</Btn>
                    <Btn v-else-if="!live.plan_done" variant="secondary" class="wm-btn" :disabled="busy" @click="asksPartner = !asksPartner"><Icon name="users" />{{ t('c_me_workouts.two_players') }}</Btn>
                </div>
                <form v-if="canChange && asksPartner && !partner" class="wm-fields" @submit.prevent="setPartner(partnerName)">
                    <Field :label="t('c_me_workouts.partner_name')">
                        <template #control="{ id }"><input :id="id" v-model="partnerName" class="field-input wm-input" maxlength="40" required></template>
                    </Field>
                    <Btn type="submit" variant="primary" class="wm-btn" :disabled="busy || !partnerName.trim()"><Icon name="users" />{{ t('c_me_workouts.partner_start') }}</Btn>
                </form>
                <p v-if="partner?.sets.length" class="wm-line wm-then">{{ t('c_me_workouts.partner_did', { name: partner.name, what: setsText(partner.sets.filter(s => s.name === live.current?.name)) || t('c_me_workouts.partner_none') }) }}</p>
                <p v-if="live.next_name && !live.plan_done" class="wm-line wm-then">{{ t('c_personal.wkt_next_up', { name: live.next_name }) }}</p>
                <CheckboxField v-model="cuesOn">{{ t('c_me_workouts.speak_cues') }}</CheckboxField>
                <p v-if="canChange" class="wm-note tv-keys">{{ t('c_personal.wkt_keys_hint') }} {{ t('c_me_workouts.keys_row_hint') }}</p>
            </section>

            <div class="wm-under">
            <SoundNow />
            <section v-if="list.length" class="frame-card wm-list" aria-labelledby="wm-list">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="wm-list">{{ t('c_me_workouts.list_title') }}</h2><span class="wm-count">{{ t('c_me_workouts.sets_today', { n: setsToday }) }}</span></div>
                <ol class="frame-list">
                    <li v-for="(e, i) in list" :key="i" class="wm-item" :data-place="e.place" :aria-current="e.place === 'now' ? 'step' : undefined">
                        <p class="wm-item-name"><Icon :name="PLACE[e.place]" size="sm" /><span>{{ e.name }}</span><span class="sr-only">{{ t(`c_me_workouts.place_${e.place}`) }}</span></p>
                        <p v-if="e.done.length" class="wm-item-done">{{ setsText(e.done) }}</p>
                        <p v-if="e.place === 'next' && e.sets && !e.done.length" class="wm-item-plan">{{ setsText(Array(e.sets * live.rounds).fill({ reps: e.reps, weight_kg: e.weight_kg, seconds: e.seconds })) }}</p>
                        <p v-else-if="e.place !== 'done' && e.sets && e.done.length < e.sets * live.rounds" class="wm-item-plan">{{ t('c_me_workouts.plan_sets', { n: e.sets * live.rounds - e.done.length }) }}</p>
                        <p v-if="e.last && e.place === 'next'" class="wm-item-plan wm-item-last">{{ lastText(e.last) }}</p>
                    </li>
                </ol>
            </section>
            </div>

            <a v-if="shortHead" href="/workspace/workouts" class="btn btn--ghost wm-to-list"><Icon name="list-checks" size="sm" />{{ t('c_personal.wkt_to_workouts') }}</a>
        </div>

        <!-- No workout runs: start one. One choice a screen: a program, then its day. -->
        <section v-else-if="loaded && st.ready && !blocked" class="frame-card" aria-labelledby="wm-start">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="play" size="sm" /></span><h2 id="wm-start">{{ program ? program.name : t('c_personal.wkt_start_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.wkt_private') }}</p>
            <template v-if="program">
                <EmptyState v-if="!program.days?.length" icon="list-checks" :title="t('c_me_workouts.no_days_title')" :body="t('c_me_workouts.no_days_body')">
                    <a href="/workspace/workouts" class="btn btn--ghost btn--sm">{{ t('c_personal.wkt_to_workouts') }}</a>
                </EmptyState>
                <ul v-else class="frame-list wm-choices">
                    <li v-for="d in program.days" :key="d.id" class="frame-row">
                        <Btn variant="primary" class="wm-choice" :disabled="busy || !canChange" @click="start({ program_id: program.id, day_id: d.id })"><Icon name="play" />{{ t('c_personal.wkt_start_day', { name: d.name }) }}</Btn>
                    </li>
                </ul>
                <div class="frame-card-foot"><Btn variant="secondary" class="wm-btn" @click="program = null"><Icon name="arrow-left" />{{ t('c_personal.wkt_other_program') }}</Btn></div>
            </template>
            <template v-else>
                <EmptyState v-if="!st.programs.length" icon="list-checks" :title="t('c_me_workouts.no_programs_title')" :body="t('c_personal.wkt_no_programs')">
                    <a href="/workspace/workouts" class="btn btn--ghost btn--sm">{{ t('c_me_workouts.write_program') }}</a>
                </EmptyState>
                <ul v-else class="frame-list wm-choices">
                    <li v-for="p in st.programs" :key="p.id" class="frame-row">
                        <Btn variant="secondary" class="wm-choice" :disabled="busy" @click="openProgram(p.id)"><Icon name="list-checks" />{{ p.name }}<Icon name="chevron-right" /></Btn>
                    </li>
                </ul>
                <form class="wm-free" @submit.prevent="start({ name: freeName })">
                    <Field :label="t('c_personal.wkt_free_name')">
                        <template #control="{ id }"><input :id="id" v-model="freeName" class="field-input wm-input" maxlength="80"></template>
                    </Field>
                    <Btn type="submit" variant="secondary" class="wm-btn" :disabled="busy || !canChange"><Icon name="play" />{{ t('c_personal.wkt_start_free') }}</Btn>
                </form>
            </template>
        </section>
    </MePage>
</template>

<style scoped>
/* Read at arm's length and across a room: the type grows with the screen, from tokens only. */
.wm-msg { justify-self: start; font-size: var(--text-lg); }
.wm-stage, .wm-clock-line { --wm-top: calc(var(--frame-head-h, 0rem) + var(--space-3)); }
[data-screen="tv"] .wm-stage, [data-screen="tv"] .wm-clock-line { --wm-top: var(--space-4); } /* the head of a TV moves away with the page */
.wm-stage { scroll-margin-block-start: var(--wm-top); display: grid; gap: var(--space-4); justify-items: center; text-align: center; padding-block: var(--space-6); }
.wm-line { margin: 0; font-size: var(--text-xl); overflow-wrap: anywhere; }
.wm-note { margin: 0; font-size: var(--text-lg); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.wm-name { margin: 0; font-size: var(--text-5xl); line-height: 1.1; overflow-wrap: anywhere; }
.wm-set { margin: 0; font-size: var(--text-4xl); font-weight: 700; }
.wm-state { font-size: var(--text-xl); padding: var(--space-1) var(--space-4); }
/* A wide screen has the exercise on one side, and the clock over the list of the workout on the other. */
.wm-live { --wm-pic: 15rem; display: grid; grid-template-columns: minmax(0, 1fr) var(--wm-side, 19rem); grid-template-rows: auto 1fr; gap: var(--space-4); align-items: start; }
.wm-stage { grid-column: 1; grid-row: 1 / span 2; }
.wm-clock-line { grid-column: 2; grid-row: 1; position: sticky; inset-block-start: var(--wm-top); z-index: 20; }
.wm-under { grid-column: 2; grid-row: 2; display: grid; gap: var(--space-4); align-content: start; min-inline-size: 0; }
.wm-to-list { grid-column: 1 / -1; }
.wm-last { font-weight: 600; }
.wm-set-of { font-weight: 400; }
.wm-pics { inline-size: 100%; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); gap: var(--space-4); align-items: start; justify-items: center; }
.wm-pics > :deep(figure) { inline-size: 100%; }
.wm-count { margin-inline-start: auto; color: var(--gov-fg-muted); }
.wm-item { display: flex; flex-wrap: wrap; justify-content: space-between; column-gap: var(--space-3); padding: var(--space-1) var(--space-3); border-inline-start: 4px solid var(--gov-border-strong); margin-block-end: var(--space-2); }
.wm-item p { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.wm-item .wm-item-name { display: flex; align-items: center; gap: var(--space-2); font-weight: 700; }
.wm-item .wm-item-last { flex-basis: 100%; font-size: var(--text-sm); }
.wm-item-plan { color: var(--gov-fg-muted); }
.wm-item[data-place="now"] .wm-item-name { flex-basis: 100%; font-size: var(--text-lg); }
.wm-item[data-place="now"] { border-color: var(--status-danger); background: color-mix(in oklch, var(--status-danger) 14%, transparent); }
.wm-item[data-place="done"] { border-color: var(--status-success); }
.wm-clock { margin: 3px; display: grid; gap: var(--space-1); justify-items: center; text-align: center; padding: var(--space-3) var(--space-4);
    border: 3px solid var(--gov-bg); border-radius: var(--radius-xl); background: var(--status-danger); color: var(--gov-bg); box-shadow: 0 0 0 3px var(--status-danger); }
.wm-clock.wm-work { background: var(--status-success); box-shadow: 0 0 0 3px var(--status-success); }
.wm-clock p { margin: 0; overflow-wrap: anywhere; }
.wm-clock-kind { display: flex; align-items: center; gap: var(--space-2); font-size: var(--text-xl); font-weight: 700; }
.wm-clock-then { font-size: var(--text-lg); font-weight: 600; }
.wm-round { font-weight: 700; }
.wm-clock .wm-clock-left { font-size: var(--text-6xl); font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1; }
/* The one main action: wide, tall, the first thing a thumb or a remote reaches. */
.btn.wm-main { inline-size: min(100%, 36rem); min-block-size: calc(var(--frame-target, 2.75rem) * 2); font-size: var(--text-3xl); justify-content: center; gap: var(--space-3); }
.btn.wm-btn { min-block-size: calc(var(--frame-target, 2.75rem) * 1.3); font-size: var(--text-xl); gap: var(--space-2); }
.wm-more { display: flex; flex-wrap: wrap; gap: var(--space-3); justify-content: center; }
.wm-change { display: grid; justify-items: center; }
.wm-fields { display: flex; flex-wrap: wrap; gap: var(--space-3); justify-content: center; align-items: flex-end; text-align: start; }
.wm-fields :deep(label) { font-size: var(--text-lg); }
.field-input.wm-input { font-size: var(--text-xl); min-block-size: calc(var(--frame-target, 2.75rem) * 1.3); max-inline-size: 14rem; }
.wm-choices .frame-row { border: 0; padding-block: var(--space-1); }
.btn.wm-choice { inline-size: 100%; justify-content: flex-start; min-block-size: calc(var(--frame-target, 2.75rem) * 1.5); font-size: var(--text-xl); gap: var(--space-3); white-space: normal; text-align: start; }
.wm-free { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: flex-end; margin-block-start: var(--space-4); }
/* The remote keys line is for a TV and a keyboard; a phone hides it. */
@media (max-width: 40rem) {
  .tv-keys { display: none; }
  .wm-name { font-size: var(--text-4xl); }
  .wm-set { font-size: var(--text-3xl); }
  .btn.wm-main { inline-size: 100%; font-size: var(--text-2xl); }
  .wm-more .btn.wm-btn { flex: 1 1 40%; justify-content: center; }
}
/* A phone held at arm's length: tight gaps, so the countdown and the main button fit the first screen. */
[data-device="phone"] .wm-stage { gap: var(--space-2); padding-block: var(--space-3); }
/* On a narrow screen the clock is one bar over the exercise, and it stays at the top while the page moves. */
@media (max-width: 64rem) {
  .wm-live { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; }
  .wm-live > * { grid-column: 1; grid-row: auto; }
  .wm-clock { grid-template-columns: 1fr auto; align-items: center; justify-items: start; text-align: start; padding-block: var(--space-2); }
  .wm-clock-then { display: none; } /* the name stands under the bar */
  .wm-clock .wm-clock-left { grid-column: 2; }
  .wm-stage.wm-beside { scroll-margin-block-start: calc(var(--wm-top) + 6.5rem); } /* room for the bar of the clock */
}
[data-device="phone"] .wm-line { font-size: var(--text-lg); }
[data-device="phone"] .wm-state { font-size: var(--text-lg); }
.wm-to-list { justify-self: center; }
[data-screen="tv"] .wm-name { font-size: var(--text-5xl); }
@media (min-width: 64.01rem) {
  /* A wide screen shows the exercise, its pictures and the main button together. The words and the other steps follow. */
  .wm-live { --wm-pic: min(15rem, 29vh); }
  .wm-stage { gap: var(--space-3); padding-block: var(--space-4); }
  .wm-stage > * { order: 3; }
  .wm-stage > .wm-line, .wm-stage > .wm-name, .wm-stage > .wm-set, .wm-stage > .wm-state, .wm-stage > .wm-last, .wm-stage > .wm-tip { order: 1; }
  .wm-stage > .wm-pics { order: 2; grid-template-columns: 2fr 3fr; gap: var(--space-2) var(--space-4); }
  .wm-stage > .wm-then { order: 3; }
  .wm-stage > .wm-day { order: 4; }
  .wm-name { font-size: var(--text-4xl); }
  .wm-set { font-size: var(--text-3xl); }
  .wm-last { font-size: var(--text-lg); }
  .btn.wm-main { min-block-size: calc(var(--frame-target, 2.75rem) * 1.5); }
  [data-screen="tv"] .wm-live { --wm-side: 24rem; }
  [data-screen="tv"] .wm-name { font-size: var(--text-4xl); }
  [data-screen="tv"] .wm-clock .wm-clock-left { font-size: calc(var(--text-6xl) * 1.3); }
}
@media (min-width: 64.01rem) {
  .wm-list { padding-block: var(--space-3); gap: var(--space-2); }
  .wm-list .frame-list { gap: var(--space-1); }
  .wm-item[data-place="done"] { padding-block: 0; }
}
</style>

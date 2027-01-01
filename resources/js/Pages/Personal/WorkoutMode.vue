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
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { clockOffset, formatLeft } from '@/lib/timerClock.js';
import { CUES_KEY, cueFor, keyStep, lastSeconds, phaseOf, restLeft, rowTarget, setsOf, speaksCues, viewOf } from '@/lib/workoutMode.js';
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
const resting = computed(() => !!live.value?.rest && !live.value.work && (live.value.rest.paused || rest.value > 0));
/* Workout routines: the phase of the step, the work count down, and the spoken change. */
const phase = computed(() => phaseOf(live.value, now.value, offset.value));
const work = computed(() => (live.value?.work ? restLeft(live.value.work, now.value, offset.value) : 0));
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
const doneSets = computed(() => setsOf(live.value));
const { isPhone } = useDeviceMode();
const onPhone = computed(() => isPhone.value && !!live.value); // the short head of a phone during a workout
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
        lastRev = next.rev;
        const c = next.current || {};
        form.value = { reps: c.reps ?? '', weight_kg: c.weight_kg ?? '', name: freeWorkout.value ? (c.name || form.value.name) : '' };
        editing.value = false;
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
    await nextTick();
    mainBtn()?.focus();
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
    mainBtn()?.focus();
});
const resumeBlocked = () => { take(blocked.value); blocked.value = null; nextTick(() => mainBtn()?.focus()); };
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

/* The page shows the rest large, so the strip of small count downs leaves that timer out. */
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
    quiet(load).then(() => nextTick(() => mainBtn()?.focus()));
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
const setLine = s => [s.reps !== null ? t('c_personal.wkt_reps_n', { n: s.reps }) : '', s.weight_kg !== null ? kgText(s.weight_kg) : '',
    s.seconds !== null ? t('c_personal.wkt_seconds_n', { n: s.seconds }) : ''].filter(Boolean).join(' · ');
</script>

<template>
    <MePage page="workspace-workout-mode" compact>
        <template v-if="!onPhone" #intro>{{ t('c_me_workouts.mode_intro') }}</template>
        <template v-if="!onPhone" #actions>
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
        <template v-if="live">
            <section class="frame-card wm-stage" aria-live="polite" aria-labelledby="wm-now">
                <p class="wm-line">{{ live.session.day_name }}<template v-if="live.session.program_name"> · {{ live.session.program_name }}</template></p>
                <p v-if="live.paused" class="frame-chip frame-chip--warn wm-state" role="status"><Icon name="clock" />{{ t('c_personal.wkt_paused') }}</p>

                <p v-if="live.rounds > 1 && !live.plan_done" class="wm-line wm-round">{{ t('c_me_workouts.round_of', { n: live.round, of: live.rounds }) }}</p>

                <div v-if="live.work" class="wm-rest wm-work" role="timer" :aria-label="t('c_me_workouts.work_label')">
                    <p class="frame-chip frame-chip--ok wm-state"><Icon name="play" />{{ t('c_me_workouts.work') }}</p>
                    <p class="wm-rest-left">{{ formatLeft(work) }}</p>
                </div>

                <div v-if="resting" class="wm-rest" role="timer" :aria-label="t('c_personal.wkt_rest_label')">
                    <p class="frame-chip frame-chip--info wm-state"><Icon name="clock" />{{ t('c_personal.wkt_rest') }}</p>
                    <p class="wm-rest-left">{{ formatLeft(rest) }}</p>
                    <p v-if="live.current" class="wm-line">{{ t('c_personal.wkt_then', { name: live.current.name }) }}</p>
                </div>

                <template v-if="live.plan_done">
                    <h2 id="wm-now" class="wm-name">{{ t('c_personal.wkt_all_done') }}</h2>
                    <p class="wm-line">{{ t('c_personal.wkt_all_done_hint') }}</p>
                </template>
                <template v-else-if="live.current">
                    <h2 id="wm-now" class="wm-name">{{ live.current.name }}</h2>
                    <p class="wm-set">{{ live.current.sets ? t('c_personal.wkt_set_of', { n: live.set, of: live.current.sets }) : t('c_personal.wkt_set_n', { n: live.set }) }}</p>
                    <p v-if="target(live.current)" class="wm-line">{{ target(live.current) }}</p>
                    <p v-if="live.current.note" class="wm-note">{{ live.current.note }}</p>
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

                <!-- The reps and weight of this set, behind one button so the screen keeps one action. -->
                <div v-if="canChange && !live.plan_done && !live.paused && !live.timed" class="wm-change">
                    <Btn v-if="!editing" variant="ghost" class="wm-btn" @click="editing = true"><Icon name="sliders" />{{ t('c_me_workouts.change_set') }}</Btn>
                    <div v-else class="wm-fields">
                        <Field :label="t('c_personal.wkt_reps_done')">
                            <template #control="{ id }"><input :id="id" v-model="form.reps" type="number" min="0" max="1000" inputmode="numeric" class="field-input wm-input"></template>
                        </Field>
                        <Field :label="isImperial() ? t('c_personal.wkt_weight_lb') : t('c_personal.wkt_weight')">
                            <template #control="{ id }"><WeightInput :id="id" v-model="form.weight_kg" class="wm-input" /></template>
                        </Field>
                        <Btn variant="secondary" class="wm-btn" @click="editing = false"><Icon name="check" />{{ t('c_me_workouts.change_done') }}</Btn>
                    </div>
                </div>

                <div v-if="canChange" class="wm-more" data-wm-row role="group" :aria-label="t('c_me_workouts.other_steps')">
                    <Btn variant="secondary" class="wm-btn" :disabled="busy || freeWorkout || live.index === 0" @click="step('back')"><Icon name="arrow-left" />{{ t('c_personal.wkt_back') }}</Btn>
                    <Btn variant="secondary" class="wm-btn" :disabled="busy || freeWorkout || live.plan_done" @click="step('next')">{{ t('c_personal.wkt_next') }}<Icon name="arrow-right" /></Btn>
                    <Btn v-if="!live.paused" variant="secondary" class="wm-btn" :disabled="busy" @click="step('pause')"><Icon name="clock" />{{ t('c_personal.wkt_pause') }}</Btn>
                    <Btn v-if="!live.plan_done" variant="secondary" class="wm-btn" :disabled="busy" @click="step('end')"><Icon name="flag" />{{ t('c_personal.wkt_end') }}</Btn>
                </div>
                <p v-if="live.next_name && !live.plan_done" class="wm-line">{{ t('c_personal.wkt_next_up', { name: live.next_name }) }}</p>
                <CheckboxField v-model="cuesOn">{{ t('c_me_workouts.speak_cues') }}</CheckboxField>
                <p v-if="canChange" class="wm-note tv-keys">{{ t('c_personal.wkt_keys_hint') }} {{ t('c_me_workouts.keys_row_hint') }}</p>
            </section>

            <section v-if="doneSets.length" class="frame-card" aria-labelledby="wm-sets">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="check" size="sm" /></span><h2 id="wm-sets">{{ t('c_personal.wkt_sets_done') }}</h2></div>
                <ol class="frame-list">
                    <li v-for="s in doneSets" :key="s.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.wkt_set_n', { n: s.set_number }) }}</span><span v-if="setLine(s)" class="frame-row-s">{{ setLine(s) }}</span></span>
                        <span class="frame-row-end"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me_workouts.set_recorded') }}</span></span>
                    </li>
                </ol>
            </section>

            <a v-if="onPhone" href="/workspace/workouts" class="btn btn--ghost wm-to-list"><Icon name="list-checks" size="sm" />{{ t('c_personal.wkt_to_workouts') }}</a>
        </template>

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
.wm-stage { display: grid; gap: var(--space-4); justify-items: center; text-align: center; padding-block: var(--space-6); }
.wm-line { margin: 0; font-size: var(--text-xl); overflow-wrap: anywhere; }
.wm-note { margin: 0; font-size: var(--text-lg); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.wm-name { margin: 0; font-size: var(--text-5xl); line-height: 1.1; overflow-wrap: anywhere; }
.wm-set { margin: 0; font-size: var(--text-4xl); font-weight: 700; }
.wm-state { font-size: var(--text-xl); padding: var(--space-1) var(--space-4); }
.wm-rest { display: grid; gap: var(--space-2); justify-items: center; padding: var(--space-4) var(--space-6); border: var(--space-1) solid var(--status-info); border-radius: var(--radius-xl); }
.wm-work { border-color: var(--status-success); }
.wm-round { font-weight: 700; }
.wm-rest-left { margin: 0; font-size: var(--text-6xl); font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1; }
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
[data-device="phone"] .wm-rest { gap: 0; inline-size: 100%; padding: var(--space-2) var(--space-4) var(--space-3); }
[data-device="phone"] .wm-line { font-size: var(--text-lg); }
[data-device="phone"] .wm-state { font-size: var(--text-lg); }
.wm-to-list { justify-self: center; }
[data-screen="tv"] .wm-name { font-size: var(--text-6xl); }
[data-screen="tv"] .wm-rest-left { font-size: calc(var(--text-6xl) * 1.6); }
</style>

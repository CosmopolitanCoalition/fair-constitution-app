<script setup>
/**
 * Lane workout-model (W-0625, W-0626, W-0627): the workouts page.
 *
 * A person writes programs by hand, copies one, saves one to a file and reads a file back in,
 * and chooses who sees a program with the "Who can see this" control. A person who sees a program
 * starts a day of it. The running workout records sets. The exercise list holds plain facts and a
 * link field: the person pastes the address of a public video, and the link opens in a new tab.
 * Sessions and sets are the person's own. The server decides who sees what.
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import WeightInput from '@/Components/Ui/WeightInput.vue';
import { isImperial, weightShown } from '@/lib/units.js';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { csrfFetch } from '@/lib/csrf';
import { videoLink, programsAfterChange } from '@/lib/workoutMode.js';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import { listText } from '@/lib/listText.js';

const { t, locale } = useI18n();
const st = ref({ exercises: [], programs: [], history: [], running: null, can_change: true });
const error = ref(''), notice = ref(''), busy = ref(false);
const canChange = computed(() => st.value.can_change !== false);

const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };
async function api(path, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(path, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        : await csrfFetch(path, { method, headers: body instanceof FormData ? { Accept: 'application/json' } : JSON_HEAD, body: body instanceof FormData ? body : (body ? JSON.stringify(body) : null) }, t);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.wkm_failed'));
    return j;
}
async function act(fn, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const load = () => act(async () => { st.value = await api('/workspace/workouts/state'); });
const reload = async () => { st.value = await api('/workspace/workouts/state'); };

/* ── Programs ─────────────────────────────────────────────────────────────────────────────── */
const open = ref(null); // the program read from the server
const edit = ref(null); // the program being written
const blankExercise = () => ({ exercise_id: '', name: '', sets: 3, reps: 10, weight_kg: null, seconds: null, rest_seconds: 60, note: '' });
const newProgram = () => { open.value = null; edit.value = { id: null, name: '', description: '', days: [{ name: t('c_personal.wkm_day_n', { n: 1 }), rounds: 1, exercises: [blankExercise()] }] }; };
const openProgram = id => act(async () => { open.value = (await api(`/workspace/workouts/programs/${id}`)).program; edit.value = null; goTo('wkm-open'); });
const editProgram = () => { edit.value = JSON.parse(JSON.stringify(open.value)); goTo('wkm-edit'); };
const addDay = () => edit.value.days.push({ name: t('c_personal.wkm_day_n', { n: edit.value.days.length + 1 }), rounds: 1, exercises: [] });
const dropDay = i => edit.value.days.splice(i, 1);
const addExercise = day => day.exercises.push(blankExercise());
const dropExercise = (day, i) => day.exercises.splice(i, 1);
function move(list, i, by) {
    const j = i + by;
    if (j < 0 || j >= list.length) return;
    [list[i], list[j]] = [list[j], list[i]];
}
/* A name picked from the list links the row to that entry. A typed name the list does not hold stays a name. */
function pickName(row) {
    const hit = st.value.exercises.find(x => x.name.toLowerCase() === (row.name || '').trim().toLowerCase());
    row.exercise_id = hit ? hit.id : '';
}
const num = v => (v === '' || v === null || v === undefined ? null : Number(v));
function payload(p) {
    return {
        name: p.name, description: p.description || '',
        days: p.days.map(d => ({ name: d.name, rounds: num(d.rounds) ?? 1, exercises: d.exercises.map(e => ({
            exercise_id: e.exercise_id || null, name: e.name, sets: num(e.sets) ?? 1, reps: num(e.reps), weight_kg: num(e.weight_kg),
            seconds: num(e.seconds), rest_seconds: num(e.rest_seconds), note: e.note || '',
        })) })),
    };
}
const saveProgram = () => act(async () => {
    const p = edit.value;
    const res = p.id ? await api(`/workspace/workouts/programs/${p.id}`, 'PUT', payload(p)) : await api('/workspace/workouts/programs', 'POST', payload(p));
    open.value = res.program; edit.value = null;
    await reload();
}, t('c_personal.wkm_saved'));
const copyProgram = id => act(async () => { open.value = (await api(`/workspace/workouts/programs/${id}/copy`, 'POST')).program; await reload(); }, t('c_personal.wkm_copied'));
const deleteProgram = p => {
    if (!window.confirm(t('c_personal.wkm_delete_confirm', { name: p.name }))) return;
    act(async () => { await api(`/workspace/workouts/programs/${p.id}`, 'DELETE'); open.value = null; await reload(); }, t('c_personal.wkm_deleted'));
};
const exportUrl = id => `/workspace/workouts/programs/${id}/export`;
const importFile = ref(null);
const importProgram = () => act(async () => {
    const f = importFile.value?.files?.[0];
    if (!f) throw new Error(t('c_personal.wkm_pick_file'));
    if (f.size > 65536) throw new Error(t('c_personal.wkm_file_too_large'));
    const fd = new FormData();
    fd.append('file', f);
    open.value = (await api('/workspace/workouts/programs/import', 'POST', fd)).program;
    importFile.value.value = '';
    await reload();
}, t('c_personal.wkm_imported'));

/* ── The running workout ──────────────────────────────────────────────────────────────────── */
const startDay = (programId, dayId) => act(async () => { await api('/workspace/workouts/sessions', 'POST', { program_id: programId, day_id: dayId }); await reload(); }, t('c_personal.wkm_started'));
const freeName = ref('');
const startFree = () => act(async () => { await api('/workspace/workouts/sessions', 'POST', { name: freeName.value }); freeName.value = ''; await reload(); }, t('c_personal.wkm_started'));
const setForm = ref({ name: '', reps: '', weight_kg: '', seconds: '' });
const recordSet = () => act(async () => {
    const f = setForm.value;
    const hit = st.value.exercises.find(x => x.name.toLowerCase() === f.name.trim().toLowerCase());
    const res = await api(`/workspace/workouts/sessions/${st.value.running.id}/sets`, 'POST',
        { exercise_id: hit ? hit.id : null, name: f.name, reps: num(f.reps), weight_kg: num(f.weight_kg), seconds: num(f.seconds) });
    st.value.running = res.session;
}, t('c_personal.wkm_set_saved'));
const finish = state => act(async () => { await api(`/workspace/workouts/sessions/${st.value.running.id}/finish`, 'POST', { state }); await reload(); }, t('c_personal.wkm_finished'));

/* ── History ──────────────────────────────────────────────────────────────────────────────── */
const past = ref(null);
const openSession = id => act(async () => { past.value = (await api(`/workspace/workouts/sessions/${id}`)).session; goTo('wkm-past'); });
const deleteSession = s => {
    if (!window.confirm(t('c_personal.wkm_session_delete_confirm'))) return;
    act(async () => { await api(`/workspace/workouts/sessions/${s.id}`, 'DELETE'); past.value = null; await reload(); }, t('c_personal.wkm_deleted'));
};

/* ── The exercise list ────────────────────────────────────────────────────────────────────── */
const q = ref('');
const shown = computed(() => {
    const w = q.value.trim().toLowerCase();
    return w ? st.value.exercises.filter(x => `${x.name} ${x.muscles} ${x.equipment}`.toLowerCase().includes(w)) : st.value.exercises;
});
const linkDraft = ref({});
const saveLink = x => act(async () => {
    const res = await api(`/workspace/workouts/exercises/${x.id}/link`, 'PUT', { url: (linkDraft.value[x.id] ?? '').trim() || null });
    Object.assign(x, res.exercise);
    delete linkDraft.value[x.id];
}, t('c_personal.wkm_saved'));
const newEx = ref({ name: '', muscles: '', equipment: '', measure: 'reps', description: '' });
const addOwn = () => act(async () => {
    await api('/workspace/workouts/exercises', 'POST', newEx.value);
    newEx.value = { name: '', muscles: '', equipment: '', measure: 'reps', description: '' };
    await reload();
}, t('c_personal.wkm_saved'));
const dropOwn = x => {
    if (!window.confirm(t('c_personal.wkm_exercise_delete_confirm', { name: x.name }))) return;
    act(async () => { await api(`/workspace/workouts/exercises/${x.id}`, 'DELETE'); await reload(); }, t('c_personal.wkm_deleted'));
};
/* Only an http or https address is shown as a link. The server checks the same. */
const safeLink = videoLink;

const kgText = kg => (isImperial() ? t('c_personal.wkm_plan_lb', { n: weightShown(kg) }) : t('c_personal.wkm_plan_kg', { n: kg }));
const plan = e => listText([
    t('c_personal.wkm_plan_sets', { n: e.sets }),
    e.reps !== null ? t('c_personal.wkm_plan_reps', { n: e.reps }) : null,
    e.weight_kg !== null ? kgText(e.weight_kg) : null,
    e.seconds !== null ? t('c_personal.wkm_plan_seconds', { n: e.seconds }) : null,
    e.rest_seconds !== null ? t('c_personal.wkm_plan_rest', { n: e.rest_seconds }) : null,
].filter(Boolean));
const when = s => (s ? new Date(s).toLocaleString(locale.value || undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '');
const stateWord = s => t(`c_personal.wkm_state_${s}`);
// Lane R1c: each state has a mark and a word, never a colour alone.
const STATE_LOOK = { running: ['frame-chip--info', 'play'], done: ['frame-chip--ok', 'check'], stopped: ['frame-chip--muted', 'x'] };
const stateLook = s => STATE_LOOK[s] ?? ['frame-chip--muted', 'info'];
const setText = s => [t('c_personal.wkm_set_n', { n: s.set_number }), s.reps !== null ? t('c_personal.wkm_plan_reps', { n: s.reps }) : null,
    s.weight_kg !== null ? kgText(s.weight_kg) : null, s.seconds !== null ? t('c_personal.wkm_plan_seconds', { n: s.seconds }) : null].filter(Boolean).join(' · ');
const linkOpen = ref({}); // the exercises whose video link field is open
const goTo = async id => { await nextTick(); document.getElementById(id)?.scrollIntoView({ block: 'start' }); document.getElementById(id)?.focus?.(); };
const newProgramHere = () => { newProgram(); goTo('wkm-edit'); };

/* W-0627: a change on another screen (the person's own, or the owner of a shared program) loads the
   lists again with no reload. A program being written here is never replaced. The open program is
   read again when it changed, and closes when it was deleted or is no longer shared with this person. */
const tellShared = id => { csrfFetch(`/workspace/workouts/programs/${id}/shared`, { method: 'POST', headers: JSON_HEAD }, t).catch(() => {}); };
useChangeFeed(['workout'], async changes => {
    try {
        await reload();
        const next = programsAfterChange(open.value?.id ?? null, changes, st.value.programs);
        if (next === 'close') open.value = null;
        else if (next === 'read') open.value = (await api(`/workspace/workouts/programs/${open.value.id}`)).program;
    } catch { /* the next change or a reload shows it */ }
});

onMounted(load);
</script>

<template>
    <MePage page="workspace-workouts">
        <template #intro>{{ t('c_personal.wkm_intro') }}</template>
        <template #actions>
            <!-- Lane workout-mode (W-0628): the big screen for the TV and the phone. -->
            <a class="btn btn--primary btn--sm" href="/workspace/workouts/live"><Icon name="play" size="sm" />{{ t('c_personal.wkt_open_mode') }}</a>
            <Btn v-if="canChange" variant="ghost" size="sm" :disabled="busy" @click="newProgramHere"><Icon name="plus" size="sm" />{{ t('c_personal.wkm_new_program') }}</Btn>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok wkm-msg"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!canChange" role="status" class="frame-chip frame-chip--muted wkm-msg"><Icon name="lock" size="sm" />{{ t('c_personal.wkm_guest') }}</p>

        <div class="frame-grid">
            <!-- The running workout -->
            <section class="frame-card" aria-labelledby="wkm-now">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="play" size="sm" /></span><h2 id="wkm-now">{{ t('c_personal.wkm_now_title') }}</h2></div>
                <template v-if="st.running">
                    <ul class="frame-list">
                        <li class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ st.running.day_name }}</span>
                                <span class="frame-row-s"><template v-if="st.running.program_name">{{ st.running.program_name }} · </template>{{ t('c_personal.wkm_started_at', { when: when(st.running.started_at) }) }}</span>
                            </span>
                            <span class="frame-row-end"><span class="frame-chip frame-chip--info"><Icon name="play" size="sm" />{{ stateWord('running') }}</span></span>
                        </li>
                        <li v-for="s in st.running.sets" :key="s.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ s.name }}</span><span class="frame-row-s">{{ setText(s) }}</span></span>
                        </li>
                    </ul>
                    <p v-if="!st.running.sets.length" class="muted">{{ t('c_personal.wkm_no_sets') }}</p>
                    <form v-if="canChange" class="me-form wkm-set-form" @submit.prevent="recordSet">
                        <Field :label="t('c_personal.wkm_exercise')">
                            <template #control="{ id }"><input :id="id" v-model="setForm.name" class="field-input" list="wkm-exercise-names" maxlength="120" required></template>
                        </Field>
                        <div class="me-form-pair">
                            <Field :label="t('c_personal.wkm_reps')">
                                <template #control="{ id }"><input :id="id" v-model="setForm.reps" type="number" min="0" max="1000" inputmode="numeric" class="field-input"></template>
                            </Field>
                            <Field :label="isImperial() ? t('c_personal.wkm_weight_lb') : t('c_personal.wkm_weight')">
                                <template #control="{ id }"><WeightInput :id="id" :label="isImperial() ? t('c_personal.wkm_weight_lb') : t('c_personal.wkm_weight')" v-model="setForm.weight_kg" /></template>
                            </Field>
                            <Field :label="t('c_personal.wkm_seconds')">
                                <template #control="{ id }"><input :id="id" v-model="setForm.seconds" type="number" min="0" max="86400" inputmode="numeric" class="field-input"></template>
                            </Field>
                        </div>
                        <div><Btn type="submit" variant="primary" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.wkm_record_set') }}</Btn></div>
                    </form>
                    <div v-if="canChange" class="frame-card-foot">
                        <Btn variant="secondary" :disabled="busy" @click="finish('done')"><Icon name="check" size="sm" />{{ t('c_personal.wkm_finish') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="finish('stopped')"><Icon name="x" size="sm" />{{ t('c_personal.wkm_stop') }}</Btn>
                    </div>
                </template>
                <template v-else>
                    <EmptyState icon="play" :title="t('c_personal.wkm_none_running')" :body="t('c_me_workouts.none_running_body')">
                        <a class="btn btn--ghost btn--sm" href="/workspace/workouts/live">{{ t('c_personal.wkt_open_mode') }}</a>
                    </EmptyState>
                    <form v-if="canChange" class="me-form" @submit.prevent="startFree">
                        <Field :label="t('c_personal.wkm_free_name')">
                            <template #control="{ id }"><input :id="id" v-model="freeName" class="field-input" maxlength="80"></template>
                        </Field>
                        <div><Btn type="submit" variant="secondary" :disabled="busy"><Icon name="play" size="sm" />{{ t('c_personal.wkm_start_free') }}</Btn></div>
                    </form>
                </template>
            </section>

            <!-- Programs -->
            <section class="frame-card" aria-labelledby="wkm-programs">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="wkm-programs">{{ t('c_personal.wkm_programs_title') }}</h2></div>
                <p class="muted">{{ t('c_personal.wkm_programs_hint') }}</p>
                <EmptyState v-if="!st.programs.length" icon="list-checks" :title="t('c_me_workouts.programs_none_title')" :body="t('c_personal.wkm_programs_none')">
                    <Btn v-if="canChange" variant="ghost" size="sm" :disabled="busy" @click="newProgramHere">{{ t('c_personal.wkm_new_program') }}</Btn>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="p in st.programs" :key="p.id" class="frame-row wkm-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ p.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.wkm_days_n', { n: p.days }, p.days) }}<template v-if="!p.own"> · {{ t('c_personal.wkm_shared_by', { name: p.owner }) }}</template></span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="!p.own" class="frame-chip frame-chip--muted"><Icon name="users" size="sm" />{{ t('c_me_workouts.shared_with_you') }}</span>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="openProgram(p.id)">{{ t('c_personal.wkm_open') }}<span class="visually-hidden"> {{ p.name }}</span></Btn>
                            <Btn v-if="canChange" variant="ghost" size="sm" :disabled="busy" @click="copyProgram(p.id)"><Icon name="copy" size="sm" />{{ t('c_personal.wkm_copy') }}<span class="visually-hidden"> {{ p.name }}</span></Btn>
                            <a class="btn btn--ghost btn--sm" :href="exportUrl(p.id)" download>{{ t('c_personal.wkm_export') }}<span class="visually-hidden"> {{ p.name }}</span></a>
                            <Btn v-if="p.own && canChange" variant="danger" size="sm" :disabled="busy" @click="deleteProgram(p)">{{ t('c_personal.wkm_delete') }}<span class="visually-hidden"> {{ p.name }}</span></Btn>
                        </span>
                    </li>
                </ul>
                <form v-if="canChange" class="me-form wkm-gap" @submit.prevent="importProgram">
                    <Field :label="t('c_personal.wkm_import_file')" :hint="t('c_personal.wkm_import_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" ref="importFile" type="file" accept=".json,application/json" class="field-input" :aria-describedby="describedBy"></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.wkm_import') }}</Btn></div>
                </form>
            </section>
        </div>

        <!-- One program, read -->
        <section v-if="open && !edit" class="frame-card" aria-labelledby="wkm-open">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span>
                <h2 id="wkm-open" tabindex="-1">{{ open.name }}</h2>
                <Btn variant="ghost" size="sm" @click="open = null"><Icon name="x" size="sm" />{{ t('c_personal.wkm_close') }}</Btn>
            </div>
            <p v-if="!open.own" class="muted">{{ t('c_personal.wkm_shared_by', { name: open.owner }) }}</p>
            <p v-if="open.description" class="me-prose">{{ open.description }}</p>
            <div class="frame-grid">
                <section v-for="d in open.days" :key="d.id" class="wkm-day" :aria-label="d.name">
                    <h3>{{ d.name }}<template v-if="d.rounds > 1"> · {{ t('c_me_workouts.rounds_n', { n: d.rounds }) }}</template></h3>
                    <ol class="frame-list">
                        <li v-for="e in d.exercises" :key="e.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ e.name }}</span><span class="frame-row-s">{{ plan(e) }}<template v-if="e.note"> · {{ e.note }}</template></span></span>
                        </li>
                    </ol>
                    <p v-if="!d.exercises.length" class="muted">{{ t('c_me_workouts.day_empty') }}</p>
                    <div><Btn v-if="canChange" variant="primary" size="sm" :disabled="busy" @click="startDay(open.id, d.id)"><Icon name="play" size="sm" />{{ t('c_personal.wkm_start_day', { name: d.name }) }}</Btn></div>
                </section>
            </div>
            <div class="frame-card-foot">
                <Btn v-if="open.own && canChange" variant="secondary" :disabled="busy" @click="editProgram"><Icon name="sliders" size="sm" />{{ t('c_personal.wkm_edit') }}</Btn>
                <WhoCanSee v-if="open.own && canChange" kind="program" :id="open.id" @saved="tellShared(open.id)" />
            </div>
        </section>

        <!-- One program, written by hand: the days on one side, the program and its save on the other. -->
        <section v-if="edit" class="frame-card" aria-labelledby="wkm-edit">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="wkm-edit" tabindex="-1">{{ edit.id ? t('c_personal.wkm_edit_title') : t('c_personal.wkm_new_program') }}</h2></div>
            <form class="wkm-editor" @submit.prevent="saveProgram">
                <div class="wkm-editor-main">
                    <fieldset v-for="(d, di) in edit.days" :key="di" class="wkm-day">
                        <legend>{{ t('c_personal.wkm_day_n', { n: di + 1 }) }}</legend>
                        <Field :label="t('c_personal.wkm_day_name')">
                            <template #control="{ id }"><input :id="id" v-model="d.name" class="field-input" maxlength="80"></template>
                        </Field>
                        <Field :label="t('c_me_workouts.day_rounds')" :hint="t('c_me_workouts.day_rounds_hint')">
                            <template #control="{ id }"><input :id="id" v-model="d.rounds" type="number" min="1" max="20" inputmode="numeric" class="field-input" required></template>
                        </Field>
                        <ol class="wkm-ex-list">
                            <li v-for="(e, ei) in d.exercises" :key="ei" class="wkm-ex">
                                <p class="wkm-ex-head">{{ t('c_me_workouts.exercise_n', { n: ei + 1 }) }}<template v-if="e.name">: {{ e.name }}</template></p>
                                <Field :label="t('c_personal.wkm_exercise')">
                                    <template #control="{ id }"><input :id="id" v-model="e.name" class="field-input" list="wkm-exercise-names" maxlength="120" required @change="pickName(e)"></template>
                                </Field>
                                <div class="wkm-ex-nums" role="group" :aria-label="t('c_me_workouts.exercise_numbers', { n: ei + 1 })">
                                    <Field :label="t('c_personal.wkm_sets')">
                                        <template #control="{ id }"><input :id="id" v-model="e.sets" type="number" min="1" max="20" inputmode="numeric" class="field-input" required></template>
                                    </Field>
                                    <Field :label="t('c_personal.wkm_reps')">
                                        <template #control="{ id }"><input :id="id" v-model="e.reps" type="number" min="0" max="1000" inputmode="numeric" class="field-input"></template>
                                    </Field>
                                    <Field :label="isImperial() ? t('c_personal.wkm_weight_lb') : t('c_personal.wkm_weight')">
                                        <template #control="{ id }"><WeightInput :id="id" :label="isImperial() ? t('c_personal.wkm_weight_lb') : t('c_personal.wkm_weight')" v-model="e.weight_kg" /></template>
                                    </Field>
                                    <Field :label="t('c_personal.wkm_seconds')">
                                        <template #control="{ id }"><input :id="id" v-model="e.seconds" type="number" min="0" max="86400" inputmode="numeric" class="field-input"></template>
                                    </Field>
                                    <Field :label="t('c_personal.wkm_rest')">
                                        <template #control="{ id }"><input :id="id" v-model="e.rest_seconds" type="number" min="0" max="3600" inputmode="numeric" class="field-input"></template>
                                    </Field>
                                </div>
                                <Field :label="t('c_personal.wkm_note')">
                                    <template #control="{ id }"><input :id="id" v-model="e.note" class="field-input" maxlength="200"></template>
                                </Field>
                                <div class="frame-card-foot">
                                    <Btn variant="secondary" size="sm" :disabled="ei === 0" :aria-label="t('c_personal.wkm_move_up_named', { name: e.name })" @click="move(d.exercises, ei, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.wkm_move_up') }}</Btn>
                                    <Btn variant="secondary" size="sm" :disabled="ei === d.exercises.length - 1" :aria-label="t('c_personal.wkm_move_down_named', { name: e.name })" @click="move(d.exercises, ei, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.wkm_move_down') }}</Btn>
                                    <Btn variant="ghost" size="sm" :aria-label="t('c_personal.wkm_remove_named', { name: e.name })" @click="dropExercise(d, ei)"><Icon name="x" size="sm" />{{ t('c_personal.wkm_remove') }}</Btn>
                                </div>
                            </li>
                        </ol>
                        <p v-if="!d.exercises.length" class="muted">{{ t('c_me_workouts.day_empty') }}</p>
                        <div class="frame-card-foot">
                            <Btn variant="secondary" size="sm" :disabled="d.exercises.length >= 30" @click="addExercise(d)"><Icon name="plus" size="sm" />{{ t('c_personal.wkm_add_exercise') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="edit.days.length <= 1" @click="dropDay(di)"><Icon name="x" size="sm" />{{ t('c_personal.wkm_remove_day') }}</Btn>
                        </div>
                    </fieldset>
                </div>
                <div class="wkm-editor-side" role="group" :aria-label="t('c_me_workouts.program_controls')">
                    <Field :label="t('c_personal.wkm_program_name')" required>
                        <template #control="{ id }"><input :id="id" v-model="edit.name" class="field-input" maxlength="120" required></template>
                    </Field>
                    <Field :label="t('c_personal.wkm_program_description')">
                        <template #control="{ id }"><textarea :id="id" v-model="edit.description" class="field-input" maxlength="600" rows="3" /></template>
                    </Field>
                    <p class="frame-row-s">{{ t('c_personal.wkm_days_n', { n: edit.days.length }, edit.days.length) }}</p>
                    <Btn variant="secondary" :disabled="edit.days.length >= 14" @click="addDay"><Icon name="plus" size="sm" />{{ t('c_personal.wkm_add_day') }}</Btn>
                    <Btn type="submit" variant="primary" :disabled="busy"><Icon name="check" size="sm" />{{ t('c_personal.wkm_save') }}</Btn>
                    <Btn variant="ghost" @click="edit = null">{{ t('c_personal.wkm_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <div class="frame-grid">
            <!-- History -->
            <section class="frame-card" aria-labelledby="wkm-history">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="wkm-history">{{ t('c_personal.wkm_history_title') }}</h2></div>
                <p class="muted">{{ t('c_personal.wkm_history_private') }}</p>
                <EmptyState v-if="!st.history.length" icon="clock" :title="t('c_personal.wkm_history_none')" :body="t('c_me_workouts.history_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="s in st.history" :key="s.id" class="frame-row wkm-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ s.day_name }}</span>
                            <span class="frame-row-s"><template v-if="s.program_name">{{ s.program_name }} · </template>{{ when(s.started_at) }} · {{ t('c_personal.wkm_sets_count', { n: s.sets }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="stateLook(s.state)[0]"><Icon :name="stateLook(s.state)[1]" size="sm" />{{ stateWord(s.state) }}</span>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="openSession(s.id)">{{ t('c_personal.wkm_open') }}<span class="visually-hidden"> {{ s.day_name }}</span></Btn>
                            <Btn v-if="canChange" variant="danger" size="sm" :disabled="busy" @click="deleteSession(s)">{{ t('c_personal.wkm_delete') }}<span class="visually-hidden"> {{ s.day_name }}</span></Btn>
                        </span>
                    </li>
                </ul>
                <div v-if="past" class="wkm-gap">
                    <h3 id="wkm-past" tabindex="-1">{{ past.day_name }} · {{ when(past.started_at) }}</h3>
                    <ol class="frame-list">
                        <li v-for="s in past.sets" :key="s.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ s.name }}</span><span class="frame-row-s">{{ setText(s) }}</span></span>
                        </li>
                    </ol>
                    <p v-if="!past.sets?.length" class="muted">{{ t('c_personal.wkm_no_sets') }}</p>
                    <div class="frame-card-foot"><Btn variant="ghost" size="sm" @click="past = null"><Icon name="x" size="sm" />{{ t('c_personal.wkm_close') }}</Btn></div>
                </div>
            </section>

            <!-- The exercise list -->
            <section class="frame-card" aria-labelledby="wkm-library">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="book-open" size="sm" /></span><h2 id="wkm-library">{{ t('c_personal.wkm_library_title') }}</h2></div>
                <p class="muted">{{ t('c_personal.wkm_library_hint') }}</p>
                <Field :label="t('c_personal.wkm_search')">
                    <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="80"></template>
                </Field>
                <EmptyState v-if="!shown.length" icon="search" :title="q ? t('c_me_workouts.search_none') : t('c_me_workouts.library_none')" :body="t('c_me_workouts.library_none_body')">
                    <a v-if="canChange" href="#wkm-add-own" class="btn btn--ghost btn--sm">{{ t('c_personal.wkm_add_own') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="x in shown" :key="x.id" class="frame-row wkm-wrap wkm-top">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ x.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.wkm_muscles') }}: {{ x.muscles || t('c_personal.wkm_not_given') }} · {{ t('c_personal.wkm_equipment') }}: {{ x.equipment || t('c_personal.wkm_not_given') }} · {{ t(`c_personal.wkm_measure_${x.measure}`) }}</span>
                            <span v-if="x.description" class="me-prose">{{ x.description }}</span>
                            <form v-if="canChange && linkOpen[x.id]" class="me-form wkm-gap" @submit.prevent="saveLink(x).then(() => { linkOpen[x.id] = !!error; })">
                                <Field :label="t('c_personal.wkm_link')" :hint="t('c_personal.wkm_link_hint')">
                                    <template #control="{ id, describedBy }"><input :id="id" type="url" class="field-input" maxlength="500" data-no-i18n placeholder="https://"
                                            :value="linkDraft[x.id] ?? (x.link || '')" :aria-describedby="describedBy" @input="linkDraft[x.id] = $event.target.value"></template>
                                </Field>
                                <div class="frame-card-foot">
                                    <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ t('c_personal.wkm_save_link') }}</Btn>
                                    <Btn variant="ghost" size="sm" @click="linkOpen[x.id] = false">{{ t('c_personal.wkm_cancel') }}</Btn>
                                </div>
                            </form>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="x.own" class="frame-chip"><Icon name="user" size="sm" />{{ t('c_personal.wkm_yours') }}</span>
                            <a v-if="safeLink(x.link)" class="btn btn--ghost btn--sm" :href="safeLink(x.link)" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"><Icon name="external-link" size="sm" />{{ t('c_personal.wkm_open_video') }}<span class="visually-hidden"> {{ x.name }}</span></a>
                            <!-- Lane workout-mode (W-0630): the person's progress on this exercise. -->
                            <a class="btn btn--secondary btn--sm" :href="`/workspace/workouts/exercises/${x.id}`"><Icon name="bar-chart" size="sm" />{{ t('c_personal.wkt_progress_link') }}<span class="visually-hidden"> {{ x.name }}</span></a>
                            <Btn v-if="canChange && !linkOpen[x.id]" variant="ghost" size="sm" @click="linkOpen[x.id] = true">{{ t('c_me_workouts.video_link') }}<span class="visually-hidden"> {{ x.name }}</span></Btn>
                            <Btn v-if="x.own && canChange" variant="danger" size="sm" :disabled="busy" @click="dropOwn(x)">{{ t('c_personal.wkm_delete') }}<span class="visually-hidden"> {{ x.name }}</span></Btn>
                        </span>
                    </li>
                </ul>
            </section>
        </div>

        <section v-if="canChange" class="frame-card" aria-labelledby="wkm-add-own">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="wkm-add-own">{{ t('c_personal.wkm_add_own') }}</h2></div>
            <form class="me-form" @submit.prevent="addOwn">
                <Field :label="t('c_personal.wkm_exercise_name')" required>
                    <template #control="{ id }"><input :id="id" v-model="newEx.name" class="field-input" maxlength="120" required></template>
                </Field>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.wkm_muscles')">
                        <template #control="{ id }"><input :id="id" v-model="newEx.muscles" class="field-input" maxlength="200"></template>
                    </Field>
                    <Field :label="t('c_personal.wkm_equipment')">
                        <template #control="{ id }"><input :id="id" v-model="newEx.equipment" class="field-input" maxlength="120"></template>
                    </Field>
                </div>
                <Field :label="t('c_personal.wkm_measure')">
                    <template #control="{ id }"><select :id="id" v-model="newEx.measure" class="select">
                            <option value="reps">{{ t('c_personal.wkm_measure_reps') }}</option>
                            <option value="time">{{ t('c_personal.wkm_measure_time') }}</option>
                        </select></template>
                </Field>
                <Field :label="t('c_personal.wkm_description')">
                    <template #control="{ id }"><textarea :id="id" v-model="newEx.description" class="field-input" maxlength="600" rows="2" /></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.wkm_add') }}</Btn></div>
            </form>
        </section>

        <datalist id="wkm-exercise-names">
            <option v-for="x in st.exercises" :key="x.id" :value="x.name" />
        </datalist>
    </MePage>
</template>

<style scoped>
.wkm-msg { justify-self: start; }
.wkm-wrap { flex-wrap: wrap; }
/* The words keep a readable column: long buttons go under them, they never squeeze them to one letter. */
.wkm-wrap > .frame-row-main { flex: 1 1 14rem; }
.wkm-top { align-items: flex-start; }
.wkm-gap { margin-block-start: var(--space-4); }
.wkm-day { display: grid; gap: var(--space-2); align-content: start; min-inline-size: 0; border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); margin: 0; }
.wkm-day h3, .wkm-day legend { margin: 0; font-size: var(--text-lg); font-weight: 600; overflow-wrap: anywhere; }
/* The editor: the days being written, and beside them the program and its save. One column on a phone. */
.wkm-editor { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 2fr) minmax(14rem, 1fr); align-items: start; }
.wkm-editor-main { display: grid; gap: var(--space-4); min-inline-size: 0; }
.wkm-editor-side { display: grid; gap: var(--space-3); position: sticky; inset-block-start: var(--space-4); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); }
.wkm-ex-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.wkm-ex { display: grid; gap: var(--space-2); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.wkm-ex-head { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.wkm-ex-nums { display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fit, minmax(min(100%, 7rem), 1fr)); }
@media (max-width: 52rem) {
  .wkm-editor { grid-template-columns: minmax(0, 1fr); }
  .wkm-editor-side { position: static; }
}
</style>

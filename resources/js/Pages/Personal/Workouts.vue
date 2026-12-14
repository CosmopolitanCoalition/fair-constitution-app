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
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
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
const newProgram = () => { open.value = null; edit.value = { id: null, name: '', description: '', days: [{ name: t('c_personal.wkm_day_n', { n: 1 }), exercises: [blankExercise()] }] }; };
const openProgram = id => act(async () => { open.value = (await api(`/workspace/workouts/programs/${id}`)).program; edit.value = null; });
const editProgram = () => { edit.value = JSON.parse(JSON.stringify(open.value)); };
const addDay = () => edit.value.days.push({ name: t('c_personal.wkm_day_n', { n: edit.value.days.length + 1 }), exercises: [] });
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
        days: p.days.map(d => ({ name: d.name, exercises: d.exercises.map(e => ({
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
const openSession = id => act(async () => { past.value = (await api(`/workspace/workouts/sessions/${id}`)).session; });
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
const safeLink = u => (typeof u === 'string' && /^https?:\/\//i.test(u) ? u : null);

const plan = e => [
    t('c_personal.wkm_plan_sets', { n: e.sets }),
    e.reps !== null ? t('c_personal.wkm_plan_reps', { n: e.reps }) : null,
    e.weight_kg !== null ? t('c_personal.wkm_plan_kg', { n: e.weight_kg }) : null,
    e.seconds !== null ? t('c_personal.wkm_plan_seconds', { n: e.seconds }) : null,
    e.rest_seconds !== null ? t('c_personal.wkm_plan_rest', { n: e.rest_seconds }) : null,
].filter(Boolean).join(', ');
const when = s => (s ? new Date(s).toLocaleString() : '');
const stateWord = s => t(`c_personal.wkm_state_${s}`);

onMounted(load);
</script>

<template>
    <PageScaffold :title="t('c_personal.wkm_title')">
        <template #intro>{{ t('c_personal.wkm_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!canChange" role="status" class="settings-notice">{{ t('c_personal.wkm_guest') }}</p>

        <!-- The running workout -->
        <section class="app-setting-card" aria-labelledby="wkm-now">
            <h2 id="wkm-now">{{ t('c_personal.wkm_now_title') }}</h2>
            <!-- Lane workout-mode (W-0628): the big screen for the TV and the phone. -->
            <p><a class="btn btn--primary" href="/workspace/workouts/live">{{ t('c_personal.wkt_open_mode') }}</a></p>
            <template v-if="st.running">
                <p><strong>{{ st.running.day_name }}</strong><span v-if="st.running.program_name" class="muted"> · {{ st.running.program_name }}</span></p>
                <p class="muted">{{ t('c_personal.wkm_started_at', { when: when(st.running.started_at) }) }}</p>
                <ol v-if="st.running.sets.length" class="ws-list">
                    <li v-for="s in st.running.sets" :key="s.id">
                        {{ s.name }} · {{ t('c_personal.wkm_set_n', { n: s.set_number }) }}<span v-if="s.reps !== null"> · {{ t('c_personal.wkm_plan_reps', { n: s.reps }) }}</span><span v-if="s.weight_kg !== null"> · {{ t('c_personal.wkm_plan_kg', { n: s.weight_kg }) }}</span><span v-if="s.seconds !== null"> · {{ t('c_personal.wkm_plan_seconds', { n: s.seconds }) }}</span>
                    </li>
                </ol>
                <p v-else class="muted">{{ t('c_personal.wkm_no_sets') }}</p>
                <form v-if="canChange" class="cluster" @submit.prevent="recordSet">
                    <Field :label="t('c_personal.wkm_exercise')">
                        <template #control="{ id }"><input :id="id" v-model="setForm.name" class="field-input" list="wkm-exercise-names" maxlength="120" required></template>
                    </Field>
                    <Field :label="t('c_personal.wkm_reps')">
                        <template #control="{ id }"><input :id="id" v-model="setForm.reps" type="number" min="0" max="1000" class="field-input"></template>
                    </Field>
                    <Field :label="t('c_personal.wkm_weight')">
                        <template #control="{ id }"><input :id="id" v-model="setForm.weight_kg" type="number" min="0" max="1000" step="0.5" class="field-input"></template>
                    </Field>
                    <Field :label="t('c_personal.wkm_seconds')">
                        <template #control="{ id }"><input :id="id" v-model="setForm.seconds" type="number" min="0" max="86400" class="field-input"></template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.wkm_record_set') }}</Btn>
                </form>
                <div v-if="canChange" class="cluster">
                    <Btn variant="secondary" :disabled="busy" @click="finish('done')">{{ t('c_personal.wkm_finish') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="finish('stopped')">{{ t('c_personal.wkm_stop') }}</Btn>
                </div>
            </template>
            <template v-else>
                <p class="muted">{{ t('c_personal.wkm_none_running') }}</p>
                <form v-if="canChange" class="cluster" @submit.prevent="startFree">
                    <Field :label="t('c_personal.wkm_free_name')">
                        <template #control="{ id }"><input :id="id" v-model="freeName" class="field-input" maxlength="80"></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.wkm_start_free') }}</Btn>
                </form>
            </template>
        </section>

        <!-- Programs -->
        <section class="app-setting-card" aria-labelledby="wkm-programs">
            <h2 id="wkm-programs">{{ t('c_personal.wkm_programs_title') }}</h2>
            <p class="muted">{{ t('c_personal.wkm_programs_hint') }}</p>
            <p v-if="!st.programs.length" class="muted">{{ t('c_personal.wkm_programs_none') }}</p>
            <ul class="ws-list">
                <li v-for="p in st.programs" :key="p.id">
                    <strong>{{ p.name }}</strong>
                    <span class="muted"> · {{ t('c_personal.wkm_days_count', { n: p.days }) }}</span>
                    <span v-if="!p.own" class="muted"> · {{ t('c_personal.wkm_shared_by', { name: p.owner }) }}</span>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="openProgram(p.id)">{{ t('c_personal.wkm_open') }}</Btn>
                        <Btn v-if="canChange" variant="secondary" :disabled="busy" @click="copyProgram(p.id)">{{ t('c_personal.wkm_copy') }}</Btn>
                        <a class="btn btn--secondary" :href="exportUrl(p.id)" download>{{ t('c_personal.wkm_export') }}</a>
                        <Btn v-if="p.own && canChange" variant="danger" :disabled="busy" @click="deleteProgram(p)">{{ t('c_personal.wkm_delete') }}</Btn>
                    </div>
                </li>
            </ul>
            <div v-if="canChange" class="cluster">
                <Btn variant="primary" :disabled="busy" @click="newProgram">{{ t('c_personal.wkm_new_program') }}</Btn>
            </div>
            <form v-if="canChange" class="cluster" @submit.prevent="importProgram">
                <Field :label="t('c_personal.wkm_import_file')" :hint="t('c_personal.wkm_import_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" ref="importFile" type="file" accept=".json,application/json" class="field-input" :aria-describedby="describedBy"></template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.wkm_import') }}</Btn>
            </form>
        </section>

        <!-- One program, read -->
        <section v-if="open && !edit" class="app-setting-card" aria-labelledby="wkm-open">
            <h2 id="wkm-open">{{ open.name }}</h2>
            <p v-if="!open.own" class="muted">{{ t('c_personal.wkm_shared_by', { name: open.owner }) }}</p>
            <p v-if="open.description">{{ open.description }}</p>
            <div v-for="d in open.days" :key="d.id" class="stack">
                <h3>{{ d.name }}</h3>
                <ol class="ws-list">
                    <li v-for="e in d.exercises" :key="e.id"><strong>{{ e.name }}</strong> · {{ plan(e) }}<span v-if="e.note" class="muted"> · {{ e.note }}</span></li>
                </ol>
                <Btn v-if="canChange" variant="secondary" :disabled="busy" @click="startDay(open.id, d.id)">{{ t('c_personal.wkm_start_day', { name: d.name }) }}</Btn>
            </div>
            <div class="cluster">
                <Btn v-if="open.own && canChange" variant="secondary" :disabled="busy" @click="editProgram">{{ t('c_personal.wkm_edit') }}</Btn>
                <Btn variant="secondary" @click="open = null">{{ t('c_personal.wkm_close') }}</Btn>
            </div>
            <WhoCanSee v-if="open.own && canChange" kind="program" :id="open.id" />
        </section>

        <!-- One program, written by hand -->
        <section v-if="edit" class="app-setting-card" aria-labelledby="wkm-edit">
            <h2 id="wkm-edit">{{ edit.id ? t('c_personal.wkm_edit_title') : t('c_personal.wkm_new_program') }}</h2>
            <form class="stack" @submit.prevent="saveProgram">
                <Field :label="t('c_personal.wkm_program_name')" required>
                    <template #control="{ id }"><input :id="id" v-model="edit.name" class="field-input" maxlength="120" required></template>
                </Field>
                <Field :label="t('c_personal.wkm_program_description')">
                    <template #control="{ id }"><textarea :id="id" v-model="edit.description" class="field-input" maxlength="600" rows="2" /></template>
                </Field>
                <fieldset v-for="(d, di) in edit.days" :key="di" class="stack">
                    <legend>{{ t('c_personal.wkm_day_n', { n: di + 1 }) }}</legend>
                    <Field :label="t('c_personal.wkm_day_name')">
                        <template #control="{ id }"><input :id="id" v-model="d.name" class="field-input" maxlength="80"></template>
                    </Field>
                    <div v-for="(e, ei) in d.exercises" :key="ei" class="cluster">
                        <Field :label="t('c_personal.wkm_exercise')">
                            <template #control="{ id }"><input :id="id" v-model="e.name" class="field-input" list="wkm-exercise-names" maxlength="120" required @change="pickName(e)"></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_sets')">
                            <template #control="{ id }"><input :id="id" v-model="e.sets" type="number" min="1" max="20" class="field-input" required></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_reps')">
                            <template #control="{ id }"><input :id="id" v-model="e.reps" type="number" min="0" max="1000" class="field-input"></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_weight')">
                            <template #control="{ id }"><input :id="id" v-model="e.weight_kg" type="number" min="0" max="1000" step="0.5" class="field-input"></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_seconds')">
                            <template #control="{ id }"><input :id="id" v-model="e.seconds" type="number" min="0" max="86400" class="field-input"></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_rest')">
                            <template #control="{ id }"><input :id="id" v-model="e.rest_seconds" type="number" min="0" max="3600" class="field-input"></template>
                        </Field>
                        <Field :label="t('c_personal.wkm_note')">
                            <template #control="{ id }"><input :id="id" v-model="e.note" class="field-input" maxlength="200"></template>
                        </Field>
                        <Btn variant="secondary" :disabled="ei === 0" :aria-label="t('c_personal.wkm_move_up_named', { name: e.name })" @click="move(d.exercises, ei, -1)">{{ t('c_personal.wkm_move_up') }}</Btn>
                        <Btn variant="secondary" :disabled="ei === d.exercises.length - 1" :aria-label="t('c_personal.wkm_move_down_named', { name: e.name })" @click="move(d.exercises, ei, 1)">{{ t('c_personal.wkm_move_down') }}</Btn>
                        <Btn variant="secondary" :aria-label="t('c_personal.wkm_remove_named', { name: e.name })" @click="dropExercise(d, ei)">{{ t('c_personal.wkm_remove') }}</Btn>
                    </div>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="d.exercises.length >= 30" @click="addExercise(d)">{{ t('c_personal.wkm_add_exercise') }}</Btn>
                        <Btn variant="secondary" :disabled="edit.days.length <= 1" @click="dropDay(di)">{{ t('c_personal.wkm_remove_day') }}</Btn>
                    </div>
                </fieldset>
                <div class="cluster">
                    <Btn variant="secondary" :disabled="edit.days.length >= 14" @click="addDay">{{ t('c_personal.wkm_add_day') }}</Btn>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.wkm_save') }}</Btn>
                    <Btn variant="secondary" @click="edit = null">{{ t('c_personal.wkm_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <!-- History -->
        <section class="app-setting-card" aria-labelledby="wkm-history">
            <h2 id="wkm-history">{{ t('c_personal.wkm_history_title') }}</h2>
            <p class="muted">{{ t('c_personal.wkm_history_private') }}</p>
            <p v-if="!st.history.length" class="muted">{{ t('c_personal.wkm_history_none') }}</p>
            <ul class="ws-list">
                <li v-for="s in st.history" :key="s.id">
                    <strong>{{ s.day_name }}</strong><span v-if="s.program_name" class="muted"> · {{ s.program_name }}</span>
                    · {{ when(s.started_at) }} · {{ stateWord(s.state) }} · {{ t('c_personal.wkm_sets_count', { n: s.sets }) }}
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="openSession(s.id)">{{ t('c_personal.wkm_open') }}</Btn>
                        <Btn v-if="canChange" variant="danger" :disabled="busy" @click="deleteSession(s)">{{ t('c_personal.wkm_delete') }}</Btn>
                    </div>
                </li>
            </ul>
            <div v-if="past">
                <h3>{{ past.day_name }} · {{ when(past.started_at) }}</h3>
                <ol class="ws-list">
                    <li v-for="s in past.sets" :key="s.id">
                        {{ s.name }} · {{ t('c_personal.wkm_set_n', { n: s.set_number }) }}<span v-if="s.reps !== null"> · {{ t('c_personal.wkm_plan_reps', { n: s.reps }) }}</span><span v-if="s.weight_kg !== null"> · {{ t('c_personal.wkm_plan_kg', { n: s.weight_kg }) }}</span><span v-if="s.seconds !== null"> · {{ t('c_personal.wkm_plan_seconds', { n: s.seconds }) }}</span>
                    </li>
                </ol>
                <Btn variant="secondary" @click="past = null">{{ t('c_personal.wkm_close') }}</Btn>
            </div>
        </section>

        <!-- The exercise list -->
        <section class="app-setting-card" aria-labelledby="wkm-library">
            <h2 id="wkm-library">{{ t('c_personal.wkm_library_title') }}</h2>
            <p class="muted">{{ t('c_personal.wkm_library_hint') }}</p>
            <Field :label="t('c_personal.wkm_search')">
                <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="80"></template>
            </Field>
            <ul class="ws-list">
                <li v-for="x in shown" :key="x.id">
                    <strong>{{ x.name }}</strong><span v-if="x.own" class="muted"> · {{ t('c_personal.wkm_yours') }}</span>
                    <div class="muted">{{ t('c_personal.wkm_muscles') }}: {{ x.muscles || t('c_personal.wkm_not_given') }} · {{ t('c_personal.wkm_equipment') }}: {{ x.equipment || t('c_personal.wkm_not_given') }} · {{ t(`c_personal.wkm_measure_${x.measure}`) }}</div>
                    <p v-if="x.description">{{ x.description }}</p>
                    <p v-if="safeLink(x.link)"><a :href="safeLink(x.link)" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ t('c_personal.wkm_open_video') }}</a></p>
                    <!-- Lane workout-mode (W-0630): the person's progress on this exercise. -->
                    <p><a :href="`/workspace/workouts/exercises/${x.id}`">{{ t('c_personal.wkt_progress_link') }}</a></p>
                    <form v-if="canChange" class="cluster" @submit.prevent="saveLink(x)">
                        <Field :label="t('c_personal.wkm_link')" :hint="t('c_personal.wkm_link_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" type="url" class="field-input" maxlength="500" placeholder="https://"
                                    :value="linkDraft[x.id] ?? (x.link || '')" :aria-describedby="describedBy" @input="linkDraft[x.id] = $event.target.value"></template>
                        </Field>
                        <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.wkm_save_link') }}</Btn>
                        <Btn v-if="x.own" variant="danger" :disabled="busy" @click="dropOwn(x)">{{ t('c_personal.wkm_delete') }}</Btn>
                    </form>
                </li>
            </ul>
            <form v-if="canChange" class="stack" @submit.prevent="addOwn">
                <h3>{{ t('c_personal.wkm_add_own') }}</h3>
                <Field :label="t('c_personal.wkm_exercise_name')" required>
                    <template #control="{ id }"><input :id="id" v-model="newEx.name" class="field-input" maxlength="120" required></template>
                </Field>
                <Field :label="t('c_personal.wkm_muscles')">
                    <template #control="{ id }"><input :id="id" v-model="newEx.muscles" class="field-input" maxlength="200"></template>
                </Field>
                <Field :label="t('c_personal.wkm_equipment')">
                    <template #control="{ id }"><input :id="id" v-model="newEx.equipment" class="field-input" maxlength="120"></template>
                </Field>
                <Field :label="t('c_personal.wkm_measure')">
                    <template #control="{ id }"><select :id="id" v-model="newEx.measure" class="select">
                            <option value="reps">{{ t('c_personal.wkm_measure_reps') }}</option>
                            <option value="time">{{ t('c_personal.wkm_measure_time') }}</option>
                        </select></template>
                </Field>
                <Field :label="t('c_personal.wkm_description')">
                    <template #control="{ id }"><textarea :id="id" v-model="newEx.description" class="field-input" maxlength="600" rows="2" /></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.wkm_add') }}</Btn>
            </form>
        </section>

        <datalist id="wkm-exercise-names">
            <option v-for="x in st.exercises" :key="x.id" :value="x.name" />
        </datalist>
    </PageScaffold>
</template>

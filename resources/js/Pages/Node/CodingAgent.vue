<script setup>
/**
 * The coding agent page. The node owner sets the command of a coding agent program installed on
 * the node, the folders it may work in and its limits, and reads every run. It is off until the
 * owner switches it on. The program uses the owner's own sign-in on the node. No key is typed here.
 * Lane wb-agent: the owner can let the program answer their ordinary questions (answer_questions). On a
 * box where it runs on the host (on_host), the command and the folders are set at the box, so they are not shown.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ ready: Boolean, can_manage: Boolean, on: Boolean, settings: Object, problem: String, limits: Object, runs: Array, on_host: Boolean, question_problem: String });
const { t } = useI18n();
const state = ref({ ready: props.ready, can_manage: props.can_manage, on: props.on, settings: props.settings, problem: props.problem, limits: props.limits, runs: props.runs || [], on_host: props.on_host, question_problem: props.question_problem });
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ enabled: false, every_turn: false, answer_questions: false, command: '', folders: '', working_folder: '', time_limit_seconds: 120, output_limit_kb: 64 });
let timer = null;

// The allowed folders are typed one on each line.
function fill() {
    const s = state.value.settings;
    if (!s) return;
    form.value = { enabled: !!s.enabled, every_turn: !!s.every_turn, answer_questions: !!s.answer_questions, command: s.command || '', folders: (s.folders || []).join('\n'), working_folder: s.working_folder || '', time_limit_seconds: s.time_limit_seconds, output_limit_kb: s.output_limit_kb };
}

async function save() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const body = { ...form.value, folders: form.value.folders.split('\n').map(x => x.trim()).filter(Boolean) };
        const r = await csrfFetch('/node/assistant/agent', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        fill();
        notice.value = t('c_personal.cab_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Only the list of runs is refreshed, so a form the owner is typing in is left alone.
async function refresh() {
    if (!state.value.can_manage) return;
    try {
        const r = await fetch('/node/assistant/agent/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) { const j = await r.json(); state.value = { ...state.value, runs: j.runs || [], problem: j.problem, question_problem: j.question_problem }; }
    } catch { /* The next refresh tries again. */ }
}

onMounted(() => { fill(); timer = setInterval(refresh, 10000); });
onBeforeUnmount(() => clearInterval(timer));

const when = v => (v ? lf.dateTime(v) : '');
</script>

<template>
    <NodeFrame page="node-assistant-agent" :title="t('c_personal.cab_title')">
        <template #intro>{{ t('c_personal.cab_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.cab_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="cab-what">
            <h2 id="cab-what">{{ t('c_personal.cab_what_title') }}</h2>
            <p>{{ t('c_personal.cab_what_1') }}</p>
            <p>{{ t('c_personal.cab_what_2') }}</p>
            <ul class="cab-rules">
                <li>{{ t('c_personal.cab_rule_owner') }}</li>
                <li>{{ t('c_personal.cab_rule_folder') }}</li>
                <li>{{ t('c_personal.cab_rule_approval') }}</li>
                <li>{{ t('c_personal.cab_rule_limits') }}</li>
                <li>{{ t('c_personal.cab_rule_record') }}</li>
            </ul>
            <p v-if="!state.can_manage" class="muted">{{ t('c_personal.cab_owner_only') }}</p>
        </section>

        <section v-if="state.can_manage" class="app-setting-card" aria-labelledby="cab-settings">
            <h2 id="cab-settings">{{ t('c_personal.cab_settings_title') }}</h2>
            <p>
                <span class="settings-pill">{{ state.on ? t('c_personal.cab_on') : t('c_personal.cab_off') }}</span>
                <span v-if="state.problem" class="field-error"> {{ t(`c_personal.cab_problem_${state.problem.replaceAll('-', '_')}`) }}</span>
                <span v-if="state.question_problem" class="field-error"> {{ t(`c_personal.cab_problem_${state.question_problem.replaceAll('-', '_')}`) }}</span>
            </p>
            <p v-if="state.on_host" class="muted">{{ t('c_personal.cab_on_host_note') }}</p>
            <form v-if="state.ready" class="cab-form" @submit.prevent="save">
                <CheckboxField v-model="form.enabled">{{ t('c_personal.cab_enabled') }}</CheckboxField>
                <template v-if="!state.on_host">
                    <Field :label="t('c_personal.cab_command')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.command" type="text" maxlength="500" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.cab_command_note') }}</p>
                    <Field :label="t('c_personal.cab_folders')">
                        <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.folders" rows="3" autocomplete="off" spellcheck="false"></textarea></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.cab_folders_note') }}</p>
                    <Field :label="t('c_personal.cab_working_folder')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.working_folder" type="text" maxlength="500" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.cab_working_folder_note') }}</p>
                </template>
                <Field :label="t('c_personal.cab_time_limit')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.time_limit_seconds" type="number" :min="state.limits.time_min" :max="state.limits.time_max"></template>
                </Field>
                <Field :label="t('c_personal.cab_output_limit')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.output_limit_kb" type="number" :min="state.limits.output_min" :max="state.limits.output_max"></template>
                </Field>
                <CheckboxField v-model="form.every_turn">{{ t('c_personal.cab_every_turn') }}</CheckboxField>
                <p class="muted">{{ t('c_personal.cab_every_turn_note') }}</p>
                <CheckboxField v-model="form.answer_questions">{{ t('c_personal.cab_answer_questions') }}</CheckboxField>
                <p class="muted">{{ t('c_personal.cab_answer_questions_note') }}</p>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.cab_save') }}</Btn>
                </div>
            </form>
        </section>

        <section v-if="state.can_manage" class="app-setting-card" aria-labelledby="cab-runs">
            <h2 id="cab-runs">{{ t('c_personal.cab_runs_title') }}</h2>
            <p class="muted">{{ t('c_personal.cab_runs_note') }}</p>
            <p v-if="!state.runs.length">{{ t('c_personal.cab_runs_none') }}</p>
            <article v-for="run in state.runs" :key="run.id" class="cab-run">
                <p>
                    <span class="settings-pill">{{ t(`c_personal.cab_status_${run.status}`) }}</span>
                    <span class="muted"> {{ when(run.created_at) }}</span>
                    <span v-if="run.seconds !== null" class="muted"> · {{ t('c_personal.cab_seconds_fmt', { n: run.seconds }) }}</span>
                </p>
                <p><strong>{{ t('c_personal.cab_asked') }}</strong> {{ run.request }}</p>
                <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" v-if="run.output" class="cab-output">{{ run.output }}</pre>
                <p v-if="run.tools_used.length" class="muted">{{ t('c_personal.cab_tools_fmt', { list: listText(run.tools_used) }) }}</p>
                <ul v-if="run.writes.length" class="cab-rules">
                    <li v-for="(w, i) in run.writes" :key="i">{{ w.path }} · {{ t(`c_personal.cab_write_${w.status.replaceAll('-', '_')}`) }}</li>
                </ul>
            </article>
        </section>
    </NodeFrame>
</template>

<style scoped>
.cab-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.cab-form label { display: grid; gap: 0.25rem; }
.cab-form label.cab-check { display: flex; gap: 0.5rem; align-items: center; }
.cab-rules { margin: 0.5rem 0; padding-inline-start: 1.25rem; }
.cab-run { border-block-start: 1px solid var(--border, currentColor); padding-block: 0.75rem; }
.cab-output { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 20rem; overflow: auto; margin: 0.25rem 0; }
</style>

<script setup>
/**
 * The change lab of the node owner (W-0553, W-0564). The owner switches the lab on, reads each
 * proposed change of the node's own code (the words, the diff, the files and the checks with their
 * real output), and approves or refuses that exact change. Approve deploys it with a backup first.
 * One button rolls back the last applied change. The coding agent of the box can be asked for a
 * change; its answer comes back as a proposal here. Text from the agent and from the checks is shown
 * as plain text only.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    ready: Boolean, enabled: Boolean, two_factor_on: Boolean, box: Object, agent: Object, never: Array, busy: Boolean,
    proposals: Array, runs: Array, steps: Array,
});
const { t } = useI18n();
const pick = p => ({ ready: p.ready, enabled: p.enabled, two_factor_on: p.two_factor_on, box: p.box || {}, agent: p.agent || {}, never: p.never || [], busy: p.busy,
    proposals: p.proposals || [], runs: p.runs || [], steps: p.steps || [] });
const state = ref(pick(props));
const busy = ref(false), error = ref(''), notice = ref('');
const code = ref('');
const stageForm = ref({ summary: '', tests: '' });
const ask = ref('');
const open = ref({}); // proposal id -> diff shown
let timer = null;

async function call(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/lab/changes${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = pick(j);
        if (done) notice.value = done;
        code.value = '';
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const switchLab = on => call('/settings', { enabled: on, code: code.value || null }, on ? t('c_personal.lab_switched_on') : t('c_personal.lab_switched_off'));
const openCopy = () => call('/open', {}, t('c_personal.lab_copy_opened'));
const stage = () => call('/stage', { summary: stageForm.value.summary, tests: stageForm.value.tests.split('\n').map(x => x.trim()).filter(Boolean) }, t('c_personal.lab_staging'))
    .then(() => { if (!error.value) stageForm.value = { summary: '', tests: '' }; });
const askAgent = () => call('/agent', { request: ask.value }, t('c_personal.lab_agent_asked')).then(() => { if (!error.value) ask.value = ''; });
// The hash sent is the hash of the diff shown on this page. The node applies that diff or nothing.
const approve = p => call(`/${p.id}/approve`, { hash: p.hash, code: code.value || null }, t('c_personal.lab_approved'));
const reject = p => call(`/${p.id}/reject`, {}, t('c_personal.lab_rejected'));
const rollback = () => call('/rollback', { code: code.value || null }, t('c_personal.lab_rolling_back'));

async function refresh() {
    if (busy.value) return;
    try {
        const r = await fetch('/node/lab/changes/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = pick(await r.json());
    } catch { /* The next refresh tries again. */ }
}
onMounted(() => { timer = setInterval(refresh, 10000); });
onBeforeUnmount(() => clearInterval(timer));

const when = v => (v ? lf.dateTime(v) : '');
const checkWord = c => (c.ok === true ? t('c_personal.lab_check_passed') : c.ok === false ? t('c_personal.lab_check_failed') : t('c_personal.lab_check_not_run'));
const hasApplied = () => state.value.proposals.some(p => p.status === 'applied');
</script>

<template>
    <NodeFrame page="node-change-lab" :title="t('c_personal.lab_title')">
        <template #intro>{{ t('c_personal.lab_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.lab_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="lab-what">
            <h2 id="lab-what">{{ t('c_personal.lab_what_title') }}</h2>
            <p>{{ t('c_personal.lab_what_1') }}</p>
            <ul class="lab-list">
                <li>{{ t('c_personal.lab_rule_copy') }}</li>
                <li>{{ t('c_personal.lab_rule_read') }}</li>
                <li>{{ t('c_personal.lab_rule_exact') }}</li>
                <li>{{ t('c_personal.lab_rule_backup') }}</li>
                <li>{{ t('c_personal.lab_rule_rollback') }}</li>
                <li>{{ t('c_personal.lab_rule_assistant') }}</li>
                <li>{{ t('c_personal.lab_rule_record') }}</li>
            </ul>
            <p>{{ t('c_personal.lab_never_title') }}</p>
            <ul class="lab-list lab-paths"><li v-for="n in state.never" :key="n"><code>{{ n }}</code></li><li>{{ t('c_personal.lab_never_env') }}</li></ul>
        </section>

        <section v-if="state.ready" class="app-setting-card" aria-labelledby="lab-switch">
            <h2 id="lab-switch">{{ t('c_personal.lab_switch_title') }}</h2>
            <p><span class="settings-pill">{{ state.enabled ? t('c_personal.lab_on') : t('c_personal.lab_off') }}</span></p>
            <Field v-if="state.two_factor_on" :label="t('c_personal.lab_code')" :hint="t('c_personal.lab_code_hint')">
                <template #control="{ id }"><input :id="id" v-model="code" class="field-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></template>
            </Field>
            <div class="cluster">
                <Btn v-if="!state.enabled" variant="primary" :disabled="busy" @click="switchLab(true)">{{ t('c_personal.lab_switch_on') }}</Btn>
                <Btn v-else variant="secondary" :disabled="busy" @click="switchLab(false)">{{ t('c_personal.lab_switch_off') }}</Btn>
            </div>
        </section>

        <template v-if="state.ready && state.enabled">
            <section class="app-setting-card" aria-labelledby="lab-copy">
                <h2 id="lab-copy">{{ t('c_personal.lab_copy_title') }}</h2>
                <p v-if="!state.box.reached" class="field-error">{{ t('c_personal.lab_box_unreached') }} {{ state.box.error }}</p>
                <p v-else-if="state.box.tree">{{ t('c_personal.lab_copy_at', { base: (state.box.base || '').slice(0, 12) }) }}</p>
                <p v-else>{{ t('c_personal.lab_copy_none') }}</p>
                <p v-if="state.box.reached && !state.box.php" class="muted">{{ t('c_personal.lab_no_php') }}</p>
                <div class="cluster"><Btn :disabled="busy" @click="openCopy">{{ t('c_personal.lab_copy_open') }}</Btn></div>
                <form class="lab-form" @submit.prevent="stage">
                    <Field :label="t('c_personal.lab_summary')" :hint="t('c_personal.lab_summary_hint')">
                        <template #control="{ id }"><input :id="id" v-model="stageForm.summary" class="field-input" type="text" maxlength="300" required></template>
                    </Field>
                    <Field :label="t('c_personal.lab_tests')" :hint="t('c_personal.lab_tests_hint')">
                        <template #control="{ id }"><textarea :id="id" v-model="stageForm.tests" class="field-input" rows="2" spellcheck="false"></textarea></template>
                    </Field>
                    <div class="cluster"><Btn type="submit" :disabled="busy || !stageForm.summary.trim()">{{ t('c_personal.lab_stage') }}</Btn></div>
                </form>
            </section>

            <section class="app-setting-card" aria-labelledby="lab-agent">
                <h2 id="lab-agent">{{ t('c_personal.lab_agent_title') }}</h2>
                <template v-if="state.agent.offered">
                    <p>{{ t('c_personal.lab_agent_body', { program: state.agent.program || '' }) }}</p>
                    <form class="lab-form" @submit.prevent="askAgent">
                        <Field :label="t('c_personal.lab_agent_ask')">
                            <template #control="{ id }"><textarea :id="id" v-model="ask" class="field-input" rows="3" maxlength="4000"></textarea></template>
                        </Field>
                        <div class="cluster"><Btn type="submit" :disabled="busy || !ask.trim()">{{ t('c_personal.lab_agent_send') }}</Btn></div>
                    </form>
                    <article v-for="run in state.runs" :key="run.id" class="lab-item">
                        <p><span class="settings-pill">{{ run.status }}</span> <span class="muted">{{ when(run.created_at) }}</span></p>
                        <p><strong>{{ t('c_personal.lab_agent_asked_label') }}</strong> {{ run.request }}</p>
                        <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" v-if="run.output" class="lab-pre">{{ run.output }}</pre>
                    </article>
                </template>
                <template v-else>
                    <p>{{ t('c_personal.lab_agent_none') }}</p>
                    <ol class="lab-list">
                        <li>{{ t('c_personal.lab_agent_install_1') }}</li>
                        <li>{{ t('c_personal.lab_agent_install_2') }}</li>
                        <li>{{ t('c_personal.lab_agent_install_3') }} <code data-no-i18n>python3 host-admin/box_admin.py lab agent-set PROGRAM</code></li>
                        <li>{{ t('c_personal.lab_agent_install_4') }}</li>
                    </ol>
                </template>
            </section>
        </template>

        <section v-if="state.ready" class="app-setting-card" aria-labelledby="lab-proposals">
            <h2 id="lab-proposals">{{ t('c_personal.lab_proposals_title') }}</h2>
            <p v-if="state.busy" role="status">{{ t('c_personal.lab_busy') }}</p>
            <div v-if="state.enabled && hasApplied()" class="cluster">
                <Btn variant="danger" :disabled="busy || state.busy" @click="rollback">{{ t('c_personal.lab_rollback') }}</Btn>
            </div>
            <p v-if="!state.proposals.length">{{ t('c_personal.lab_proposals_none') }}</p>
            <article v-for="p in state.proposals" :key="p.id" class="lab-item">
                <p>
                    <span class="settings-pill">{{ t(`c_personal.lab_status_${p.status}`) }}</span>
                    <span class="muted"> {{ when(p.created_at) }} · {{ p.source === 'agent' ? t('c_personal.lab_from_agent') : t('c_personal.lab_from_owner') }}</span>
                </p>
                <p><strong>{{ p.summary }}</strong></p>
                <p v-if="p.refusal" class="field-error">{{ p.refusal }}</p>
                <p v-if="p.files.length" class="muted">{{ t('c_personal.lab_files', { list: listText(p.files) }) }}</p>
                <p v-if="p.migration" class="muted">{{ t('c_personal.lab_migration') }}</p>
                <ul v-if="p.checks.length" class="lab-list">
                    <li v-for="(c, i) in p.checks" :key="i">
                        {{ c.name }} · {{ checkWord(c) }}
                        <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" v-if="c.output" class="lab-pre">{{ c.output }}</pre>
                    </li>
                </ul>
                <p v-if="p.hash" class="muted">{{ t('c_personal.lab_hash', { hash: p.hash }) }}</p>
                <div v-if="p.diff" class="cluster">
                    <Btn size="sm" :pressed="!!open[p.id]" @click="open[p.id] = !open[p.id]">{{ open[p.id] ? t('c_personal.lab_hide_diff') : t('c_personal.lab_show_diff') }}</Btn>
                </div>
                <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" v-if="p.diff && open[p.id]" class="lab-pre lab-diff">{{ p.diff }}</pre>
                <p v-if="p.base_commit" class="muted">{{ t('c_personal.lab_base', { base: p.base_commit.slice(0, 12) }) }}</p>
                <p v-if="p.db_marker" class="muted">{{ t('c_personal.lab_db_backup', { at: p.db_marker.at || '' }) }}</p>
                <p v-if="p.rollback_command" class="muted">{{ t('c_personal.lab_rollback_step') }} <code>{{ p.rollback_command }}</code></p>
                <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" v-if="p.result" class="lab-pre">{{ p.result }}</pre>
                <div v-if="p.status === 'staged' && state.enabled" class="cluster">
                    <Btn variant="primary" :disabled="busy || state.busy || !open[p.id]" @click="approve(p)">{{ t('c_personal.lab_approve') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="reject(p)">{{ t('c_personal.lab_reject') }}</Btn>
                </div>
                <p v-if="p.status === 'staged' && !open[p.id]" class="muted">{{ t('c_personal.lab_read_first') }}</p>
            </article>
        </section>

        <section v-if="state.ready && state.steps.length" class="app-setting-card" aria-labelledby="lab-steps">
            <h2 id="lab-steps">{{ t('c_personal.lab_steps_title') }}</h2>
            <ul class="lab-list">
                <li v-for="(s, i) in state.steps" :key="i">{{ when(s.at) }} · {{ s.step }} · {{ s.ok ? t('c_personal.lab_step_ok') : t('c_personal.lab_step_not_ok') }}<span v-if="s.detail" class="muted"> · {{ s.detail }}</span></li>
            </ul>
        </section>
    </NodeFrame>
</template>

<style scoped>
.lab-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.lab-list { margin: 0.5rem 0; padding-inline-start: 1.25rem; }
.lab-paths { columns: 2; font-size: 0.9em; }
.lab-item { border-block-start: 1px solid var(--border, currentColor); padding-block: 0.75rem; }
.lab-pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 20rem; overflow: auto; margin: 0.25rem 0; }
.lab-diff { max-height: 40rem; }
</style>

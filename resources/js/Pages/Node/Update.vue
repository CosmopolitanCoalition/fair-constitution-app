<script setup>
/**
 * The update page of the node (W-0650, lane node-update). The owner sees the version the node runs,
 * presses Check to read the newest released version and its notes, and presses Update. The box makes
 * a copy of the database first, installs the version, restarts the app and checks it. The page shows
 * each step with its time. It asks again every few seconds while a run is on its way, and keeps asking
 * while the app restarts. Roll back goes to the version before the last update; the data is kept unless
 * the owner chooses to put the database copy back. Release notes and step texts are shown as plain text.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';

const props = defineProps({
    ready: Boolean, two_factor_on: Boolean, daily_check: Boolean, current: Object, check: Object, newer: Boolean, box: Object,
    run: Object, busy: Boolean, history: Array, poll_seconds: Number,
});
const { t } = useI18n();
const pick = p => ({ ready: p.ready, two_factor_on: p.two_factor_on, daily_check: p.daily_check, current: p.current || {}, check: p.check || null,
    newer: p.newer, box: p.box || {}, run: p.run || null, busy: p.busy, history: p.history || [], poll_seconds: p.poll_seconds || 3 });
const state = ref(pick(props));
const working = ref(false), error = ref(''), notice = ref(''), away = ref(false);
const code = ref(''), password = ref(''), showPassword = ref(false);
const keepData = ref('keep');
let timer = null;

async function call(path, data, done) {
    working.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/update${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = pick(j);
        if (done) notice.value = done;
        code.value = ''; password.value = '';
    } catch (e) { error.value = e.message; } finally { working.value = false; }
}

const again = () => ({ code: code.value || null, password: password.value || null });
const check = () => call('/check', {}, t('c_personal.nup_checked'));
const setDaily = on => call('/settings', { daily_check: on });
const update = () => call('/start', again(), t('c_personal.nup_started'));
const rollback = () => call('/rollback', { restore_data: keepData.value === 'restore', ...again() }, t('c_personal.nup_rollback_started'));

// While a run is on its way the page asks every few seconds. A failed ask is the app restarting: it tries again.
async function refresh() {
    if (working.value) return;
    try {
        const r = await fetch('/node/update/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(String(r.status));
        state.value = pick(await r.json());
        away.value = false;
    } catch { away.value = true; }
}
function plan() {
    clearInterval(timer);
    timer = setInterval(refresh, (state.value.busy || away.value ? state.value.poll_seconds : 60) * 1000);
}
watch(() => [state.value.busy, away.value], plan);
onMounted(plan);
onBeforeUnmount(() => clearInterval(timer));

const when = v => (v ? new Date(v).toLocaleString() : '');
const short = c => (c ? String(c).slice(0, 12) : '');
const versionText = v => (v && v.version ? v.version : t('c_personal.nup_not_release'));
const stepName = n => t(`c_personal.nup_step_${n}`);
const statusWord = s => t(`c_personal.nup_status_${s}`);
const readyToAsk = computed(() => (state.value.two_factor_on ? code.value.trim() !== '' : password.value !== ''));
const canUpdate = computed(() => state.value.ready && state.value.newer && state.value.box.reached && !state.value.busy && !working.value);
const canRollback = computed(() => state.value.ready && !!state.value.box.previous && state.value.box.reached && !state.value.busy && !working.value);
const dataChoices = computed(() => [
    { value: 'keep', label: t('c_personal.nup_keep_data') },
    { value: 'restore', label: t('c_personal.nup_restore_data') },
]);
</script>

<template>
    <NodeFrame page="node-update" :title="t('c_personal.nup_title')">
        <template #intro>{{ t('c_personal.nup_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="away" role="status" class="settings-notice">{{ t('c_personal.nup_away') }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.nup_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="nup-now">
            <h3 id="nup-now">{{ t('c_personal.nup_now_title') }}</h3>
            <p>{{ t('c_personal.nup_now_version', { version: versionText(state.current) }) }}</p>
            <p v-if="state.current.commit" class="muted">{{ t('c_personal.nup_commit', { commit: short(state.current.commit) }) }}</p>
            <p class="muted">{{ t('c_personal.nup_no_auto') }}</p>
            <div class="cluster"><Btn :disabled="working || !state.ready" @click="check">{{ t('c_personal.nup_check') }}</Btn></div>
            <p v-if="state.check" class="muted">{{ t('c_personal.nup_checked_at', { at: when(state.check.checked_at) }) }}</p>
            <CheckboxField v-if="state.ready" :model-value="state.daily_check" :disabled="working" @update:model-value="setDaily">{{ t('c_personal.nup_daily') }}</CheckboxField>
        </section>

        <section v-if="state.check" class="app-setting-card" aria-labelledby="nup-new">
            <h3 id="nup-new">{{ t('c_personal.nup_new_title') }}</h3>
            <p v-if="!state.check.ok" class="field-error">{{ state.check.error }}</p>
            <p v-else-if="!state.check.tag">{{ t('c_personal.nup_no_release') }}</p>
            <template v-else>
                <p>{{ t('c_personal.nup_new_version', { version: state.check.version }) }} <span v-if="state.check.published_at" class="muted">· {{ when(state.check.published_at) }}</span></p>
                <p v-if="!state.newer">{{ t('c_personal.nup_up_to_date') }}</p>
                <p v-if="state.check.name"><strong>{{ state.check.name }}</strong></p>
                <h4>{{ t('c_personal.nup_notes') }}</h4>
                <pre class="nup-pre">{{ state.check.notes || t('c_personal.nup_no_notes') }}</pre>
                <p class="muted">{{ t('c_personal.nup_changes_count', { count: state.check.migrations.length }) }}</p>
                <div v-if="state.check.irreversible.length" class="settings-notice settings-notice--error" role="note">
                    <p>{{ t('c_personal.nup_irreversible') }}</p>
                    <ul class="nup-list"><li v-for="m in state.check.irreversible" :key="m"><code>{{ m }}</code></li></ul>
                </div>
                <p class="muted">{{ state.check.assets ? t('c_personal.nup_assets_yes') : t('c_personal.nup_assets_no') }}</p>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="nup-box">
            <h3 id="nup-box">{{ t('c_personal.nup_box_title') }}</h3>
            <template v-if="!state.box.set_up">
                <p>{{ t('c_personal.nup_box_none') }}</p>
                <ol class="nup-list">
                    <li>{{ t('c_personal.nup_box_step_1') }}</li>
                    <li>{{ t('c_personal.nup_box_step_2') }}</li>
                    <li>{{ t('c_personal.nup_box_step_3') }}</li>
                </ol>
            </template>
            <p v-else-if="!state.box.reached" class="field-error">{{ t('c_personal.nup_box_unreached') }} {{ state.box.error }}</p>
            <template v-else>
                <p>{{ t('c_personal.nup_box_ok') }}</p>
                <p class="muted">{{ state.box.signed_tags ? t('c_personal.nup_signed_yes') : t('c_personal.nup_signed_no') }}</p>
            </template>
            <ul class="nup-list">
                <li>{{ t('c_personal.nup_rule_backup') }}</li>
                <li>{{ t('c_personal.nup_rule_verify') }}</li>
                <li>{{ t('c_personal.nup_rule_one') }}</li>
                <li>{{ t('c_personal.nup_rule_back') }}</li>
            </ul>
        </section>

        <section v-if="state.ready && (canUpdate || canRollback)" class="app-setting-card" aria-labelledby="nup-again">
            <h3 id="nup-again">{{ t('c_personal.nup_again_title') }}</h3>
            <Field v-if="state.two_factor_on" :label="t('c_personal.nup_code')" :hint="t('c_personal.nup_code_hint')">
                <template #control="{ id }"><input :id="id" v-model="code" class="field-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></template>
            </Field>
            <template v-else>
                <Field :label="t('c_personal.nup_password')" :hint="t('c_personal.nup_password_hint')">
                    <template #control="{ id }"><input :id="id" v-model="password" class="field-input" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" maxlength="500"></template>
                </Field>
                <div class="cluster"><Btn size="sm" :pressed="showPassword" @click="showPassword = !showPassword">{{ showPassword ? t('c_personal.nup_hide') : t('c_personal.nup_show') }}</Btn></div>
            </template>
            <div v-if="canUpdate" class="cluster">
                <Btn variant="primary" :disabled="!readyToAsk" @click="update">{{ t('c_personal.nup_update', { version: state.check.version }) }}</Btn>
            </div>
        </section>

        <section v-if="state.run" class="app-setting-card" aria-labelledby="nup-run">
            <h3 id="nup-run">{{ state.run.kind === 'rollback' ? t('c_personal.nup_run_rollback') : t('c_personal.nup_run_update') }}</h3>
            <p><span class="settings-pill">{{ statusWord(state.run.status) }}</span> <span class="muted">{{ when(state.run.started_at) }}</span></p>
            <p v-if="state.busy" role="status">{{ t('c_personal.nup_wait') }}</p>
            <ol class="nup-steps">
                <li v-for="(s, i) in state.run.steps" :key="i">
                    {{ stepName(s.name) }} · {{ statusWord(s.status) }}
                    <span class="muted"> · {{ when(s.started_at) }}</span>
                    <span v-if="s.detail" class="muted"> · {{ s.detail }}</span>
                </li>
            </ol>
            <p v-if="state.run.status === 'done' && state.run.kind === 'update'">{{ t('c_personal.nup_result_done', { version: state.run.to_version || short(state.run.to_commit) }) }}</p>
            <p v-if="state.run.status === 'done' && state.run.kind === 'rollback'">{{ t('c_personal.nup_result_back') }}</p>
            <p v-if="state.run.error" class="field-error">{{ state.run.error }}</p>
        </section>

        <section v-if="state.ready && state.box.previous" class="app-setting-card" aria-labelledby="nup-back">
            <h3 id="nup-back">{{ t('c_personal.nup_back_title') }}</h3>
            <p>{{ t('c_personal.nup_back_body', { version: state.box.previous.from_version || t('c_personal.nup_not_release') }) }}</p>
            <RadioGroup v-model="keepData" :options="dataChoices" :label="t('c_personal.nup_data_label')" />
            <p v-if="keepData === 'keep'" class="muted">{{ t('c_personal.nup_keep_data_means', { count: state.box.previous.migrations }) }}</p>
            <p v-else class="muted">{{ t('c_personal.nup_restore_data_means') }}</p>
            <div class="cluster">
                <Btn variant="danger" :disabled="!canRollback || !readyToAsk" @click="rollback">{{ t('c_personal.nup_rollback') }}</Btn>
            </div>
        </section>

        <section v-if="state.history.length" class="app-setting-card" aria-labelledby="nup-history">
            <h3 id="nup-history">{{ t('c_personal.nup_history_title') }}</h3>
            <ul class="nup-list">
                <li v-for="h in state.history" :key="h.id">
                    {{ when(h.started_at) }} · {{ h.kind === 'rollback' ? t('c_personal.nup_kind_rollback') : t('c_personal.nup_kind_update') }}
                    · {{ versionText({ version: h.from_version }) }} → {{ h.to_version || short(h.to_commit) || h.tag || '' }}
                    · {{ statusWord(h.status) }}<span v-if="h.restore_data"> · {{ t('c_personal.nup_with_data') }}</span>
                    <span v-if="h.error" class="muted"> · {{ h.error }}</span>
                </li>
            </ul>
        </section>
    </NodeFrame>
</template>

<style scoped>
.nup-list { margin: 0.5rem 0; padding-inline-start: 1.25rem; }
.nup-steps { margin: 0.5rem 0; padding-inline-start: 1.5rem; }
.nup-pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 24rem; overflow: auto; margin: 0.25rem 0; }
</style>

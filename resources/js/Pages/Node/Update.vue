<script setup>
/**
 * The update page of the node (W-0650, lane node-update). The owner sees the version the node runs,
 * presses Check to read the newest released version and its notes, and presses Update. The box makes
 * a copy of the database first, installs the version, restarts the app and checks it. The page shows
 * each step with its time. It asks again every few seconds while a run is on its way, and keeps asking
 * while the app restarts. Roll back goes to the version before the last update; the data is kept unless
 * the owner chooses to put the database copy back. Release notes and step texts are shown as plain text.
 * Lane R5b: redrawn in the cards of the frame. Each step and each run shows its state as a mark and a word.
 * The account password stays a password field: it is the person's sign-in password, not a key.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { whenText } from '@/lib/boxPages.js';

const props = defineProps({
    ready: Boolean, two_factor_on: Boolean, password_command: String, daily_check: Boolean, current: Object, check: Object, newer: Boolean, box: Object,
    run: Object, busy: Boolean, history: Array, poll_seconds: Number,
});
const { t, locale } = useI18n();
// The answer to Update and Roll back names the run by its id; the run itself is then the first of the history.
const runOf = p => (p.run && typeof p.run === 'object' ? p.run : (p.history || [])[0]) || null;
const pick = p => ({ ready: p.ready, two_factor_on: p.two_factor_on, password_command: p.password_command || null, daily_check: p.daily_check, current: p.current || {}, check: p.check || null,
    newer: p.newer, box: p.box || {}, run: runOf(p), busy: p.busy, history: p.history || [], poll_seconds: p.poll_seconds || 3 });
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

const when = v => whenText(v, '', locale.value);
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
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="away" role="status" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ t('c_personal.nup_away') }}</p></div>
        <div v-if="!state.ready" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.nup_not_ready') }}</p></div>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.nup_now_title')" mark="box" space="box">
                <p class="frame-big bx-kind">{{ versionText(state.current) }}</p>
                <p v-if="!state.current.version && state.current.commit" class="frame-row-s">{{ t('c_personal.nup_commit', { commit: short(state.current.commit) }) }}</p>
                <p class="frame-row-s">{{ t('c_personal.nup_no_auto') }}</p>
                <p v-if="state.check" class="frame-row-s">{{ t('c_personal.nup_checked_at', { at: when(state.check.checked_at) }) }}</p>
                <CheckboxField v-if="state.ready" :model-value="state.daily_check" :disabled="working" @update:model-value="setDaily">{{ t('c_personal.nup_daily') }}</CheckboxField>
                <div class="frame-card-foot"><Btn :disabled="working || !state.ready" @click="check"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.nup_check') }}</Btn></div>
            </FrameCard>

            <FrameCard :title="t('c_personal.nup_box_title')" mark="gear" space="box">
                <template v-if="!state.box.set_up">
                    <div class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.nup_box_none') }}</p></div>
                    <ol class="wz-steps-plain">
                        <li><p>{{ t('c_personal.nup_box_step_1') }}</p></li>
                        <li><p>{{ t('c_personal.nup_box_step_2') }}</p></li>
                        <li><p>{{ t('c_personal.nup_box_step_3') }}</p></li>
                        <li><p>{{ t('c_personal.nup_box_step_4') }}</p></li>
                    </ol>
                </template>
                <div v-else-if="!state.box.reached" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><div class="wz-msg-body"><p>{{ t('c_personal.nup_box_unreached') }}</p><p v-if="state.box.error" class="frame-row-s">{{ state.box.error }}</p></div></div>
                <template v-else>
                    <p><StateChip state="ok">{{ t('c_personal.nup_box_ok') }}</StateChip></p>
                    <p class="frame-row-s">{{ state.box.signed_tags ? t('c_personal.nup_signed_yes') : t('c_personal.nup_signed_no') }}</p>
                </template>
                <ul class="bx-marks">
                    <li><Icon name="check" size="sm" />{{ t('c_personal.nup_rule_backup') }}</li>
                    <li><Icon name="check" size="sm" />{{ t('c_personal.nup_rule_verify') }}</li>
                    <li><Icon name="check" size="sm" />{{ t('c_personal.nup_rule_one') }}</li>
                    <li><Icon name="check" size="sm" />{{ t('c_personal.nup_rule_back') }}</li>
                </ul>
            </FrameCard>
        </div>

        <FrameCard v-if="state.check" :title="t('c_personal.nup_new_title')" mark="arrow-up" space="box">
            <div v-if="!state.check.ok" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ state.check.error }}</p></div>
            <EmptyState v-else-if="!state.check.tag" icon="info" :title="t('c_personal.nup_no_release')" />
            <template v-else>
                <p><strong>{{ t('c_personal.nup_new_version', { version: state.check.version }) }}</strong> <span v-if="state.check.published_at" class="frame-row-s">· {{ when(state.check.published_at) }}</span></p>
                <p v-if="!state.newer"><StateChip state="ok">{{ t('c_personal.nup_up_to_date') }}</StateChip></p>
                <p v-if="state.check.name"><strong>{{ state.check.name }}</strong></p>
                <h3 class="bx-h3">{{ t('c_personal.nup_notes') }}</h3>
                <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="bx-pre">{{ state.check.notes || t('c_personal.nup_no_notes') }}</pre>
                <p class="frame-row-s">{{ t('c_personal.nup_changes_count', { count: state.check.migrations.length }) }}</p>
                <div v-if="state.check.irreversible.length" class="wz-msg wz-msg--bad" role="note">
                    <Icon name="alert-triangle" size="sm" />
                    <div class="wz-msg-body">
                        <p>{{ t('c_personal.nup_irreversible') }}</p>
                        <p class="frame-row-s">{{ t('c_boxpages.up_irreversible_count', { n: state.check.irreversible.length }) }}</p>
                    </div>
                </div>
                <p class="frame-row-s">{{ state.check.assets ? t('c_personal.nup_assets_yes') : t('c_personal.nup_assets_no') }}</p>
            </template>
        </FrameCard>

        <FrameCard v-if="state.ready && (canUpdate || canRollback)" :title="t('c_personal.nup_again_title')" mark="lock" space="box">
            <div class="wz-form">
                <Field v-if="state.two_factor_on" :label="t('c_personal.nup_code')" :hint="t('c_personal.nup_code_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="code" :aria-describedby="describedBy" class="field-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></template>
                </Field>
                <template v-else>
                    <Field :label="t('c_personal.nup_password')" :hint="t('c_personal.nup_password_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="password" :aria-describedby="describedBy" class="field-input" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" maxlength="500"></template>
                    </Field>
                    <div class="wz-actions"><Btn size="sm" variant="ghost" :pressed="showPassword" @click="showPassword = !showPassword"><Icon name="lock" size="sm" />{{ showPassword ? t('c_personal.nup_hide') : t('c_personal.nup_show') }}</Btn></div>
                    <p v-if="state.password_command" class="frame-row-s">{{ t('c_personal.nup_no_password', { command: state.password_command }) }}</p>
                </template>
                <div v-if="canUpdate" class="wz-actions">
                    <span class="wz-grow"></span>
                    <Btn variant="primary" :disabled="!readyToAsk" @click="update">{{ t('c_personal.nup_update', { version: state.check.version }) }}</Btn>
                </div>
            </div>
        </FrameCard>

        <FrameCard v-if="state.run" :title="state.run.kind === 'rollback' ? t('c_personal.nup_run_rollback') : t('c_personal.nup_run_update')" mark="list-checks" space="box">
            <p><StateChip :state="state.run.status">{{ statusWord(state.run.status) }}</StateChip> <span class="frame-row-s">{{ when(state.run.started_at) }}</span></p>
            <p v-if="state.busy" role="status">{{ t('c_personal.nup_wait') }}</p>
            <ol class="frame-list bx-runsteps">
                <li v-for="(s, i) in state.run.steps" :key="i" class="frame-row">
                    <span class="wz-num" aria-hidden="true">{{ i + 1 }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ stepName(s.name) }}</span>
                        <span class="frame-row-s">{{ when(s.started_at) }}<template v-if="s.detail"> · {{ s.detail }}</template></span>
                    </span>
                    <StateChip :state="s.status">{{ statusWord(s.status) }}</StateChip>
                </li>
            </ol>
            <div v-if="state.run.status === 'done'" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ state.run.kind === 'rollback' ? t('c_personal.nup_result_back') : t('c_personal.nup_result_done', { version: state.run.to_version || short(state.run.to_commit) }) }}</p></div>
            <div v-if="state.run.error" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ state.run.error }}</p></div>
        </FrameCard>

        <FrameCard v-if="state.ready && state.box.previous" :title="t('c_personal.nup_back_title')" mark="undo" space="box">
            <p>{{ t('c_personal.nup_back_body', { version: state.box.previous.from_version || t('c_personal.nup_not_release') }) }}</p>
            <RadioGroup v-model="keepData" :options="dataChoices" :label="t('c_personal.nup_data_label')" />
            <p v-if="keepData === 'keep'" class="frame-row-s">{{ t('c_personal.nup_keep_data_means', { count: state.box.previous.migrations }) }}</p>
            <div v-else class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ t('c_personal.nup_restore_data_means') }}</p></div>
            <div class="wz-actions">
                <span class="wz-grow"></span>
                <Btn variant="danger" :disabled="!canRollback || !readyToAsk" @click="rollback">{{ t('c_personal.nup_rollback') }}</Btn>
            </div>
            <p v-if="canRollback && !readyToAsk" class="frame-row-s">{{ t('c_boxpages.up_confirm_first') }}</p>
        </FrameCard>

        <FrameCard v-if="state.history.length" :title="t('c_personal.nup_history_title')" mark="clock" space="box">
            <ul class="frame-list">
                <li v-for="h in state.history" :key="h.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ h.kind === 'rollback' ? t('c_personal.nup_kind_rollback') : t('c_personal.nup_kind_update') }}: {{ versionText({ version: h.from_version }) }} &#8594; {{ h.to_version || short(h.to_commit) || h.tag || '' }}</span>
                        <span class="frame-row-s">{{ when(h.started_at) }}<template v-if="h.restore_data"> · {{ t('c_personal.nup_with_data') }}</template><template v-if="h.error"> · {{ h.error }}</template></span>
                    </span>
                    <StateChip :state="h.status">{{ statusWord(h.status) }}</StateChip>
                </li>
            </ul>
        </FrameCard>
    </NodeFrame>
</template>

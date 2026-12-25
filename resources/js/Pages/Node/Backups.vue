<script setup>
/**
 * The backups page (lane R5b redraw). One card for each kind of copy: when the last one was made,
 * checked and sent to the second place, each state a mark and a word. Then the second place and the
 * check. Every signed-in person reads the page; only the node operator sets the second place and
 * starts a check. A key typed here goes to the vault. The server never sends it back.
 *
 * Lane P1: Back up now and Check the backups lead the page. Both call BackupRequests, the calls of the
 * back-up-box guide and the admin action. The card shows the state of the last backup asked for
 * (waiting, running, done or failed, from `make` of the summary) and the time and size of the last
 * good backup. A person who is not the owner sees the state and no buttons. The buttons wait only on
 * the page's own call, never on the state of a backup: a request that waits never blocks a new one.
 *
 * Rows W-0511, W-0513: BackupPlans sets how often each kind runs, how long copies stay, and starts a
 * restore test. An attached drive is a second place: the owner picks it from a list (BackupDriveChoice),
 * sees whether it is there and its free room, and lets it go before unplugging it.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import StateChip from '@/Components/Node/StateChip.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue';
import BackupPlans from '@/Components/Node/BackupPlans.vue';
import BackupDriveChoice from '@/Components/Node/BackupDriveChoice.vue';
import { csrfFetch } from '@/lib/csrf';
import { whenText } from '@/lib/boxPages.js';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({ ready: Boolean, can_manage: Boolean, target_set: Boolean, target: Object, kinds: Array, database: Object, make: Object, plans: Object, drive: Object });
const { t, locale } = useI18n();
const state = ref({ ready: props.ready, can_manage: props.can_manage, target_set: props.target_set, target: props.target, kinds: props.kinds || [], database: props.database, make: props.make || null, plans: props.plans || null, drive: props.drive || null });
const busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ kind: 'drive', destination: '', port: 22, endpoint: '', region: '', prefix: '', access_key: '', secret: '' });
const form = ref(blank());
const editing = ref(false);
const PLACES = [['drive', 'hard-drive'], ['folder', 'folder'], ['rsync', 'monitor'], ['s3', 'box']];
let timer = null;

function fill() {
    const x = state.value.target;
    form.value = x ? { ...blank(), kind: x.kind, destination: x.destination, port: x.port || 22, endpoint: x.endpoint || '', region: x.region || '', prefix: x.prefix || '' } : blank();
}

async function call(method, path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/backups${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...j, kinds: j.kinds || [] };
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
async function refresh() {
    try {
        const r = await fetch('/node/backups/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) { const j = await r.json(); state.value = { ...j, kinds: j.kinds || [] }; }
    } catch { /* The next refresh tries again. */ }
}
// A path is no drive and a drive is no path: another kind of place starts with an empty field.
watch(() => form.value.kind, (kind) => { form.value.destination = kind === state.value.target?.kind ? state.value.target.destination : ''; });
const save = () => call('POST', '/target', form.value, t('c_personal.bkd_saved')).then(ok => { if (ok) { fill(); editing.value = false; } });
const remove = () => call('DELETE', '/target', null, t('c_personal.bkd_removed')).then(ok => { if (ok) fill(); });
const check = () => call('POST', '/check', null, t('c_boxpages.bn_check_started'));
const make = () => call('POST', '/make', null, t('c_boxpages.bn_started'));
// Rows W-0511, W-0513: the plan of each kind, a copy or a restore test of one kind now, and letting the drive go.
const setPlan = (d) => call('POST', '/plan', d, t('c_boxpages.bq_saved'));
const makeKind = (kind) => call('POST', '/make', { kind }, t('c_boxpages.bq_make_started'));
const testKind = (kind) => call('POST', '/test', { kind }, t('c_boxpages.bq_test_started'));
const rest = (on) => call('POST', '/drive/rest', { rest: on }, t(on ? 'c_boxpages.bv_rest_started' : 'c_boxpages.bv_use_started'));
const drive = computed(() => (state.value.target?.kind === 'drive' ? state.value.drive : null));
// The state of the drive in one word: the wish of the owner first, then what the drive program saw.
const driveState = computed(() => {
    const d = drive.value;
    if (!d) return '';
    if (d.helper !== 'running') return d.helper;
    const s = d.chosen?.uuid === state.value.target.destination ? d.chosen.state : 'none';
    return d.resting && s !== 'resting' ? 'letting_go' : (!d.resting && s === 'resting' ? 'none' : s);
});
const DRIVE_LOOK = { ready: 'good', resting: 'off', none: 'waiting', letting_go: 'waiting' };
const MADE = ['waiting', 'running', 'done', 'failed'];
const lastMade = computed(() => {
    const l = state.value.make?.last;
    return l && MADE.includes(l.status) ? l : null;
});

onMounted(() => { fill(); timer = setInterval(refresh, 15000); });
onBeforeUnmount(() => clearInterval(timer));

const when = v => whenText(v, t('c_personal.bkd_none_yet'), locale.value);
// The size in the unit that fits it. A backup of a few small files is shown in KB, never as "0.0 MB".
const mb = n => {
    const b = Number(n) || 0;
    if (b < 1024) return t('c_personal.bkr_size_bytes_fmt', { n: b });
    if (b < 1048576) return t('c_personal.bkr_size_kb_fmt', { kb: fixedText(b / 1024, b < 10240 ? 1 : 0) });
    if (b < 1073741824) return t('c_personal.bkd_size_fmt', { mb: fixedText(b / 1048576, 1) });
    return t('c_personal.bkr_size_gb_fmt', { gb: fixedText(b / 1073741824, 1) });
};
const kindIcon = k => ({ people: 'users', matrix: 'message-square', files: 'folder' }[k] || 'box');
</script>

<template>
    <NodeFrame page="node-backups" :title="t('c_personal.set_nav_backups')">
        <template #intro>{{ t('c_personal.bkd_intro') }}</template>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="!state.ready" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.bkd_not_ready') }}</p></div>
        <FlowLaunchCards v-if="!(state.kinds || []).some((k) => k.kind === 'people' && k.last_backup)" surface="node.backups" :level="2" />

        <FrameCard :title="t('c_boxpages.bn_title')" mark="hard-drive" space="box">
            <p class="frame-row-s">{{ t('c_boxpages.bn_note') }}</p>
            <dl class="wz-facts bx-facts" aria-live="polite">
                <dt>{{ t('c_boxpages.bn_state') }}</dt>
                <dd>
                    <template v-if="lastMade">
                        <StateChip :state="lastMade.status">{{ t(`c_boxpages.bn_status_${lastMade.status}`) }}</StateChip>
                        {{ t(`c_boxpages.bn_state_${lastMade.status}`, { when: when(lastMade.at) }) }}
                        <span v-if="lastMade.status === 'failed' && lastMade.detail" class="bx-detail">{{ lastMade.detail }}</span>
                    </template>
                    <template v-else>{{ t('c_boxpages.bn_state_none') }}</template>
                </dd>
                <dt>{{ t('c_boxpages.bn_last_good') }}</dt>
                <dd>
                    <template v-if="state.make?.last_good">{{ t('c_boxpages.bn_last_good_fmt', { when: when(state.make.last_good.at), size: mb(state.make.last_good.bytes) }) }}</template>
                    <template v-else>{{ t('c_boxpages.bn_last_good_none') }}</template>
                </dd>
            </dl>
            <div v-if="state.can_manage" class="frame-card-foot">
                <Btn variant="primary" :disabled="busy" @click="make"><Icon name="hard-drive" size="sm" />{{ t('c_personal.bkd_make_now') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !state.ready" @click="check"><Icon name="list-checks" size="sm" />{{ t('c_boxpages.bn_check') }}</Btn>
            </div>
            <p v-else class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_boxpages.bn_owner_only') }}</p>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard v-for="k in state.kinds" :key="k.kind" :title="t(`c_personal.bkd_kind_${k.kind}`)" :mark="kindIcon(k.kind)" space="box">
                <p class="frame-row-s">{{ t(`c_personal.bkd_kind_${k.kind}_note`) }}</p>
                <dl class="wz-facts bx-facts">
                    <dt>{{ t('c_personal.bkd_last_backup') }}</dt>
                    <dd>{{ when(k.last_backup?.made_at) }}<span v-if="k.last_backup" class="frame-row-s"> · {{ mb(k.last_backup.bytes) }}</span></dd>
                    <dt>{{ t('c_personal.bkd_last_check') }}</dt>
                    <dd>
                        <template v-if="k.last_check">
                            <StateChip :state="k.last_check.status">{{ t(`c_personal.bkd_status_${k.last_check.status}`) }}</StateChip> {{ when(k.last_check.at) }}
                            <span v-if="k.last_check.detail" class="bx-detail">{{ k.last_check.detail }}</span>
                        </template>
                        <template v-else>{{ t('c_personal.bkd_none_yet') }}</template>
                    </dd>
                    <dt>{{ t('c_personal.bkd_last_delivery') }}</dt>
                    <dd>
                        <template v-if="k.last_delivery">
                            <StateChip :state="k.last_delivery.status">{{ t(`c_personal.bkd_status_${k.last_delivery.status}`) }}</StateChip> {{ when(k.last_delivery.at) }}
                            <span v-if="k.last_delivery.status === 'running'" class="frame-row-s"> · {{ t('c_personal.bkd_progress_fmt', { done: k.last_delivery.files_done, total: k.last_delivery.files_total }) }}</span>
                            <span v-if="k.last_delivery.detail" class="bx-detail">{{ k.last_delivery.detail }}</span>
                        </template>
                        <template v-else>{{ t('c_personal.bkd_none_yet') }}</template>
                    </dd>
                    <dt>{{ t('c_personal.bkd_last_good') }}</dt>
                    <dd>{{ when(k.last_good_delivery?.at) }}</dd>
                </dl>
            </FrameCard>

            <FrameCard :title="t('c_personal.bkr_database_title')" mark="box" space="box">
                <p class="frame-row-s">{{ t('c_personal.bkr_database_note') }}</p>
                <dl class="wz-facts bx-facts">
                    <dt>{{ t('c_personal.bkd_last_backup') }}</dt>
                    <dd>{{ when(state.database?.made_at) }}<span v-if="state.database" class="frame-row-s"> · {{ mb(state.database.bytes) }}</span></dd>
                    <template v-if="state.database">
                        <dt>{{ t('c_personal.bkr_database_tables') }}</dt>
                        <dd>{{ t('c_personal.bkr_database_tables_fmt', { written: state.database.tables, left_out: state.database.left_out }) }}</dd>
                        <template v-if="state.database.last_test">
                            <dt>{{ t('c_personal.bkr_database_test') }}</dt>
                            <dd>
                                <StateChip :state="state.database.last_test.status">{{ t(`c_boxpages.bq_test_${state.database.last_test.status}`) }}</StateChip> {{ when(state.database.last_test.at) }}
                                <span v-if="state.database.last_test.detail" class="bx-detail">{{ state.database.last_test.detail }}</span>
                            </dd>
                        </template>
                    </template>
                </dl>
            </FrameCard>
        </div>

        <BackupPlans v-if="state.plans" :plans="state.plans.kinds" :can-manage="!!state.can_manage" :ready="!!state.plans.ready" :busy="busy" :place="state.target?.kind || null"
            @save="setPlan" @make="makeKind" @test="testKind" />

        <FrameCard :title="t('c_personal.bkd_target_title')" mark="shield" space="box">
            <p class="frame-row-s">{{ t('c_personal.bkd_target_note') }}</p>
            <EmptyState v-if="!state.target_set" icon="alert-triangle" :title="t('c_personal.bkd_target_none')" />
            <dl v-else-if="state.target" class="wz-facts bx-facts">
                <dt>{{ t('c_personal.bkd_target_now') }}</dt>
                <dd><strong>{{ state.target.kind === 'drive' ? (state.target.label || t('c_boxpages.bv_no_name')) : state.target.destination }}</strong></dd>
                <dt>{{ t('c_personal.bkd_kind') }}</dt>
                <dd>{{ t(`c_personal.bkd_target_${state.target.kind}`) }}</dd>
                <template v-if="drive">
                    <dt>{{ t('c_boxpages.bv_state') }}</dt>
                    <dd>
                        <StateChip :state="DRIVE_LOOK[driveState] || 'failed'">{{ t(`c_boxpages.bv_state_${driveState}`) }}</StateChip>
                        <span class="bx-detail">{{ t(`c_boxpages.bv_about_${driveState}`) }}</span>
                    </dd>
                    <template v-if="driveState === 'ready' && drive.chosen.bytes"><dt>{{ t('c_boxpages.bv_free') }}</dt><dd>{{ t('c_boxpages.bv_free_fmt', { free: mb(drive.chosen.free), total: mb(drive.chosen.bytes) }) }}</dd></template>
                    <dt>{{ t('c_boxpages.bv_folder') }}</dt><dd data-no-i18n>{{ state.target.folder }}</dd>
                </template>
                <template v-if="state.target.has_secret"><dt><Icon name="key" size="sm" /></dt><dd>{{ t('c_personal.bkd_target_key_stored') }}</dd></template>
            </dl>
            <p v-else>{{ t('c_personal.bkd_target_set_hidden') }}</p>

            <template v-if="state.can_manage && state.ready">
                <div v-if="!editing" class="frame-card-foot">
                    <Btn variant="primary" @click="editing = true">{{ state.target_set ? t('c_boxpages.bk_change') : t('c_boxpages.bk_set') }}</Btn>
                    <Btn v-if="drive && !drive.resting" variant="secondary" :disabled="busy" @click="rest(true)"><Icon name="pause" size="sm" />{{ t('c_boxpages.bv_rest') }}</Btn>
                    <Btn v-if="drive && drive.resting" variant="secondary" :disabled="busy" @click="rest(false)"><Icon name="play" size="sm" />{{ t('c_boxpages.bv_use') }}</Btn>
                    <Btn v-if="state.target_set" variant="ghost" :disabled="busy" @click="remove">{{ t('c_personal.bkd_remove') }}</Btn>
                </div>
                <form v-else class="wz-form bx-edit" @submit.prevent="save">
                    <p class="field-label">{{ t('c_personal.bkd_kind') }}</p>
                    <ChoiceCards v-model="form.kind" :label="t('c_personal.bkd_kind')" :options="PLACES.map(([k, icon]) => ({ value: k, icon, label: t(`c_personal.bkd_target_${k}`) }))" />
                    <BackupDriveChoice v-if="form.kind === 'drive'" v-model="form.destination" :drive="state.drive" :size="mb" />
                    <Field v-else :label="t(`c_personal.bkd_destination_${form.kind}`)">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.destination" type="text" required maxlength="500" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <template v-if="form.kind === 'rsync'">
                        <Field :label="t('c_personal.bkd_port')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.port" type="number" inputmode="numeric" min="1" max="65535"></template>
                        </Field>
                        <Field :label="t('c_personal.bkd_ssh_key')" :hint="t('c_personal.bkd_ssh_key_note')">
                            <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="form.secret" :aria-describedby="describedBy" rows="4" maxlength="16000" autocomplete="off" spellcheck="false"></textarea></template>
                        </Field>
                    </template>
                    <template v-if="form.kind === 's3'">
                        <Field :label="t('c_personal.bkd_endpoint')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.endpoint" type="text" required maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://"></template>
                        </Field>
                        <Field :label="t('c_personal.bkd_region')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.region" type="text" maxlength="40" autocomplete="off" spellcheck="false"></template>
                        </Field>
                        <Field :label="t('c_personal.bkd_prefix')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.prefix" type="text" maxlength="200" autocomplete="off" spellcheck="false"></template>
                        </Field>
                        <SecretInput v-model="form.access_key" :label="t('c_personal.bkd_access_key')" name="backup-access-key" />
                        <SecretInput v-model="form.secret" :label="t('c_personal.bkd_secret_key')" :hint="t('c_personal.bkd_secret_key_note')" name="backup-secret-key" />
                    </template>
                    <div class="wz-actions">
                        <Btn variant="ghost" :disabled="busy" @click="editing = false; fill()">{{ t('c_boxpages.cancel') }}</Btn>
                        <span class="wz-grow"></span>
                        <Btn type="submit" variant="primary" :disabled="busy || !form.destination">{{ t('c_personal.bkd_save') }}</Btn>
                    </div>
                </form>
            </template>
            <p v-else-if="!state.can_manage" class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.bkd_operator_only') }}</p>
        </FrameCard>

    </NodeFrame>
</template>

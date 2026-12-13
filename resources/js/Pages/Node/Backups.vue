<script setup>
/**
 * The backups page. It shows, for each kind of backup, when the last one was made, checked and
 * sent to the second place. The node operator sets the second place and starts a check.
 * A key typed here goes to the vault. The server never sends it back.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ ready: Boolean, can_manage: Boolean, target_set: Boolean, target: Object, kinds: Array, database: Object });
const { t } = useI18n();
const state = ref({ ready: props.ready, can_manage: props.can_manage, target_set: props.target_set, target: props.target, kinds: props.kinds, database: props.database });
const busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ kind: 'folder', destination: '', port: 22, endpoint: '', region: '', prefix: '', access_key: '', secret: '' });
const form = ref(blank());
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
        state.value = j;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
async function refresh() {
    try {
        const r = await fetch('/node/backups/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = await r.json();
    } catch { /* The next refresh tries again. */ }
}
const save = () => call('POST', '/target', form.value, t('c_personal.bkd_saved')).then(ok => { if (ok) fill(); });
const remove = () => call('DELETE', '/target', null, t('c_personal.bkd_removed')).then(ok => { if (ok) fill(); });
const check = () => call('POST', '/check', null, t('c_personal.bkd_check_started'));

onMounted(() => { fill(); timer = setInterval(refresh, 15000); });
onBeforeUnmount(() => clearInterval(timer));

const when = v => (v ? new Date(v).toLocaleString() : t('c_personal.bkd_none_yet'));
// The size in the unit that fits it. A backup of a few small files is shown in KB, never as "0.0 MB".
const mb = n => {
    const b = Number(n) || 0;
    if (b < 1024) return t('c_personal.bkr_size_bytes_fmt', { n: b });
    if (b < 1048576) return t('c_personal.bkr_size_kb_fmt', { kb: (b / 1024).toFixed(b < 10240 ? 1 : 0) });
    if (b < 1073741824) return t('c_personal.bkd_size_fmt', { mb: (b / 1048576).toFixed(1) });
    return t('c_personal.bkr_size_gb_fmt', { gb: (b / 1073741824).toFixed(1) });
};
</script>

<template>
    <NodeFrame page="node-backups" :title="t('c_personal.set_nav_backups')">
        <template #intro>{{ t('c_personal.bkd_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.bkd_not_ready') }}</p>

        <section v-for="k in state.kinds" :key="k.kind" class="app-setting-card" :aria-labelledby="`bkd-${k.kind}`">
            <h3 :id="`bkd-${k.kind}`">{{ t(`c_personal.bkd_kind_${k.kind}`) }}</h3>
            <p class="muted">{{ t(`c_personal.bkd_kind_${k.kind}_note`) }}</p>
            <dl class="bkd">
                <dt>{{ t('c_personal.bkd_last_backup') }}</dt>
                <dd>{{ when(k.last_backup?.made_at) }}<span v-if="k.last_backup" class="muted"> · {{ mb(k.last_backup.bytes) }}</span></dd>
                <dt>{{ t('c_personal.bkd_last_check') }}</dt>
                <dd>
                    <template v-if="k.last_check">
                        <span class="settings-pill">{{ t(`c_personal.bkd_status_${k.last_check.status}`) }}</span> {{ when(k.last_check.at) }}
                        <span v-if="k.last_check.detail" class="field-error bkd-detail">{{ k.last_check.detail }}</span>
                    </template>
                    <template v-else>{{ t('c_personal.bkd_none_yet') }}</template>
                </dd>
                <dt>{{ t('c_personal.bkd_last_delivery') }}</dt>
                <dd>
                    <template v-if="k.last_delivery">
                        <span class="settings-pill">{{ t(`c_personal.bkd_status_${k.last_delivery.status}`) }}</span> {{ when(k.last_delivery.at) }}
                        <span v-if="k.last_delivery.status === 'running'" class="muted"> · {{ t('c_personal.bkd_progress_fmt', { done: k.last_delivery.files_done, total: k.last_delivery.files_total }) }}</span>
                        <span v-if="k.last_delivery.detail" class="field-error bkd-detail">{{ k.last_delivery.detail }}</span>
                    </template>
                    <template v-else>{{ t('c_personal.bkd_none_yet') }}</template>
                </dd>
                <dt>{{ t('c_personal.bkd_last_good') }}</dt>
                <dd>{{ when(k.last_good_delivery?.at) }}</dd>
            </dl>
        </section>

        <section class="app-setting-card" aria-labelledby="bkr-database">
            <h3 id="bkr-database">{{ t('c_personal.bkr_database_title') }}</h3>
            <p class="muted">{{ t('c_personal.bkr_database_note') }}</p>
            <dl class="bkd">
                <dt>{{ t('c_personal.bkd_last_backup') }}</dt>
                <dd>{{ when(state.database?.made_at) }}<span v-if="state.database" class="muted"> · {{ mb(state.database.bytes) }}</span></dd>
                <template v-if="state.database">
                    <dt>{{ t('c_personal.bkr_database_tables') }}</dt>
                    <dd>{{ t('c_personal.bkr_database_tables_fmt', { written: state.database.tables, left_out: state.database.left_out }) }}</dd>
                </template>
            </dl>
        </section>

        <section class="app-setting-card" aria-labelledby="bkd-target">
            <h3 id="bkd-target">{{ t('c_personal.bkd_target_title') }}</h3>
            <p class="muted">{{ t('c_personal.bkd_target_note') }}</p>
            <p v-if="!state.target_set">{{ t('c_personal.bkd_target_none') }}</p>
            <p v-else-if="state.target">
                {{ t('c_personal.bkd_target_now') }}: <strong>{{ state.target.destination }}</strong>
                <span class="muted"> · {{ t(`c_personal.bkd_target_${state.target.kind}`) }}</span>
                <span v-if="state.target.has_secret" class="muted"> · {{ t('c_personal.bkd_target_key_stored') }}</span>
            </p>
            <p v-else>{{ t('c_personal.bkd_target_set_hidden') }}</p>

            <form v-if="state.can_manage && state.ready" class="bkd-form" @submit.prevent="save">
                <Field :label="t('c_personal.bkd_kind')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.kind">
                        <option value="folder">{{ t('c_personal.bkd_target_folder') }}</option>
                        <option value="rsync">{{ t('c_personal.bkd_target_rsync') }}</option>
                        <option value="s3">{{ t('c_personal.bkd_target_s3') }}</option>
                    </select></template>
                </Field>
                <Field :label="t(`c_personal.bkd_destination_${form.kind}`)">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.destination" type="text" required maxlength="500" autocomplete="off" spellcheck="false"></template>
                </Field>
                <template v-if="form.kind === 'rsync'">
                    <Field :label="t('c_personal.bkd_port')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.port" type="number" min="1" max="65535"></template>
                    </Field>
                    <Field :label="t('c_personal.bkd_ssh_key')">
                        <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.secret" rows="4" maxlength="16000" autocomplete="off" spellcheck="false"></textarea></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.bkd_ssh_key_note') }}</p>
                </template>
                <template v-if="form.kind === 's3'">
                    <Field :label="t('c_personal.bkd_endpoint')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.endpoint" type="text" required maxlength="300" autocomplete="off" spellcheck="false" placeholder="https://"></template>
                    </Field>
                    <Field :label="t('c_personal.bkd_region')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.region" type="text" maxlength="40" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t('c_personal.bkd_prefix')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.prefix" type="text" maxlength="200" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t('c_personal.bkd_access_key')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.access_key" type="text" maxlength="200" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t('c_personal.bkd_secret_key')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.secret" type="text" maxlength="200" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.bkd_secret_key_note') }}</p>
                </template>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.bkd_save') }}</Btn>
                    <Btn variant="ghost" v-if="state.target_set" :disabled="busy" @click="remove">{{ t('c_personal.bkd_remove') }}</Btn>
                </div>
            </form>
            <p v-else-if="!state.can_manage" class="muted">{{ t('c_personal.bkd_operator_only') }}</p>
        </section>

        <section v-if="state.can_manage" class="app-setting-card" aria-labelledby="bkd-check">
            <h3 id="bkd-check">{{ t('c_personal.bkd_check_title') }}</h3>
            <p class="muted">{{ t('c_personal.bkd_check_note') }}</p>
            <Btn variant="secondary" :disabled="busy" @click="check">{{ t('c_personal.bkd_check_now') }}</Btn>
        </section>
    </NodeFrame>
</template>

<style scoped>
.bkd { display: grid; grid-template-columns: minmax(8rem, max-content) 1fr; gap: 0.25rem 1rem; margin: 0; }
.bkd dt { font-weight: 600; } .bkd dd { margin: 0; overflow-wrap: anywhere; }
.bkd-detail { display: block; }
.bkd-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.bkd-form label { display: grid; gap: 0.25rem; }
@media (max-width: 30rem) { .bkd { grid-template-columns: 1fr; } }
</style>

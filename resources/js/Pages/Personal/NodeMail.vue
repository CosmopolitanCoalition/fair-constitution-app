<script setup>
/**
 * "Mail on this node" (lane node-mail, W-0501, W-0683).
 *
 * Everyone signed in sees their mail address on this node, whether their sign-in address is
 * confirmed, and mail they sent that failed. They can ask for a confirmation link, or change their
 * address: the new address counts only after its link is opened.
 * The person who acts for a mail domain sees its DNS records, copies each one, makes the signing
 * key, and checks the records in public DNS when they press Check.
 * The node operator switches the mail server on or off, sets the limits, and asks the box to start
 * or stop the mail program.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ view: Object });
const { t } = useI18n();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const newEmail = ref('');
const checks = ref({}); // domain -> list of records with "found"
const limits = ref({ ...(props.view.settings || {}) });
// Each limit with the key of its label. The keys are written out so the text tools find them.
const LIMIT_LABELS = {
    max_message_kb: 'c_personal.nml_limit_max_message_kb',
    max_attachment_kb: 'c_personal.nml_limit_max_attachment_kb',
    inbound_per_sender_hour: 'c_personal.nml_limit_inbound_per_sender_hour',
    outbound_per_person_hour: 'c_personal.nml_limit_outbound_per_person_hour',
    reset_per_address_hour: 'c_personal.nml_limit_reset_per_address_hour',
    reset_per_sender_hour: 'c_personal.nml_limit_reset_per_sender_hour',
    reset_link_minutes: 'c_personal.nml_limit_reset_link_minutes',
};
const LIMIT_KEYS = Object.keys(LIMIT_LABELS);

async function call(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/mail${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.account) { state.value = j; limits.value = { ...(j.settings || {}) }; }
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

const sendConfirm = () => call('/address', {}, t('c_personal.nml_confirm_sent'));
async function changeAddress() {
    const j = await call('/address', { email: newEmail.value }, t('c_personal.nml_change_sent'));
    if (j) newEmail.value = '';
}
const saveSettings = () => call('', { enabled: !!limits.value.enabled, ...Object.fromEntries(LIMIT_KEYS.map(k => [k, limits.value[k] === '' ? null : limits.value[k]])) }, t('c_personal.nml_saved'));
const server = action => call('/server', { action }, t('c_personal.nml_server_asked'));
const makeKey = d => call('/keys', { domain: d.domain }, t('c_personal.nml_key_made'));
async function check(d) {
    const j = await call('/check', { domain: d.domain });
    if (j && j.records) checks.value = { ...checks.value, [d.domain]: j.records };
}
const found = (d, r) => (checks.value[d.domain] || []).find(x => x.host === r.host && x.type === r.type)?.found;
async function copy(text) {
    try { await navigator.clipboard.writeText(text); notice.value = t('c_personal.nml_copied'); } catch { error.value = t('c_personal.nml_copy_failed'); }
}
</script>

<template>
    <SettingsShell current="mail" :title="t('c_personal.nml_title')">
        <template #intro>{{ t('c_personal.nml_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.nml_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="nml-me">
            <h3 id="nml-me">{{ t('c_personal.nml_me_title') }}</h3>
            <p v-if="state.my_address">{{ t('c_personal.nml_my_address', { address: state.my_address }) }}</p>
            <p v-else class="muted">{{ t('c_personal.nml_no_address') }}</p>
            <p>
                <strong>{{ state.account.email }}</strong>
                <span class="muted"> · {{ state.account.confirmed ? t('c_personal.nml_confirmed') : t('c_personal.nml_not_confirmed') }}</span>
            </p>
            <p v-if="state.account.waiting" class="muted">{{ t('c_personal.nml_waiting', { address: state.account.waiting }) }}</p>
            <template v-if="state.account.can_send">
                <Btn v-if="!state.account.confirmed" variant="secondary" :disabled="busy" @click="sendConfirm">{{ t('c_personal.nml_confirm_send') }}</Btn>
                <form @submit.prevent="changeAddress">
                    <Field id="nml-new" :label="t('c_personal.nml_change_label')"><template #control="{ id }">
                        <input :id="id" v-model="newEmail" type="email" maxlength="255" autocomplete="email" class="field-input" required>
                    </template></Field>
                    <p class="muted">{{ t('c_personal.nml_change_note') }}</p>
                    <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.nml_change_send') }}</Btn>
                </form>
            </template>
            <p v-else class="muted">{{ t('c_personal.nml_cannot_send') }}</p>
            <template v-if="state.failed.length">
                <h4>{{ t('c_personal.nml_failed_title') }}</h4>
                <ul class="settings-list">
                    <li v-for="(f, i) in state.failed" :key="i">{{ f.note }}</li>
                </ul>
            </template>
        </section>

        <section v-for="d in state.domains" :key="d.domain" class="app-setting-card" :aria-labelledby="`nml-d-${d.domain}`">
            <h3 :id="`nml-d-${d.domain}`">{{ t('c_personal.nml_domain_title', { domain: d.domain }) }}</h3>
            <p class="muted">{{ t('c_personal.nml_records_note') }}</p>
            <ul class="settings-list">
                <li v-for="r in d.records" :key="r.type + r.host" class="stack">
                    <span><strong>{{ r.type }}</strong> {{ r.host }}</span>
                    <code style="word-break: break-all">{{ r.value }}</code>
                    <span class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="copy(r.value)">{{ t('c_personal.nml_copy') }}</Btn>
                        <span v-if="found(d, r) === true">{{ t('c_personal.nml_found') }}</span>
                        <span v-else-if="found(d, r) === false" class="field-error">{{ t('c_personal.nml_missing') }}</span>
                        <span v-else-if="checks[d.domain]" class="muted">{{ t('c_personal.nml_unknown') }}</span>
                    </span>
                </li>
            </ul>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="check(d)">{{ t('c_personal.nml_check') }}</Btn>
                <Btn v-if="d.can_key" variant="secondary" :disabled="busy" @click="makeKey(d)">{{ d.has_key ? t('c_personal.nml_key_renew') : t('c_personal.nml_key_make') }}</Btn>
            </div>
            <p class="muted">{{ t('c_personal.nml_check_note') }}</p>
        </section>

        <section v-if="state.is_operator" class="app-setting-card" aria-labelledby="nml-op">
            <h3 id="nml-op">{{ t('c_personal.nml_op_title') }}</h3>
            <p class="muted">{{ state.own_server ? t('c_personal.nml_op_on') : t('c_personal.nml_op_off') }}</p>
            <form @submit.prevent="saveSettings">
                <CheckboxField v-model="limits.enabled" name="nml-enabled">{{ t('c_personal.nml_op_enabled') }}</CheckboxField>
                <Field v-for="k in LIMIT_KEYS" :id="`nml-${k}`" :key="k" :label="t(LIMIT_LABELS[k])"><template #control="{ id }">
                    <input :id="id" v-model.number="limits[k]" type="number" min="0" class="field-input">
                </template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.nml_save') }}</Btn>
            </form>
            <h4>{{ t('c_personal.nml_server_title') }}</h4>
            <p v-if="state.server" class="muted">{{ (state.server.lines || []).join(' ') }}</p>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="server('start')">{{ t('c_personal.nml_server_start') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="server('stop')">{{ t('c_personal.nml_server_stop') }}</Btn>
            </div>
            <h4>{{ t('c_personal.nml_steps_title') }}</h4>
            <ol>
                <li>{{ t('c_personal.nml_step_config', { command: state.commands?.config }) }}</li>
                <li>{{ t('c_personal.nml_step_dns') }}</li>
                <li>{{ t('c_personal.nml_step_port') }}</li>
                <li>{{ t('c_personal.nml_step_reverse', { host: state.mail_host || '' }) }}</li>
                <li>{{ t('c_personal.nml_step_start', { command: state.commands?.start }) }}</li>
            </ol>
        </section>
    </SettingsShell>
</template>

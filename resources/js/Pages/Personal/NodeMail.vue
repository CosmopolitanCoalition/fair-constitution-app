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
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { Link } from '@inertiajs/vue3';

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
    <MePage settings :title="t('c_personal.nml_title')">
        <template #intro>{{ t('c_personal.nml_intro') }}</template>
        <template #actions>
            <Link href="/settings/domains" class="btn btn--ghost btn--sm"><Icon name="globe" size="sm" />{{ t('c_personal.adr_nav') }}</Link>
        </template>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!state.ready" class="settings-notice"><Icon name="clock" size="sm" /> {{ t('c_personal.nml_not_ready') }}</p>

        <section class="frame-card" aria-labelledby="nml-me">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="nml-me">{{ t('c_personal.nml_me_title') }}</h2></div>
            <EmptyState v-if="!state.my_address" icon="mail" :title="t('c_me.nm_no_address_title')" :body="t('c_personal.nml_no_address')">
                <Link href="/settings/domains" class="btn btn--ghost btn--sm">{{ t('c_personal.adr_nav') }}</Link>
            </EmptyState>
            <p v-else>{{ t('c_personal.nml_my_address', { address: state.my_address }) }}</p>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-s">{{ t('c_me.nm_signin_address') }}</span>
                        <span class="frame-row-t">{{ state.account.email }}</span>
                        <span v-if="state.account.waiting" class="frame-row-s">{{ t('c_personal.nml_waiting', { address: state.account.waiting }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="state.account.confirmed" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.nml_confirmed') }}</span>
                        <span v-else class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_personal.nml_not_confirmed') }}</span>
                        <Btn v-if="state.account.can_send && !state.account.confirmed" variant="secondary" size="sm" :disabled="busy" @click="sendConfirm">{{ t('c_personal.nml_confirm_send') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="state.account.can_send" class="me-form" @submit.prevent="changeAddress">
                <Field id="nml-new" :label="t('c_personal.nml_change_label')" :hint="t('c_personal.nml_change_note')"><template #control="{ id, describedBy }">
                    <input :id="id" v-model="newEmail" type="email" maxlength="255" autocomplete="email" class="field-input" required :aria-describedby="describedBy">
                </template></Field>
                <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.nml_change_send') }}</Btn></div>
            </form>
            <p v-else class="frame-row-s">{{ t('c_personal.nml_cannot_send') }}</p>
            <template v-if="state.failed.length">
                <h3>{{ t('c_personal.nml_failed_title') }}</h3>
                <ul class="frame-list">
                    <li v-for="(f, i) in state.failed" :key="i" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ f.note }}</span></span>
                        <span class="frame-row-end"><span class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_me.nm_not_sent') }}</span></span>
                    </li>
                </ul>
            </template>
        </section>

        <section v-for="d in state.domains" :key="d.domain" class="frame-card" :aria-labelledby="`nml-d-${d.domain}`">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 :id="`nml-d-${d.domain}`">{{ t('c_personal.nml_domain_title', { domain: d.domain }) }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.nml_records_note') }}</p>
            <ul class="frame-list">
                <li v-for="r in d.records" :key="r.type + r.host" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.type }} · {{ r.host }}</span>
                        <code class="frame-row-s nm-value">{{ r.value }}</code>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="found(d, r) === true" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.nml_found') }}</span>
                        <span v-else-if="found(d, r) === false" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.nml_missing') }}</span>
                        <span v-else-if="checks[d.domain]" class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.nml_unknown') }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="copy(r.value)"><Icon name="copy" size="sm" />{{ t('c_personal.nml_copy') }}</Btn>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn variant="secondary" :disabled="busy" @click="check(d)"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.nml_check') }}</Btn>
                <Btn v-if="d.can_key" variant="secondary" :disabled="busy" @click="makeKey(d)"><Icon name="key" size="sm" />{{ d.has_key ? t('c_personal.nml_key_renew') : t('c_personal.nml_key_make') }}</Btn>
            </div>
            <p class="frame-row-s">{{ t('c_personal.nml_check_note') }}</p>
        </section>

        <section v-if="state.is_operator" class="frame-card" aria-labelledby="nml-op">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="nml-op">{{ t('c_personal.nml_op_title') }}</h2></div>
            <p>
                <span v-if="state.own_server" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.nml_op_on') }}</span>
                <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.nml_op_off') }}</span>
            </p>
            <form class="me-form" @submit.prevent="saveSettings">
                <CheckboxField v-model="limits.enabled" name="nml-enabled">{{ t('c_personal.nml_op_enabled') }}</CheckboxField>
                <div class="me-form-pair">
                    <Field v-for="k in LIMIT_KEYS" :id="`nml-${k}`" :key="k" :label="t(LIMIT_LABELS[k])"><template #control="{ id }">
                        <input :id="id" v-model.number="limits[k]" type="number" min="0" class="field-input">
                    </template></Field>
                </div>
                <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.nml_save') }}</Btn></div>
            </form>
            <h3>{{ t('c_personal.nml_server_title') }}</h3>
            <p v-if="state.server && (state.server.lines || []).length" class="frame-row-s">{{ (state.server.lines || []).join(' ') }}</p>
            <div class="frame-card-foot">
                <Btn variant="secondary" :disabled="busy" @click="server('start')"><Icon name="play" size="sm" />{{ t('c_personal.nml_server_start') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="server('stop')"><Icon name="stop" size="sm" />{{ t('c_personal.nml_server_stop') }}</Btn>
            </div>
            <h3>{{ t('c_personal.nml_steps_title') }}</h3>
            <ol class="nm-steps">
                <li>{{ t('c_personal.nml_step_config', { command: state.commands?.config }) }}</li>
                <li>{{ t('c_personal.nml_step_dns') }}</li>
                <li>{{ t('c_personal.nml_step_port') }}</li>
                <li>{{ t('c_personal.nml_step_reverse', { host: state.mail_host || '' }) }}</li>
                <li>{{ t('c_personal.nml_step_start', { command: state.commands?.start }) }}</li>
            </ol>
        </section>
    </MePage>
</template>

<style scoped>
/* A record value is long; it wraps at any point so it is read whole on a phone. */
.nm-value { overflow-wrap: anywhere; word-break: break-all; }
.nm-steps { margin: 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-2); }
</style>

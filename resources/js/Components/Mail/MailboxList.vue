<script setup>
/**
 * W-0568, W-0547: the mailboxes a person connected by their own servers (IMAP and SMTP), on the mail
 * page. A mailbox is connected with an address and a password, or with a stored credential named by
 * its name. The password goes to the server once and is never sent back to this page.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';

const emit = defineEmits(['changed', 'senders']);
const { t, locale } = useI18n();
const state = ref({ data: [], credentials: { imap: [], smtp: [] } });
const busy = ref(false), error = ref(''), notice = ref('');
const removing = ref(null), withMail = ref(false), more = ref(false);
const blank = () => ({ how: 'password', address: '', name: '', username: '', password: '', imap_host: '', imap_port: '', smtp_host: '', smtp_port: '', imap_secret_id: '', smtp_secret_id: '' });
const form = ref(blank());
const guessed = ref({ imap: '', smtp: '' });
const stored = computed(() => form.value.how === 'stored');

async function call(path = '', method = 'GET', data = null, done = '') {
    if (method !== 'GET') { busy.value = true; error.value = ''; notice.value = ''; }
    try {
        const r = await csrfFetch(`/connections/mailboxes${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.part ? `${t(`c_personal.mbx_part_${j.part}`)}: ${j.message}` : (j.message || t('c_personal.failed')));
        state.value = j;
        emit('senders', j.senders || []);
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { if (method !== 'GET') busy.value = false; }
}

// The server names most providers use. The person can change them; a changed name is never written over.
function guess() {
    const domain = form.value.address.split('@')[1]?.trim().toLowerCase();
    if (!domain) return;
    for (const kind of ['imap', 'smtp']) {
        if (form.value[`${kind}_host`] === guessed.value[kind]) form.value[`${kind}_host`] = guessed.value[kind] = `${kind}.${domain}`;
    }
}

// A copy runs apart from the page. The page looks again until the time of the last copy changes.
let timer = null;
function watchCopy(id, before, left = 40) {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const j = await call();
        const box = j?.data?.find(b => b.id === id);
        if (box && box.checked_at === before && left > 0) { watchCopy(id, before, left - 1); return; }
        notice.value = '';
        emit('changed');
    }, 3000);
}
onMounted(() => call());
onBeforeUnmount(() => clearTimeout(timer));

async function connect() {
    const f = form.value;
    const data = { address: f.address, name: f.name || null };
    if (stored.value) Object.assign(data, { imap_secret_id: f.imap_secret_id, smtp_secret_id: f.smtp_secret_id || null });
    else Object.assign(data, { password: f.password, username: f.username || null, imap_host: f.imap_host, imap_port: f.imap_port || null, smtp_host: f.smtp_host || null, smtp_port: f.smtp_port || null });
    const known = state.value.data.map(b => b.id);
    const j = await call('', 'POST', data, t('c_personal.mbx_connected'));
    if (!j) return;
    form.value = blank(); guessed.value = { imap: '', smtp: '' }; more.value = false;
    const box = j.data.find(b => !known.includes(b.id));
    if (box) watchCopy(box.id, box.checked_at);
    emit('changed');
}
const copy = async b => { if (await call(`/${b.id}/copy`, 'POST', null, t('c_personal.mbx_copying'))) watchCopy(b.id, b.checked_at); };
const turn = b => call(`/${b.id}`, 'PATCH', { enabled: !b.enabled });
const askRemove = b => { removing.value = b.id; withMail.value = false; };
const remove = async b => { if (await call(`/${b.id}`, 'DELETE', { with_mail: withMail.value })) { removing.value = null; emit('changed'); } };
const stamp = v => parseTs(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
const LOOK = { ok: ['frame-chip--ok', 'check', 'mbx_ready'], failed: ['frame-chip--warn', 'alert-triangle', 'mbx_failed'], off: ['frame-chip--muted', 'x', 'mbx_stopped'], new: ['frame-chip--info', 'clock', 'mbx_waiting'] };
const look = b => LOOK[b.enabled ? (b.status || 'new') : 'off'] || LOOK.new;
</script>

<template>
    <section class="frame-card" aria-labelledby="mbx-h">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="mbx-h">{{ t('c_personal.mbx_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.mbx_intro') }}</p>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!state.data.length" class="muted">{{ t('c_personal.mbx_none') }}</p>
        <ul v-else class="frame-list">
            <li v-for="b in state.data" :key="b.id" class="frame-row mbx-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ b.name }}</span>
                    <span class="frame-row-s">{{ b.address }}<template v-if="b.checked_at"> · {{ t('c_personal.mbx_checked', { when: stamp(b.checked_at) }) }}</template></span>
                    <span v-if="b.message" class="frame-row-s">{{ b.message }}</span>
                </span>
                <span class="frame-row-end">
                    <span class="frame-chip" :class="look(b)[0]"><Icon :name="look(b)[1]" size="sm" />{{ t(`c_personal.${look(b)[2]}`) }}</span>
                    <span v-if="!b.sends" class="frame-chip frame-chip--muted"><Icon name="eye" size="sm" />{{ t('c_personal.mbx_reads_only') }}</span>
                    <Btn v-if="b.enabled" variant="secondary" size="sm" :disabled="busy" @click="copy(b)">{{ t('c_personal.mbx_copy') }}</Btn>
                    <Btn variant="ghost" size="sm" :disabled="busy" @click="turn(b)">{{ b.enabled ? t('c_personal.mbx_stop') : t('c_personal.mbx_start') }}</Btn>
                    <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="removing === b.id" @click="askRemove(b)">{{ t('c_personal.mbx_remove') }}</Btn>
                </span>
                <div v-if="removing === b.id" class="mbx-remove">
                    <p>{{ t('c_personal.mbx_remove_q', { name: b.name }) }}</p>
                    <CheckboxField v-model="withMail">{{ t('c_personal.mbx_remove_mail') }}</CheckboxField>
                    <div class="cluster">
                        <Btn variant="primary" size="sm" :disabled="busy" @click="remove(b)">{{ t('c_personal.mbx_remove_yes') }}</Btn>
                        <Btn variant="ghost" size="sm" @click="removing = null">{{ t('c_personal.mbx_keep') }}</Btn>
                    </div>
                </div>
            </li>
        </ul>

        <h3 id="mbx-add">{{ t('c_personal.mbx_add') }}</h3>
        <form class="me-form" aria-labelledby="mbx-add" @submit.prevent="connect">
            <Field :label="t('c_personal.mbx_how')">
                <template #control="{ id }"><select :id="id" v-model="form.how" class="select"><option value="password">{{ t('c_personal.mbx_how_password') }}</option><option value="stored">{{ t('c_personal.mbx_how_stored') }}</option></select></template>
            </Field>
            <Field :label="t('c_personal.mbx_address')">
                <template #control="{ id }"><input :id="id" v-model="form.address" class="field-input" type="email" required maxlength="254" autocomplete="off" :placeholder="'name@example.org'" @change="guess"></template>
            </Field>
            <template v-if="stored">
                <p v-if="!state.credentials.imap.length" class="muted">{{ t('c_personal.mbx_no_cred') }} <a href="/connections">{{ t('c_personal.olc_goto_credentials') }}</a></p>
                <div v-else class="me-form-pair">
                    <Field :label="t('c_personal.mbx_imap_cred')">
                        <template #control="{ id }"><select :id="id" v-model="form.imap_secret_id" class="select" required><option value="" disabled>{{ t('c_personal.olc_choose') }}</option><option v-for="c in state.credentials.imap" :key="c.id" :value="c.id">{{ c.name }}</option></select></template>
                    </Field>
                    <Field :label="t('c_personal.mbx_smtp_cred')">
                        <template #control="{ id }"><select :id="id" v-model="form.smtp_secret_id" class="select"><option value="">{{ t('c_personal.mbx_no_sending') }}</option><option v-for="c in state.credentials.smtp" :key="c.id" :value="c.id">{{ c.name }}</option></select></template>
                    </Field>
                </div>
            </template>
            <template v-else>
                <SecretInput v-model="form.password" :label="t('c_personal.mbx_password')" :hint="t('c_personal.mbx_password_hint')" required />
                <div class="me-form-pair">
                    <Field :label="t('c_personal.mbx_imap_host')">
                        <template #control="{ id }"><input :id="id" v-model="form.imap_host" class="field-input" type="text" required maxlength="253" autocomplete="off" autocapitalize="none" spellcheck="false" :placeholder="'imap.example.org'"></template>
                    </Field>
                    <Field :label="t('c_personal.mbx_smtp_host')" :hint="t('c_personal.mbx_smtp_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="form.smtp_host" class="field-input" type="text" maxlength="253" autocomplete="off" autocapitalize="none" spellcheck="false" :placeholder="'smtp.example.org'" :aria-describedby="describedBy"></template>
                    </Field>
                </div>
            </template>
            <div><Btn variant="ghost" :aria-expanded="more" @click="more = !more"><Icon :name="more ? 'chevron-down' : 'chevron-right'" size="sm" />{{ t('c_personal.mbx_more') }}</Btn></div>
            <template v-if="more">
                <Field :label="t('c_personal.mbx_name')">
                    <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" type="text" maxlength="80" autocomplete="off"></template>
                </Field>
                <template v-if="!stored">
                    <Field :label="t('c_personal.mbx_username')" :hint="t('c_personal.mbx_username_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="form.username" class="field-input" type="text" maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false" :aria-describedby="describedBy"></template>
                    </Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.mbx_imap_port')" :hint="t('c_personal.mbx_port_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="form.imap_port" class="field-input" type="number" min="1" max="65535" :aria-describedby="describedBy"></template>
                        </Field>
                        <Field :label="t('c_personal.mbx_smtp_port')" :hint="t('c_personal.mbx_port_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="form.smtp_port" class="field-input" type="number" min="1" max="65535" :aria-describedby="describedBy"></template>
                        </Field>
                    </div>
                </template>
            </template>
            <div><Btn type="submit" variant="primary" :disabled="busy || (stored && !state.credentials.imap.length)">{{ busy ? t('c_personal.mbx_connecting') : t('c_personal.mbx_connect') }}</Btn></div>
        </form>
    </section>
</template>

<style scoped>
.mbx-row { flex-wrap: wrap; align-items: flex-start; }
.mbx-remove { flex: 1 1 100%; display: grid; gap: var(--space-2); }
</style>

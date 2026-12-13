<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { useDraft } from '@/composables/useDraft';
import Btn from '@/Components/Ui/Btn.vue';
// Lane many-accounts (W-0606): the name the person gave the account an item was copied from.
import { useAccountNames } from '@/composables/useAccountNames.js';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';

const { t, locale } = useI18n();
const { accountName } = useAccountNames(); // lane many-accounts
const busy = ref(false), error = ref(''), notice = ref('');
const counts = ref({ data: [], total: { unread: 0, flagged: 0, due: 0 } });
const messages = ref([]), drafts = ref([]);
const view = ref({ unread: false, flagged: false, account: '' });
const opened = ref(null);
const draft = ref({ to: '', subject: '', body: '' });
// The mail the person is writing follows them to their next screen until they save it below.
const unsent = useDraft(() => 'mail:new', {
    get: () => ({ text: draft.value.body, fields: { to: draft.value.to, subject: draft.value.subject } }),
    set: d => { draft.value = { to: d.fields?.to || '', subject: d.fields?.subject || '', body: d.text || '' }; },
});

async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function load() {
    const q = new URLSearchParams();
    if (view.value.unread) q.set('unread', '1');
    if (view.value.flagged) q.set('flagged', '1');
    if (view.value.account) q.set('account', view.value.account);
    if (labelId.value) q.set('label_id', labelId.value); // lane labels-projects
    counts.value = await wapi('/mail/counts');
    const all = (await wapi(`/mail/messages?${q}`)).data;
    const words = (view.value.q || '').toLowerCase();
    messages.value = words ? all.filter(m => `${m.from_name} ${m.from_email} ${m.subject} ${m.preview}`.toLowerCase().includes(words)) : all;
    drafts.value = (await wapi('/mail/drafts')).data;
}
// Lane labels-projects (W-0604): the chosen label goes to the server with each read of the list.
const labelId = ref('');
watch(labelId, () => run(load));
onMounted(() => run(load));
watch(view, () => run(load), { deep: true });
const read = m => run(async () => { opened.value = (await wapi(`/mail/messages/${m.id}`)).data; if (!m.is_read) await wapi(`/mail/messages/${m.id}`, 'PATCH', { is_read: true }); await load(); });
const flag = m => run(async () => { await wapi(`/mail/messages/${m.id}`, 'PATCH', { is_flagged: !m.is_flagged }); await load(); });
const stamp = v => parseTs(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
const addresses = d => (typeof d.to_addresses === 'string' ? JSON.parse(d.to_addresses) : d.to_addresses).join(', ');

const save = () => run(async () => {
    const to = draft.value.to.split(/[\s,;]+/).filter(Boolean);
    await wapi('/mail/drafts', 'POST', { to_addresses: to, subject: draft.value.subject, body: draft.value.body });
    draft.value = { to: '', subject: '', body: '' };
    unsent.sent();
    notice.value = t('c_personal.ws_saved');
    await load();
});
const ask = d => run(async () => { await wapi(`/mail/drafts/${d.id}/request-send`, 'POST'); await load(); });
async function decide(d, verb) {
    const response = await csrfFetch(`/connections/drafts/${d.id}/${verb}`, { method: 'POST', headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || t('c_personal.failed'));
    await load();
}
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') view.value = { ...view.value, q: value };
    else if (verb === 'filter') view.value = { unread: value === 'unread', flagged: value === 'flagged', account: '', q: '' };
    else if (verb === 'open' && messages.value[Number(value) - 1]) read(messages.value[Number(value) - 1]);
    else if (verb === 'step') {
        const i = messages.value.findIndex(m => m.id === opened.value?.id);
        const m = messages.value[i < 0 ? 0 : i + Number(value)];
        if (m) read(m);
    }
});
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.mail_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="mail-counts">
            <h2 id="mail-counts">{{ t('c_personal.mail_counts') }}</h2>
            <p>{{ t('c_personal.mail_totals', { unread: counts.total.unread, flagged: counts.total.flagged, due: counts.total.due }) }}</p>
            <ul class="ws-list">
                <li v-for="a in counts.data" :key="a.account"><strong>{{ accountName(a.account) }}</strong> · {{ t('c_personal.mail_totals', { unread: a.unread, flagged: a.flagged, due: a.due }) }}</li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="mail-list">
            <h2 id="mail-list">{{ t('c_personal.mail_messages') }}</h2>
            <div class="app-setting-actions">
                <CheckboxField v-model="view.unread">{{ t('c_personal.mail_only_unread') }}</CheckboxField>
                <CheckboxField v-model="view.flagged">{{ t('c_personal.mail_only_flagged') }}</CheckboxField>
                <Field :label="t('c_personal.mail_account')"><template #control="{ id }">
                    <select :id="id" v-model="view.account" class="select"><option value="">{{ t('c_personal.tasks_all') }}</option><option v-for="a in counts.data" :key="a.account" :value="a.account">{{ accountName(a.account) }}</option></select>
                </template></Field>
                <LabelFilter v-model="labelId" />
            </div>
            <p v-if="!messages.length" class="muted">{{ t('c_personal.mail_none') }}</p>
            <ul class="ws-list">
                <li v-for="m in messages" :key="m.id">
                    <Btn variant="secondary" :disabled="busy" @click="read(m)"><strong v-if="!m.is_read">{{ m.subject || t('c_personal.mail_no_subject') }}</strong><template v-else>{{ m.subject || t('c_personal.mail_no_subject') }}</template></Btn>
                    <span class="muted"> {{ m.from_name || m.from_email }} · {{ stamp(m.received_at) }} · {{ accountName(m.account) }}</span>
                    <Btn variant="secondary" :disabled="busy" @click="flag(m)">{{ m.is_flagged ? t('c_personal.mail_unflag') : t('c_personal.mail_flag') }}</Btn>
                    <ItemLabels kind="mail" :item-key="m.id" @changed="labelId && run(load)" />
                    <p class="muted">{{ m.preview }}</p>
                </li>
            </ul>
            <article v-if="opened" class="app-setting-card" aria-live="polite">
                <h3>{{ opened.subject }}</h3>
                <p class="muted">{{ opened.from_name }} {{ opened.from_email }} · {{ stamp(opened.received_at) }} · {{ accountName(opened.account) }}</p>
                <pre class="ws-body">{{ opened.body || opened.preview }}</pre>
            </article>
        </section>

        <section class="app-setting-card" aria-labelledby="mail-drafts">
            <h2 id="mail-drafts">{{ t('c_personal.mail_drafts') }}</h2>
            <p>{{ t('c_personal.mail_drafts_body') }}</p>
            <p v-if="!drafts.length" class="muted">{{ t('c_personal.mail_drafts_none') }}</p>
            <article v-for="d in drafts" :key="d.id" class="ws-draft">
                <h3>{{ d.subject }} <small>({{ t('c_personal.mail_status_' + d.status) }})</small></h3>
                <p class="muted">{{ t('c_personal.to') }}: {{ addresses(d) }}</p>
                <pre class="ws-body">{{ d.body }}</pre>
                <Btn v-if="d.status === 'draft'" variant="secondary" :disabled="busy" @click="ask(d)">{{ t('c_personal.mail_ask') }}</Btn>
                <template v-if="d.status === 'pending'">
                    <Btn variant="primary" :disabled="busy" @click="run(() => decide(d, 'approve'))">{{ t('c_personal.approve') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="run(() => decide(d, 'reject'))">{{ t('c_personal.reject') }}</Btn>
                </template>
            </article>
            <form @submit.prevent="save" @focusout="unsent.leave()">
                <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                    <Btn variant="ghost" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                </p>
                <Field :label="t('c_personal.to')"><template #control="{ id }"><input :id="id" v-model="draft.to" required :placeholder="t('c_personal.mail_to_hint')" class="field-input"></template></Field>
                <Field :label="t('c_personal.mail_subject')"><template #control="{ id }"><input :id="id" v-model="draft.subject" required maxlength="400" class="field-input"></template></Field>
                <Field :label="t('c_personal.mail_body')"><template #control="{ id }"><textarea :id="id" v-model="draft.body" required rows="6" class="field-input"></textarea></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.mail_save_draft') }}</Btn>
            </form>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.ws-list { list-style: none; padding: 0; }
.ws-list li { margin-block: 0.5rem; overflow-wrap: anywhere; }
.ws-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.ws-draft { margin-block: 1rem; }
</style>

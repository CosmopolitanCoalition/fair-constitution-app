<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { sizeIn } from '@/lib/fileSize.js';
import { focusNext } from '@/lib/focusNext.js';
import { useDraft } from '@/composables/useDraft';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane many-accounts (W-0606): the name the person gave the account an item was copied from.
import { useAccountNames } from '@/composables/useAccountNames.js';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// W-0568, W-0547: the connected mailboxes, and the account a new mail goes out from.
import MailboxList from '@/Components/Mail/MailboxList.vue';
import { listText } from '@/lib/listText.js';

const { t, locale } = useI18n();
const { accountName, reload: readNames } = useAccountNames(); // lane many-accounts
const busy = ref(false), error = ref(''), notice = ref('');
const counts = ref({ data: [], total: { unread: 0, flagged: 0, due: 0 } });
const messages = ref([]), drafts = ref([]);
const view = ref({ unread: false, flagged: false, account: '', q: '' });
const senders = ref([]), from = ref('');
function onSenders(list) {
    senders.value = list;
    if (!list.some(s => s.account === from.value)) from.value = list[0]?.account || '';
}
const onMailbox = () => { readNames(); run(load); };
const opened = ref(null);
const draft = ref({ to: '', subject: '', body: '' });
const editing = ref(null); // the saved draft that is changed in the form
const aside = ref({ to: '', subject: '', body: '' }); // the new mail the person was writing before that
// The mail the person is writing follows them to their next screen until they save it below.
const unsent = useDraft(() => 'mail:new', {
    // While a saved draft is changed in the form, the new mail waits aside. It is not lost and not mixed with the change.
    get: () => { const d = editing.value ? aside.value : draft.value; return { text: d.body, fields: { to: d.to, subject: d.subject } }; },
    set: d => { const mail = { to: d.fields?.to || '', subject: d.fields?.subject || '', body: d.text || '' }; if (editing.value) aside.value = mail; else draft.value = mail; },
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
    if (view.value.q?.trim()) q.set('q', view.value.q.trim().slice(0, 120)); // W-0568: the server searches all mail, not only this page
    counts.value = await wapi('/mail/counts');
    const page = await wapi(`/mail/messages?${q}`);
    messages.value = page.data;
    older.value = page.next ? `${q}&before=${encodeURIComponent(page.next)}` : '';
    drafts.value = (await wapi('/mail/drafts')).data;
}
const older = ref(''); // the query of the next older page, or empty on the last one
const search = ref('');
const find = () => { view.value = { ...view.value, q: search.value }; };
const more = () => run(async () => {
    const page = await wapi(`/mail/messages?${older.value}`);
    messages.value.push(...page.data);
    older.value = page.next ? older.value.replace(/&before=[^&]*$/, '') + `&before=${encodeURIComponent(page.next)}` : '';
});
// Lane labels-projects (W-0604): the chosen label goes to the server with each read of the list.
const labelId = ref('');
watch(labelId, () => run(load));
onMounted(() => run(load));
watch(view, () => run(load), { deep: true });
const read = m => run(async () => { opened.value = (await wapi(`/mail/messages/${m.id}`)).data; files.value = null; readFiles(m.id, false); if (!m.is_read) { await wapi(`/mail/messages/${m.id}`, 'PATCH', { is_read: true }); m.is_read = true; await count(); } });
// Only the numbers are read again. The list keeps its older pages, so the person stays at their place.
const count = async () => { counts.value = await wapi('/mail/counts'); };
/* W-0568: the files of the open mail. They stay in the mailbox: the list is read when it is known here, else the person asks for it. */
const files = ref(null); // { known, files: [{ name, bytes, url }] }
async function send(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = r.status === 204 ? {} : await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function readFiles(id, ask) {
    const got = await send(`/connections/mail/${id}/files${ask ? '?ask=1' : ''}`, 'GET').catch(e => { if (ask) throw e; return null; });
    if (opened.value?.id === id) files.value = got;
}
const askFiles = () => run(() => readFiles(opened.value.id, true));
// The file is read first, so a mailbox that does not give it says why on the page.
const openFile = f => run(async () => {
    const r = await csrfFetch(f.url, { headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    const link = document.createElement('a');
    link.href = URL.createObjectURL(await r.blob());
    link.download = f.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
});
const size = n => (n >= 1048576 ? sizeIn((n / 1048576).toFixed(1), 'MB') : sizeIn(Math.max(1, Math.round(n / 1024)), 'KB'));
const flag = m => run(async () => { await wapi(`/mail/messages/${m.id}`, 'PATCH', { is_flagged: !m.is_flagged }); m.is_flagged = !m.is_flagged; await count(); });
const stamp = v => parseTs(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
const addresses = d => listText((typeof d.to_addresses === 'string' ? JSON.parse(d.to_addresses) : d.to_addresses));

const save = () => run(async () => {
    const to = draft.value.to.split(/[\s,;]+/).filter(Boolean);
    if (editing.value) await send(`/connections/drafts/${editing.value.id}`, 'PATCH', { to_addresses: to, subject: draft.value.subject, body: draft.value.body, account: from.value || null });
    else await wapi('/mail/drafts', 'POST', { to_addresses: to, subject: draft.value.subject, body: draft.value.body, account: from.value || null, in_reply_to: answers.value?.external_id || null });
    if (editing.value) closeForm();
    else { answers.value = null; draft.value = { to: '', subject: '', body: '' }; unsent.sent(); }
    notice.value = t('c_personal.ws_saved');
    await load();
});
// W-0568: an answer to the open mail. It goes out from the account the mail came to when that one sends,
// else from the first account that does. It waits for the person's yes, as every mail does.
const answers = ref(null); // the mail the form answers
function answer(m) {
    if (editing.value) closeForm();
    answers.value = m;
    const about = (m.subject || '').trim();
    draft.value = { to: m.from_email || '', subject: /^re:/i.test(about) ? about : t('c_personal.mail_re', { subject: about || t('c_personal.mail_no_subject') }), body: draft.value.body };
    if (senders.value.some(s => s.account === m.account)) from.value = m.account;
    toForm();
}
function toForm() {
    document.getElementById('mail-form')?.scrollIntoView?.({ block: 'start' });
    document.querySelector('#mail-form textarea')?.focus?.({ preventScroll: true });
}
/* W-0568: a saved draft is changed in the same form, or deleted after a second press. */
const deleting = ref('');
const OPEN = ['draft', 'pending', 'rejected'];
function change(d) {
    if (!editing.value) aside.value = { ...draft.value };
    editing.value = d; answers.value = null; deleting.value = '';
    draft.value = { to: addresses(d), subject: d.subject, body: d.body };
    if (senders.value.some(s => s.account === d.account)) from.value = d.account;
    toForm();
}
const erase = d => run(async () => { await send(`/connections/drafts/${d.id}`, 'DELETE'); deleting.value = ''; if (editing.value?.id === d.id) dropAnswer(); await load(); focusNext('mail-drafts'); });
function askDelete(d) { deleting.value = d.id; focusNext('mail-no-' + d.id); }
function keepDraft(d) { deleting.value = ''; focusNext('mail-del-' + d.id); }
// The form closes for a change, and the new mail that waited aside comes back.
function closeForm() { const mail = { ...aside.value }; editing.value = null; draft.value = mail; }
const dropAnswer = () => { if (editing.value) { closeForm(); return; } answers.value = null; draft.value = { to: '', subject: '', body: '' }; };
const ask = d => run(async () => { await wapi(`/mail/drafts/${d.id}/request-send`, 'POST'); await load(); });
async function decide(d, verb) {
    const response = await csrfFetch(`/connections/drafts/${d.id}/${verb}`, { method: 'POST', headers: { Accept: 'application/json' } });
    // A refused yes can change the sender of the mail, so the list is read again in both cases.
    const refused = response.ok ? '' : (await response.json().catch(() => ({}))).message || t('c_personal.failed');
    await load();
    if (refused) throw new Error(refused);
}
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') { search.value = value; find(); }
    else if (verb === 'filter') view.value = { unread: value === 'unread', flagged: value === 'flagged', account: '', q: (search.value = '') };
    else if (verb === 'open' && messages.value[Number(value) - 1]) read(messages.value[Number(value) - 1]);
    else if (verb === 'older') { if (older.value) more(); }
    else if (verb === 'files') { if (opened.value) (files.value?.known ? Promise.resolve() : askFiles()).then(() => focusNext('mail-files-h')); }
    else if (verb === 'step') {
        const i = messages.value.findIndex(m => m.id === opened.value?.id);
        const m = messages.value[i < 0 ? 0 : i + Number(value)];
        if (m) read(m);
    }
});
</script>

<template>
    <MePage page="workspace-inbox">
        <template #intro>{{ t('c_personal.mail_intro') }}</template>
        <template #actions><a href="#mail-drafts" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_me.mail_write') }}</a></template>
        <template #tabs>
            <form class="mail-search" role="search" @submit.prevent="find">
                <Field :label="t('c_personal.mail_search')"><template #control="{ id }"><input :id="id" v-model="search" type="search" maxlength="120" class="field-input" @search="find"></template></Field>
                <Btn type="submit" variant="secondary" size="sm" :disabled="busy">{{ t('c_personal.mail_search_go') }}</Btn>
            </form>
            <CheckboxField v-model="view.unread">{{ t('c_personal.mail_only_unread') }}</CheckboxField>
            <CheckboxField v-model="view.flagged">{{ t('c_personal.mail_only_flagged') }}</CheckboxField>
            <Field :label="t('c_personal.mail_account')"><template #control="{ id }">
                <select :id="id" v-model="view.account" class="select"><option value="">{{ t('c_personal.tasks_all') }}</option><option v-for="a in counts.data" :key="a.account" :value="a.account">{{ accountName(a.account) }}</option></select>
            </template></Field>
            <LabelFilter v-model="labelId" />
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok mail-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <div class="mail-layout" :class="{ 'mail-layout--open': opened }">
            <section class="frame-card" aria-labelledby="mail-list">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="mail-list">{{ t('c_personal.mail_messages') }}</h2></div>
                <p class="muted">{{ t('c_personal.mail_totals', { unread: counts.total.unread, flagged: counts.total.flagged, due: counts.total.due }) }}</p>
                <p v-if="view.q" role="status" class="muted">{{ t('c_personal.mail_found', { q: view.q }) }} <Btn variant="ghost" size="sm" @click="search = ''; find()">{{ t('c_personal.mail_search_clear') }}</Btn></p>
                <EmptyState v-if="!messages.length && view.q" icon="mail" :title="t('c_personal.mail_none_found')" :body="t('c_personal.mail_none_found_body')" />
                <EmptyState v-else-if="!messages.length" icon="mail" :title="t('c_personal.mail_none')" :body="counts.data.length ? '' : t('c_me.mail_none_body')">
                    <a v-if="!counts.data.length" href="#mbx-h" class="btn btn--primary btn--sm">{{ t('c_personal.mbx_add') }}</a>
                    <a v-if="!counts.data.length" href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="m in messages" :key="m.id" class="frame-row mail-row" :class="{ 'is-unread': !m.is_read }">
                        <Btn variant="row" class="mail-open" :aria-current="opened?.id === m.id ? 'true' : undefined" :disabled="busy" @click="read(m)">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ m.subject || t('c_personal.mail_no_subject') }}</span>
                                <span class="frame-row-s">{{ m.from_name || m.from_email }} · {{ stamp(m.received_at) }} · {{ accountName(m.account) }}</span>
                                <span class="frame-row-s mail-preview">{{ m.preview }}</span>
                            </span>
                        </Btn>
                        <span class="frame-row-end">
                            <span v-if="!m.is_read" class="frame-chip frame-chip--info"><Icon name="bell" size="sm" />{{ t('c_me.mail_unread') }}</span>
                            <ItemLabels kind="mail" :item-key="m.id" @changed="labelId && run(load)" />
                            <Btn variant="ghost" size="sm" :disabled="busy" :pressed="!!m.is_flagged" @click="flag(m)"><Icon name="flag" size="sm" />{{ m.is_flagged ? t('c_personal.mail_unflag') : t('c_personal.mail_flag') }}</Btn>
                        </span>
                    </li>
                </ul>
                <div v-if="older" class="frame-card-foot"><Btn variant="secondary" size="sm" :disabled="busy" @click="more">{{ t('c_personal.mail_older') }}</Btn></div>
                <details v-if="counts.data.length > 1" class="mail-accounts">
                    <summary>{{ t('c_personal.mail_counts') }}</summary>
                    <ul class="frame-list">
                        <li v-for="a in counts.data" :key="a.account" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ accountName(a.account) }}</span><span class="frame-row-s">{{ t('c_personal.mail_totals', { unread: a.unread, flagged: a.flagged, due: a.due }) }}</span></span></li>
                    </ul>
                </details>
            </section>
            <article v-if="opened" class="frame-card mail-read" aria-live="polite" aria-labelledby="mail-open-h">
                <div class="frame-card-head"><h2 id="mail-open-h">{{ opened.subject || t('c_personal.mail_no_subject') }}</h2></div>
                <p class="muted">{{ opened.from_name }} {{ opened.from_email }} · {{ stamp(opened.received_at) }} · {{ accountName(opened.account) }}</p>
                <p class="ws-body">{{ opened.body || opened.preview }}</p>
                <template v-if="files?.files.length">
                    <h3 id="mail-files-h" tabindex="-1">{{ t('c_personal.mail_files') }}</h3>
                    <ul class="mail-files" aria-labelledby="mail-files-h">
                        <li v-for="f in files.files" :key="f.url"><a class="btn btn--ghost btn--sm" :href="f.url" download @click.prevent="openFile(f)"><Icon name="file-text" size="sm" /><bdi>{{ f.name }}</bdi></a> <span class="muted">{{ size(f.bytes) }}</span></li>
                    </ul>
                </template>
                <p v-else-if="files && !files.known" class="muted">{{ t('c_personal.mail_files_ask_note') }} <Btn variant="ghost" size="sm" :disabled="busy" @click="askFiles">{{ t('c_personal.mail_files_ask') }}</Btn></p>
                <div v-if="opened.from_email"><Btn variant="primary" size="sm" @click="answer(opened)"><Icon name="mail" size="sm" />{{ t('c_personal.mail_reply') }}</Btn></div>
            </article>
        </div>

        <section class="frame-card" aria-labelledby="mail-drafts">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 id="mail-drafts" tabindex="-1">{{ t('c_personal.mail_drafts') }}</h2></div>
            <p class="muted">{{ t('c_personal.mail_drafts_body') }}</p>
            <p v-if="!drafts.length" class="muted">{{ t('c_personal.mail_drafts_none') }}</p>
            <ul v-else class="frame-list">
                <li v-for="d in drafts" :key="d.id" class="frame-row ws-draft">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ d.subject }}</span>
                        <span class="frame-row-s">{{ t('c_personal.to') }}: {{ addresses(d) }}</span>
                        <span v-if="d.account" class="frame-row-s">{{ t('c_personal.mbx_from') }}: {{ accountName(d.account) }}</span>
                        <span v-if="d.failed_note" class="field-error">{{ t('c_personal.mbx_came_back', { reason: d.failed_note }) }}</span>
                        <span class="ws-body">{{ d.body }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="d.status === 'pending' ? 'frame-chip--warn' : 'frame-chip--muted'"><Icon :name="d.status === 'pending' ? 'clock' : 'file-text'" size="sm" />{{ t('c_personal.mail_status_' + d.status) }}</span>
                        <Btn v-if="d.status === 'draft'" variant="secondary" size="sm" :disabled="busy" @click="ask(d)">{{ t('c_personal.mail_ask') }}</Btn>
                        <template v-if="d.status === 'pending'">
                            <Btn variant="primary" size="sm" :disabled="busy" @click="run(() => decide(d, 'approve'))">{{ t('c_personal.approve') }}</Btn>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="run(() => decide(d, 'reject'))">{{ t('c_personal.reject') }}</Btn>
                        </template>
                        <template v-if="OPEN.includes(d.status)">
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.mail_change_named', { subject: d.subject })" @click="change(d)">{{ t('c_personal.mail_change') }}</Btn>
                            <Btn v-if="deleting !== d.id" :id="'mail-del-' + d.id" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.mail_delete_named', { subject: d.subject })" @click="askDelete(d)">{{ t('c_personal.mail_delete') }}</Btn>
                            <template v-else>
                                <span role="status">{{ t('c_personal.mail_delete_ask') }}</span>
                                <Btn variant="danger" size="sm" :disabled="busy" @click="erase(d)">{{ t('c_personal.mail_delete_yes') }}</Btn>
                                <Btn :id="'mail-no-' + d.id" variant="secondary" size="sm" @click="keepDraft(d)">{{ t('c_personal.ph_no') }}</Btn>
                            </template>
                        </template>
                    </span>
                </li>
            </ul>
            <form id="mail-form" class="me-form mail-form" @submit.prevent="save" @focusout="unsent.leave()">
                <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                    <Btn variant="ghost" size="sm" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                </p>
                <p v-if="editing" role="status" class="muted">{{ t('c_personal.mail_changing', { subject: editing.subject }) }}
                    <Btn variant="ghost" size="sm" @click="dropAnswer">{{ t('c_personal.mail_answer_drop') }}</Btn>
                </p>
                <p v-if="answers" role="status" class="muted">{{ t('c_personal.mail_answers', { who: answers.from_name || answers.from_email }) }}
                    <Btn variant="ghost" size="sm" @click="dropAnswer">{{ t('c_personal.mail_answer_drop') }}</Btn>
                </p>
                <Field v-if="senders.length" :label="t('c_personal.mbx_from')"><template #control="{ id }">
                    <select :id="id" v-model="from" class="select"><option v-for="s in senders" :key="s.account" :value="s.account">{{ s.address }}</option></select>
                </template></Field>
                <p v-else class="muted">{{ t('c_personal.mbx_from_none') }}</p>
                <Field :label="t('c_personal.to')"><template #control="{ id }"><input :id="id" v-model="draft.to" required :placeholder="t('c_personal.mail_to_hint')" class="field-input"></template></Field>
                <Field :label="t('c_personal.mail_subject')"><template #control="{ id }"><input :id="id" v-model="draft.subject" required maxlength="400" class="field-input"></template></Field>
                <Field :label="t('c_personal.mail_body')"><template #control="{ id }"><textarea :id="id" v-model="draft.body" required rows="6" class="field-input"></textarea></template></Field>
                <div><Btn variant="secondary" type="submit" :disabled="busy">{{ editing ? t('c_personal.mail_save_change') : t('c_personal.mail_save_draft') }}</Btn></div>
            </form>
        </section>

        <MailboxList @senders="onSenders" @changed="onMailbox" />
    </MePage>
</template>

<style scoped>
.mail-note { justify-self: start; }
.mail-layout { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 64rem) { .mail-layout--open { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); } }
.mail-row { flex-wrap: wrap; }
.mail-open { flex: 1 1 16rem; min-inline-size: 0; display: flex; text-align: start; background: none; border: 0; padding: 0; color: inherit; font: inherit; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
.mail-open[aria-current] .frame-row-t { text-decoration: underline; }
.mail-row:not(.is-unread) .frame-row-t { font-weight: 400; }
.mail-preview { overflow: hidden; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.ws-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.ws-draft { align-items: flex-start; flex-wrap: wrap; }
.mail-accounts { margin-block-start: var(--space-3); }
.mail-accounts > summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; font-weight: 600; }
.mail-search { display: flex; flex-wrap: wrap; align-items: flex-end; gap: var(--space-2); }
.mail-files { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-1); justify-items: start; }
.mail-files a { max-inline-size: 100%; overflow-wrap: anywhere; white-space: normal; }
.mail-form { margin-block-start: var(--space-4); }
</style>

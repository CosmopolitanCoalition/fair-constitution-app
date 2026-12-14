<script setup>
/**
 * The messages page. One list holds every conversation of the person. A person starts a
 * conversation by the address of another person, or makes a group from a household, a circle or
 * a list of addresses. Inside a conversation: text, replies, a file, read state, a call, mute,
 * block and report.
 *
 * The page always says how the open conversation is protected. An encrypted Matrix room is read
 * and written in the person's Matrix app, because this box holds no key of it. A conversation
 * stored on this box is sealed there, and the page says that this is not end-to-end encryption.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import { useCall } from '@/lib/callSession.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';

const props = defineProps({ list: Object, blocks: Array, reports: Array, groups: Object, new_encryption: Object, file_max_mb: Number, open: String });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const call = useCall();

const rows = ref(props.list?.data || []);
const next = ref(props.list?.next || null);
const other = ref(props.list?.other || []);
const blocks = ref(props.blocks || []);
const reports = ref(props.reports || []);
const busy = ref(false), error = ref(''), notice = ref('');

const current = ref(null); // the open conversation
const messages = ref([]);
const earlier = ref(null); // the `before` value of the next older page
const draft = ref(''), replyTo = ref(null), file = ref(null), fileInput = ref(null);
const reportFor = ref(null), reportText = ref('');
const address = ref('');
const group = ref({ open: false, title: '', source: 'addresses', household_id: '', circle_id: '', addresses: '' });
const thread = ref(null);
let timer = null;
// The unsent text follows the person to their next screen. A conversation that is read in the
// Matrix app has no text field here, so it has no draft.
const unsent = useDraft(
    () => (current.value?.encryption?.readable_here && !current.value.blocked_by_me ? `message:${current.value.id}` : null),
    { get: () => ({ text: draft.value }), set: d => { draft.value = d.text || ''; } },
);

const households = computed(() => props.groups?.households || []);
const circles = computed(() => props.groups?.circles || []);
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : `${localeFmt.date(d)} ${localeFmt.time(d)}`; };
const size = n => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
// The sentence that says how a conversation is protected. It follows what the server stored.
const protection = e => (e?.end_to_end ? t('c_personal.dmx_enc_matrix') : t('c_personal.dmx_enc_sealed'));
const previewOf = r => {
    if (r.encryption?.end_to_end) return t('c_personal.dmx_preview_encrypted');
    if (!r.preview) return t('c_personal.dmx_preview_none');
    const who = r.preview.mine ? t('c_personal.dmx_you') : r.preview.sender;
    if (r.preview.kind === 'file') return t('c_personal.dmx_preview_file', { name: who });
    if (r.preview.kind === 'call') return t('c_personal.dmx_preview_call', { name: who });
    return `${who}: ${r.preview.text}`;
};

async function api(path, method = 'GET', data = null, form = null) {
    error.value = '';
    try {
        const options = { method, headers: { Accept: 'application/json' } };
        if (form) options.body = form;
        else if (data) { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(data); }
        const r = await csrfFetch(`/messages${path}`, options);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; }
}
async function act(fn) { busy.value = true; notice.value = ''; try { return await fn(); } finally { busy.value = false; } }

async function reloadList() {
    const j = await api('/list');
    if (j) { rows.value = j.data; next.value = j.next; other.value = j.other || []; }
}
async function moreRows() {
    const j = await api(`/list?after=${encodeURIComponent(next.value)}`);
    if (j) { rows.value.push(...j.data); next.value = j.next; }
}
function show(j) {
    current.value = j.conversation;
    messages.value = j.messages;
    earlier.value = j.next_before;
    replyTo.value = null; reportFor.value = null;
    markRead();
    nextTick(() => { if (thread.value) thread.value.scrollTop = thread.value.scrollHeight; });
}
async function openRow(id) {
    const j = await act(() => api(`/${id}`));
    if (j) show(j);
}
async function olderMessages() {
    const j = await api(`/${current.value.id}?before=${earlier.value}`);
    if (j) { messages.value.unshift(...j.messages); earlier.value = j.next_before; }
}
// Reads the newest page again and adds what is new. The page asks every few seconds while it is in front.
async function refresh() {
    if (document.hidden || busy.value) return;
    await reloadList();
    if (!current.value || !current.value.encryption.readable_here) return;
    const id = current.value.id;
    const j = await api(`/${id}`);
    if (!j || current.value?.id !== id) return;
    const known = new Set(messages.value.map(m => m.id));
    const fresh = j.messages.filter(m => !known.has(m.id));
    const live = new Map(j.messages.map(m => [m.id, m]));
    const oldest = j.messages.length ? j.messages[0].seq : Infinity;
    // A message that was taken back leaves the page. A delivery state that changed is shown.
    messages.value = messages.value.filter(m => m.seq < oldest || live.has(m.id)).map(m => live.get(m.id) || m).concat(fresh);
    current.value = j.conversation;
    if (fresh.length) markRead();
}
async function markRead() {
    const c = current.value;
    if (!c || !c.encryption.readable_here || c.last_seq <= c.last_read_seq) return;
    const j = await api(`/${c.id}/read`, 'POST', { seq: c.last_seq });
    if (j) { c.last_read_seq = j.last_read_seq; const row = rows.value.find(r => r.id === c.id); if (row) row.unread = 0; }
}

async function start() {
    const j = await act(() => api('', 'POST', { address: address.value }));
    if (j) { address.value = ''; show(j); reloadList(); }
}
async function startGroup() {
    const g = group.value;
    const data = { title: g.title };
    if (g.source === 'household') data.household_id = g.household_id;
    else if (g.source === 'circle') data.circle_id = g.circle_id;
    else data.addresses = g.addresses.split(/[\n,;]+/).map(s => s.trim()).filter(Boolean);
    const j = await act(() => api('', 'POST', data));
    if (j) { group.value = { open: false, title: '', source: 'addresses', household_id: '', circle_id: '', addresses: '' }; show(j); reloadList(); }
}
function pickFile(e) {
    const f = e.target.files?.[0] || null;
    if (f && f.size > (props.file_max_mb || 25) * 1048576) { error.value = t('c_personal.dmx_file_too_large', { n: props.file_max_mb || 25 }); e.target.value = ''; file.value = null; return; }
    file.value = f;
}
async function send() {
    const form = new FormData();
    if (draft.value.trim()) form.append('body', draft.value);
    if (replyTo.value) form.append('reply_to', replyTo.value.id);
    if (file.value) form.append('file', file.value);
    const j = await act(() => api(`/${current.value.id}/messages`, 'POST', null, form));
    if (!j) return;
    messages.value.push(j.message);
    current.value.last_seq = j.message.seq; current.value.last_read_seq = j.message.seq;
    draft.value = ''; replyTo.value = null; file.value = null;
    unsent.sent();
    if (fileInput.value) fileInput.value.value = '';
    if (j.message.delivery === 'failed') error.value = t('c_personal.dmx_not_delivered') + ' ' + t('c_personal.mxa_retry_auto');
    nextTick(() => { if (thread.value) thread.value.scrollTop = thread.value.scrollHeight; });
    reloadList();
}
async function retry(m) {
    const j = await act(() => api(`/${current.value.id}/messages/${m.id}/retry`, 'POST'));
    if (j) { Object.assign(m, j.message); if (m.delivery === 'failed') error.value = t('c_personal.dmx_not_delivered'); }
}
async function takeBack(m) {
    const j = await act(() => api(`/${current.value.id}/messages/${m.id}`, 'DELETE'));
    if (j) { messages.value = messages.value.filter(x => x.id !== m.id); reloadList(); }
}
async function mute() {
    const j = await act(() => api(`/${current.value.id}/mute`, 'POST', { on: !current.value.muted }));
    if (j) { current.value.muted = j.muted; const row = rows.value.find(r => r.id === current.value.id); if (row) row.muted = j.muted; }
}
async function block(userId = null) {
    const j = await act(() => api(`/${current.value.id}/block`, 'POST', userId ? { user_id: userId } : {}));
    if (!j) return;
    blocks.value = j.blocks;
    if (current.value.kind === 'direct') current.value.blocked_by_me = true;
    notice.value = j.encrypted_group ? t('c_personal.dmx_blocked_encrypted_group') : t('c_personal.dmx_blocked');
    if (current.value.kind === 'group') openRow(current.value.id);
}
async function unblock(b) {
    const j = await act(() => api(`/blocks/${b.id}`, 'DELETE'));
    if (j) { blocks.value = j.blocks; if (current.value) openRow(current.value.id); }
}
async function report() {
    const j = await act(() => api(`/${current.value.id}/report`, 'POST', { reason: reportText.value, message_id: reportFor.value?.id || null }));
    if (j) { reportFor.value = null; reportText.value = ''; notice.value = (j.copy_sent ? t('c_personal.dmx_reported_copy') : t('c_personal.dmx_reported')) + (j.told_other_box ? ' ' + t('c_personal.mxa_reported_other_box') : ''); }
}
async function closeReport(r) {
    const j = await act(() => api(`/reports/${r.id}`, 'POST'));
    if (j) reports.value = j.reports;
}
async function leave() {
    const j = await act(() => api(`/${current.value.id}/leave`, 'POST'));
    if (j) { current.value = null; messages.value = []; reloadList(); }
}
async function startCall(announce = true) {
    const c = current.value;
    const j = announce ? await act(() => api(`/${c.id}/call`, 'POST')) : { room: `dm-${c.id}`, title: c.title, token_url: `/messages/${c.id}/call/token`, href: `/messages?open=${c.id}` };
    if (!j) return;
    await call.startCall({ mode: 'url', tokenUrl: j.token_url, room: j.room, title: j.title, href: j.href });
    if (announce) refresh();
}

onMounted(() => {
    if (props.open) openRow(props.open);
    timer = setInterval(refresh, 10000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <PageScaffold :title="t('c_personal.dmx_title')">
        <template #intro>{{ t('c_personal.dmx_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="dmx-new">
            <h2 id="dmx-new">{{ t('c_personal.dmx_new') }}</h2>
            <form @submit.prevent="start">
                <Field :label="t('c_personal.dmx_address')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="address" type="text" required maxlength="320" autocomplete="off" autocapitalize="none" spellcheck="false" :placeholder="t('c_personal.dmx_address_example')"></template>
                </Field>
                <p class="muted">{{ t('c_personal.dmx_new_protection') }} {{ protection(new_encryption) }}</p>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('c_personal.dmx_start') }}</Btn>
                    <Btn variant="secondary" :aria-expanded="group.open" @click="group.open = !group.open">{{ t('c_personal.dmx_group_new') }}</Btn>
                </div>
            </form>
            <form v-if="group.open" @submit.prevent="startGroup">
                <Field :label="t('c_personal.dmx_group_from')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="group.source">
                            <option value="addresses">{{ t('c_personal.dmx_group_from_addresses') }}</option>
                            <option v-if="households.length" value="household">{{ t('c_personal.dmx_group_from_household') }}</option>
                            <option v-if="circles.length" value="circle">{{ t('c_personal.dmx_group_from_circle') }}</option>
                        </select></template>
                </Field>
                <Field v-if="group.source === 'household'" :label="t('c_personal.dmx_group_household')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="group.household_id" required><option v-for="h in households" :key="h.id" :value="h.id">{{ h.name }}</option></select></template>
                </Field>
                <Field v-if="group.source === 'circle'" :label="t('c_personal.dmx_group_circle')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="group.circle_id" required><option v-for="c in circles" :key="c.id" :value="c.id">{{ c.name }}</option></select></template>
                </Field>
                <Field v-if="group.source === 'addresses'" :label="t('c_personal.dmx_group_addresses')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="group.addresses" rows="3" required autocapitalize="none" spellcheck="false"></textarea></template>
                </Field>
                <Field :label="t('c_personal.dmx_group_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="group.title" type="text" maxlength="120" :required="group.source === 'addresses'"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.dmx_group_make') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="dmx-list">
            <h2 id="dmx-list">{{ t('c_personal.dmx_list') }}</h2>
            <p v-if="!rows.length && !other.length" class="muted">{{ t('c_personal.dmx_empty') }}</p>
            <ul class="settings-list">
                <li v-for="r in rows" :key="r.id">
                    <Btn variant="ghost" class="dmx-row" :aria-current="current?.id === r.id ? 'true' : undefined" :disabled="busy" @click="openRow(r.id)">
                        <strong>{{ r.title || t('c_personal.dmx_no_name') }}</strong>
                        <span v-if="r.kind === 'group'" class="settings-pill">{{ t('c_personal.dmx_group') }}</span>
                        <span v-if="r.unread && !r.muted" class="settings-pill">{{ t('c_personal.dmx_unread', { n: r.unread }) }}</span>
                        <span v-if="r.muted" class="settings-pill">{{ t('c_personal.dmx_muted') }}</span>
                        <span class="muted dmx-preview">{{ previewOf(r) }}</span>
                    </Btn>
                </li>
                <li v-for="o in other" :key="o.key">
                    <a class="btn btn--ghost dmx-row" :href="o.href">
                        <strong>{{ o.title }}</strong> <span class="settings-pill">{{ o.channel }}</span>
                        <span v-if="o.unread" class="settings-pill">{{ t('c_personal.dmx_unread', { n: o.unread }) }}</span>
                        <span class="muted dmx-preview">{{ o.preview }}</span>
                    </a>
                </li>
            </ul>
            <Btn v-if="next" variant="secondary" :disabled="busy" @click="moreRows">{{ t('c_personal.dmx_more') }}</Btn>
        </section>

        <section v-if="current" class="app-setting-card settings-tile--open" aria-labelledby="dmx-open">
            <h2 id="dmx-open">{{ current.title || t('c_personal.dmx_no_name') }}</h2>
            <p class="settings-notice" role="note">{{ current.protection === 'node_link' ? t('c_personal.mxa_enc_node_link') : protection(current.encryption) }}</p>
            <p v-if="current.kind === 'group'" class="muted">{{ t('c_personal.dmx_people', { names: current.members.map(m => (m.me ? t('c_personal.dmx_you') : m.label)).join(', ') }) }}</p>
            <p v-if="current.other_box" class="muted">{{ current.reachable ? t('c_personal.dmx_other_box', { address: current.address }) : t('c_personal.dmx_other_box_unreachable') }}</p>
            <p v-if="current.blocked_by_me" class="settings-notice settings-notice--error">{{ t('c_personal.dmx_you_blocked') }}</p>

            <div class="cluster">
                <Btn v-if="!current.other_box" variant="secondary" :disabled="busy || !!current.blocked_by_me" @click="startCall(true)">{{ t('c_personal.dmx_call') }}</Btn>
                <Btn variant="ghost" :disabled="busy" :pressed="!!current.muted" @click="mute">{{ current.muted ? t('c_personal.dmx_unmute') : t('c_personal.dmx_mute') }}</Btn>
                <Btn v-if="current.kind === 'direct' && !current.blocked_by_me" variant="ghost" :disabled="busy" @click="block()">{{ t('c_personal.dmx_block') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="reportFor = {}; reportText = ''">{{ t('c_personal.dmx_report') }}</Btn>
                <Btn v-if="current.kind === 'group'" variant="ghost" :disabled="busy" @click="leave">{{ t('c_personal.dmx_leave') }}</Btn>
            </div>
            <ul v-if="current.kind === 'group'" class="settings-list">
                <li v-for="m in current.members.filter(x => !x.me && x.user_id)" :key="m.user_id">
                    {{ m.label }} <Btn variant="ghost" :disabled="busy" @click="block(m.user_id)">{{ t('c_personal.dmx_block_person', { name: m.label }) }}</Btn>
                </li>
            </ul>

            <form v-if="reportFor" @submit.prevent="report">
                <p v-if="reportFor.id" class="muted">{{ t('c_personal.dmx_report_message', { name: reportFor.sender }) }}</p>
                <Field :label="t('c_personal.dmx_report_why')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="reportText" type="text" required maxlength="500"></template>
                </Field>
                <p class="muted">{{ current.encryption.readable_here ? t('c_personal.dmx_report_note') : t('c_personal.dmx_report_note_encrypted') }}</p>
                <div class="cluster">
                    <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.dmx_report_send') }}</Btn>
                    <Btn variant="ghost" @click="reportFor = null">{{ t('c_personal.dmx_cancel') }}</Btn>
                </div>
            </form>

            <template v-if="current.encryption.readable_here">
                <TranslateNote :key="`trb-${current.id}`" kind="dm" :source="current.id" />
                <Btn v-if="earlier !== null" variant="secondary" :disabled="busy" @click="olderMessages">{{ t('c_personal.dmx_earlier') }}</Btn>
                <div ref="thread" class="dmx-thread" role="log" aria-live="polite" :aria-label="t('c_personal.dmx_thread_label')">
                    <p v-if="!messages.length" class="muted">{{ t('c_personal.dmx_thread_empty') }}</p>
                    <article v-for="m in messages" :key="m.id" class="settings-tile" :class="{ 'dmx-mine': m.mine }">
                        <p><strong>{{ m.mine ? t('c_personal.dmx_you') : m.sender }}</strong> <span class="muted">{{ when(m.at) }}</span>
                            <span v-if="m.mine && current.other_box && m.delivery === 'sent'" class="settings-pill">{{ t('c_personal.dmx_delivered') }}</span>
                            <span v-if="m.delivery === 'failed'" class="settings-pill">{{ t('c_personal.dmx_failed') }}</span>
                            <!-- Lane messages-across: the states of a message that goes to another box. -->
                            <span v-if="m.mine && m.delivery === 'queued'" class="settings-pill">{{ t('c_personal.mxa_queued') }}</span>
                            <span v-if="m.mine && m.delivery === 'read'" class="settings-pill settings-pill--ok">{{ t('c_personal.mxa_read') }}</span>
                            <span v-if="m.mine && m.delivery === 'refused'" class="settings-pill">{{ t('c_personal.mxa_refused') }}</span>
                        </p>
                        <blockquote v-if="m.reply_to" class="muted">{{ m.reply_to.sender }}: {{ m.reply_to.body || t('c_personal.dmx_reply_gone') }}</blockquote>
                        <p v-if="m.kind === 'call'">{{ t('c_personal.dmx_call_started', { name: m.mine ? t('c_personal.dmx_you') : m.sender }) }}
                            <Btn v-if="!m.mine" variant="secondary" :disabled="busy" @click="startCall(false)">{{ t('c_personal.dmx_call_join') }}</Btn>
                        </p>
                        <p v-if="m.body" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ m.body }}</p>
                        <TranslateControl v-if="m.body && !m.mine" kind="dm" :source="current.id" :message="m.id" :text="m.body" />
                        <p v-if="m.file"><a :href="m.file.url" download>{{ m.file.name }}</a> <span class="muted">{{ size(m.file.bytes) }}</span></p>
                        <div class="cluster">
                            <Btn variant="ghost" :disabled="busy" @click="replyTo = m">{{ t('c_personal.dmx_reply') }}</Btn>
                            <Btn v-if="m.delivery === 'failed'" variant="ghost" :disabled="busy" @click="retry(m)">{{ t('c_personal.dmx_retry') }}</Btn>
                            <Btn v-if="m.mine" variant="ghost" :disabled="busy" @click="takeBack(m)">{{ t('c_personal.dmx_take_back') }}</Btn>
                            <Btn v-else variant="ghost" :disabled="busy" @click="reportFor = m; reportText = ''">{{ t('c_personal.dmx_report') }}</Btn>
                        </div>
                    </article>
                </div>
                <form v-if="!current.blocked_by_me" @submit.prevent="send">
                    <p v-if="replyTo" class="muted">{{ t('c_personal.dmx_replying', { name: replyTo.mine ? t('c_personal.dmx_you') : replyTo.sender }) }}
                        <Btn variant="ghost" @click="replyTo = null">{{ t('c_personal.dmx_cancel') }}</Btn>
                    </p>
                    <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                        <Btn variant="ghost" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                    </p>
                    <Field :label="t('c_personal.dmx_message')">
                        <template #control="{ id }"><textarea :id="id" class="field-input" v-model="draft" rows="2" maxlength="8000" @blur="unsent.leave()" @keydown.enter.exact.prevent="(draft.trim() || file) && !busy && send()"></textarea></template>
                    </Field>
                    <Field v-if="!current.other_box" :label="t('c_personal.dmx_file', { n: current.file_max_mb })">
                        <template #control="{ id }"><input :id="id" class="field-input" ref="fileInput" type="file" @change="pickFile"></template>
                    </Field>
                    <p v-if="!current.other_box" class="muted">{{ t('c_personal.dmx_file_note') }}</p>
                    <Btn type="submit" variant="primary" :disabled="busy || (!draft.trim() && !file)">{{ t('c_personal.dmx_send') }}</Btn>
                </form>
            </template>
            <template v-else>
                <p>{{ t('c_personal.dmx_matrix_how') }}</p>
                <p v-if="current.matrix_link"><a class="btn btn--primary" :href="current.matrix_link" target="_blank" rel="noopener noreferrer">{{ t('c_personal.dmx_matrix_open') }}</a></p>
            </template>
        </section>

        <section v-if="blocks.length" class="app-setting-card" aria-labelledby="dmx-blocks">
            <h2 id="dmx-blocks">{{ t('c_personal.dmx_blocks') }}</h2>
            <p class="muted">{{ t('c_personal.dmx_blocks_hint') }}</p>
            <ul class="settings-list">
                <li v-for="b in blocks" :key="b.id">{{ b.label }}
                    <Btn variant="ghost" :disabled="busy" @click="unblock(b)">{{ t('c_personal.dmx_unblock') }}</Btn>
                </li>
            </ul>
        </section>

        <section v-if="reports.length" class="app-setting-card" aria-labelledby="dmx-reports">
            <h2 id="dmx-reports">{{ t('c_personal.dmx_reports') }}</h2>
            <p class="muted">{{ t('c_personal.dmx_reports_hint') }}</p>
            <ul class="settings-list">
                <li v-for="r in reports" :key="r.id">
                    <p><strong>{{ r.reporter }}</strong> <span class="muted">{{ when(r.at) }}</span></p>
                    <p v-if="r.reported">{{ t('c_personal.dmx_report_about', { name: r.reported }) }}</p>
                    <p>{{ t('c_personal.dmx_report_reason', { reason: r.reason }) }}</p>
                    <p v-if="r.copy" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ r.copy }}</p>
                    <p v-else class="muted">{{ t('c_personal.dmx_report_no_copy') }}</p>
                    <Btn variant="secondary" :disabled="busy" @click="closeReport(r)">{{ t('c_personal.dmx_report_close') }}</Btn>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>
.dmx-row { display: flex; flex-wrap: wrap; width: 100%; text-align: start; }
.dmx-preview { flex-basis: 100%; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dmx-thread { max-height: 60vh; overflow-y: auto; display: grid; gap: 0.5rem; margin-block: 0.75rem; }
.dmx-mine { margin-inline-start: 10%; }
</style>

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
import { sizeIn } from '@/lib/fileSize.js';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useCall } from '@/lib/callSession.js';
import { incomingCall } from '@/lib/incomingCall.js'; // W-0548: the call that waits for an answer
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import { useAnswerInView } from '@/composables/useAnswerInView.js'; // W-0548: an answer above the screen of a phone comes into view
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { initialsOf } from '@/lib/spaces.js';
import Field from '@/Components/Ui/Field.vue';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';
// W-0504: the rules of a group: who reads the earlier messages, and who the admins are.
import RoomRulesPanel from '@/Components/Messages/RoomRulesPanel.vue';
import CarSayIt from '@/Components/Ui/CarSayIt.vue'; // lane F29-W3: "Say it" in a car, through the frame's voice button
import ConversationCall from '@/Components/Messages/ConversationCall.vue'; // W-0548: the running call, inside its conversation
import RoomsList from '@/Components/Messages/RoomsList.vue'; // W-0579: the private rooms, once a page of their own
// W-0547, W-0548: people who have no node: their conversation opens here, and a new one begins here.
import OutsideThread from '@/Components/Outside/OutsideThread.vue';
// W-1118: a chat of WhatsApp, Signal, Telegram or Discord, in place.
import BridgeThread from '@/Components/Outside/BridgeThread.vue';
import OutsideStart from '@/Components/Outside/OutsideStart.vue';
import { outsideKind } from '@/lib/outsideAddress.js';
import { usePage } from '@inertiajs/vue3';
import { listText } from '@/lib/listText.js';

const props = defineProps({ list: Object, blocks: Array, reports: Array, groups: Object, new_encryption: Object, file_max_mb: Number, open: String, outside: String, bridge: String, chat_links: Boolean, created_room: String });
// W-0579: the one-time status line of the rooms (a room was made, a room was left) is shown here now.
const flashStatus = computed(() => usePage().props.flash?.status ?? null);
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const call = useCall();

const rows = ref(props.list?.data || []);
const next = ref(props.list?.next || null);
const other = ref(props.list?.other || []);
const blocks = ref(props.blocks || []);
const reports = ref(props.reports || []);
const busy = ref(false), error = ref(''), notice = ref('');
const answers = useAnswerInView([error, notice]);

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
// W-0548: the people of my own households. One touch opens the conversation; no address is typed.
const housemates = computed(() => props.groups?.people || []);
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : `${localeFmt.date(d)} ${localeFmt.time(d)}`; };
const size = n => (n >= 1048576 ? sizeIn((n / 1048576).toFixed(1), 'MB') : sizeIn(Math.max(1, Math.round(n / 1024)), 'KB'));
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

const refusal = ref(''); // the state the server gave with its last refusal
async function api(path, method = 'GET', data = null, form = null) {
    error.value = '';
    try {
        const options = { method, headers: { Accept: 'application/json' } };
        if (form) options.body = form;
        else if (data) { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(data); }
        const r = await csrfFetch(`/messages${path}`, options);
        const j = await r.json().catch(() => ({}));
        refusal.value = r.ok ? '' : j.state || '';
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
    if (current.value?.id !== j.conversation?.id) matrixCall.value = '';
    current.value = j.conversation;
    messages.value = j.messages;
    earlier.value = j.next_before;
    replyTo.value = null; reportFor.value = null;
    markRead();
    nextTick(() => { if (thread.value) thread.value.scrollTop = thread.value.scrollHeight; });
}
async function openRow(id) {
    const j = await act(() => api(`/${id}`));
    if (j) { outsideId.value = ''; bridgeId.value = ''; show(j); }
    toOpen();
}
/* W-0547: one list. Texts, mail and calls from outside stand between the other conversations, newest first. */
const listed = computed(() => [...rows.value, ...other.value].sort((a, b) => (b.at_ms || 0) - (a.at_ms || 0)));
// W-0547: a conversation by email or telephone opens beside the list, as every other one does.
const outsideId = ref('');
const outsideNew = ref({ open: false, address: '' });
// W-1118: a chat of an outside service is one more row that opens in place.
const bridgeId = ref('');
const bridgeRow = o => (String(o.key || '').startsWith('bridge:') ? o.key.slice(7) : '');
function openBridge(id) { current.value = null; messages.value = []; outsideId.value = ''; bridgeId.value = id; toOpen(); }
function bridgeChanged(chat) { const row = other.value.find(o => bridgeRow(o) === chat.id); if (row) { row.unread = 0; row.muted = chat.muted; } }
// The links that must be made again. The bridges are asked one time, when the page opens.
const linkNeeds = ref([]);
async function askLinks() {
    if (!props.chat_links) return;
    try {
        const r = await csrfFetch('/connections/chats/needs', { headers: { Accept: 'application/json' } });
        if (r.ok) linkNeeds.value = (await r.json()).needs || [];
    } catch { /* The page Outside chats shows the state too. */ }
}
const isOpen = r => (bridgeRow(r) ? bridgeId.value === bridgeRow(r) : outsideRow(r) ? outsideId.value === outsideRow(r) : current.value?.id === r.id);
const openAny = r => (bridgeRow(r) ? openBridge(bridgeRow(r)) : outsideRow(r) ? openOutside(outsideRow(r)) : openRow(r.id));
const outsideRow = o => (String(o.key || '').startsWith('outside:') ? o.key.slice(8) : '');
function openOutside(id) { current.value = null; messages.value = []; bridgeId.value = ''; outsideId.value = id; toOpen(); }
function outsideStarted(j) { outsideNew.value = { open: false, address: '' }; address.value = ''; error.value = ''; if (j.thread) openOutside(j.thread.id); reloadList(); }
function outsideChanged() { const row = other.value.find(o => outsideRow(o) === outsideId.value); if (row) row.unread = 0; }
// W-0548: on a phone the open conversation takes the page. It starts at the top of the screen, and one button goes back to the list.
const openCard = ref(null);
const toOpen = () => nextTick(() => {
    const card = openCard.value?.$el || openCard.value;
    if (card && window.matchMedia('(max-width: 63.99rem)').matches) card.scrollIntoView({ block: 'start', behavior: 'instant' });
});
function toList() { current.value = null; outsideId.value = ''; bridgeId.value = ''; messages.value = []; nextTick(() => document.getElementById('dmx-list')?.scrollIntoView({ block: 'center', behavior: 'instant' })); }
async function olderMessages() {
    const j = await api(`/${current.value.id}?before=${earlier.value}`);
    if (j) { messages.value.unshift(...j.messages); earlier.value = j.next_before; }
}
// Reads the newest page again and adds what is new. The page asks every few seconds while it is in front.
async function refresh() {
    now.value = Date.now();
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
    if (current.value?.id !== j.conversation?.id) matrixCall.value = '';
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
    const typed = address.value.trim();
    // A telephone number is never an address of the mesh. A mail address can be one, so the mesh is asked first.
    if (outsideKind(typed) === 'telephone') { outsideNew.value = { open: true, address: typed }; return; }
    const j = await act(() => api('', 'POST', { address: typed }));
    if (j) { address.value = ''; outsideId.value = ''; bridgeId.value = ''; show(j); toOpen(); reloadList(); return; }
    if (outsideKind(typed) === 'email' && refusal.value === 'unknown') { outsideNew.value = { open: true, address: typed }; error.value = ''; notice.value = t('c_personal.dmx_not_here_mail'); }
}
async function startWith(person) {
    const j = await act(() => api('', 'POST', { user_id: person.id }));
    if (j) { outsideId.value = ''; bridgeId.value = ''; show(j); toOpen(); reloadList(); }
}
async function startGroup() {
    const g = group.value;
    const data = { title: g.title };
    if (g.source === 'household') data.household_id = g.household_id;
    else if (g.source === 'circle') data.circle_id = g.circle_id;
    else data.addresses = g.addresses.split(/[\n,;]+/).map(s => s.trim()).filter(Boolean);
    const j = await act(() => api('', 'POST', data));
    if (j) { group.value = { open: false, title: '', source: 'addresses', household_id: '', circle_id: '', addresses: '' }; outsideId.value = ''; bridgeId.value = ''; show(j); reloadList(); }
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
/* W-0546: the call of an encrypted room is made in the Matrix app. The page gives the link. */
const matrixCall = ref('');
async function startCall(announce = true) {
    const c = current.value;
    matrixCall.value = '';
    // An encrypted room: the call opens in the Matrix app at once, inside the press, so no blocker stops it.
    if (c.encryption?.end_to_end && c.matrix_link) {
        matrixCall.value = c.matrix_link;
        if (typeof window !== 'undefined') window.open(c.matrix_link, '_blank', 'noopener');
        return;
    }
    const j = announce ? await act(() => api(`/${c.id}/call`, 'POST')) : { room: `dm-${c.id}`, title: c.title, token_url: `/messages/${c.id}/call/token`, href: `/messages?open=${c.id}` };
    if (!j) return;
    if (j.matrix_link) { matrixCall.value = j.matrix_link; return; }
    await call.startCall({ mode: 'url', tokenUrl: j.token_url, room: j.room, title: j.title, href: j.href, inPage: true });
    // The person pressed "Start a call" or "Answer": the microphone goes on, and the browser asks the first time.
    if (call.voice.connectionState.value === 'connected' && call.isFor(j.room) && !call.voice.micEnabled.value) await call.voice.toggleMic();
    if (announce) refresh();
}

/* W-0548: a call rings on the page too, with "Answer" and "Not now". The notice of a call opens the page with call=1. */
const now = ref(Date.now()), declined = ref([]);
const fromNotice = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('call') === '1';
const ringing = computed(() => (current.value && !current.value.blocked_by_me
    ? incomingCall(messages.value, { now: now.value, declined: declined.value, inCall: call.isFor(`dm-${current.value.id}`), fromNotice: fromNotice && current.value.id === props.open }) : null));

onMounted(() => {
    if (props.open) openRow(props.open);
    else if (props.outside) openOutside(props.outside);
    else if (props.bridge) openBridge(props.bridge);
    askLinks();
    timer = setInterval(refresh, 10000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <MePage :title="t('c_personal.dmx_title')">
        <template #intro>{{ t('c_personal.dmx_intro') }}</template>
        <template #actions>
            <a href="#dmx-new" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_personal.dmx_new') }}</a>
        </template>
        <div ref="answers" class="page-answers">
            <p v-if="notice" role="status" class="frame-chip frame-chip--ok dmx-note"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="flashStatus && !notice" role="status" class="frame-chip frame-chip--ok dmx-note"><Icon name="check" size="sm" />{{ flashStatus }}</p>
            <p v-if="error" role="alert" class="frame-chip frame-chip--warn dmx-note"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
        </div>

        <!-- W-1118: an outside account that must be linked again. -->
        <p v-for="n in linkNeeds" :key="n.service + n.state" role="status" class="frame-chip frame-chip--warn dmx-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.bth_link_needs', { name: n.name }) }} <a class="car-hide" :href="`/connections/chats?service=${n.service}`">{{ t('c_personal.bth_link_needs_go') }}</a></p>

        <div class="dmx-layout" :class="{ 'dmx-layout--open': current || outsideId || bridgeId }">
            <div class="dmx-side">
                <section class="frame-card" aria-labelledby="dmx-list">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="dmx-list">{{ t('c_personal.dmx_list') }}</h2></div>
                    <EmptyState v-if="!rows.length && !other.length" icon="message-square" :title="t('c_personal.dmx_empty')" :body="t('c_me.dmx_empty_body')">
                        <a href="#dmx-new" class="btn btn--ghost btn--sm car-hide">{{ t('c_personal.dmx_new') }}</a>
                    </EmptyState>
                    <ul v-else class="frame-list">
                        <li v-for="r in listed" :key="r.key || r.id">
                            <!-- W-0547: a person without a node is one more row of the same list. The row opens in place. -->
                            <Btn v-if="!r.href || outsideRow(r) || bridgeRow(r)" variant="row" class="frame-row dmx-row" :aria-current="isOpen(r) ? 'true' : undefined" :disabled="busy" @click="openAny(r)">
                                <span class="avatar" aria-hidden="true"><Icon v-if="r.kind === 'group' || r.group" name="users" size="sm" /><template v-else>{{ initialsOf(r.title || '?') }}</template></span>
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ r.title || t('c_personal.dmx_no_name') }}</span>
                                    <span class="frame-row-s dmx-preview">{{ r.href ? r.preview : previewOf(r) }}</span>
                                </span>
                                <span class="frame-row-end">
                                    <span v-if="r.href" class="frame-chip"><Icon :name="bridgeRow(r) ? 'message-square' : r.kind === 'telephone' ? 'phone' : 'mail'" size="sm" />{{ r.channel }}</span>
                                    <span v-if="r.kind === 'group' || r.group" class="frame-chip"><Icon name="users" size="sm" />{{ t('c_personal.dmx_group') }}</span>
                                    <span v-if="r.unread && !r.muted" class="frame-chip frame-chip--info"><Icon name="bell" size="sm" />{{ t('c_personal.dmx_unread', { n: r.unread }) }}</span>
                                    <span v-if="r.muted" class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.dmx_muted') }}</span>
                                </span>
                            </Btn>
                            <a v-else class="frame-row dmx-row" :href="r.href">
                                <span class="avatar" aria-hidden="true">{{ initialsOf(r.title || '?') }}</span>
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ r.title }}</span>
                                    <span class="frame-row-s dmx-preview">{{ r.preview }}</span>
                                </span>
                                <span class="frame-row-end">
                                    <span class="frame-chip"><Icon name="external-link" size="sm" />{{ r.channel }}</span>
                                    <span v-if="r.unread" class="frame-chip frame-chip--info"><Icon name="bell" size="sm" />{{ t('c_personal.dmx_unread', { n: r.unread }) }}</span>
                                </span>
                            </a>
                        </li>
                    </ul>
                    <div v-if="next" class="frame-card-foot"><Btn variant="secondary" size="sm" :disabled="busy" @click="moreRows">{{ t('c_personal.dmx_more') }}</Btn></div>
                </section>

                <!-- W-0579: the private rooms of the person. Their own page (/civic/rooms) redirects here. -->
                <RoomsList :created="created_room" />

                <section class="frame-card car-hide" aria-labelledby="dmx-new">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="dmx-new">{{ t('c_personal.dmx_new') }}</h2></div>
                    <template v-if="housemates.length">
                        <p id="dmx-home">{{ t('c_personal.dmx_home_people') }}</p>
                        <div class="me-seg dmx-home" role="group" aria-labelledby="dmx-home">
                            <Btn v-for="p in housemates" :key="p.id" variant="secondary" :disabled="busy" @click="startWith(p)"><Icon name="message-square" size="sm" />{{ p.name }}</Btn>
                        </div>
                    </template>
                    <form class="me-form" @submit.prevent="start">
                        <Field :label="t('c_personal.dmx_address')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="address" type="text" required maxlength="320" autocomplete="off" autocapitalize="none" spellcheck="false" :placeholder="t('c_personal.dmx_address_example')"></template>
                        </Field>
                        <p class="muted"><Icon name="lock" size="sm" /> {{ t('c_personal.dmx_new_protection') }} {{ protection(new_encryption) }}</p>
                        <div class="me-seg">
                            <Btn type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('c_personal.dmx_start') }}</Btn>
                            <Btn variant="secondary" :aria-expanded="group.open" @click="group.open = !group.open"><Icon name="users" size="sm" />{{ t('c_personal.dmx_group_new') }}</Btn>
                            <Btn variant="secondary" :aria-expanded="outsideNew.open" @click="outsideNew = { open: !outsideNew.open, address: '' }"><Icon name="phone" size="sm" />{{ t('c_personal.dmx_outside_new') }}</Btn>
                        </div>
                    </form>
                    <div v-if="outsideNew.open" class="dmx-group-form">
                        <p class="muted">{{ t('c_personal.dmx_outside_note') }} <a href="/outside">{{ t('c_personal.olc_title') }}</a>. <a href="/connections/chats">{{ t('c_personal.clk_title') }}</a></p>
                        <OutsideStart :address="outsideNew.address" @started="outsideStarted" />
                    </div>
                    <form v-if="group.open" class="me-form dmx-group-form" @submit.prevent="startGroup">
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
                        <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.dmx_group_make') }}</Btn></div>
                    </form>
                </section>
            </div>

            <OutsideThread v-if="outsideId" :id="outsideId" ref="openCard" back class="dmx-outside" @back="toList" @changed="outsideChanged" />
            <BridgeThread v-else-if="bridgeId" :id="bridgeId" ref="openCard" :file-max-mb="file_max_mb || 25" :needs="linkNeeds" class="dmx-outside" @back="toList" @changed="bridgeChanged" />
            <section v-else-if="current" ref="openCard" class="frame-card dmx-open" aria-labelledby="dmx-open">
                <Btn variant="ghost" size="sm" class="dmx-back" @click="toList"><Icon name="arrow-left" size="sm" />{{ t('c_personal.dmx_all') }}</Btn>
                <div class="frame-card-head">
                    <span class="avatar" aria-hidden="true"><Icon v-if="current.kind === 'group'" name="users" size="sm" /><template v-else>{{ initialsOf(current.title || '?') }}</template></span>
                    <h2 id="dmx-open">{{ current.title || t('c_personal.dmx_no_name') }}</h2>
                </div>
                <p class="frame-chip dmx-protect" role="note"><Icon name="lock" size="sm" />{{ current.protection === 'node_link' ? t('c_personal.mxa_enc_node_link') : protection(current.encryption) }}</p>
                <p v-if="current.kind === 'group'" class="muted">{{ t('c_personal.dmx_people', { names: listText(current.members.map(m => (m.me ? t('c_personal.dmx_you') : m.label))) }) }}</p>
                <p v-if="current.other_box" class="muted">{{ current.reachable ? t('c_personal.dmx_other_box', { address: current.address }) : t('c_personal.dmx_other_box_unreachable') }}</p>
                <p v-if="matrixCall" role="status" class="car-hide"><a class="btn btn--primary" :href="matrixCall" target="_blank" rel="noopener noreferrer">{{ t('c_personal.dmx_call_matrix') }}<Icon name="external-link" size="sm" /></a></p>
                <p v-if="current.blocked_by_me" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.dmx_you_blocked') }}</p>

                <ConversationCall v-if="call.isFor(`dm-${current.id}`)" :key="`call-${current.id}`" :room="`dm-${current.id}`" />
                <div v-if="ringing" class="dmx-ringing" role="alert">
                    <p><Icon name="call" size="sm" /> <strong>{{ t('c_personal.dmx_ringing', { name: ringing.sender }) }}</strong></p>
                    <div class="me-seg">
                        <Btn variant="primary" :disabled="busy" @click="startCall(false)">{{ t('c_personal.dmx_answer') }}</Btn>
                        <Btn variant="secondary" @click="declined.push(ringing.id)">{{ t('c_personal.dmx_not_now') }}</Btn>
                    </div>
                </div>

                <div class="me-seg dmx-tools">
                    <Btn v-if="(!current.other_box || current.encryption?.end_to_end) && !call.isFor(`dm-${current.id}`)" variant="secondary" size="sm" :disabled="busy || !!current.blocked_by_me" @click="startCall(true)"><Icon name="call" size="sm" />{{ t('c_personal.dmx_call') }}</Btn>
                    <Btn variant="ghost" size="sm" class="car-hide" :disabled="busy" :pressed="!!current.muted" @click="mute">{{ current.muted ? t('c_personal.dmx_unmute') : t('c_personal.dmx_mute') }}</Btn>
                    <Btn v-if="current.kind === 'direct' && !current.blocked_by_me" variant="ghost" size="sm" class="car-hide" :disabled="busy" @click="block()">{{ t('c_personal.dmx_block') }}</Btn>
                    <Btn variant="ghost" size="sm" class="car-hide" :disabled="busy" @click="reportFor = {}; reportText = ''">{{ t('c_personal.dmx_report') }}</Btn>
                    <Btn v-if="current.kind === 'group'" variant="ghost" size="sm" class="car-hide" :disabled="busy" @click="leave">{{ t('c_personal.dmx_leave') }}</Btn>
                </div>
                <ul v-if="current.kind === 'group'" class="frame-list">
                    <li v-for="m in current.members.filter(x => !x.me && x.user_id)" :key="m.user_id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ m.label }}</span></span>
                        <span class="frame-row-end car-hide"><Btn variant="ghost" size="sm" :disabled="busy" @click="block(m.user_id)">{{ t('c_personal.dmx_block_person', { name: m.label }) }}</Btn></span>
                    </li>
                </ul>

                <RoomRulesPanel v-if="current.rules" class="car-hide" :rules="current.rules" list-name="admin_ids" :encrypted="!!current.encryption?.end_to_end"
                    :people="current.members.filter(m => m.user_id).map(m => ({ key: m.user_id, label: m.me ? t('c_personal.dmx_you') : m.label }))"
                    @changed="r => { current.rules = r; openRow(current.id); }" />

                <form v-if="reportFor" class="me-form car-hide" @submit.prevent="report">
                    <p v-if="reportFor.id" class="muted">{{ t('c_personal.dmx_report_message', { name: reportFor.sender }) }}</p>
                    <Field :label="t('c_personal.dmx_report_why')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="reportText" type="text" required maxlength="500"></template>
                    </Field>
                    <p class="muted">{{ current.encryption.readable_here ? t('c_personal.dmx_report_note') : t('c_personal.dmx_report_note_encrypted') }}</p>
                    <div class="me-seg">
                        <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.dmx_report_send') }}</Btn>
                        <Btn variant="ghost" @click="reportFor = null">{{ t('c_personal.dmx_cancel') }}</Btn>
                    </div>
                </form>

                <template v-if="current.encryption.readable_here">
                    <TranslateNote :key="`trb-${current.id}`" kind="dm" :source="current.id" />
                    <Btn v-if="earlier !== null" variant="secondary" size="sm" class="car-hide" :disabled="busy" @click="olderMessages">{{ t('c_personal.dmx_earlier') }}</Btn>
                    <div ref="thread" class="dmx-thread" role="log" aria-live="polite" :aria-label="t('c_personal.dmx_thread_label')">
                        <p v-if="!messages.length" class="muted">{{ t('c_personal.dmx_thread_empty') }}</p>
                        <article v-for="m in messages" :key="m.id" class="dmx-msg" :class="{ 'dmx-mine': m.mine }">
                            <p class="dmx-msg-head"><strong>{{ m.mine ? t('c_personal.dmx_you') : m.sender }}</strong> <span class="muted">{{ when(m.at) }}</span>
                                <span v-if="m.mine && current.other_box && m.delivery === 'sent'" class="frame-chip"><Icon name="check" size="sm" />{{ t('c_personal.dmx_delivered') }}</span>
                                <span v-if="m.delivery === 'failed'" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.dmx_failed') }}</span>
                                <!-- Lane messages-across: the states of a message that goes to another box. -->
                                <span v-if="m.mine && m.delivery === 'queued'" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.mxa_queued') }}</span>
                                <span v-if="m.mine && m.delivery === 'read'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.mxa_read') }}</span>
                                <span v-if="m.mine && m.delivery === 'refused'" class="frame-chip frame-chip--warn"><Icon name="x" size="sm" />{{ t('c_personal.mxa_refused') }}</span>
                            </p>
                            <blockquote v-if="m.reply_to" class="muted">{{ m.reply_to.sender }}: {{ m.reply_to.body || t('c_personal.dmx_reply_gone') }}</blockquote>
                            <p v-if="m.kind === 'call'">{{ t('c_personal.dmx_call_started', { name: m.mine ? t('c_personal.dmx_you') : m.sender }) }}
                                <Btn v-if="!m.mine" variant="secondary" size="sm" :disabled="busy" @click="startCall(false)">{{ t('c_personal.dmx_call_join') }}</Btn>
                            </p>
                            <p v-if="m.body" class="dmx-body">{{ m.body }}</p>
                            <TranslateControl v-if="m.body && !m.mine" kind="dm" :source="current.id" :message="m.id" :text="m.body" />
                            <p v-if="m.file"><a :href="m.file.url" download><Icon name="file-text" size="sm" /> {{ m.file.name }}</a> <span class="muted">{{ size(m.file.bytes) }}</span></p>
                            <div class="me-seg dmx-msg-tools car-hide">
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="replyTo = m">{{ t('c_personal.dmx_reply') }}</Btn>
                                <Btn v-if="m.delivery === 'failed'" variant="ghost" size="sm" :disabled="busy" @click="retry(m)">{{ t('c_personal.dmx_retry') }}</Btn>
                                <Btn v-if="m.mine" variant="ghost" size="sm" :disabled="busy" @click="takeBack(m)">{{ t('c_personal.dmx_take_back') }}</Btn>
                                <Btn v-else variant="ghost" size="sm" :disabled="busy" @click="reportFor = m; reportText = ''">{{ t('c_personal.dmx_report') }}</Btn>
                            </div>
                        </article>
                    </div>
                    <!-- Lane F29-W3: no typing in a car. The reply goes by voice, through the frame's voice button. -->
                    <CarSayIt v-if="!current.blocked_by_me" :example="t('c_me.car_ex_messages')" />
                    <form v-if="!current.blocked_by_me" class="me-form dmx-compose car-hide" @submit.prevent="send">
                        <p v-if="replyTo" class="muted">{{ t('c_personal.dmx_replying', { name: replyTo.mine ? t('c_personal.dmx_you') : replyTo.sender }) }}
                            <Btn variant="ghost" size="sm" @click="replyTo = null">{{ t('c_personal.dmx_cancel') }}</Btn>
                        </p>
                        <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                            <Btn variant="ghost" size="sm" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                        </p>
                        <Field :label="t('c_personal.dmx_message')">
                            <template #control="{ id }"><textarea :id="id" class="field-input" v-model="draft" rows="2" maxlength="8000" @blur="unsent.leave()" @keydown.enter.exact.prevent="(draft.trim() || file) && !busy && send()"></textarea></template>
                        </Field>
                        <Field v-if="!current.other_box" :label="t('c_personal.dmx_file', { n: current.file_max_mb })">
                            <template #control="{ id }"><input :id="id" class="field-input" ref="fileInput" type="file" @change="pickFile"></template>
                        </Field>
                        <p v-if="!current.other_box" class="muted">{{ t('c_personal.dmx_file_note') }}</p>
                        <div><Btn type="submit" variant="primary" :disabled="busy || (!draft.trim() && !file)">{{ t('c_personal.dmx_send') }}</Btn></div>
                    </form>
                </template>
                <template v-else>
                    <p>{{ t('c_personal.dmx_matrix_how') }}</p>
                    <p v-if="current.matrix_link"><a class="btn btn--primary" :href="current.matrix_link" target="_blank" rel="noopener noreferrer">{{ t('c_personal.dmx_matrix_open') }}<Icon name="external-link" size="sm" /></a></p>
                </template>
            </section>
        </div>

        <div v-if="blocks.length || reports.length" class="frame-grid">
            <section v-if="blocks.length" class="frame-card car-hide" aria-labelledby="dmx-blocks">
                <div class="frame-card-head"><h2 id="dmx-blocks">{{ t('c_personal.dmx_blocks') }}</h2></div>
                <p class="muted">{{ t('c_personal.dmx_blocks_hint') }}</p>
                <ul class="frame-list">
                    <li v-for="b in blocks" :key="b.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ b.label }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="unblock(b)">{{ t('c_personal.dmx_unblock') }}</Btn></span>
                    </li>
                </ul>
            </section>

            <section v-if="reports.length" class="frame-card" aria-labelledby="dmx-reports">
                <div class="frame-card-head"><h2 id="dmx-reports">{{ t('c_personal.dmx_reports') }}</h2></div>
                <p class="muted">{{ t('c_personal.dmx_reports_hint') }}</p>
                <ul class="frame-list">
                    <li v-for="r in reports" :key="r.id" class="frame-row dmx-report">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.reporter }} <span class="muted">{{ when(r.at) }}</span></span>
                            <span v-if="r.reported" class="frame-row-s">{{ t('c_personal.dmx_report_about', { name: r.reported }) }}</span>
                            <span class="frame-row-s">{{ t('c_personal.dmx_report_reason', { reason: r.reason }) }}</span>
                            <span v-if="r.copy" class="dmx-body">{{ r.copy }}</span>
                            <span v-else class="frame-row-s">{{ t('c_personal.dmx_report_no_copy') }}</span>
                        </span>
                        <span class="frame-row-end"><Btn variant="secondary" size="sm" :disabled="busy" @click="closeReport(r)">{{ t('c_personal.dmx_report_close') }}</Btn></span>
                    </li>
                </ul>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.dmx-ringing { border: 2px solid var(--status-info); border-radius: var(--radius-lg); padding: var(--space-3); display: grid; gap: var(--space-2); }
.dmx-ringing p { margin: 0; }
.dmx-note { justify-self: start; }
.dmx-layout { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 64rem) { .dmx-layout--open { grid-template-columns: minmax(18rem, 2fr) minmax(0, 3fr); } }
[data-screen="tv"] .dmx-layout--open { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); }
.dmx-side { display: grid; gap: var(--space-4); min-inline-size: 0; }
.dmx-open { scroll-margin-block-start: calc(var(--frame-head-h, 4rem) + var(--space-2)); }
.dmx-back { justify-self: start; display: none; }
/* W-0548: a phone or a small tablet shows the list or the open conversation, one at a time. */
@media (max-width: 63.99rem) {
    .dmx-layout--open > .dmx-side { display: none; }
    .dmx-back { display: inline-flex; }
}
[data-screen="tv"] .dmx-layout--open > .dmx-side { display: grid; }
[data-screen="tv"] .dmx-back { display: none; }
.dmx-row { inline-size: 100%; text-align: start; background: none; border-inline: 0; border-block-end: 0; color: inherit; font: inherit; cursor: pointer; border-radius: var(--radius-md); padding-inline: var(--space-2); }
.dmx-row:hover { background: color-mix(in oklch, var(--gov-fg) 5%, transparent); }
.dmx-row[aria-current] { background: color-mix(in oklch, var(--gov-primary) 25%, var(--gov-surface)); box-shadow: inset 3px 0 0 var(--gov-gold); }
li:first-child > .dmx-row { border-block-start: 0; }
.dmx-preview { overflow: hidden; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.dmx-open { display: grid; gap: var(--space-3); min-inline-size: 0; }
.dmx-open > .frame-card-head { margin: 0; }
.dmx-protect { justify-self: start; white-space: normal; }
.dmx-thread { max-block-size: 60vh; overflow-y: auto; display: grid; gap: var(--space-2); padding: var(--space-1); }
.dmx-msg { padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-bg)); max-inline-size: 90%; justify-self: start; }
.dmx-msg p { margin: 0 0 var(--space-1); }
.dmx-msg-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.dmx-mine { justify-self: end; border-color: var(--gov-gold-line, var(--gov-border-strong)); background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); }
.dmx-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.dmx-msg blockquote { margin: 0 0 var(--space-1); padding-inline-start: var(--space-2); border-inline-start: 3px solid var(--gov-border-strong); }
.dmx-group-form { margin-block-start: var(--space-3); }
.dmx-compose { max-inline-size: none; }
.dmx-report { align-items: flex-start; }
[data-screen="tv"] .dmx-thread { max-block-size: 50vh; }
</style>

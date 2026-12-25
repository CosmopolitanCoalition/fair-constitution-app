<script setup>
/**
 * W-1118 - one chat of WhatsApp, Signal, Telegram or Discord inside the messages page.
 *
 * What a person types goes out when they press Send. A message the assistant writes has its own card to
 * approve and is not made here. The page says that this box can read the chat. It reads again every ten
 * seconds while it is in front, and tells the messages page that the chat was read.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { sizeIn } from '@/lib/fileSize.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import { useAnswerInView } from '@/composables/useAnswerInView.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CarSayIt from '@/Components/Ui/CarSayIt.vue';
import ChatCall from '@/Components/Outside/ChatCall.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    id: { type: String, required: true },
    fileMaxMb: { type: Number, default: 25 },
    /** The links of the person that must be made again: [{ service, name, state }]. */
    needs: { type: Array, default: () => [] },
});
const emit = defineEmits(['changed', 'back']);
const { t } = useI18n({ useScope: 'global' });
const fmt = useLocaleFormat();
/* The signs most apps offer. They are signs and no words, so they are the same in every language. */
const SIGNS = ['\u{1F44D}', '\u2764\uFE0F', '\u{1F602}', '\u{1F62E}', '\u{1F622}', '\u{1F64F}'];
const PICTURES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
const FILMS = ['video/mp4', 'video/webm', 'video/quicktime'];
const SOUNDS = ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/webm', 'audio/wav'];

const chat = ref(null), members = ref([]), messages = ref([]), more = ref(false), call = ref(null);
const busy = ref(false), error = ref(''), lost = ref(false);
const text = ref(''), replyTo = ref(null), editing = ref(null), file = ref(null), fileInput = ref(null), signFor = ref('');
const list = ref(null);
const answers = useAnswerInView([error]);
let timer = null, sendKey = null, held = '';

// The unsent words follow the person to their next screen. The text of a change is no draft.
const unsent = useDraft(() => (chat.value && !chat.value.left ? `message:bridge:${props.id}` : null), { get: () => ({ text: editing.value ? held : text.value }), set: d => { text.value = d.text || ''; } });

const need = computed(() => props.needs.find(n => n.service === chat.value?.service));
const people = computed(() => listText(members.value.map(m => (m.me ? t('c_personal.dmx_you') : m.name))));
const when = ms => { const d = new Date(ms); return Number.isNaN(d.getTime()) ? '' : `${fmt.date(d)} ${fmt.time(d)}`; };
const size = n => (n >= 1048576 ? sizeIn((n / 1048576).toFixed(1), 'MB') : sizeIn(Math.max(1, Math.round(n / 1024)), 'KB'));
const who = m => (m.mine ? t('c_personal.dmx_you') : m.from);
const mime = m => String(m.file?.mime || '').split(';')[0].trim().toLowerCase();
const nameKey = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : null);

async function api(path = '', method = 'GET', data = null, quiet = false) {
    if (!quiet) error.value = '';
    try {
        const options = { method, headers: { Accept: 'application/json' } };
        if (data instanceof FormData) options.body = data;
        else if (data) { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(data); }
        const r = await csrfFetch(`/bridge-chats/${props.id}${path}`, options);
        const j = await r.json().catch(() => ({}));
        if (r.status === 404 && !chat.value) lost.value = true;
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { if (!quiet) error.value = e.message; return null; }
}
const atEnd = () => { const el = list.value; return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 80; };
const toEnd = () => nextTick(() => { if (list.value) list.value.scrollTop = list.value.scrollHeight; });

/** Takes the newest page of the chat. Older messages that are on the page already stay. */
function take(j, end = false) {
    if (!j?.chat || j.chat.id !== props.id) return;
    const stay = end || atEnd();
    const first = j.messages[0];
    const fresh = new Set(j.messages.map(m => m.id));
    const old = first ? messages.value.filter(m => !fresh.has(m.id) && m.at_ms <= first.at_ms) : [];
    if (!old.length) more.value = j.more;
    messages.value = [...old, ...j.messages];
    members.value = j.members;
    chat.value = j.chat;
    call.value = j.call || null;
    if (stay) toEnd();
    markRead();
}
async function markRead() {
    if (document.hidden || !chat.value) return;
    if (chat.value.unread) { if (!await api('/read', 'POST', null, true)) return; chat.value.unread = 0; }
    emit('changed', chat.value);
}
async function load() { const id = props.id; const j = await api(); if (id === props.id) take(j, true); }
async function again() { if (document.hidden || busy.value || !chat.value) return; take(await api('', 'GET', null, true)); }
async function older() {
    const el = list.value, height = el?.scrollHeight || 0;
    const j = await api(`?before=${messages.value[0].id}`);
    if (!j) return;
    messages.value = [...j.messages, ...messages.value]; more.value = j.more;
    nextTick(() => { if (el) el.scrollTop += el.scrollHeight - height; });
}
async function act(path, method, data = null, end = false) {
    busy.value = true;
    const j = await api(path, method, data);
    busy.value = false;
    if (j) take(j, end);
    return j;
}

function pickFile(e) {
    const f = e.target.files?.[0] || null;
    sendKey = null;
    if (f && f.size > props.fileMaxMb * 1048576) { error.value = t('c_personal.dmx_file_too_large', { n: props.fileMaxMb }); e.target.value = ''; file.value = null; return; }
    file.value = f;
}
async function send() {
    if (editing.value) {
        if (await act(`/messages/${editing.value.id}`, 'PUT', { body: text.value })) stopEdit();
        return;
    }
    // One key for one message: a second press after a lost answer sends nothing twice.
    sendKey ||= nameKey();
    const form = new FormData();
    if (text.value.trim()) form.append('body', text.value);
    if (replyTo.value) form.append('reply_to', replyTo.value.id);
    if (file.value) form.append('file', file.value);
    if (sendKey) form.append('key', sendKey);
    if (!await act('/messages', 'POST', form, true)) return;
    sendKey = null; text.value = ''; replyTo.value = null; file.value = null;
    unsent.sent();
    if (fileInput.value) fileInput.value.value = '';
}
const focusText = () => nextTick(() => document.getElementById('bth-text')?.focus());
function edit(m) { if (!editing.value) held = text.value; editing.value = m; replyTo.value = null; text.value = m.body; focusText(); }
function stopEdit() { editing.value = null; text.value = held; held = ''; }
function answer(m) { if (editing.value) stopEdit(); replyTo.value = m; focusText(); }
async function sign(m, mark) { signFor.value = ''; await act(`/messages/${m.id}/mark`, 'POST', { mark }); }
watch(text, () => { if (!busy.value) sendKey = null; });

function reset() {
    chat.value = null; members.value = []; messages.value = []; more.value = false; call.value = null; lost.value = false; error.value = '';
    replyTo.value = null; editing.value = null; held = ''; file.value = null; signFor.value = ''; sendKey = null;
}
watch(() => props.id, () => { reset(); load(); });
onMounted(() => { load(); timer = setInterval(again, 10000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <section class="frame-card bth-card" aria-labelledby="bth-open">
        <Btn variant="ghost" size="sm" class="bth-back" @click="emit('back')"><Icon name="arrow-left" size="sm" />{{ t('c_personal.dmx_all') }}</Btn>
        <div ref="answers" class="page-answers">
            <p v-if="error && !lost" role="alert" class="frame-chip frame-chip--warn bth-note"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
        </div>
        <template v-if="chat">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="chat.kind === 'group' ? 'users' : 'message-circle'" size="sm" /></span>
                <h2 id="bth-open"><bdi>{{ chat.title }}</bdi></h2>
                <span class="frame-chip">{{ t('c_personal.bth_service', { name: chat.service_name }) }}</span>
            </div>
            <p class="frame-chip bth-note" role="note"><Icon name="info" size="sm" />{{ t('c_personal.bth_protect', { name: chat.service_name }) }}</p>
            <p v-if="need" class="frame-chip frame-chip--warn bth-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.bth_link_needs', { name: chat.service_name }) }} <a :href="`/connections/chats?service=${chat.service}`">{{ t('c_personal.bth_link_needs_go') }}</a></p>
            <p v-if="chat.kind === 'group'" class="muted">{{ t('c_personal.bth_people', { names: people }) }}</p>
            <div class="me-seg car-hide">
                <Btn variant="ghost" size="sm" :disabled="busy" :pressed="chat.muted" @click="act('/mute', 'POST', { on: !chat.muted })">{{ t(chat.muted ? 'c_personal.dmx_unmute' : 'c_personal.dmx_mute') }}</Btn>
                <Btn v-if="more" variant="secondary" size="sm" :disabled="busy" @click="older">{{ t('c_personal.dmx_earlier') }}</Btn>
            </div>

            <ChatCall v-if="call" :chat="chat" :call="call" :busy="busy" :run="(method, data = null) => act('/call', method, data, true)" />

            <div ref="list" class="bth-list" role="log" aria-live="polite" tabindex="0" :aria-label="t('c_personal.dmx_thread_label')">
                <p v-if="!messages.length" class="muted">{{ t('c_personal.dmx_thread_empty') }}</p>
                <article v-for="m in messages" :key="m.id" class="bth-msg" :class="{ 'bth-mine': m.mine }">
                    <p class="bth-head"><strong><bdi>{{ who(m) }}</bdi></strong> <span class="muted">{{ when(m.at_ms) }}</span>
                        <span v-if="m.edited && !m.removed" class="muted">{{ t('c_personal.bth_edited') }}</span>
                        <span v-if="m.status === 'sending'" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.bth_sending') }}</span>
                        <span v-if="m.status === 'failed'" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.bth_failed') }}</span>
                        <span v-if="m.mine && m.read" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.bth_read') }}</span>
                    </p>
                    <p v-if="m.removed" class="muted">{{ t('c_personal.bth_removed') }}</p>
                    <template v-else>
                        <blockquote v-if="m.reply" class="muted"><bdi>{{ m.reply.from }}</bdi>: {{ m.reply.text || t('c_personal.dmx_reply_gone') }}</blockquote>
                        <template v-if="m.file">
                            <a v-if="PICTURES.includes(mime(m))" :href="m.file.href" target="_blank" rel="noopener" :aria-label="m.body || t('c_personal.bth_picture', { name: who(m) })"><img class="bth-picture" loading="lazy" decoding="async" :src="m.file.href" :width="m.file.width || undefined" :height="m.file.height || undefined" :alt="m.body || t('c_personal.bth_picture', { name: who(m) })"></a>
                            <video v-else-if="FILMS.includes(mime(m))" class="bth-picture" controls preload="none" :src="m.file.href" :aria-label="t('c_personal.bth_film', { name: who(m) })"></video>
                            <audio v-else-if="SOUNDS.includes(mime(m))" controls preload="none" :src="m.file.href" :aria-label="t('c_personal.bth_sound', { name: who(m) })"></audio>
                            <p v-else><a :href="m.file.href" download><Icon name="file-text" size="sm" /> {{ m.file.name }}</a> <span v-if="m.file.bytes" class="muted">{{ size(m.file.bytes) }}</span></p>
                        </template>
                        <p v-if="m.kind === 'call'"><Icon name="phone" size="sm" /> {{ t('c_personal.bcl_incoming', { name: chat.service_name }) }}</p>
                        <p v-if="m.body" class="bth-body" dir="auto">{{ m.body }}</p>
                        <p v-if="m.error" class="muted">{{ m.error }}</p>
                        <div v-if="m.marks.length" class="me-seg">
                            <Btn v-for="k in m.marks" :key="k.mark" variant="ghost" size="sm" :disabled="busy || chat.left" :pressed="k.mine" :title="listText(k.people)" :aria-label="t('c_personal.bth_sign_by', { mark: k.mark, names: listText(k.people) })" @click="sign(m, k.mark)">{{ k.mark }} {{ k.people.length }}</Btn>
                        </div>
                        <div v-if="!chat.left" class="me-seg car-hide">
                            <template v-if="m.status === 'failed'"><Btn variant="secondary" size="sm" :disabled="busy" @click="act(`/messages/${m.id}/again`, 'POST')">{{ t('c_personal.dmx_retry') }}</Btn></template>
                            <template v-else-if="m.status !== 'sending'">
                                <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.bth_answer_to', { name: who(m) })" @click="answer(m)">{{ t('c_personal.dmx_reply') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="signFor === m.id" :aria-label="t('c_personal.bth_signs')" @click="signFor = signFor === m.id ? '' : m.id">{{ t('c_personal.bth_sign') }}</Btn>
                                <Btn v-if="m.mine && m.kind === 'text'" variant="ghost" size="sm" :disabled="busy" @click="edit(m)">{{ t('c_personal.bth_edit') }}</Btn>
                            </template>
                            <Btn v-if="m.mine && m.status !== 'sending'" variant="ghost" size="sm" :disabled="busy" @click="act(`/messages/${m.id}`, 'DELETE')">{{ t('c_personal.dmx_take_back') }}</Btn>
                        </div>
                        <div v-if="signFor === m.id" class="me-seg" role="group" :aria-label="t('c_personal.bth_signs')">
                            <Btn v-for="k in SIGNS" :key="k" variant="ghost" class="bth-sign" :disabled="busy" :aria-label="t('c_personal.bth_sign_put', { mark: k })" @click="sign(m, k)">{{ k }}</Btn>
                        </div>
                    </template>
                </article>
            </div>

            <p v-if="chat.left" role="note">{{ t('c_personal.bth_left') }}</p>
            <template v-else>
                <CarSayIt :example="t('c_me.car_ex_messages')" />
                <form class="me-form bth-compose car-hide" @submit.prevent="send">
                    <p v-if="replyTo" class="muted">{{ t('c_personal.dmx_replying', { name: who(replyTo) }) }} <Btn variant="ghost" size="sm" @click="replyTo = null">{{ t('c_personal.dmx_cancel') }}</Btn></p>
                    <p v-if="editing" class="muted">{{ t('c_personal.bth_editing') }} <Btn variant="ghost" size="sm" @click="stopEdit">{{ t('c_personal.dmx_cancel') }}</Btn></p>
                    <p v-if="unsent.restored.value && !editing" role="status" class="muted">{{ t('c_personal.drf_restored') }} <Btn variant="ghost" size="sm" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn></p>
                    <Field id="bth-text" :label="t('c_personal.dmx_message')">
                        <template #control="{ id: fid }"><textarea :id="fid" v-model="text" class="field-input" rows="2" maxlength="8000" dir="auto" @blur="unsent.leave()" @keydown.enter.exact.prevent="(text.trim() || file) && !busy && send()"></textarea></template>
                    </Field>
                    <Field v-if="!editing" :label="t('c_personal.bth_file', { n: fileMaxMb })" :hint="t('c_personal.bth_file_note', { name: chat.service_name })">
                        <template #control="{ id: fid, describedBy }"><input :id="fid" ref="fileInput" class="field-input" type="file" :aria-describedby="describedBy" @change="pickFile"></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy || (!text.trim() && (!file || !!editing))">{{ t(editing ? 'c_personal.bth_edit_save' : 'c_personal.dmx_send') }}</Btn></div>
                </form>
            </template>
        </template>
        <h2 v-else id="bth-open">{{ t(lost ? 'c_personal.bth_gone' : 'c_personal.bth_loading') }}</h2>
    </section>
</template>

<style scoped>
.bth-card { display: grid; gap: var(--space-3); min-inline-size: 0; scroll-margin-block-start: calc(var(--frame-head-h, 4rem) + var(--space-2)); }
.bth-card > .frame-card-head { margin: 0; flex-wrap: wrap; }
.bth-card p { margin: 0; overflow-wrap: anywhere; }
.bth-note { justify-self: start; white-space: normal; }
.bth-back { justify-self: start; display: none; }
@media (max-width: 63.99rem) { .bth-back { display: inline-flex; } }
[data-screen="tv"] .bth-back { display: none; }
.bth-list { max-block-size: 60vh; overflow-y: auto; display: grid; gap: var(--space-2); padding: var(--space-1); }
[data-screen="tv"] .bth-list { max-block-size: 50vh; }
.bth-msg { display: grid; gap: var(--space-1); padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-bg)); max-inline-size: 90%; min-inline-size: 0; justify-self: start; }
.bth-mine { justify-self: end; border-color: var(--gov-gold-line, var(--gov-border-strong)); background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); }
.bth-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.bth-body { white-space: pre-wrap; }
.bth-msg blockquote { margin: 0; padding-inline-start: var(--space-2); border-inline-start: 3px solid var(--gov-border-strong); overflow-wrap: anywhere; }
.bth-picture { display: block; max-inline-size: 100%; max-block-size: 24rem; inline-size: auto; block-size: auto; object-fit: contain; border-radius: var(--radius-md); }
.bth-msg audio { max-inline-size: 100%; }
.bth-sign { min-inline-size: 2.75rem; min-block-size: 2.75rem; font-size: var(--text-lg); }
.bth-compose { max-inline-size: none; }
</style>

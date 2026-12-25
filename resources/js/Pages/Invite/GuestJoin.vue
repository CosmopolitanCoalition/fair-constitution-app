<script setup>
/**
 * Setup flow 19 (W-0784, steps G2, G3, G4, G5, G10): the page of a call guest. One page with no
 * menu. A guest has no account; every action reads the session's one seat on the server.
 *
 *   mode 'link' or 'walk_in'  the join page: the room, who invited, 'No account needed.', one name
 *                             field, 'Join the call', a microphone and camera check (both off).
 *   mode 'seat'               waiting for the host, in the call (the guest bar, the call, a raised
 *                             hand, the room chat to read and write), or the line that says why
 *                             the visit ended.
 *
 * The call itself lives in lib/callSession.js (mode 'guest'): its pass comes from the seat, for the
 * seat's one room, and is asked again on every join. The account form opens over the call
 * (GuestRegisterPanel) and the call keeps running.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import { useCall } from '@/lib/callSession.js';
import CallAudio from '@/Components/Shell/CallAudio.vue'; // this page has no frame, so it plays the voices of the call itself
import TopWindow from '@/Components/Shell/TopWindow.vue'; // W-1119: the call above other programs
import MeetingControls from '@/Components/Shell/MeetingControls.vue'; // W-1119: what runs in the call, told before the entry
import RecordingNotice from '@/Components/Shell/RecordingNotice.vue'; // W-1119: a recording is told before the entry and in the call
import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
import GuestRegisterPanel from '@/Components/Civic/Room/GuestRegisterPanel.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import MicCheck from '@/Components/Ui/MicCheck.vue'; // lane P1: the one microphone check of the app

defineOptions({ layout: null });

const props = defineProps({
    mode: { type: String, default: 'link' }, // link | walk_in | seat
    join_url: { type: String, default: null },
    inviter: { type: String, default: null },
    admit_each: { type: Boolean, default: false },
    room: { type: Object, default: null }, // { kind, title, private, open, encrypted }
    /** W-1119: this call is recorded now. */
    recorded: { type: Boolean, default: false },
    public_meeting: { type: Boolean, default: false },
    secure: { type: Boolean, default: false },
    signed_in: { type: Boolean, default: false },
    suggested_name: { type: String, default: null },
    register: { type: Object, default: () => ({ mode: 'open', form: true }) },
    seat: { type: Object, default: null },
    end_line: { type: String, default: null },
});
const { t } = useI18n();
const call = useCall();

// ── The join page ───────────────────────────────────────────────────────────
const form = useForm({ name: props.suggested_name ?? '' });
function join() {
    if (!props.join_url || form.processing) return;
    // The seat opens on this same page. Only a refusal keeps the page as it is; a kept page would say that the call has ended.
    form.post(props.join_url, { preserveScroll: true, preserveState: 'errors' });
}
const roomGone = computed(() => !props.room || props.room.open === false || props.room.encrypted);

// The camera check: off at the start; a tap asks the browser once and lets go at once. The microphone
// check is the shared one (Ui/MicCheck): a level bar for a few seconds, then the microphone is let go.
const check = ref({ camera: null });
async function checkCamera() {
    if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) { check.value = { camera: 'blocked' }; return; }
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ video: true });
        stream.getTracks().forEach((track) => track.stop());
        check.value = { camera: 'works' };
    } catch {
        check.value = { camera: 'blocked' };
    }
}

// ── The seat: waiting, in the call, ended ───────────────────────────────────
const state = ref(props.seat);
const line = ref(props.end_line);
const status = computed(() => state.value?.status ?? null);
const admitted = computed(() => status.value === 'admitted');
const waiting = computed(() => status.value === 'waiting');
const ended = computed(() => !!state.value?.ended);
const showRegister = ref(false);
const callRoom = computed(() => (state.value ? 'guest:' + state.value.id : ''));
const variant = computed(() => ({ legislature: 'legislature', court: 'court', committee: 'committee', board: 'board' }[props.room?.kind] ?? 'commons'));

let timer = null;
async function poll() {
    if (props.mode !== 'seat') return;
    try {
        const response = await fetch('/guest-call/seat', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const json = await response.json().catch(() => null);
        if (!response.ok || !json) { finish(t('c_guestcall.call_ended')); return; }
        state.value = json;
        line.value = json.line ?? null;
        if (json.ended) finish(json.line);
    } catch { /* the next check tries again */ }
}
function finish(text) {
    stopPolling();
    line.value = text || t('c_guestcall.call_ended');
    if (call.isFor(callRoom.value)) void call.endCall();
    // A visit that ended by itself goes to the thanks page; a removal or a refusal stays on its line.
    if (!['removed', 'refused'].includes(status.value)) router.visit('/guest-call/after');
}
function stopPolling() { if (timer) { clearInterval(timer); timer = null; } }
onMounted(() => {
    if (props.mode === 'seat' && !ended.value) timer = setInterval(poll, 4000);
});
onBeforeUnmount(stopPolling);

const handBusy = ref(false);
async function toggleHand() {
    if (handBusy.value) return;
    handBusy.value = true;
    try {
        const response = await csrfFetch('/guest-call/hand', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ action: state.value?.hand_raised ? 'lower' : 'raise' }) }, t);
        if (response.ok) state.value = await response.json();
        else if (response.status === 429) line.value = t('c_guestcall.too_many');
    } finally {
        handBusy.value = false;
    }
}

const message = ref('');
const messageError = ref(null);
async function send() {
    const body = message.value.trim();
    if (!body) return;
    messageError.value = null;
    const response = await csrfFetch('/guest-call/message', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ body }) }, t);
    if (response.ok) { message.value = ''; void readChat(); return; }
    messageError.value = response.status === 429 ? t('c_guestcall.too_many') : t('c_guestcall.message_failed');
}

// The room chat (W-0784): the recent lines of the seat's one room, read every few seconds while admitted.
const chat = ref([]);
const chatError = ref(null);
let chatTimer = null;
async function readChat() {
    if (!admitted.value) return;
    try {
        const response = await fetch('/guest-call/messages', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) { chatError.value = response.status === 429 ? null : t('c_guestcall.chat_unavailable'); return; }
        const json = await response.json().catch(() => null);
        chat.value = Array.isArray(json?.messages) ? json.messages : [];
        chatError.value = null;
    } catch {
        chatError.value = t('c_guestcall.chat_unavailable');
    }
}
function chatName(line) {
    if (line.mine) return t('c_guestcall.chat_you');
    return line.name ? line.name + ':' : t('c_guestcall.chat_someone');
}
watch(admitted, (now) => {
    if (now && !chatTimer) { void readChat(); chatTimer = setInterval(readChat, 5000); }
    if (!now && chatTimer) { clearInterval(chatTimer); chatTimer = null; }
}, { immediate: true });
onBeforeUnmount(() => { if (chatTimer) { clearInterval(chatTimer); chatTimer = null; } });

async function leave() {
    stopPolling();
    if (call.isFor(callRoom.value)) await call.endCall();
    await csrfFetch('/guest-call/leave', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' }, t).catch(() => {});
    router.visit('/guest-call/after');
}

const needsAccount = computed(() => [
    t('c_guestcall.no_vote'), t('c_guestcall.no_forms'), t('c_guestcall.no_messages'), t('c_guestcall.no_broadcast'), t('c_guestcall.no_invite'), t('c_guestcall.no_pages'),
]);
</script>

<template>
    <Head :title="room?.title || t('c_guestcall.page_title')" />
    <main class="guest-page">
        <!-- The join page (G2) -->
        <template v-if="mode !== 'seat'">
            <header class="guest-page__head">
                <h1>{{ room?.title || t('c_guestcall.page_title') }}</h1>
                <p v-if="inviter">{{ t('c_guestcall.invited_by', { name: inviter }) }}</p>
            </header>
            <p v-if="roomGone" role="status" class="guest-page__big">{{ t('c_guestcall.call_ended') }}</p>
            <template v-else>
                <p class="guest-page__big">{{ t('c_guestcall.no_account') }}</p>
                <p v-if="recorded" class="guest-page__recorded" role="status">{{ t('c_dock.rn_guest') }}</p>
                <p v-if="public_meeting" class="guest-page__note">{{ t('c_guestcall.public_recorded') }}</p>
                <p v-if="!secure" class="guest-page__note">{{ t('c_guestcall.plain_address') }}</p>
                <form class="guest-page__form" @submit.prevent="join">
                    <Field id="guest-name" :label="t('c_guestcall.your_name')" :error="form.errors.name" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="form.name" type="text" name="name" maxlength="40" autocomplete="nickname" required
                                class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <p v-if="admit_each" class="guest-page__note">{{ t('c_guestcall.host_admits') }}</p>
                    <Btn type="submit" variant="primary" :disabled="form.processing || !form.name.trim()">{{ t('c_guestcall.join') }}</Btn>
                </form>
                <div class="guest-page__check">
                    <MicCheck :label="t('c_guestcall.check_mic')" :listening="t('c_guestcall.check_listening')" :heard="t('c_guestcall.check_works')"
                              :quiet="t('c_guestcall.check_quiet')" :none="t('c_guestcall.check_blocked')" button-class="btn btn--ghost btn--sm" />
                    <Btn variant="ghost" size="sm" @click="checkCamera">{{ t('c_guestcall.check_camera') }}</Btn>
                    <span v-if="check.camera" role="status">{{ check.camera === 'works' ? t('c_guestcall.check_works') : t('c_guestcall.check_blocked') }}</span>
                </div>
                <p class="guest-page__note">{{ t('c_guestcall.account_offer') }}</p>
                <h2 class="guest-page__h2">{{ t('c_guestcall.may_title') }}</h2>
                <ul class="guest-page__list">
                    <li>{{ t('c_guestcall.may_listen') }}</li>
                    <li>{{ t('c_guestcall.may_speak') }}</li>
                    <li>{{ t('c_guestcall.may_chat') }}</li>
                    <li>{{ t('c_guestcall.may_hand') }}</li>
                </ul>
                <h2 class="guest-page__h2">{{ t('c_guestcall.may_not_title') }}</h2>
                <ul class="guest-page__list">
                    <li v-for="(item, i) in needsAccount" :key="i">{{ item }}</li>
                </ul>
            </template>
        </template>

        <!-- The seat (G3, G4, G7) -->
        <template v-else>
            <div v-if="admitted" class="guest-page__bar" role="status">
                <template v-if="state?.has_account">{{ t('c_guestcall.bar_account') }}</template>
                <template v-else>
                    <span>{{ t('c_guestcall.bar_guest') }}</span>
                    <Btn variant="primary" size="sm" @click="showRegister = !showRegister">{{ t('c_guestcall.create_account') }}</Btn>
                </template>
            </div>
            <header class="guest-page__head">
                <h1>{{ room?.title || t('c_guestcall.page_title') }}</h1>
                <p v-if="state?.name">{{ state.name }} <span class="guest-page__tag">{{ t('c_guestcall.tag_guest') }}</span></p>
            </header>

            <GuestRegisterPanel v-if="showRegister && !state?.has_account" :name="state?.name || ''" :register="register" @close="showRegister = false" />

            <template v-if="waiting">
                <p class="guest-page__big" role="status">{{ t('c_guestcall.waiting') }}</p>
                <MeetingControls :room="callRoom" guest />
            </template>
            <template v-else-if="ended || !admitted">
                <p class="guest-page__big" role="status">{{ line || t('c_guestcall.call_ended') }}</p>
                <p><a href="/guest-call/after" class="btn btn--secondary">{{ t('c_guestcall.want_account') }}</a></p>
            </template>
            <template v-else>
                <CallAudio />
                <RecordingNotice />
                <TopWindow />
                <LiveRoom :room="callRoom" jurisdiction-id="" :pseudonym="state.identity" :subject-user-id="state.id"
                    call-mode="guest" :title="room?.title || ''" :variant="variant" />
                <div class="guest-page__row">
                    <Btn v-if="state?.room?.has_floor" variant="secondary" :disabled="handBusy" :pressed="!!state?.hand_raised" @click="toggleHand">
                        {{ state?.hand_raised ? t('c_guestcall.lower_hand') : t('c_guestcall.raise_hand') }}
                    </Btn>
                    <Btn variant="danger" @click="leave">{{ t('c_guestcall.leave') }}</Btn>
                </div>
                <p v-if="line" role="status">{{ line }}</p>
                <form class="guest-page__form" @submit.prevent="send">
                    <Field id="guest-message" :label="t('c_guestcall.chat_label')" :error="messageError">
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="message" rows="2" maxlength="2000" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                        </template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="!message.trim()">{{ t('c_guestcall.send') }}</Btn>
                </form>
                <section class="guest-page__chat" :aria-label="t('c_guestcall.chat_title')">
                    <h2 class="guest-page__h2">{{ t('c_guestcall.chat_title') }}</h2>
                    <p v-if="chatError" role="status" class="guest-page__note">{{ chatError }}</p>
                    <p v-else-if="!chat.length" class="guest-page__note">{{ t('c_guestcall.chat_empty') }}</p>
                    <ul v-else class="guest-page__list" aria-live="polite">
                        <li v-for="(line, i) in chat" :key="line.id || i"><strong>{{ chatName(line) }}</strong> {{ line.body }}</li>
                    </ul>
                </section>
                <section class="guest-page__limits">
                    <h2 class="guest-page__h2">{{ t('c_guestcall.may_not_title') }}</h2>
                    <ul class="guest-page__list">
                        <li v-for="(item, i) in needsAccount" :key="i">{{ item }}</li>
                    </ul>
                </section>
            </template>
        </template>
    </main>
</template>

<style scoped>
.guest-page { max-width: 48rem; margin: 0 auto; padding: 1.5rem 1rem 3rem; display: grid; gap: 1rem; }
.guest-page__head h1 { margin: 0; font-size: var(--text-2xl, 1.5rem); }
.guest-page__big { font-size: var(--text-xl, 1.25rem); font-weight: 600; margin: 0; }
.guest-page__note { color: var(--gov-text-muted); margin: 0; }
.guest-page__recorded { margin: 0; padding: .75rem; border: 1px solid var(--status-danger); border-inline-start-width: .35rem; border-radius: .5rem; font-weight: 600; }
.guest-page__form { display: grid; gap: .75rem; }
.guest-page__form :deep(.btn) { justify-self: start; }
.guest-page__check, .guest-page__row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.guest-page__list { margin: 0; padding-inline-start: 1.25rem; }
.guest-page__h2 { font-size: var(--text-base, 1rem); margin: .5rem 0 0; }
.guest-page__bar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; padding: .75rem; border-radius: .5rem; background: var(--gov-surface-raised); border: 1px solid var(--gov-border); }
.guest-page__tag { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; border: 1px solid var(--gov-border); border-radius: .25rem; padding: 0 .3rem; }
</style>

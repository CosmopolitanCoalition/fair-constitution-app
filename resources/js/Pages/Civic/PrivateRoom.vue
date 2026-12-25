<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/PrivateRoom — a user-owned PRIVATE room (group / DM): text + voice/video, member-gated, in
 * the v3 conversation chrome (.msg-thread / .msg-bubble). A non-member only ever sees a "you need an
 * invite" stub (the controller never sends them the room). OFF the civic plane — no testimony, no
 * public record. Reuses LiveRoom (the REAL AV client) pointed at the member-gated private token path,
 * and InviteButton (kind=space) to invite a friend into the room.
 *
 * Honest-empty: there is no live-presence signal, so no "live now" dot is shown; the composer is
 * text (voice/video are the real thing above) and no attachment chips are faked. Shown in the one
 * frame: the page head, the conversation card (call + chat), the people card. The DM-vs-group distinction is not persisted — the real
 * member count carries it.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLiveRoom } from '@/composables/useLiveRoom';
import { useCall } from '@/lib/callSession.js';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
import CallChatLayout from '@/Components/Civic/Room/CallChatLayout.vue';
import InviteButton from '@/Components/Invite/InviteButton.vue';
// Setup flow 19 (W-0784): 'Invite a guest' for a member of the room.
import GuestHostPanel from '@/Components/Civic/Room/GuestHostPanel.vue';
import TranscriptPanel from '@/Components/Civic/Room/TranscriptPanel.vue';
import RoomCaptions from '@/Components/Civic/Room/RoomCaptions.vue';
// Lane qr-short-links (W-0702): the room's own short address as a QR code, to open it on another device.
import QrCode from '@/Components/Sharing/QrCode.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';
// W-0504: the rules of the room: who reads the earlier messages, and who the admins are.
import RoomRulesPanel from '@/Components/Messages/RoomRulesPanel.vue';
import { initialsOf } from '@/lib/spaces.js';
// W-1113: the assistants of the room, and who runs the model of each one.
import RoomAssistantsPanel from '@/Components/Messages/RoomAssistantsPanel.vue';
import { callOut } from '@/lib/roomAssistants.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    locked: { type: Boolean, default: false },
    room: { type: Object, required: true },       // { id, title, is_owner }
    roomId: { type: String, default: null },       // the Matrix room id (the call/text channel)
    reachable: { type: Boolean, default: true },
    messages: { type: Array, default: () => [] },
    members: { type: Array, default: () => [] },
    myMxid: { type: String, default: null },
    myUserId: { type: String, default: null },
    // W-0777: the room address from the stable box address (App\Services\Node\BoxAddress), never localhost when a better one is known.
    roomAddress: { type: String, default: null },
    roomAddressNote: { type: String, default: null },
    // Setup flow 19 (W-0784): { kind: 'private', id } — the guest host panel.
    guestCall: { type: Object, default: null },
    // W-0504: { history, admins, admin_members, can_set, url }.
    rules: { type: Object, default: null },
    // W-1113: RoomAssistants::view. Null on a box before its database update.
    assistants: { type: Object, default: null },
});

// Lane qr-short-links: the full address of this room. It opens for members only. W-0777: the server builds it
// from the stable box address, so a page opened at localhost never hands out a localhost QR code.
const qrAddress = computed(() => props.roomAddress || '');
// W-0777: the note code beside the address ('lan' or 'localhost_only'), in words.
const addressNoteKey = computed(() => (props.roomAddressNote === 'lan' ? 'c_boxaddress.note_lan' : props.roomAddressNote === 'localhost_only' ? 'c_boxaddress.note_localhost_only' : ''));

const page = usePage();
// The S7.4a step opens the room with ?guests=1: the guest panel starts open.
const guestsOpen = computed(() => typeof page.url === 'string' && /[?&]guests=1\b/.test(page.url));
const flashStatus = computed(() => page.props.flash?.status ?? null);

// A group (more than two people) shows each other speaker's handle above their bubble; a two-person
// DM does not (it would be noise). Member count is REAL; there is no persisted DM-vs-group kind.
const isGroup = computed(() => props.members.length > 2);
const rulePeople = computed(() => props.members.filter(m => m.member_id).map(m => ({ key: m.member_id, label: '@' + m.handle })));
const memberLine = computed(() =>
    props.members.length <= 1 ? t('c_civic.private_room.just_you', 'Just you') : t('c_civic.private_room.people_n', { count: props.members.length }, props.members.length),
);


const compose = useForm({ body: '' });
function submit() {
    if (!props.roomId) return;
    compose.post(`/civic/rooms/${props.room.id}/post`, { preserveScroll: true, onSuccess: () => compose.reset('body') });
}

// W-1113: "Ask <name>" puts the name into the message field and goes there.
function ask(name) {
    compose.body = callOut(name, compose.body);
    nextTick(() => document.getElementById('pr-compose')?.querySelector('textarea')?.focus());
}
function senderLabel(sender) {
    if (!sender) return t('c_civic.private_room.member', 'member');
    return String(sender).replace(/^@/, '').split(':')[0];
}
function mine(m) {
    return props.myMxid !== null && m.sender === props.myMxid;
}
function msgWhen(m) {
    if (!m || m.at == null) return '';
    const d = new Date(Number(m.at));
    if (Number.isNaN(d.getTime())) return '';
    return localeFmt.time(d, { hour: '2-digit', minute: '2-digit' });
}
function initials(title) {
    const t = (title || '?').trim();
    const parts = t.split(/\s+/).filter(Boolean);
    return parts.length >= 2 ? initialsOf(t) : t.slice(0, 2).toUpperCase();
}
// A person who leaves the room leaves its call too. The call window would else go on with the sound of the room.
const call = useCall();
function leave() {
    if (props.roomId && call.isFor(props.roomId)) void call.endCall();
    router.post(`/civic/rooms/${props.room.id}/leave`);
}

// Keep the thread pinned to its newest message (bubbles render oldest-first).
const threadEl = ref(null);
function scrollToEnd() {
    const el = threadEl.value;
    if (el) el.scrollTop = el.scrollHeight;
}
onMounted(() => nextTick(scrollToEnd));
watch(() => props.messages, () => nextTick(scrollToEnd));

// Live text — keep `messages`/`reachable` fresh via useLiveRoom (the shared store). A locked or
// room-less page never polls; a hidden tab pauses; an in-flight post skips the tick.
useLiveRoom({
    keys: ['messages', 'reachable'],
    isLive: () => (props.locked || !props.roomId ? 'adjourned' : 'open'),
    busy: () => compose.processing,
    cadenceMs: 5000,
});
</script>

<template>
    <CivicPage :title="locked ? t('c_civic.private_room.locked_title', 'This is a private room') : room.title" :area="t('c_community.messages', 'Messages')">
        <template v-if="!locked" #intro><Icon :name="isGroup ? 'users' : 'user'" size="sm" /> {{ memberLine }}</template>
        <template v-if="!locked" #actions>
            <InviteButton v-if="!room.organization_id" :spec="{ kind: 'space', space_id: room.id }" :label="t('c_civic.private_room.invite_friend', 'Invite a friend')" />
            <Link href="/messages" class="btn btn--ghost">{{ t('c_civic.private_room.all_messages', 'All messages') }}</Link>
            <button v-if="!room.is_owner" type="button" class="btn btn--ghost" @click="leave">{{ t('c_civic.private_room.leave', 'Leave') }}</button>
        </template>

        <FrameCard v-if="locked" :title="t('c_civic.private_room.head_locked', 'Private room')">
            <div class="frame-empty">
                <span class="frame-empty-art" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                <div>
                    <p class="civ-note" style="color: var(--gov-fg-muted)">{{ t('c_civic.private_room.locked_body', 'You need an invite to join. Ask whoever shared it to send you a fresh link.') }}</p>
                    <div class="frame-card-foot"><Link href="/messages" class="btn btn--secondary btn--sm">{{ t('c_civic.private_room.back_to_messages', 'Back to your messages') }}</Link></div>
                </div>
            </div>
        </FrameCard>
        <template v-else>
            <p v-if="flashStatus" class="civ-actions" role="status"><CivicChip tone="ok">{{ flashStatus }}</CivicChip></p>

            <FrameCard :title="t('c_civic.private_room.conversation', 'Conversation')">
                <p class="civ-actions pr-state">
                    <CivicChip tone="info" icon="lock">{{ t('c_civic_frame.rb_pr_private') }}</CivicChip>
                    <CivicChip v-if="roomId && !reachable" tone="warn">{{ t('c_civic_frame.rb_pr_offline') }}</CivicChip>
                </p>
                <GuestHostPanel v-if="guestCall && roomId" :kind="guestCall.kind" :id="guestCall.id" :start-open="guestsOpen" />
                <!-- W-0967: the transcript of the room. Off until the owner turns it on; every member sees when it is on. -->
                <TranscriptPanel v-if="guestCall && roomId" :kind="guestCall.kind" :id="guestCall.id" :call-room="roomId" :signed-in="!!myUserId" />

                <CallChatLayout :room="roomId">
                <template #call>
                <!-- REAL voice/video — the same member-gated live-room client every room carries. -->
                <LiveRoom
                    v-if="roomId && myMxid && myUserId"
                    :jurisdiction-id="room.id"
                    :room="roomId"
                    :pseudonym="myMxid"
                    :subject-user-id="myUserId"
                    call-mode="private"
                    :title="room.title"
                    :chat-key="'private:' + room.id"
                />
                <!-- W-0935: live captions, directly under the stage. A member of the room turns them on; nothing is kept unless the room keeps a transcript. -->
                <RoomCaptions v-if="guestCall && roomId" :kind="guestCall.kind" :id="guestCall.id" />
                </template>
                <template #chat>

                <TranslateNote v-if="roomId" kind="room" :source="roomId" />
                <div v-if="roomId" ref="threadEl" class="msg-thread" role="log" :aria-label="t('c_civic.private_room.conversation', 'Conversation')" aria-live="polite">
                    <p v-if="messages.length === 0" class="civ-note pr-empty">
                        {{ reachable ? t('c_civic.private_room.no_messages_yet') : t('c_civic.private_room.no_messages_offline') }}
                    </p>
                    <div
                        v-for="m in messages"
                        :key="m.event_id"
                        class="msg-bubble"
                        :class="{ 'msg-bubble--mine': mine(m) }"
                    >
                        <span v-if="m.assistant" class="msg-from"><Icon name="sparkles" size="sm" /> {{ m.assistant }} <span class="frame-chip">{{ t('c_assistants.room_chip') }}</span></span>
                        <span v-else-if="isGroup && !mine(m)" class="msg-from">{{ senderLabel(m.sender) }}</span>
                        <span class="msg-text">{{ m.body }}</span>
                        <TranslateControl v-if="m.body && !mine(m)" kind="room" :source="roomId" :message="m.event_id" :text="m.body" />
                        <span class="msg-when">{{ msgWhen(m) }}</span>
                    </div>
                </div>
                <EmptyState v-else icon="refresh-cw" :title="t('c_civic.private_room.channel_not_up', 'The live channel for this room isn’t up yet. Try again shortly.')" />

                <div v-if="roomId" id="pr-compose" class="msg-composer">
                    <form class="civ-form" @submit.prevent="submit">
                        <Field :label="t('c_civic.private_room.message_label', 'Message')" :error="compose.errors.body">
                            <template #control="{ id, invalid, describedBy }">
                                <textarea
                                    :id="id"
                                    v-model="compose.body"
                                    rows="2"
                                    class="field-input"
                                    maxlength="20000"
                                    :placeholder="t('c_civic.private_room.message_placeholder', 'Write a message…')"
                                    :aria-invalid="invalid ? 'true' : undefined"
                                    :aria-describedby="describedBy"
                                ></textarea>
                            </template>
                        </Field>
                        <div class="civ-actions">
                            <button type="submit" class="btn btn--primary" :disabled="compose.processing || !compose.body.trim()">
                                <Icon name="arrow-right" size="sm" /> {{ t('c_civic.private_room.send', 'Send') }}
                            </button>
                        </div>
                    </form>
                </div>
                </template>
                </CallChatLayout>
            </FrameCard>

            <FrameCard v-if="members.length" :title="t('c_civic.private_room.in_this_room', 'In this room')">
                <ul class="frame-list">
                    <li v-for="(m, i) in members" :key="i" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="user" size="sm" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">@{{ m.handle }}</span></span>
                        <span v-if="m.role === 'owner'" class="frame-row-end"><CivicChip tone="info" icon="key">{{ t('c_civic_frame.rb_pr_owner') }}</CivicChip></span>
                    </li>
                </ul>
                <RoomRulesPanel v-if="rules" class="frame-card-foot" :rules="rules" list-name="admin_members"
                    :people="rulePeople"
                    @changed="router.reload({ only: ['rules', 'messages'] })" />
                <p class="civ-note frame-card-foot">{{ t('c_civic.private_room.add_leave_note', 'Anyone here can add a person, or leave, at any time. When the last person leaves, the conversation is gone.') }}</p>
                <div class="civ-actions frame-card-foot">
                    <Link href="/organizations" class="btn btn--ghost btn--sm">
                        <Icon name="building" size="sm" /> {{ t('c_civic.private_room.make_organization', 'Make this a standing organization') }}
                    </Link>
                </div>
            </FrameCard>

            <FrameCard v-if="assistants && roomId" :title="t('c_assistants.room_title')">
                <RoomAssistantsPanel :assistants="assistants" @ask="ask" @changed="router.reload({ only: ['messages'] })" />
            </FrameCard>

            <!-- Lane qr-short-links (W-0702): the room's own short address as a QR code. -->
            <FrameCard v-if="room.href && qrAddress" :title="t('c_personal.qrl_room_summary')">
                <QrCode :value="qrAddress" :label="t('c_personal.qrl_room_label')" />
                <p v-if="addressNoteKey" class="civ-note frame-card-foot">{{ t(addressNoteKey) }}</p>
            </FrameCard>
        </template>
    </CivicPage>
</template>

<style scoped>
.pr-state { margin-block-end: var(--space-3); }
.pr-empty { text-align: center; padding: var(--space-4); }
.msg-composer textarea { inline-size: 100%; }
</style>

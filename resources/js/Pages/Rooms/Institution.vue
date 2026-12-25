<script setup>
/**
 * Rooms/Institution — the live room of a chamber, a court hearing or a board, in the one frame.
 * The call and floor components (LiveRoom, CivicFloor, GuestHostPanel) are unchanged; this page
 * lays out the cards around them: joining, the speaking floor, the room discussion.
 */
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import CivicFloor from '@/Components/Civic/Room/CivicFloor.vue';
import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
// Setup flow 19 (W-0784): 'Invite a guest' for a person in the room.
import GuestHostPanel from '@/Components/Civic/Room/GuestHostPanel.vue';
import TranscriptPanel from '@/Components/Civic/Room/TranscriptPanel.vue';
import RoomCaptions from '@/Components/Civic/Room/RoomCaptions.vue';
import { isGuestIdentity, personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import { useLiveRoom } from '@/composables/useLiveRoom';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';

defineOptions({ layout: AppShellV2 });
const props = defineProps({
    title: String, variant: String, private: Boolean, jurisdiction: Object,
    roster: { type: Array, default: () => [] }, rosterTruncated: Boolean, rosterLimit: Number,
    displayNames: { type: Object, default: () => ({}) }, floorHolder: String, activeWitness: String,
    floorControls: { type: Object, default: () => ({}) }, rosterUrl: String,
    messages: { type: Array, default: () => [] }, timelineAvailable: Boolean,
    voice: { type: Object, default: () => ({}) }, recordHref: String, roomHref: String, messagesHref: String,
    callAvailable: { type: Boolean, default: true },
    canJoin: { type: Boolean, default: true },
    // Setup flow 19 and 20 (W-0784, W-0785): { kind, id, walkIn } — the guest host panel and the walk-in address (G11).
    guestCall: { type: Object, default: null },
});
const { t } = useI18n();
/* Lane GF6-A: the case of a court room (its address ends with the case id), for the witness guide. */
const courtCaseId = computed(() => (props.variant === 'court' && props.roomHref ? String(props.roomHref).split('/').pop() : ''));
/* W-0892: the board of a board room (its address ends with the board id), for the guides of the chair and the members. */
const boardId = computed(() => (props.variant === 'board' && props.roomHref ? String(props.roomHref).split('/').pop() : ''));
const text = (key, fallback) => t('c_rooms.' + key, fallback);
const voiceReady = computed(() => props.voice.roomId && props.voice.myMxid && props.voice.myUserId);
// The server prop is an additional gate: a public body's board renders for a
// non-member with canJoin=false, so the call join and compose form stay hidden.
const mayJoin = computed(() => props.canJoin && Boolean(voiceReady.value));
const compose = useForm({ body: '' });
const floorForm = useForm({ action: '', handle: null });
function floorAction(action, handle = null) {
    if (floorForm.processing) return;
    floorForm.action = action;
    floorForm.handle = handle;
    floorForm.post(props.roomHref + '/floor', { preserveScroll: true });
}
const floorName = computed(() => props.floorHolder ? personLabel({ identity: props.floorHolder, display_name: props.displayNames[props.floorHolder] }) : null);
const witnessName = computed(() => props.activeWitness ? personLabel({ identity: props.activeWitness, display_name: props.displayNames[props.activeWitness] }) : null);
const seating = computed(() => {
    const rows = props.roster.map(person => ({ ...person, display_name: props.displayNames[person.handle] || person.display_name }));
    for (const handle of [props.floorHolder, props.activeWitness].filter(Boolean)) {
        if (!rows.some(person => person.handle === handle)) rows.push({ handle, display_name: props.displayNames[handle], role: isGuestIdentity(handle) ? 'guest' : 'visitor' });
    }
    return rows;
});
function send() {
    if (!compose.body.trim() || !mayJoin.value) return;
    compose.post(props.messagesHref, { preserveScroll: true, onSuccess: () => compose.reset('body') });
}
const senderName = sender => personLabel({ identity: sender, display_name: props.displayNames[sender] });
useLiveRoom({ keys: ['roster', 'rosterTruncated', 'displayNames', 'floorHolder', 'activeWitness', 'floorControls', 'voice', 'messages', 'timelineAvailable'],
    isLive: () => 'open', busy: () => compose.processing || floorForm.processing, cadenceMs: 5000 });
</script>

<template>
    <CivicPage :title="title || text('courtroom', 'Courtroom')" :area="t('c_civic_frame.area_rooms')">
        <template #intro>{{ private ? text('private_board_intro', 'Meet with the current seated members of this board.') : text('institution_intro', 'Watch the room, join the conversation, and follow its official record.') }}</template>
        <template #actions>
            <Link :href="recordHref" class="btn btn--secondary">{{ text('official_workspace', 'Open official workspace') }}</Link>
            <Link :href="jurisdiction ? '/rooms?jurisdiction=' + jurisdiction.id : '/rooms'" class="btn btn--ghost">{{ text('all_rooms', 'Browse rooms') }}</Link>
            <Link v-if="jurisdiction" :href="'/jurisdictions/' + jurisdiction.slug" class="btn btn--ghost">{{ jurisdiction.name }}</Link>
        </template>

        <!-- Lane D1 (ruling first-live-room): the guide of a first live room, offered until the person finished it once. -->
        <FlowLaunchCards v-if="voice.myUserId" surface="rooms.live.first" :level="2" />

        <FrameCard :title="t('c_civic_frame.rb_inst_room')">
            <div class="civ-actions inst-state">
                <CivicChip v-if="mayJoin" tone="ok" icon="check">{{ t('c_civic_frame.rb_inst_can_join') }}</CivicChip>
                <CivicChip v-else-if="canJoin === false" tone="muted" icon="lock">{{ t('c_civic_frame.rb_inst_watch_only') }}</CivicChip>
                <CivicChip v-else-if="!voice.myUserId" tone="info" icon="user">{{ t('c_civic_frame.rb_inst_guest') }}</CivicChip>
                <CivicChip v-if="(private && !callAvailable) || (!private && !voice.roomId)" tone="warn" icon="alert-triangle">{{ t('c_civic_frame.rb_inst_no_call') }}</CivicChip>
            </div>
            <p v-if="!voice.myUserId" class="civ-note">{{ text('sign_in_to_join', 'You can explore this public room. Sign in to join its voice and video conversation.') }}</p>
            <!-- Setup flow 20 (W-0785, G11): with the owner's switch on, a person with no account walks in as a guest. -->
            <div v-if="!voice.myUserId" class="civ-actions">
                <Link v-if="guestCall?.walkIn" :href="guestCall.walkIn" class="btn btn--primary">{{ t('c_guestcall.walk_in') }}</Link>
                <Link href="/login" class="btn btn--secondary">{{ text('sign_in', 'Sign in') }}</Link>
            </div>
            <p v-if="private && !callAvailable" class="civ-note" role="status">{{ text('institution.no_live_call', 'No call is live in this room right now.') }}</p>
            <p v-if="canJoin === false" class="civ-note" role="status">{{ text('institution.read_only_public_body', 'This is a public body. Its meeting is readable by every resident; only its seated members can join the call and speak.') }}</p>
            <p v-if="!private && !voice.roomId" class="civ-actions" role="status">
                <span class="civ-note">{{ text('room_unavailable_retry', 'The call room is not available yet. Its seats and official workspace remain available.') }}</span>
                <a :href="roomHref" class="btn btn--ghost btn--sm">{{ text('retry_room', 'Retry room') }}</a>
            </p>
            <div class="inst-live">
                <LiveRoom v-if="mayJoin" :key="voice.roomId" :jurisdiction-id="voice.jurisdictionId || ''"
                    :room="voice.roomId" :pseudonym="voice.myMxid" :subject-user-id="voice.myUserId"
                    :call-mode="voice.tokenUrl ? 'url' : 'commons'" :token-url="voice.tokenUrl || null" :title="title" :variant="variant" :roster="seating" :roster-url="rosterUrl"
                    :floor-holder="floorHolder" :active-witness="activeWitness" :display-names="displayNames" />
                <CivicFloor v-else :variant="variant" :roster="seating" :floor-holder="floorHolder" :active-witness="activeWitness" />
            </div>
            <!-- W-0935: live captions, directly under the stage. Any person who may read the room turns them on. -->
            <RoomCaptions v-if="guestCall" :kind="guestCall.kind" :id="guestCall.id" />
            <p v-if="rosterTruncated" class="civ-note">{{ t('c_rooms.roster_preview', { count: rosterLimit }, 'This view shows up to {count} assigned seat. Open the official workspace for the full membership. Other callers appear as they join. | This view shows up to {count} assigned seats. Open the official workspace for the full membership. Other callers appear as they join.') }}</p>
            <GuestHostPanel v-if="voice.myUserId && mayJoin && guestCall" :kind="guestCall.kind" :id="guestCall.id" />
            <!-- W-0967: the transcript of the room. Everyone sees whether it is kept. -->
            <TranscriptPanel v-if="guestCall" :kind="guestCall.kind" :id="guestCall.id" :call-room="voice.roomId || null" :signed-in="!!voice.myUserId" />
            <p v-if="voice.myUserId" class="civ-actions frame-card-foot">
                <Link href="/people" class="btn btn--ghost btn--sm">{{ text('edit_public_profile', 'Edit public profile') }}</Link>
                <span class="civ-note">{{ text('public_name_hint', 'Choose the public name other people see in rooms.') }}</span>
            </p>
        </FrameCard>

        <FrameCard :title="text('floor_heading', 'Speaking floor')">
            <p class="civ-actions" role="status">
                <CivicChip v-if="floorName" tone="info" icon="users">{{ text('recognized_speaker', { name: floorName }) }}</CivicChip>
                <CivicChip v-else tone="ok" icon="check">{{ text('floor_open', 'The floor is open.') }}</CivicChip>
                <CivicChip v-if="witnessName" tone="info" icon="user">{{ text('active_witness', { name: witnessName }) }}</CivicChip>
            </p>
            <p v-if="variant === 'court'" class="civ-note">{{ text('witness_position_note', 'The presiding judge can invite a waiting participant to the witness stand. Formal testimony is recorded through the case workspace.') }}</p>
            <!-- Lane GF6-A: a witness asks to speak and takes the stand with a guide, or practises on a sample case. -->
            <FlowLaunchCards v-if="courtCaseId" surface="rooms.court.witness" :subject="'case:' + courtCaseId" />
            <!-- W-0892: the chair or a member of the board follows this meeting with a guide. -->
            <template v-if="boardId && canJoin">
                <FlowLaunchCards surface="rooms.board.chair" :subject="'board:' + boardId" />
                <FlowLaunchCards surface="rooms.board.member" :subject="'board:' + boardId" />
            </template>
            <div v-if="floorControls.canRequest || floorControls.canPreside" class="civ-actions inst-floor-actions">
                <Btn variant="secondary" v-if="floorControls.canRequest" :disabled="floorForm.processing" @click="floorAction(floorControls.myHandRaised ? 'lower' : 'raise')">{{ floorControls.myHandRaised ? text('lower_hand', 'Lower my hand') : text('raise_hand', 'Raise my hand') }}</Btn>
                <template v-if="floorControls.canPreside">
                    <Btn variant="primary" :disabled="floorForm.processing || !floorControls.queue?.length" @click="floorAction('recognize')">{{ text('recognize_next', 'Recognize next speaker') }}</Btn>
                    <Btn variant="secondary" :disabled="floorForm.processing || !floorHolder" @click="floorAction('yield')">{{ text('yield_floor', 'Yield the floor') }}</Btn>
                </template>
            </div>
            <p v-else class="civ-note">{{ t('c_civic_frame.rb_inst_floor_who') }}</p>
            <p v-for="(error, key) in floorForm.errors" :key="key" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_saved') }}</CivicChip><span>{{ error }}</span></p>
            <ol v-if="floorControls.queue?.length" class="frame-list" :aria-label="text('queue_aria', 'Waiting to speak')">
                <li v-for="(person, i) in floorControls.queue" :key="person.handle" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ person.display_name || senderName(person.handle) }}</span></span>
                    <span v-if="floorControls.canPreside" class="frame-row-end">
                        <Btn variant="secondary" size="sm" :disabled="floorForm.processing" :aria-label="text('recognize_aria', { name: person.display_name || senderName(person.handle) })" @click="floorAction('recognize', person.handle)">{{ text('recognize_person', 'Recognize') }}</Btn>
                        <Btn variant="secondary" size="sm" v-if="variant === 'court'" :disabled="floorForm.processing" :aria-label="text('invite_witness_aria', { name: person.display_name || senderName(person.handle) })" @click="floorAction('witness', person.handle)">{{ text('call_witness', 'Invite to witness stand') }}</Btn>
                    </span>
                </li>
            </ol>
            <EmptyState v-else icon="users" :title="text('no_queue', 'No one is waiting to speak.')" />
        </FrameCard>

        <FrameCard :title="text('room_discussion', 'Room discussion')">
            <p class="civ-note">{{ text('timeline_recent', 'The latest text messages from this room. Formal actions and filings belong in the official workspace.') }}</p>
            <TranslateNote v-if="voice.myUserId && voice.roomId" kind="room" :source="voice.roomId" />
            <p v-if="!timelineAvailable" class="civ-actions" role="status"><CivicChip tone="warn">{{ text('timeline_unavailable', 'The room conversation is not available right now.') }}</CivicChip></p>
            <EmptyState v-else-if="!messages.length" icon="message-square" :title="text('timeline_empty', 'No text messages in this room yet.')" />
            <ol v-else class="frame-list inst-messages">
                <li v-for="message in messages" :key="message.id">
                    <p class="frame-row-t">{{ senderName(message.sender) }}</p>
                    <p class="inst-body">{{ message.body }}</p>
                    <TranslateControl v-if="voice.myUserId && voice.roomId && message.body && message.sender !== voice.myMxid" kind="room" :source="voice.roomId" :message="message.id" :text="message.body" />
                </li>
            </ol>
            <form v-if="mayJoin" class="civ-form frame-card-foot" @submit.prevent="send">
                <Field id="room-message" :label="text('discussion_message', 'Message to this room')" :error="compose.errors.body" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="compose.body" class="field-input" rows="3" maxlength="4000" required :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <div class="civ-actions">
                    <Btn variant="primary" type="submit" :disabled="compose.processing || !compose.body.trim()">{{ text('send_message', 'Send message') }}</Btn>
                </div>
            </form>
            <p v-else class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_inst_write_who') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.inst-state { margin-block-end: var(--space-2); }
.inst-live { margin-block: var(--space-3); min-inline-size: 0; }
.inst-floor-actions { margin-block: var(--space-3); }
.inst-messages > li { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.inst-messages > li:first-child { border-block-start: 0; }
.inst-messages p { margin: 0; }
.inst-body { white-space: pre-wrap; overflow-wrap: anywhere; margin-block: var(--space-1) 0; }
.civ-form textarea { min-block-size: 6rem; }
</style>

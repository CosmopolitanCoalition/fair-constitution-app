<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import CivicFloor from '@/Components/Civic/Room/CivicFloor.vue';
import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
// Setup flow 19 (W-0784): 'Invite a guest' for a person in the room.
import GuestHostPanel from '@/Components/Civic/Room/GuestHostPanel.vue';
import { isGuestIdentity, personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import { useLiveRoom } from '@/composables/useLiveRoom';
import Btn from '@/Components/Ui/Btn.vue';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';
import Field from '@/Components/Ui/Field.vue';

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
    <PageScaffold :title="title || text('courtroom', 'Courtroom')">
        <!-- This mark switches on the shared control sizes for this page (resources/css/cga/node-pages.css). -->
        <span class="ndp-page" hidden></span>
        <template #intro>{{ private ? text('private_board_intro', 'Meet with the current seated members of this board.') : text('institution_intro', 'Watch the room, join the conversation, and follow its official record.') }}</template>
        <nav class="room-links" :aria-label="text('room_navigation', 'Room navigation')">
            <Link :href="jurisdiction ? '/rooms?jurisdiction=' + jurisdiction.id : '/rooms'" class="btn">{{ text('all_rooms', 'Browse rooms') }}</Link>
            <Link :href="recordHref" class="btn">{{ text('official_workspace', 'Open official workspace') }}</Link>
            <Link v-if="jurisdiction" :href="'/jurisdictions/' + jurisdiction.slug" class="btn">{{ jurisdiction.name }}</Link>
        </nav>
        <p v-if="!voice.myUserId" class="room-note">{{ text('sign_in_to_join', 'You can explore this public room. Sign in to join its voice and video conversation.') }} <Link v-if="!guestCall?.walkIn" href="/login">{{ text('sign_in', 'Sign in') }}</Link></p>
        <!-- Setup flow 20 (W-0785, G11): with the owner's switch on, a person with no account walks in as a guest. -->
        <div v-if="!voice.myUserId && guestCall?.walkIn" class="room-links">
            <Link :href="guestCall.walkIn" class="btn btn--primary">{{ t('c_guestcall.walk_in') }}</Link>
            <Link href="/login" class="btn">{{ text('sign_in', 'Sign in') }}</Link>
        </div>
        <GuestHostPanel v-if="voice.myUserId && mayJoin && guestCall" :kind="guestCall.kind" :id="guestCall.id" />
        <p v-if="voice.myUserId" class="room-note"><Link href="/people">{{ text('edit_public_profile', 'Edit public profile') }}</Link> · {{ text('public_name_hint', 'Choose the public name other people see in rooms.') }}</p>
        <p v-if="private && !callAvailable" class="room-note" role="status">{{ text('institution.no_live_call', 'No call is live in this room right now.') }}</p>
        <p v-if="canJoin === false" class="room-note" role="status">{{ text('institution.read_only_public_body', 'This is a public body. Its meeting is readable by every resident; joining the call and the floor belong to its seated members.') }}</p>
        <p v-if="!private && !voice.roomId" class="room-note" role="status">{{ text('room_unavailable_retry', 'The call room is not available yet. Its seats and official workspace remain available.') }} <a :href="roomHref">{{ text('retry_room', 'Retry room') }}</a></p>
        <LiveRoom v-if="mayJoin" :key="voice.roomId" :jurisdiction-id="voice.jurisdictionId || ''"
            :room="voice.roomId" :pseudonym="voice.myMxid" :subject-user-id="voice.myUserId"
            :call-mode="voice.tokenUrl ? 'url' : 'commons'" :token-url="voice.tokenUrl || null" :title="title" :variant="variant" :roster="seating" :roster-url="rosterUrl"
            :floor-holder="floorHolder" :active-witness="activeWitness" :display-names="displayNames" />
        <CivicFloor v-else :variant="variant" :roster="seating" :floor-holder="floorHolder" :active-witness="activeWitness" />
        <p v-if="rosterTruncated" class="room-note">{{ t('c_rooms.roster_preview', { count: rosterLimit }, 'This view shows up to {count} assigned seats. Open the official workspace for the full membership. Other callers appear as they join.') }}</p>
        <section class="room-floor-controls" aria-labelledby="room-floor-heading">
            <h2 id="room-floor-heading">{{ text('floor_heading', 'Speaking floor') }}</h2>
            <p role="status">{{ floorName ? text('recognized_speaker', { name: floorName }) : text('floor_open', 'The floor is open.') }}</p>
            <p v-if="witnessName" role="status">{{ text('active_witness', { name: witnessName }) }}</p>
            <p v-if="variant === 'court'" class="room-note">{{ text('witness_position_note', 'The presiding judge can invite a waiting participant to the witness stand. Formal testimony is recorded through the case workspace.') }}</p>
            <div class="room-links">
                <Btn variant="secondary" v-if="floorControls.canRequest" :disabled="floorForm.processing" @click="floorAction(floorControls.myHandRaised ? 'lower' : 'raise')">{{ floorControls.myHandRaised ? text('lower_hand', 'Lower my hand') : text('raise_hand', 'Raise my hand') }}</Btn>
                <template v-if="floorControls.canPreside">
                    <Btn variant="primary" :disabled="floorForm.processing || !floorControls.queue?.length" @click="floorAction('recognize')">{{ text('recognize_next', 'Recognize next speaker') }}</Btn>
                    <Btn variant="secondary" :disabled="floorForm.processing || !floorHolder" @click="floorAction('yield')">{{ text('yield_floor', 'Yield the floor') }}</Btn>
                </template>
            </div>
            <p v-for="(error, key) in floorForm.errors" :key="key" role="alert">{{ error }}</p>
            <ol v-if="floorControls.queue?.length" class="room-messages" :aria-label="text('queue_aria', 'Waiting to speak')">
                <li v-for="person in floorControls.queue" :key="person.handle">
                    <strong>{{ person.display_name || senderName(person.handle) }}</strong>
                    <div v-if="floorControls.canPreside" class="room-links">
                        <Btn variant="secondary" :disabled="floorForm.processing" :aria-label="text('recognize_aria', { name: person.display_name || senderName(person.handle) })" @click="floorAction('recognize', person.handle)">{{ text('recognize_person', 'Recognize') }}</Btn>
                        <Btn variant="secondary" v-if="variant === 'court'" :disabled="floorForm.processing" :aria-label="text('invite_witness_aria', { name: person.display_name || senderName(person.handle) })" @click="floorAction('witness', person.handle)">{{ text('call_witness', 'Invite to witness stand') }}</Btn>
                    </div>
                </li>
            </ol>
            <p v-else class="room-note">{{ text('no_queue', 'No one is waiting to speak.') }}</p>
        </section>
        <section class="room-timeline" aria-labelledby="room-timeline-heading">
            <h2 id="room-timeline-heading">{{ text('room_discussion', 'Room discussion') }}</h2>
            <p class="room-note">{{ text('timeline_recent', 'The latest text messages from this room. Formal actions and filings belong in the official workspace.') }}</p>
            <TranslateNote v-if="voice.myUserId && voice.roomId" kind="room" :source="voice.roomId" />
            <p v-if="!timelineAvailable" role="status">{{ text('timeline_unavailable', 'The room conversation is not available right now.') }}</p>
            <p v-else-if="!messages.length">{{ text('timeline_empty', 'No text messages in this room yet.') }}</p>
            <ol v-else class="room-messages">
                <li v-for="message in messages" :key="message.id"><strong>{{ senderName(message.sender) }}</strong><p>{{ message.body }}</p>
                    <TranslateControl v-if="voice.myUserId && voice.roomId && message.body && message.sender !== voice.myMxid" kind="room" :source="voice.roomId" :message="message.id" :text="message.body" /></li>
            </ol>
            <form v-if="mayJoin" class="room-compose" @submit.prevent="send">
                <Field id="room-message" :label="text('discussion_message', 'Message to this room')" :error="compose.errors.body" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="compose.body" class="field-input" rows="3" maxlength="4000" required :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="compose.processing || !compose.body.trim()">{{ text('send_message', 'Send message') }}</Btn>
            </form>
        </section>
    </PageScaffold>
</template>

<style scoped>
.room-links { display: flex; flex-wrap: wrap; gap: .65rem; }
.room-note { color: var(--gov-text-muted); max-width: 70ch; }
.room-timeline { border-block-start: 1px solid var(--gov-border); padding-block-start: 1rem; }
.room-messages { display: grid; gap: 1rem; list-style: none; padding: 0; }
.room-messages li { padding: .85rem; border: 1px solid var(--gov-border); border-radius: .5rem; overflow-wrap: anywhere; }
.room-messages p { white-space: pre-wrap; margin-block: .4rem 0; }
.room-compose { display: grid; gap: .5rem; margin-block-start: 1rem; }
.room-compose textarea { min-height: 6rem; }
.room-compose :deep(.btn) { justify-self: start; }
</style>

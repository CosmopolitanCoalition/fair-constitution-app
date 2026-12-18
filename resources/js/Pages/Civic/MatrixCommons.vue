<script setup>
/**
 * Civic/MatrixCommons — Phase K-3 (K3-L), the embedded client for the LIVE commons over the Matrix
 * mesh (Plane B), the counterpart to the K-1 Plane-A record views. Reads the appservice-backed
 * timeline; posting is open to signed-in players + pseudonymous; in the halls you may file your OWN message as
 * testimony (the Plane B → Plane A seal). Senders are pseudonymous @u-<handle> mxids by construction —
 * never a legal name. A down homeserver degrades to an empty timeline (a notice, never a broken page).
 * Everything here is the SELF-HOSTED in-app client — there is no external Matrix client in this system.
 * Shown in the one frame: the page head, the place card, the room state as a chip with a word, then
 * the call and the chat side by side (CallChatLayout, unchanged).
 */
import { computed, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLiveRoom } from '@/composables/useLiveRoom';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
import CallChatLayout from '@/Components/Civic/Room/CallChatLayout.vue';
import InviteButton from '@/Components/Invite/InviteButton.vue';
// Lane translate-button (W-0694): the translate control under a message, and the privacy line.
import TranslateControl from '@/Components/Messages/TranslateControl.vue';
import TranslateNote from '@/Components/Messages/TranslateNote.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { personLabel } from '@/Components/Civic/Room/roomPresentation.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    spaceType: { type: String, required: true },
    isHalls: { type: Boolean, default: false },
    jurisdictionId: { type: String, default: '' },
    selectedPlace: { type: Object, default: null },
    roomState: { type: String, default: 'not_ready' },
    roomId: { type: String, default: null },
    reachable: { type: Boolean, default: true },
    messages: { type: Array, default: () => [] },
    jurisdictions: { type: Array, default: () => [] },
    isAssociated: { type: Boolean, default: false },
    myMxid: { type: String, default: null },
    displayNames: { type: Object, default: () => ({}) },
});

const page = usePage();
const { t } = useI18n();
const text = (key, values = {}) => t('c_live_commons.' + key, values);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? page.props.errors?.room ?? null);
// The player's OWN id — the device signs the voice request over it (deviceIdentity).
const myUserId = computed(() => page.props.auth?.user?.id ?? null);

const basePath = computed(() => (props.isHalls ? '/civic/commons/halls' : '/civic/commons/square'));
const roomHref = computed(() => basePath.value + (props.jurisdictionId ? '?jurisdiction=' + encodeURIComponent(props.jurisdictionId) : ''));
const roomsHref = computed(() => '/rooms' + (props.jurisdictionId ? '?jurisdiction=' + encodeURIComponent(props.jurisdictionId) : ''));

function switchJurisdiction(id) {
    if (!id) return;
    router.get(basePath.value, { jurisdiction: id }, { preserveState: false, preserveScroll: true });
}

const compose = useForm({ jurisdiction_id: props.jurisdictionId, room_id: props.roomId, body: '' });
watch(() => [props.jurisdictionId, props.roomId], ([jurisdictionId, roomId]) => {
    compose.jurisdiction_id = jurisdictionId;
    compose.room_id = roomId;
});
function submit() {
    if (!props.roomId || !myUserId.value) return;
    compose.post('/civic/commons/post', { preserveScroll: true, onSuccess: () => compose.reset('body') });
}

function fileTestimony(message) {
    router.post('/civic/commons/testimony', {
        room_id: props.roomId,
        event_id: message.event_id,
    }, { preserveScroll: true });
}

// The pseudonymous localpart for display (@u-handle:domain -> u-handle). Never a legal name.
function senderLabel(sender) {
    return personLabel({ identity: sender, display_name: props.displayNames[sender] });
}
function mine(message) {
    return props.myMxid !== null && message.sender === props.myMxid;
}

// Live timeline. The page renders a server snapshot of the room; to make it a
// LIVE commons we keep the `messages`/`reachable` props fresh via useLiveRoom —
// a 5s Inertia partial reload that patches them in without touching the compose
// form or the AV call, pauses on a hidden tab, and skips a tick while a post is
// in flight. Consolidated onto the shared store (W4 ⑦) — this IS the pattern
// useLiveRoom was extracted from, so behaviour is unchanged.
useLiveRoom({
    keys: ['messages', 'reachable', 'displayNames', 'roomId', 'roomState'],
    // The mount guard: no room ⇒ nothing to poll ('adjourned' never arms).
    isLive: () => (props.roomId ? 'open' : 'adjourned'),
    busy: () => compose.processing,
    cadenceMs: 5000,
});
</script>

<template>
    <CivicPage :surface="surface" :area="t('c_civic_frame.area_square')">
        <template #intro>
            {{ text('intro') }}
            <template v-if="isHalls">{{ text('halls_intro') }}</template>
        </template>
        <template #actions>
            <Link :href="roomsHref" class="btn btn--ghost">{{ text('back_rooms') }}</Link>
            <Link v-if="selectedPlace" :href="`/jurisdictions/${selectedPlace.slug}`" class="btn btn--ghost">{{ text('place_overview') }}</Link>
        </template>

        <p v-if="flashStatus" class="civ-actions" role="status"><CivicChip tone="ok">{{ flashStatus }}</CivicChip></p>
        <p v-if="constitutionError" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_filed') }}</CivicChip><span>{{ constitutionError }}</span></p>

        <FrameCard :title="text('place_navigation')">
            <template v-if="selectedPlace">
                <p class="civ-actions">
                    <CivicChip tone="info" icon="map-pin">{{ selectedPlace.name }}</CivicChip>
                    <CivicChip v-if="roomId && reachable" tone="ok" icon="check">{{ t('c_civic_frame.rb_mc_open') }}</CivicChip>
                    <CivicChip v-else-if="roomState === 'waiting_for_government'" tone="muted" icon="clock">{{ t('c_civic_frame.rb_mc_waiting') }}</CivicChip>
                    <CivicChip v-else-if="!reachable" tone="warn" icon="alert-triangle">{{ t('c_civic_frame.rb_mc_unavailable') }}</CivicChip>
                    <CivicChip v-else tone="warn" icon="clock">{{ t('c_civic_frame.rb_mc_not_ready') }}</CivicChip>
                </p>
                <p class="civ-note"><Link href="/jurisdictions" class="prose-link">{{ text('browse_world') }}</Link></p>
            </template>
            <div v-else class="frame-empty">
                <span class="frame-empty-art" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
                <div>
                    <h3>{{ text('choose_place') }}</h3>
                    <p><Link href="/jurisdictions" class="prose-link">{{ text('browse_world') }}</Link></p>
                </div>
            </div>
            <div v-if="jurisdictions.length" class="civ-form frame-card-foot">
                <label class="field">
                    <span class="field-label">{{ text('residence_shortcut') }}</span>
                    <select id="commons-residence" class="select" value="" @change="switchJurisdiction($event.target.value)">
                        <option value="">{{ text('choose_residence') }}</option>
                        <option v-for="j in jurisdictions" :key="j.id" :value="j.id">{{ j.name }}</option>
                    </select>
                </label>
            </div>

            <template v-if="selectedPlace">
                <div v-if="roomState === 'waiting_for_government'" class="civ-actions frame-card-foot" role="status">
                    <span class="civ-note">{{ text('waiting_for_government') }}</span>
                    <Link :href="`/civic/commons/square?jurisdiction=${encodeURIComponent(jurisdictionId)}`" class="btn btn--secondary btn--sm">{{ text('open_square') }}</Link>
                </div>
                <div v-else-if="!reachable" class="civ-actions frame-card-foot" role="status">
                    <span class="civ-note">{{ text('unavailable') }}</span>
                    <Link :href="roomHref" preserve-state preserve-scroll class="btn btn--secondary btn--sm">{{ text('retry') }}</Link>
                </div>
                <div v-else-if="!roomId" class="civ-actions frame-card-foot" role="status">
                    <span class="civ-note">{{ text('not_ready') }}</span>
                    <Link :href="roomHref" preserve-state preserve-scroll class="btn btn--secondary btn--sm">{{ text('retry') }}</Link>
                </div>
                <div v-if="!myUserId" class="civ-actions frame-card-foot">
                    <span class="civ-note">{{ text('guest') }}</span>
                    <Link href="/login" class="btn btn--primary btn--sm">{{ text('sign_in') }}</Link>
                </div>
            </template>
        </FrameCard>

        <FrameCard v-if="roomId && myUserId" :title="text('invite_title')">
            <p class="civ-note">{{ text('invite_share', { space: isHalls ? text('space_hall') : text('space_square') }) }}</p>
            <div class="civ-actions frame-card-foot">
                <InviteButton
                    :spec="{ kind: 'call', jurisdiction_id: jurisdictionId, space: isHalls ? 'halls' : 'square' }"
                    :label="text('invite_friend')"
                />
            </div>
        </FrameCard>

        <CallChatLayout :room="roomId">
        <template #call>
        <LiveRoom
            v-if="roomId && myMxid && myUserId"
            :jurisdiction-id="jurisdictionId"
            :room="roomId"
            :pseudonym="myMxid"
            :subject-user-id="myUserId"
            :display-names="displayNames"
            :title="selectedPlace?.name || ''"
            :chat-key="isHalls ? null : 'commons:' + jurisdictionId"
        />
        </template>
        <template #chat>

        <FrameCard v-if="roomId" :title="text('timeline')">
            <TranslateNote v-if="myUserId" :key="`trb-${roomId}`" kind="room" :source="roomId" />
            <EmptyState v-if="messages.length === 0" icon="message-square" :title="reachable ? text('no_messages') : text('no_messages_offline')" />
            <ul v-else class="frame-list mc-messages">
                <li v-for="m in messages" :key="m.event_id">
                    <p class="civ-actions mc-who">
                        <span class="frame-row-t">{{ senderLabel(m.sender) }}</span>
                        <CivicChip v-if="m.seat" tone="info" icon="landmark">{{ m.seat }}</CivicChip>
                        <CivicChip v-if="mine(m)" tone="muted" icon="user">{{ text('you') }}</CivicChip>
                    </p>
                    <p class="mc-body">{{ m.body }}</p>
                    <TranslateControl v-if="myUserId && m.body && !mine(m)" kind="room" :source="roomId" :message="m.event_id" :text="m.body" />
                    <div v-if="isHalls && mine(m)" class="civ-actions">
                        <button type="button" class="btn btn--ghost btn--sm" @click="fileTestimony(m)">{{ text('file_testimony') }}</button>
                    </div>
                </li>
            </ul>
        </FrameCard>

        <FrameCard v-if="roomId && myUserId" :title="text('post_to_commons')">
            <form class="civ-form" @submit.prevent="submit">
                <Field :label="text('message_label')" :error="compose.errors.body">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea
                            :id="id"
                            v-model="compose.body"
                            rows="3"
                            class="field-input"
                            maxlength="20000"
                            :placeholder="text('compose_placeholder')"
                            :aria-invalid="invalid ? 'true' : undefined"
                            :aria-describedby="describedBy"
                        ></textarea>
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="compose.processing || !compose.body.trim()">{{ text('post') }}</button>
                </div>
            </form>
        </FrameCard>
        </template>
        </CallChatLayout>
    </CivicPage>
</template>

<style scoped>
.mc-messages > li { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.mc-messages > li:first-child { border-block-start: 0; }
.mc-who { margin: 0; }
.mc-body { white-space: pre-wrap; overflow-wrap: anywhere; margin: var(--space-1) 0 0; }
.civ-form textarea { inline-size: 100%; }
</style>

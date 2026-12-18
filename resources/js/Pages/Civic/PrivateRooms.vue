<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/PrivateRooms — the MESSAGES inbox (mockups/v3/groups/groups-home.html contract): direct &
 * group messages as a thin UI over the EXISTING private-room primitive (SocialSpace group/is_private
 * + SocialMembership), in the v3 conversation chrome (.conv-row / .msg-inbox).
 *
 * A row's preview is the room's REAL last message (server-read, degraded to "No messages yet" when a
 * room has no live channel or the homeserver is down — never faked). Unread counts, a live-now dot,
 * and a persisted DM-vs-group KIND have no source table, so the inbox does NOT show them
 * (honest-empty); the real member count carries the DM/group sense instead. Starting a conversation
 * happens on /civic/rooms/new; the "Bring people in" panel then mints the room's invite link
 * (kind=space) — the only way in, since identities are pseudonymous and there is no user directory.
 * Rooms are OFF the public record: only the people in the room can read them (the "Art. I private half").
 * Shown in the one frame: the page head, the share step, the conversations as rows, the note.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import InviteButton from '@/Components/Invite/InviteButton.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

defineProps({
    // [{ id, title, is_owner, memberCount, openedAt, preview, lastAt }]
    rooms: { type: Array, default: () => [] },
    created: { type: Object, default: null }, // the just-created room — opens "Bring people in"
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);

/* The path of a new conversation; right after creating one, the share step is the current one. */
const steps = [
    { key: 'name', label: t('c_civic_frame.rb_prc_step_name') },
    { key: 'start', label: t('c_civic_frame.rb_prc_step_start') },
    { key: 'share', label: t('c_civic_frame.rb_prc_step_share') },
];

// Avatar initials from the conversation title (the room has no separate avatar source).
function initials(title) {
    const t = (title || '?').trim();
    const parts = t.split(/\s+/).filter(Boolean);
    if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
    return t.slice(0, 2).toUpperCase();
}

// A compact, locale-aware "when" from the last message (falls back to when the room opened).
function whenLabel(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const min = Math.floor((Date.now() - d.getTime()) / 60000);
    if (min < 1) return t('places.messages.when_now', 'now');
    if (min < 60) return `${min}m`;
    const hr = Math.floor(min / 60);
    if (hr < 24) return `${hr}h`;
    const day = Math.floor(hr / 24);
    if (day < 7) return localeFmt.date(d, { weekday: 'short' });
    return localeFmt.date(d, { month: 'short', day: 'numeric' });
}
</script>

<template>
    <CivicPage :title="t('places.messages.title', 'Messages')" :area="t('c_community.messages', 'Messages')">
        <template #intro>{{ t('places.messages.intro', 'Your direct and group messages — private, like a ballot; only the people in the room can read them.') }}</template>
        <template #actions>
            <Link href="/civic/rooms/new" class="btn btn--primary">
                <Icon name="plus" size="sm" /> {{ t('places.messages.new_message', 'New message') }}
            </Link>
            <Link href="/rooms" class="btn btn--ghost">{{ t('c_civic_frame.area_rooms') }}</Link>
        </template>

        <p v-if="flashStatus" class="civ-actions" role="status"><CivicChip tone="ok">{{ flashStatus }}</CivicChip></p>

        <!-- Right after creating a conversation: bring people in with a link (the only way in). -->
        <FrameCard v-if="created" :title="t('places.messages.bring_people', 'Bring people in')">
            <div class="civ-scroll pr-steps"><CivicSteps :steps="steps" current="share" :label="t('places.messages.bring_people', 'Bring people in')" /></div>
            <p class="civ-note">“{{ created.title }}” {{ t('places.messages.created_ready', 'is ready. Share this link — whoever opens it lands in this room with a seat saved.') }}</p>
            <div class="civ-actions frame-card-foot">
                <InviteButton :spec="{ kind: 'space', space_id: created.id }" :label="t('places.messages.create_link', 'Create the invite link')" />
                <Link :href="created.href || `/civic/rooms/${created.id}`" class="btn btn--secondary">{{ t('places.messages.open_conversation', 'Open the conversation') }}</Link>
            </div>
        </FrameCard>

        <FrameCard :title="t('places.messages.conversations', 'Conversations')">
            <p class="civ-note">{{ t('places.messages.tagline', 'Talk, files, voice, and video — a conversation, not a place you have to keep.') }}</p>
            <ul v-if="rooms.length" class="frame-list">
                <li v-for="r in rooms" :key="r.id">
                    <Link class="frame-row" :href="r.href || `/civic/rooms/${r.id}`">
                        <span class="civ-row-mark" aria-hidden="true">{{ initials(r.title) }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.title }}</span>
                            <span class="frame-row-s">
                                {{ r.memberCount === 1 ? t('places.messages.just_you', 'Just you') : t('places.messages.people', { count: r.memberCount }) }}
                                · {{ r.is_owner ? t('places.messages.you_own', 'you own this') : t('places.messages.member', 'member') }}
                            </span>
                            <span class="frame-row-s pr-preview">{{ r.preview || t('places.messages.no_messages', 'No messages yet') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="civ-note">{{ whenLabel(r.lastAt || r.openedAt) }}</span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </span>
                    </Link>
                </li>
            </ul>
            <EmptyState v-else icon="message-square" :title="t('places.messages.no_messages', 'No messages yet')">
                <Link href="/civic/rooms/new" class="btn btn--secondary btn--sm">{{ t('places.messages.empty_start', 'start a conversation') }}</Link>
            </EmptyState>
        </FrameCard>

        <FrameCard :title="t('places.messages.note_title', 'A group message is just people talking.')">
            <p class="civ-actions">
                <CivicChip tone="info" icon="lock">{{ t('c_civic_frame.rb_pr_private') }}</CivicChip>
            </p>
            <p class="civ-note">
                {{ t('places.messages.note_body', 'It is temporary, it grants no governance power, and it is private to its members — nobody else can read it. If a group wants to last, it can become an') }}
                <Link href="/organizations" class="prose-link">{{ t('places.messages.organization', 'organization') }}</Link>{{ t('places.messages.note_tail', ' — but it never has to.') }}
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.pr-steps { margin-block-end: var(--space-3); }
.pr-preview { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
</style>

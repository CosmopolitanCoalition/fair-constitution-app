<script setup>
/**
 * W-0579: the private rooms of the person, inside the one Messages page. Before, they had a page
 * of their own at /civic/rooms; that address now redirects to /messages.
 *
 * The rows come from GET /civic/rooms/list after the page is shown, so a slow or stopped chat
 * server never holds the Messages page. A row's preview is the room's real last message, or
 * nothing. Right after a room is made, the share step ("Bring people in") is shown for it: the
 * invite link is the only way in.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import InviteButton from '@/Components/Invite/InviteButton.vue';
import { initialsOf } from '@/lib/spaces.js';
import { roomWhen } from '@/lib/roomsList.js';

const props = defineProps({ created: { type: String, default: null } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const rooms = ref([]);
const made = ref(null);
const state = ref('loading'); // loading | ready | failed

async function load() {
    try {
        const r = await fetch('/civic/rooms/list' + (props.created ? '?created=' + encodeURIComponent(props.created) : ''), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(String(r.status));
        const data = await r.json();
        rooms.value = Array.isArray(data.rooms) ? data.rooms : [];
        made.value = data.created || null;
        state.value = 'ready';
    } catch {
        state.value = 'failed';
    }
}
const when = iso => {
    const w = roomWhen(iso, Date.now());
    if (w === null) return '';
    if (w.unit === 'now') return t('places.messages.when_now', 'now');
    if (w.unit === 'm' || w.unit === 'h') return `${w.n}${w.unit}`;
    return localeFmt.date(w.date, w.unit === 'weekday' ? { weekday: 'short' } : { month: 'short', day: 'numeric' });
};
onMounted(load);
</script>

<template>
    <section class="frame-card" aria-labelledby="dmx-rooms">
        <div class="frame-card-head">
            <span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span>
            <h2 id="dmx-rooms">{{ t('c_personal.pmg_rooms_title') }}</h2>
        </div>
        <p class="muted"><Icon name="lock" size="sm" /> {{ t('c_civic_frame.rb_pr_private') }}</p>

        <!-- Right after a room is made: bring people in with a link. -->
        <div v-if="made" class="frame-chip frame-chip--ok dmx-rooms-made" role="status">
            <p>“{{ made.title }}” {{ t('places.messages.created_ready', 'is ready. Share this link. Whoever opens it lands in this room with a seat saved.') }}</p>
            <div class="me-seg">
                <InviteButton :spec="{ kind: 'space', space_id: made.id }" :label="t('places.messages.create_link', 'Create the invite link')" />
                <Link :href="made.href || `/civic/rooms/${made.id}`" class="btn btn--secondary btn--sm">{{ t('places.messages.open_conversation', 'Open the conversation') }}</Link>
            </div>
        </div>

        <p v-if="state === 'loading'" class="muted" role="status">{{ t('c_personal.pmg_rooms_loading') }}</p>
        <p v-else-if="state === 'failed'" class="frame-chip frame-chip--warn" role="alert"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.pmg_rooms_failed') }}</p>
        <ul v-else-if="rooms.length" class="frame-list">
            <li v-for="r in rooms" :key="r.id">
                <Link class="frame-row dmx-row" :href="r.href || `/civic/rooms/${r.id}`">
                    <span class="avatar" aria-hidden="true">{{ initialsOf(r.title || '?') }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.title }}</span>
                        <span class="frame-row-s">
                            {{ r.memberCount === 1 ? t('places.messages.just_you', 'Just you') : t('places.messages.people_n', { count: r.memberCount }, r.memberCount ?? 0) }}
                            · {{ r.is_owner ? t('places.messages.you_own', 'you own this') : t('places.messages.member', 'member') }}
                        </span>
                        <span class="frame-row-s dmx-preview">{{ r.preview || t('places.messages.no_messages', 'No messages yet') }}</span>
                    </span>
                    <span class="frame-row-end"><span class="muted">{{ when(r.lastAt || r.openedAt) }}</span><Icon name="chevron-right" size="sm" /></span>
                </Link>
            </li>
        </ul>
        <EmptyState v-else icon="lock" :title="t('c_personal.pmg_rooms_empty')" />

        <div class="frame-card-foot me-seg car-hide">
            <Link href="/civic/rooms/new" class="btn btn--secondary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.pmg_rooms_new') }}</Link>
            <Link href="/civic/rooms/mine" class="btn btn--ghost btn--sm">{{ t('c_personal.pmg_rooms_mine') }}</Link>
            <Link href="/rooms" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.area_rooms') }}</Link>
        </div>
    </section>
</template>

<style scoped>
.dmx-rooms-made { display: block; margin-block-end: var(--space-3); }
</style>

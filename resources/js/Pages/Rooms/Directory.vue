<script setup>
/**
 * Rooms/Directory — the live rooms of one place, in the one frame. One kind of room at a time
 * (chambers, committees, court hearings, my board rooms); the commons rooms and each
 * institution's standing rooms sit above. Listing never provisions a room.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const props = defineProps({ surface: Object, selectedPlace: Object, section: String, rooms: Array, commons: Array, pagination: Object, standingRooms: { type: Array, default: () => [] } });
// Lane minutes-rooms (W-0696): the name of a room category.
const categoryLabel = c => t('c_personal.mnr_cat_' + c);
const tabs = [
    ['chambers', t('c_civic.directory.tab_chambers', 'Chambers')],
    ['committees', t('c_civic.directory.tab_committees', 'Committees')],
    ['courts', t('c_civic.directory.tab_courts', 'Court hearings')],
    ['boards', t('c_civic.directory.tab_boards', 'My board rooms')],
];
const scope = () => props.selectedPlace ? '&jurisdiction=' + encodeURIComponent(props.selectedPlace.slug) : '';
const ICON = { chambers: 'landmark', committees: 'users', courts: 'scale', boards: 'briefcase' };
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic.directory.title', 'Live rooms')" :area="t('c_civic_frame.area_rooms')">
        <template #intro>{{ t('c_civic.directory.lede', 'Find a place to talk, attend a hearing or join your institution. Rooms support text, voice and video.') }}</template>
        <template #actions>
            <Link v-if="selectedPlace" :href="'/jurisdictions/' + selectedPlace.slug" class="btn btn--ghost">{{ t('c_civic.directory.place_overview', 'Place overview') }}</Link>
            <Link href="/jurisdictions" class="btn btn--ghost">{{ t('c_civic.directory.choose_another', 'Choose another place') }}</Link>
            <Link href="/recordings" class="btn btn--ghost">{{ t('c_recording.list_title') }}</Link>
            <Link href="/messages" class="btn btn--ghost">{{ t('c_civic.directory.private_messages', 'Private messages & groups') }}</Link>
        </template>

        <FrameCard v-if="!selectedPlace" :title="t('c_civic.directory.nav_location', 'Room location')">
            <EmptyState icon="map-pin" :title="t('c_civic_frame.rb_rooms_no_place_title')" :body="t('c_civic_frame.rb_rooms_no_place_body')">
                <Link href="/jurisdictions" class="btn btn--secondary btn--sm">{{ t('c_civic.directory.choose_another', 'Choose another place') }}</Link>
            </EmptyState>
        </FrameCard>

        <FrameCard v-if="commons.length" :title="t('c_civic_frame.rb_rooms_commons')">
            <ul class="frame-list">
                <li v-for="room in commons" :key="room.href">
                    <Link :href="room.href" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="message-square" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ room.title }}</span>
                            <span class="frame-row-s">{{ room.detail }}</span>
                        </span>
                        <span class="frame-row-end">{{ t('c_civic.directory.open_room', 'Open room') }}<Icon name="chevron-right" size="sm" class="civ-row-chev" /></span>
                    </Link>
                </li>
            </ul>
        </FrameCard>

        <!-- Lane minutes-rooms (W-0696): each institution's standing rooms, in its own order. -->
        <FrameCard v-for="inst in standingRooms" :key="inst.type + inst.id" :title="inst.title" :more="inst.manage_href" :more-label="t('c_personal.mnr_rooms_open')">
            <ol v-if="inst.rooms.length" class="frame-list">
                <li v-for="room in inst.rooms" :key="room.id ?? room.href">
                    <Link v-if="room.href" :href="room.href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ room.name }}</span>
                            <span class="frame-row-s">{{ categoryLabel(room.category) }}</span>
                        </span>
                        <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                    </Link>
                    <div v-else class="frame-row civ-row-off">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ room.name }}</span>
                            <span class="frame-row-s">{{ categoryLabel(room.category) }}</span>
                        </span>
                    </div>
                </li>
            </ol>
            <p v-else class="civ-note">{{ t('c_personal.mnr_rooms_none') }}</p>
        </FrameCard>

        <FrameCard v-if="selectedPlace || section === 'boards'" :title="t('c_civic.directory.nav_kinds', 'Kinds of room')">
            <nav class="civ-actions dir-kinds" :aria-label="t('c_civic.directory.nav_kinds', 'Kinds of room')">
                <Link v-for="[key, label] in tabs" :key="key" :href="'/rooms?section=' + key + scope()" class="btn btn--sm" :class="section === key ? 'btn--primary' : 'btn--ghost'" :aria-current="section === key ? 'page' : undefined">
                    <Icon :name="ICON[key]" size="sm" />{{ label }}
                </Link>
            </nav>
            <p v-if="section === 'boards'" class="civ-note">{{ t('c_civic.directory.boards_note', 'Only boards where you currently hold a seat appear here. Their rooms remain private.') }}</p>
            <ul v-if="rooms.length" class="frame-list">
                <li v-for="room in rooms" :key="room.id">
                    <Link :href="room.href" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon :name="ICON[section] ?? 'home'" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ room.title }}</span>
                            <span class="frame-row-s">{{ room.detail }}</span>
                        </span>
                        <span class="frame-row-end">{{ room.action ?? t('c_civic.directory.open_room', 'Open room') }}<Icon name="chevron-right" size="sm" class="civ-row-chev" /></span>
                    </Link>
                </li>
            </ul>
            <EmptyState v-else icon="search" :title="t('c_civic.directory.no_rooms', 'No rooms in this section. Try another kind of room or another place.')" />
            <nav v-if="pagination?.previous || pagination?.next" class="civ-actions frame-card-foot" :aria-label="t('c_civic.directory.nav_pages', 'Room pages')">
                <Link v-if="pagination.previous" :href="pagination.previous" class="btn btn--ghost btn--sm">{{ t('c_civic.directory.previous_rooms', 'Previous rooms') }}</Link>
                <Link v-if="pagination.next" :href="pagination.next" class="btn btn--ghost btn--sm">{{ t('c_civic.directory.more_rooms', 'More rooms') }}</Link>
            </nav>
        </FrameCard>
        <p class="civ-note">{{ t('c_civic_frame.rb_rooms_open_to_all') }}</p>
    </CivicPage>
</template>

<style scoped>
.dir-kinds { margin-block-end: var(--space-3); }
</style>

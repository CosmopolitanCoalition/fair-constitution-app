<script setup>
/**
 * Civic/RoleExplorer — explore the civic roles in the one frame (lane R4).
 *
 * Choose a place and a role (resident, legislator, judge, witness ...). The page
 * says what the role does, opens its pages in the chosen place, links its lesson
 * and shows how its room is arranged. Every perspective is open to read; a role
 * gates actions only. Props, the role registry and the /explore query are unchanged.
 */
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CivicFloor from '@/Components/Civic/Room/CivicFloor.vue';
import { CIVIC_ROLES, EXPLORER_LINKS, EXPLORER_GLOBAL_LINKS, ROOM_GUIDES } from '@/registry/roleExplorer.js';

defineOptions({ layout: AppShellV2 });
const props = defineProps({ place: { type: Object, default: null }, destinations: { type: Object, default: () => ({}) } });
const page = usePage();
const { t } = useI18n();
const selected = computed(() => new URL(page.url, 'http://localhost').searchParams.get('role'));
const role = computed(() => CIVIC_ROLES.find(r => r.id === selected.value) ?? CIVIC_ROLES[0]);
const guide = computed(() => {
    const g = ROOM_GUIDES[role.value.room] ?? {};
    return { ...g, roster: (g.roster ?? []).map((seat) => ({ ...seat, display_name: t(seat.display_key, seat.display_name) })) };
});
const text = (key, fallback) => t('c_explore.' + key, fallback);
const roleTitle = r => text(r.id + '.title', r.title);
function selectRole(id) {
    router.get('/explore', { ...(props.place ? { jurisdiction: props.place.slug } : {}), role: id }, { preserveScroll: true, preserveState: true, replace: true });
}
const href = key => props.destinations[key] ?? EXPLORER_GLOBAL_LINKS[key] ?? null;
const home = computed(() => page.props.homeJurisdiction?.current);
const openLinks = computed(() => role.value.destinations.filter(key => href(key)));
const needsPlace = computed(() => !props.place && role.value.destinations.some(key => !EXPLORER_GLOBAL_LINKS[key]));
const forming = computed(() => !!props.place && role.value.destinations.some(key => !href(key)));
</script>

<template>
    <CivicPage :title="text('title', 'Explore civic roles')" :area="t('c_civic_frame.area_learning')">
        <template #intro>{{ text('intro', 'Choose a perspective, open its workspace, and follow government in action.') }}</template>
        <template #actions>
            <Link href="/journeys" class="btn btn--ghost">{{ t('c_civic_frame.ra_rx_journeys') }}</Link>
            <Link href="/tour" class="btn btn--ghost">{{ t('c_civic_frame.ra_rx_tour') }}</Link>
        </template>
        <template #about>
            <p>{{ text('perspective_note', 'You can explore every perspective. Your account and public identity stay with you as you move between workspaces.') }}</p>
        </template>

        <FrameCard :title="text('place_label', 'Your place to explore')">
            <div class="frame-row ra-row">
                <span class="civ-row-mark" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ place?.name ?? text('choose_place', 'Choose a place anywhere in the world') }}</span>
                </span>
                <span class="frame-row-end civ-actions">
                    <Link v-if="!place && home" :href="'/explore?jurisdiction=' + encodeURIComponent(home.slug) + '&role=' + encodeURIComponent(role.id)" class="btn btn--primary btn--sm">{{ home.name }}</Link>
                    <Link href="/jurisdictions" class="btn btn--secondary btn--sm">{{ text('browse_places', 'Browse places') }}</Link>
                </span>
            </div>
        </FrameCard>

        <FrameCard :title="text('choose_role', 'Choose a civic role')">
            <div class="ra-roles" role="group" :aria-label="text('choose_role', 'Choose a civic role')">
                <button
                    v-for="choice in CIVIC_ROLES"
                    :key="choice.id"
                    type="button"
                    class="btn ra-role"
                    :class="choice.id === role.id ? 'btn--primary' : 'btn--secondary'"
                    :aria-pressed="choice.id === role.id ? 'true' : 'false'"
                    @click="selectRole(choice.id)"
                >
                    <Icon :name="choice.icon" size="sm" />
                    <span>{{ roleTitle(choice) }}</span>
                    <Icon v-if="choice.id === role.id" name="check" size="sm" class="ra-role-on" />
                </button>
            </div>
        </FrameCard>

        <div class="civ-split">
            <FrameCard :title="roleTitle(role)">
                <p>{{ text(role.id + '.description', role.description) }}</p>
                <ul v-if="openLinks.length" class="frame-list ra-gap">
                    <li v-for="key in openLinks" :key="key">
                        <Link :href="href(key)" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ text('link.' + key, EXPLORER_LINKS[key]) }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else-if="needsPlace" icon="map-pin" :title="text('choose_place', 'Choose a place anywhere in the world')" :body="text('place_prompt', 'Choose a place to open its institutions and current activity.')">
                    <Link href="/jurisdictions" class="btn btn--secondary">{{ text('browse_places', 'Browse places') }}</Link>
                </EmptyState>
                <p v-if="openLinks.length && needsPlace" class="civ-note ra-gap">{{ text('place_prompt', 'Choose a place to open its institutions and current activity.') }}</p>
                <p v-else-if="forming" class="civ-note ra-gap">
                    {{ text('forming', 'Some institutions or elections have not formed in this place yet. Its overview shows what exists and the places around it.') }}
                </p>
                <div class="civ-actions frame-card-foot">
                    <Link :href="role.lesson" class="btn btn--secondary"><Icon name="book-open" size="sm" /> {{ text('learn_role', 'Learn this role') }}</Link>
                </div>
            </FrameCard>

            <FrameCard v-if="role.room" :title="text('room_heading', 'How the room is arranged')">
                <p class="civ-note">{{ text('room_guide_examples', 'These labeled seats are examples for learning the room. Enter a live room to see its actual participants and current speaker.') }}</p>
                <div class="civ-scroll ra-gap">
                    <CivicFloor :key="role.room" :variant="role.room" :roster="guide.roster" :floor-holder="guide.floorHolder" :active-witness="guide.activeWitness" />
                </div>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-row { flex-wrap: wrap; }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; }
.ra-roles { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 11rem), 1fr)); gap: var(--space-2); }
.ra-role { justify-content: flex-start; text-align: start; gap: var(--space-2); min-block-size: 3rem; }
.ra-role-on { margin-inline-start: auto; }
</style>

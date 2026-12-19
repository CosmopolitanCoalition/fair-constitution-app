<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Show — the legislature overview, in the one frame (lane R4b).
 *
 * Who this legislature is (seats, term, status, speaker), which district maps it has,
 * and the doors to its work. The district mapper itself is Legislature/Districts.vue;
 * every older mapper deep link is forwarded there by the controller.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import LegislatureWorkspaceNav from '@/Components/Legislature/LegislatureWorkspaceNav.vue';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, default: null },
    workspace: { type: Object, required: true },
    /** { id, slug, name, status, term_number, term_starts_on, term_ends_on,
     *    type_a_seats, type_b_seats, serving, seated, speaker_name, chamber_seated } */
    legislature: { type: Object, required: true },
    /** { total, active: { id, name, status, district_count } | null } */
    maps: { type: Object, default: () => ({ total: 0, active: null }) },
    /** The district-mapper URL (/legislatures/{slug}/districts). */
    districtsHref: { type: String, required: true },
});
const { t } = useI18n();
const text = key => t('c_legislature_workspace.' + key);

/* The legislature's state in words, with a tone and a mark. */
const STATUS = {
    active: { tone: 'ok', icon: 'check', key: 'sh_status_active' },
    forming: { tone: 'info', icon: 'clock', key: 'sh_status_forming' },
    dissolved: { tone: 'muted', icon: 'minus', key: 'sh_status_dissolved' },
};
const status = computed(() => {
    const s = STATUS[props.legislature.status];
    return s ? { ...s, label: t('c_civic_leg.' + s.key) } : { tone: 'muted', icon: 'minus', label: t('c_civic_frame.stage_unknown') };
});
/* A map's state in words. */
const MAP_STATE = { draft: 'sh_map_draft', active: 'sh_map_active', archived: 'sh_map_archived' };
const mapState = (s) => (MAP_STATE[s] ? t('c_civic_leg.' + MAP_STATE[s]) : t('c_civic_frame.stage_unknown'));

const totalSeats = computed(() => (props.legislature.type_a_seats ?? 0) + (props.legislature.type_b_seats ?? 0));

function fmtDate(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.date(new Date(iso));
    } catch {
        return iso;
    }
}
function fmtNum(n) {
    return typeof n === 'number' ? localeFmt.number(n) : (n ?? noneWord());
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_workspace.show.title', { name: legislature.name }, '{name}: legislature')">
        <template #intro>{{ t('c_civic_leg.sh_intro') }}</template>
        <template #actions>
            <Link v-if="legislature.chamber_seated && workspace.chamber" :href="workspace.chamber" class="btn btn--primary">{{ t('c_civic_leg.sh_open_chamber') }}</Link>
            <Link :href="workspace.bills" class="btn btn--secondary">{{ t('c_civic_leg.sh_bills') }}</Link>
        </template>

        <LegislatureWorkspaceNav :workspace="workspace" active="overview" />

        <div class="frame-grid">
            <!-- =========================================== the chamber ====== -->
            <FrameCard :title="t('c_legislature_workspace.show.seats_term', 'Seats & term')">
                <p class="sh-chips">
                    <CivicChip :tone="status.tone" :icon="status.icon">{{ status.label }}</CivicChip>
                    <span v-if="legislature.term_number" class="civ-note">
                        {{ t('c_legislature_workspace.show.term', { n: legislature.term_number }, 'Term {n}') }}
                        <template v-if="legislature.term_starts_on">· {{ t('c_civic_leg.sh_term_dates', { from: fmtDate(legislature.term_starts_on), to: fmtDate(legislature.term_ends_on) }) }}</template>
                    </span>
                </p>
                <dl class="civ-stats">
                    <div><dt>{{ t('c_legislature_workspace.show.seats', 'seats') }}</dt><dd>{{ fmtNum(totalSeats) }}</dd></div>
                    <div><dt>{{ t('c_civic_frame.ch_district_seats') }}</dt><dd>{{ fmtNum(legislature.type_a_seats) }}</dd></div>
                    <div v-if="legislature.type_b_seats > 0"><dt>{{ t('c_civic_frame.ch_panel_seats') }}</dt><dd>{{ fmtNum(legislature.type_b_seats) }}</dd></div>
                    <div><dt>{{ t('c_legislature_workspace.show.serving_now', 'serving now') }}</dt><dd>{{ fmtNum(legislature.serving) }}</dd></div>
                </dl>
                <p v-if="legislature.speaker_name" class="civ-note frame-card-foot">
                    {{ t('c_legislature_workspace.show.speaker', { name: legislature.speaker_name }, 'Speaker: {name}') }}
                </p>
                <p v-else-if="legislature.chamber_seated" class="civ-note frame-card-foot">{{ t('c_civic_leg.sh_no_speaker') }}</p>
            </FrameCard>

            <!-- ===================================== districts & maps ====== -->
            <FrameCard :title="text('maps')">
                <p class="civ-note">{{ text('map_intro') }}</p>
                <dl class="civ-stats frame-card-foot">
                    <div><dt>{{ maps.total === 1 ? t('c_legislature_workspace.show.district_map', 'district map') : t('c_legislature_workspace.show.district_maps', 'district maps') }}</dt><dd>{{ fmtNum(maps.total) }}</dd></div>
                    <div v-if="maps.active"><dt>{{ t('c_civic_leg.sh_districts_on', { name: maps.active.name }) }}</dt><dd>{{ fmtNum(maps.active.district_count) }}</dd></div>
                </dl>
                <p v-if="maps.active" class="frame-card-foot"><CivicChip tone="info" icon="map">{{ mapState(maps.active.status) }}</CivicChip></p>
                <EmptyState v-else icon="map" :title="t('c_legislature_workspace.show.no_active_map', 'no active map yet')" :body="t('c_civic_leg.sh_no_map_body')" />
                <div class="civ-actions frame-card-foot">
                    <Link :href="districtsHref" class="btn btn--secondary btn--sm">{{ text('open_maps') }}</Link>
                </div>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.sh-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0 0 var(--space-3); }
</style>

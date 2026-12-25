<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Index — every legislature on this box, in the one frame (lane R4b).
 *
 * Each legislature is one row: the place, its level, seats and districts, then its
 * chamber, election and activation state as chips with words, and the doors at the row
 * end (overview, chamber, current election, results). Reading is open to everyone.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const words = civicWords(t);

defineProps({
    surface: { type: Object, required: true },
    /** [{ id, jurisdiction, slug, adm_level, type_a_seats, type_b_seats,
     *     status, district_count, activation_state, activated_at, members_count,
     *     election: { id, status } | null, results_election_id }] */
    legislatures: { type: Array, required: true },
    total_legislatures: { type: Number, default: null },
});

/* The election state as a chip tone; the word comes from the shared civic words. */
const ELECTION_TONE = {
    scheduled: 'muted', approval_open: 'info', finalist_cutoff: 'info', ranked_open: 'warn', voting_closed: 'warn',
    tabulating: 'warn', certified: 'ok', audit_rerun: 'warn', final: 'ok',
};

/* The activation state of the place. No row on the planet root = founded at setup;
   no row elsewhere = a dormant boundary. */
function activationChip(row) {
    switch (row.activation_state) {
        case 'self_governing':
            return { tone: 'ok', icon: 'check', label: t('c_legislature_workspace.index.act_self_governing', 'Self-governing') };
        case 'bootstrapping':
            return { tone: 'info', icon: 'clock', label: t('c_legislature_workspace.index.act_bootstrapping', 'Bootstrapping') };
        case 'critical_population':
            return { tone: 'warn', icon: 'users', label: t('c_legislature_workspace.index.act_critical_population', 'Critical population') };
        case 'boundary_loaded':
            return { tone: 'muted', icon: 'minus', label: t('c_legislature_workspace.index.act_dormant', 'Dormant') };
        default:
            return row.adm_level === 0
                ? { tone: 'ok', icon: 'check', label: t('c_legislature_workspace.index.act_founded', 'Founded at setup') }
                : { tone: 'muted', icon: 'minus', label: t('c_legislature_workspace.index.act_dormant', 'Dormant') };
    }
}

/* Natural level names; a numeric level is a development term and never shows. */
const ADM_NATURAL = ['Planet', 'Country', 'State / Province', 'County', 'Municipality', 'Township', 'Neighborhood'];
function admNatural(level) {
    const i = Math.min(Math.max(Math.trunc(level ?? 0), 0), 6);
    return t('c_legislature_workspace.index.adm_' + i, ADM_NATURAL[i]);
}

function formatDate(iso) {
    if (!iso) return null;
    try {
        return localeFmt.date(new Date(iso), { dateStyle: 'medium' });
    } catch {
        return iso;
    }
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic_leg.ix_title')">
        <template #intro>{{ t('c_civic_leg.ix_intro') }}</template>
        <template #about>
            <p>{{ t('c_civic_leg.ix_about') }}</p>
        </template>

        <EmptyState v-if="legislatures.length === 0" icon="landmark"
                    :title="t('c_civic_leg.ix_empty_title')"
                    :body="t('c_civic_leg.ix_empty_body')">
            <Link href="/jurisdictions" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.ix_places') }}</Link>
        </EmptyState>

        <FrameCard v-else :title="t('c_civic_leg.ix_list_title')">
            <p v-if="total_legislatures && total_legislatures > legislatures.length" class="civ-note">
                {{ t('c_legislature_workspace.index.showing_largest', { shown: localeFmt.number(legislatures.length), count: localeFmt.number(legislatures.length), total: localeFmt.number(total_legislatures) }) }}
            </p>
            <ul class="frame-list" :aria-label="t('c_legislature_workspace.index.caption', 'Legislatures, by jurisdiction')">
                <li v-for="row in legislatures" :key="row.id" class="frame-row ix-row">
                    <span class="frame-row-main">
                        <Link :href="`/legislatures/${row.slug}`" class="frame-row-t prose-link">{{ row.jurisdiction }}</Link>
                        <span class="frame-row-s">
                            {{ admNatural(row.adm_level) }}
                            · {{ t('c_civic_leg.ix_seats', { n: localeFmt.number((row.type_a_seats ?? 0) + (row.type_b_seats ?? 0)) }) }}
                            <template v-if="row.type_b_seats > 0">({{ t('c_civic_leg.ix_seats_ab', { a: localeFmt.number(row.type_a_seats), b: localeFmt.number(row.type_b_seats) }) }})</template>
                            · {{ t('c_civic_leg.ix_districts', { n: localeFmt.number(row.district_count ?? 0) }) }}
                        </span>
                        <span class="ix-chips">
                            <CivicChip :tone="row.members_count > 0 ? 'ok' : 'muted'" :icon="row.members_count > 0 ? 'users' : 'clock'">
                                {{ row.members_count > 0 ? t('c_civic_leg.ix_seated') : t('c_civic_leg.ix_forming') }}
                            </CivicChip>
                            <CivicChip v-if="row.election" :tone="ELECTION_TONE[row.election.status] ?? 'muted'" icon="vote">
                                {{ words.electionStatus(row.election.status) }}
                            </CivicChip>
                            <CivicChip :tone="activationChip(row).tone" :icon="activationChip(row).icon">{{ activationChip(row).label }}</CivicChip>
                            <span v-if="row.activation_state === 'self_governing' && formatDate(row.activated_at)" class="frame-row-s">
                                {{ t('c_legislature_workspace.index.since', { date: formatDate(row.activated_at) }) }}
                            </span>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <Link v-if="row.members_count > 0" :href="`/legislatures/${row.id}/chamber`" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.ix_chamber') }}</Link>
                        <Link v-if="row.election" :href="`/elections/${row.election.id}`" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.ix_election') }}</Link>
                        <Link v-if="row.results_election_id" :href="`/elections/${row.results_election_id}/results`" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.ix_results') }}</Link>
                        <Link :href="`/legislatures/${row.slug}`" class="btn btn--ghost btn--sm" :aria-label="t('c_civic_leg.ix_open_aria', { name: row.jurisdiction })">{{ t('c_civic_leg.ix_open') }}</Link>
                    </span>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ix-row { align-items: flex-start; flex-wrap: wrap; }
.ix-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); align-items: center; margin-block-start: var(--space-1); }
</style>

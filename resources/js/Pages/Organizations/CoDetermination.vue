<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Organizations/CoDetermination — FE-D7 (PHASE_D_DESIGN_frontend.md §B.10;
 * surface organizations/co-determination) ← the CLK-13 exit surface.
 *
 * The constitutional centerpiece: the CoDetScale explorer (bound to ?org
 * when present, else the generic explorer at the resolved thresholds), the
 * composition-change → joint-chair rule, and THE applies-equally table —
 * one row per LIVE board across all three entity kinds (private orgs, CGCs,
 * departments): ONE boards table, ONE engine. A row with composition_valid
 * = false carries the warning + the worker-track election link — this is
 * where the CLK-13 flip is observed (an org's headcount crossing the
 * minimum flips its row below → scaling · 1 seat, composition_valid=false).
 *
 * EVERY threshold/seat-count here is an ENGINE SNAPSHOT from the controller
 * (boards.worker_seats / .owner_seats / .composition_valid; the CLK-13/14
 * thresholds resolved server-side). The page renders them — the only client
 * arithmetic lives inside CoDetScale's explicitly-labelled explorer.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import AmendableSetting from '@/Components/Ui/AmendableSetting.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF12: guided flows inside an organization
import CoDetScale from '@/Components/Organizations/CoDetScale.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t, te } = useI18n();
/* A stored word in plain words: a catalogue word when one exists, else the word with spaces. Never a raw code. */
const plain = (group, v) => {
    if (v === null || v === undefined || v === '') return noneWord();
    const key = 'c_orgspace_gov.' + group + '_' + v;
    if (typeof te === 'function' && te(key)) return t(key);
    const s = String(v).replaceAll('_', ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
};

const props = defineProps({
    surface: { type: Object, required: true },
    /** Bound org/department (CoDetScale props), or null = generic explorer. */
    focus: { type: Object, default: null },
    organization: { type: Object, default: null },
    pagination: { type: Object, default: null },
    /**
     * The focused board, or one bounded page of the live register:
     * [{ entity:{name,href}, kind, workers, owner_side:{seats,label}|null,
     *    worker_seats, state:'below'|'scaling'|'parity', composition_valid,
     *    election:{status, href}|null }]
     */
    appliesTable: { type: Array, default: () => [] },
    /** CLK-13 amendable card: { value, default, basis, bounds_gloss, enacted_by:{act,href}|null }. */
    clk13: { type: Object, required: true },
    /** CLK-14 amendable card: same shape. */
    clk14: { type: Object, required: true },
    /** F-ORG-004 SurfaceMeta form record (registry reference card). */
    jointChairForm: { type: Object, default: null },
});

/* The thresholds backing the generic explorer come from the resolved
   CLK-13/14 values — NEVER the hardcoded 100/2000 (those are the AMENDABLE
   defaults shown for comparison only). */
const thresholds = computed(() => ({ min: props.clk13.value, parity: props.clk14.value }));

/* When no org is bound, the explorer renders honestly at zero live state:
   a representative owner-side board to explore the published formula, no
   live entity numbers asserted. */
const explorerScale = computed(() => ({
    workers: 0,
    ownerSeats: 9,
    workerSeats: 0,
    thresholds: thresholds.value,
    nextStepAt: thresholds.value.min,
}));

const STATE_BADGE = {
    below: { tone: 'muted', icon: 'minus', text: t('c_institutions.co_determination.state_below', 'below threshold') },
    scaling: { tone: 'info', icon: 'users', text: t('c_institutions.co_determination.state_scaling', 'scaling') },
    parity: { tone: 'ok', icon: 'users', text: t('c_institutions.co_determination.state_parity', 'parity') },
};
function stateBadge(row) {
    return STATE_BADGE[row.state] ?? STATE_BADGE.below;
}
const intro = computed(() => t('c_institutions.co_determination.intro_before', { min: localeFmt.number(props.clk13.value), parity: localeFmt.number(props.clk14.value), count: localeFmt.number(props.clk14.value) })
    + ' ' + t('c_institutions.co_determination.intro_em', 'co-determination')
    + t('c_institutions.co_determination.intro_after', '. The same scale applies to private companies, Common Good Corporations, and government departments.'));
</script>


<template>
    <div class="frame-page">
        <OrganizationNav v-if="organization" :organization="organization" current="representation" :intro="intro" />
        <SpaceHead v-else space="organizations" :title="focus ? t('c_institutions.co_determination.page_title', { name: focus.entity.name }) : t('c_institutions.co_determination.page_title_generic', 'Worker representation')" :intro="intro">
            <Link v-if="focus" :href="focus.entity.href" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.open_entity', { name: focus.entity.name }) }}</Link>
        </SpaceHead>
        <FlowLaunchCards surface="organizations.co-determination" :subject="organization?.id ? 'organization:' + organization.id : ''" :level="3" />

        <!-- ============================== the representation scale ======== -->
        <FrameCard :title="focus?.scale ? t('c_institutions.co_determination.scale_title', { name: focus.entity.name }) : t('c_institutions.co_determination.scale_title_generic', 'Explore the representation scale')">
            <p v-if="focus && !focus.scale" class="og-muted og-first">{{ t('c_institutions.co_determination.no_board_focus', { name: focus.entity.name }) }}</p>
            <p v-else-if="!focus" class="og-muted og-first">{{ t('c_institutions.co_determination.explore_gloss', 'Explore how worker representation changes with headcount, or choose a board from the register below to see its recorded numbers.') }}</p>
            <div class="og-scroll">
                <CoDetScale v-if="focus?.scale" v-bind="focus.scale" :entity-label="focus.entity.name" interactive />
                <CoDetScale v-else v-bind="explorerScale" interactive />
            </div>
        </FrameCard>

        <!-- ============================ the boards on record ============== -->
        <FrameCard :title="focus ? t('c_institutions.co_determination.applies_title_focus', 'This board’s representation') : t('c_institutions.co_determination.applies_title_all', 'Browse recorded boards')"
            :more="focus ? '/organizations/co-determination' : ''" :more-label="t('c_institutions.co_determination.compare_boards', 'Compare with other boards')">
            <p class="og-muted og-first">{{ t('c_institutions.co_determination.applies_cite', 'Worker representation follows the same scale in private enterprises, Common Good Corporations, and executive departments. The numbers below are recorded board values.') }}</p>

            <ul v-if="appliesTable.length" class="frame-list">
                <li v-for="(row, i) in appliesTable" :key="row.entity.href ?? row.entity.name + i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">
                            <Link v-if="row.entity.representation_href" :href="row.entity.representation_href">{{ row.entity.name }}</Link>
                            <template v-else>{{ row.entity.name }}</template>
                        </span>
                        <span class="frame-row-s">
                            {{ plain('kind', row.kind) }}
                            · {{ t('c_orgspace_gov.workers_n', { n: localeFmt.number(row.workers) }) }}
                            · {{ t('c_orgspace_gov.worker_seats_n', { n: row.worker_seats }) }}
                            <template v-if="row.owner_side"> · {{ t('c_orgspace_gov.owner_side_n', { n: row.owner_side.seats, label: row.owner_side.label }) }}</template>
                        </span>
                        <span v-if="!row.composition_valid" class="frame-row-s">
                            <template v-if="row.election">
                                <Link :href="row.election.href">{{ t('c_orgspace_gov.see_worker_election') }}</Link>
                            </template>
                            <template v-else>{{ t('c_orgspace_gov.worker_election_needed') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="'frame-chip--' + stateBadge(row).tone"><Icon :name="stateBadge(row).icon" size="sm" />{{ stateBadge(row).text }}</span>
                        <span v-if="!row.composition_valid" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_orgspace_gov.cannot_act') }}</span>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="users"
                :title="focus ? t('c_institutions.co_determination.no_board_title_focus', 'No active board is recorded for this entity.') : t('c_institutions.co_determination.no_board_title_all', 'No active boards on this page.')"
                :body="t('c_orgspace_gov.no_board_body')">
                <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_institutions.co_determination.choose_org', 'choose an organization') }}</Link>
            </EmptyState>

            <nav v-if="pagination?.previous || pagination?.next" :aria-label="t('c_institutions.co_determination.pages_aria', 'Board register pages')" class="og-pages">
                <Link v-if="pagination.previous" :href="pagination.previous" rel="prev" class="btn btn--ghost btn--sm">{{ t('c_institutions.co_determination.previous_boards', 'Previous boards') }}</Link>
                <Link v-if="pagination.next" :href="pagination.next" rel="next" class="btn btn--ghost btn--sm">{{ t('c_institutions.co_determination.next_boards', 'Next boards') }}</Link>
            </nav>
        </FrameCard>

        <!-- ===================== a change in the board → a new chair ===== -->
        <FrameCard :title="t('c_institutions.co_determination.chair_title', 'Choosing a chair after board changes')">
            <p class="og-text">{{ t('c_institutions.co_determination.chair_body', 'Any composition change (a seat added by the scale, a vacancy, a transfer) triggers a fresh joint chair election by the entire board. The board is valid only while its composition matches the scale; until the worker-track election and the joint chair election complete, the board cannot act.') }}</p>
            <div class="frame-card-foot">
                <Link v-if="organization" :href="`/organizations/${organization.id}/board-elections`" class="btn btn--ghost btn--sm">{{ t('c_institutions.co_determination.chair_workspace', 'Board & elections workspace') }}</Link>
                <Link v-else-if="focus?.entity.href" :href="focus.entity.href" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.open_entity', { name: focus.entity.name }) }}</Link>
            </div>
        </FrameCard>

        <!-- ===================== the two amendable numbers ================ -->
        <div class="frame-grid">
            <FrameCard :title="t('c_institutions.co_determination.first_seat_title', 'First worker seat')">
                <AmendableSetting :value="localeFmt.number(clk13.value)" setting-key="worker_rep_min_employees" :label="t('c_institutions.co_determination.first_seat_amend_label', 'Workers needed for the first board seat')" :default-value="localeFmt.number(clk13.default)" :citation="clk13.basis" />
                <p class="og-muted">{{ t('c_institutions.co_determination.first_seat_body', { gloss: clk13.bounds_gloss }) }}</p>
                <p class="og-muted">
                    <template v-if="clk13.enacted_by">{{ t('c_institutions.co_determination.enacted_by', { act: clk13.enacted_by.act }) }} · <Link :href="clk13.enacted_by.href">{{ t('c_orgspace_gov.see_record') }}</Link></template>
                    <template v-else>{{ t('c_orgspace_gov.founding_value') }}</template>
                </p>
            </FrameCard>
            <FrameCard :title="t('c_institutions.co_determination.parity_title', 'Equal worker and owner representation')">
                <AmendableSetting :value="localeFmt.number(clk14.value)" setting-key="worker_rep_parity_employees" :label="t('c_institutions.co_determination.parity_amend_label', 'Workers needed for equal representation')" :default-value="localeFmt.number(clk14.default)" :citation="clk14.basis" />
                <p class="og-muted">{{ t('c_institutions.co_determination.parity_body', { gloss: clk14.bounds_gloss }) }}</p>
                <p class="og-muted">
                    <template v-if="clk14.enacted_by">{{ t('c_institutions.co_determination.enacted_by', { act: clk14.enacted_by.act }) }} · <Link :href="clk14.enacted_by.href">{{ t('c_orgspace_gov.see_record') }}</Link></template>
                    <template v-else>{{ t('c_orgspace_gov.founding_value') }}</template>
                </p>
            </FrameCard>
        </div>

        <p class="og-muted og-about">{{ t('c_institutions.co_determination.about', 'Workers elect representatives to share in their organization’s decisions. This page shows the required worker seats and recorded board composition. Use the explorer to see how representation changes as the workforce grows.') }}</p>
    </div>
</template>

<style scoped>
.og-first { margin-block-start: 0; }
.og-text { margin: 0; }
.og-muted { margin: var(--space-2) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-about { max-inline-size: 46rem; }
.og-scroll { overflow-x: auto; max-inline-size: 100%; margin-block-start: var(--space-3); }
.og-pages { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-3); }
.og-pages .btn, .frame-card-foot .btn { min-block-size: var(--frame-target, 2.75rem); }
.frame-row-t a { color: inherit; }
.frame-row-s a { font-weight: 600; }
.frame-row-end { flex-direction: column; align-items: flex-end; }
@media (max-width: 40rem) { .frame-row-end { flex-direction: row; align-items: center; } }
.frame-chip { white-space: normal; }
</style>

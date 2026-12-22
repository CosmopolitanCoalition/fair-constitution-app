<script setup>
/**
 * Judiciary/Home — FE-E2 (PHASE_E_DESIGN_frontend.md §B.1; surface
 * judiciary/judiciary-home).
 *
 * The LIVE model of ONE judiciary, rendered by type (appointed default ·
 * Art. IV §1) + ESM-18 status. The mockup's conversion meter sliders are a
 * demo affordance; in product every meter is an engine snapshot the
 * controller read from the chamber_votes / multi_jurisdiction_votes rows.
 *
 * Composes (zero new CSS — pure composition over the Phase A–D kit):
 *   - "How this court sits": HardenedChip + the seated-bench StatusBadge +
 *     the severity→panel DataTable (CLK-16 rule citations, NOT computed sizes)
 *   - "How this court was created": F-LEG-017 FormChip + the creation-act
 *     card + the supermajority VoteTally that chartered it
 *   - JudicialConfirmations: bounded nomination records and existing
 *     legislative consent / Speaker tie controls, with public names and terms.
 *   - "Conversion to an elected judiciary": F-LEG-018 FormChip +
 *     ConstituentConsentPanel (the SAME Phase D component — Art. IV §3 dual
 *     supermajority) when a process exists, else the reference + deep-link
 *   - "Term length": AmendableSetting (10 yrs · CLK-09 · lockstep CLK-10)
 *
 * Every threshold/required number is an engine snapshot; nothing is computed
 * in the Vue. Records are public; confirmation actions follow the exact
 * source legislature's member and Speaker context.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import AmendableSetting from '@/Components/Ui/AmendableSetting.vue';
import Banner from '@/Components/Ui/Banner.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import ConstituentConsentPanel from '@/Components/Legislature/ConstituentConsentPanel.vue';
import JudicialConfirmations from '@/Components/Judiciary/JudicialConfirmations.vue';
import JudicialNominations from '@/Components/Judiciary/JudicialNominations.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
// Court chain lane (W-0707): where appeals go and where they come from.
import CourtAppealChain from '@/Components/Judiciary/CourtAppealChain.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /**
     * { id, name, type:'appointed'|'elected', status (ESM-18),
     *   judges_on_bench, min_judges_per_race,
     *   jurisdiction:{id,name,href}|null,
     *   legislature:{id,name,chamber_href}|null }
     */
    judiciary: { type: Object, required: true },
    /** ESM-18 legend (the Judiciary lifecycle), current highlighted by status. */
    machine: { type: Array, default: () => [] },
    /** W-0711: the other courts of the place: [{ id, name, subject, href }]. */
    otherCourts: { type: Array, default: () => [] },
    /** { rows:[{severity,panel,rule}] } — CLK-16 severity→panel table. */
    panelRule: { type: Object, default: () => ({ rows: [] }) },
    /** { act:{act_number,href,enacted_at,effective_on}, nomination_mode, judge_count, vote: VoteTallyProps|null } | null. */
    creation: { type: Object, default: null },
    /* Work row W-1073: the opening at the population breakpoint, when no act created the court. */
    opening: { type: Object, default: null },
    /** F-LEG-021 ×N consent rows. */
    nominations: { type: Array, default: () => [] },
    nominationContext: { type: Object, default: () => ({}) },
    vacantSeats: { type: Object, default: () => ({ rows: [], pages: {} }) },
    judicialCommittees: { type: Object, default: () => ({ rows: [], pages: {} }) },
    judicialProposals: { type: Object, default: () => ({ rows: [], pages: {} }) },
    judicialNominees: { type: Object, default: () => ({ candidates: [] }) },
    confirmationPages: { type: Object, default: () => ({}) },
    confirmationContext: { type: Object, default: () => ({ preview: true }) },
    /** { subjectLabel, act, legislatureVote: VoteTallyProps|null, process: ConstituentConsentPanelProps|null } | null. */
    conversion: { type: Object, default: null },
    /** { years, clk, civilLockstep, amendable }. */
    term: { type: Object, default: () => ({ years: 10, clk: 'CLK-09', civilLockstep: 'CLK-10', amendable: true }) },
    can: { type: Object, default: () => ({ proposeCreationBill: false, proposeConversionBill: false }) },
    /* Lane court-paths: { dissolved_on, act:{act_number,href}|null, judges:[{seat_number,name,term_ended_on}], open_cases:[{docket_no,title,status,href}] } | null. */
    dissolution: { type: Object, default: null },
    /** Court chain lane (W-0707): { goes_to, comes_from, page, has_more, has_previous } | null */
    appealChain: { type: Object, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const status = computed(() => props.judiciary.status);
const TYPE_LABELS = { appointed: t('c_institutions.judiciary_home.type_appointed', 'Appointed'), elected: t('c_institutions.judiciary_home.type_elected', 'Elected') };
const typeLabel = computed(() => TYPE_LABELS[props.judiciary.type] ?? props.judiciary.type);
const isAppointed = computed(() => props.judiciary.type === 'appointed');


/* Institution acts are filed in the court's exact source legislature. */
const creationDeepLink = computed(
    () => props.judiciary.legislature ? `/legislatures/${props.judiciary.legislature.id}/institution-acts?action=create-court` : null,
);
const conversionDeepLink = computed(
    () => props.judiciary.legislature ? `/legislatures/${props.judiciary.legislature.id}/institution-acts?action=elect-court` : null,
);

const MODE_LABELS = {
    constituent: t('c_institutions.judiciary_home.mode_constituent', 'equal number from every constituent jurisdiction'),
    committee: t('c_institutions.judiciary_home.mode_committee', 'judicial committee (the constitutional fallback)'),
};
const nominationModeLabel = computed(
    () => MODE_LABELS[props.creation?.nomination_mode] ?? props.creation?.nomination_mode ?? null,
);

/* The court's state in words, and its path as the step line (lane R4). */
const COURT = {
    forming: () => t('c_civic_frame.ju_forming'),
    creating: () => t('c_civic_frame.ju_creating'),
    appointed: () => t('c_civic_frame.ju_appointed'),
    conversion_voted: () => t('c_civic_frame.ex_conversion_voted'),
    elected: () => t('c_civic_frame.ju_elected'),
    dissolved: () => t('c_civic_frame.ex_dissolved'),
    reverted: () => t('c_civic_frame.ju_reverted'),
};
const courtWord = (s) => (Object.prototype.hasOwnProperty.call(COURT, s) ? COURT[s]() : t('c_civic_frame.stage_unknown'));
const courtSteps = computed(() => props.machine.map((key) => ({ key, label: courtWord(key) })));
const seated = computed(() => status.value === 'appointed' || status.value === 'elected');
</script>

<template>
    <CivicPage :surface="surface" :title="judiciary.name">
        <template #intro>{{ t('c_civic_frame.ju_intro') }}</template>
        <template #about>
            <p>{{ t('c_institutions.judiciary_home.intro', 'An independent court serving this jurisdiction and its constituents. Created by supermajority act of the legislature; judges nominated by the constituent jurisdictions in equal numbers (or the judicial committee as fallback) and confirmed by consent vote. Appointed is the default kind of court. Converting it to an elected court takes two separate supermajorities.') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- ===================================== where it stands ======= -->
        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps :steps="courtSteps" :current="status" :finished="seated" :stopped="['dissolved', 'reverted'].includes(status)" :label="t('c_civic_frame.ju_steps_label')" />
            <p class="frame-card-foot ju-chips">
                <CivicChip tone="muted" icon="scale">{{ typeLabel }}</CivicChip>
                <CivicChip :tone="seated ? 'ok' : 'muted'" icon="landmark">{{ courtWord(status) }}</CivicChip>
                <CivicChip tone="muted" icon="users">{{ t('c_institutions.judiciary_home.judges_on_bench', { count: judiciary.judges_on_bench, s: judiciary.judges_on_bench === 1 ? '' : 's' }) }}</CivicChip>
            </p>
            <dl v-if="judiciary.jurisdiction || judiciary.legislature || judiciary.subject" class="civ-facts frame-card-foot">
                <template v-if="judiciary.subject"><dt>{{ t('c_institutions.judiciary_home.subject') }}</dt><dd>{{ judiciary.subject }}</dd></template>
                <template v-if="judiciary.jurisdiction"><dt>{{ t('c_civic_frame.ju_serves') }}</dt><dd><Link :href="judiciary.jurisdiction.href">{{ judiciary.jurisdiction.name }}</Link></dd></template>
                <template v-if="judiciary.legislature"><dt>{{ t('c_civic_frame.ju_made_by') }}</dt><dd><Link :href="judiciary.legislature.chamber_href">{{ judiciary.legislature.name }}</Link></dd></template>
            </dl>
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ju_default') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link href="/judiciary/docket" class="btn btn--primary btn--sm">{{ t('c_civic_frame.ju_docket') }}</Link>
                <Link href="/judiciary/challenges" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ju_challenges') }}</Link>
                <Link :href="`/institution-maps/judiciary/${judiciary.id}`" class="btn btn--ghost btn--sm">{{ t('c_institutions.judiciary_home.maps') }}</Link>
                <Link :href="`/rooms/institution/judiciary/${judiciary.id}`" class="btn btn--ghost btn--sm">{{ t('c_personal.pll_standing_rooms') }}</Link>
            </div>
        </FrameCard>

        <!-- Work row W-0711: a place may have a court for one subject beside its general court. -->
        <FrameCard v-if="otherCourts.length" :title="t('c_institutions.judiciary_home.other_courts')">
            <ul class="frame-list">
                <li v-for="c in otherCourts" :key="c.id">
                    <Link :href="c.href" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ c.name }}</span><span v-if="c.subject" class="frame-row-s">{{ c.subject }}</span></span>
                        <span class="civ-row-chev" aria-hidden="true">›</span>
                    </Link>
                </li>
            </ul>
        </FrameCard>

        <!-- Lane court-paths: a dissolved court, its closed judge terms and its open cases. -->
        <FrameCard v-if="dissolution" :title="t('c_personal.cpa_court_dissolved_title', 'This court is dissolved')">
            <p>
                {{ t('c_personal.cpa_court_dissolved_on', 'The legislature dissolved this court on {date}. The court takes no new cases.', { named: { date: dissolution.dissolved_on ?? '' } }) }}
                <a v-if="dissolution.act" :href="dissolution.act.href">{{ dissolution.act.act_number }}</a>
            </p>
            <h3 class="civ-section-title frame-card-foot">{{ t('c_personal.cpa_court_judges_heading', 'Judges whose terms closed') }}</h3>
            <ul v-if="dissolution.judges.length" class="frame-list">
                <li v-for="judge in dissolution.judges" :key="judge.seat_number" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.cpa_court_judge_row', 'Seat {seat}: {name}. Term closed on {date}.', { named: { seat: judge.seat_number, name: judge.name, date: judge.term_ended_on ?? '' } }) }}</span></span>
                </li>
            </ul>
            <p v-else class="civ-note">{{ t('c_personal.cpa_court_no_judges', 'No judge was serving when the court was dissolved.') }}</p>
            <h3 class="civ-section-title frame-card-foot">{{ t('c_personal.cpa_court_open_heading', 'Open cases that need a new court') }}</h3>
            <ul v-if="dissolution.open_cases.length" class="frame-list">
                <li v-for="item in dissolution.open_cases" :key="item.docket_no">
                    <Link :href="item.href" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ item.docket_no }} · {{ item.title }}</span></span>
                        <span class="civ-row-chev" aria-hidden="true">›</span>
                    </Link>
                </li>
            </ul>
            <p v-else class="civ-note">{{ t('c_personal.cpa_court_no_open', 'This court had no open cases.') }}</p>
        </FrameCard>

        <!-- Court chain lane (W-0707): appeals go up the chain of courts. -->
        <CourtAppealChain :chain="appealChain" />

        <!-- ===================================== how it sits =========== -->
        <FrameCard :title="t('c_institutions.judiciary_home.sits_title', 'How this court sits')">
            <ul v-if="panelRule.rows.length" class="frame-list" :aria-label="t('c_institutions.judiciary_home.panel_caption', 'Panel size by case severity')">
                <li v-for="(row, i) in panelRule.rows" :key="i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.severity }}</span>
                        <span class="frame-row-s">{{ row.panel }}</span>
                    </span>
                </li>
            </ul>
            <p class="civ-note frame-card-foot">{{ t('c_institutions.judiciary_home.severity_gloss', 'Severity scaling: the heavier the possible consequence, the more judges must hear it. The panel is always odd so no case can deadlock.') }}</p>
            <p class="civ-note">{{ t('c_civic_frame.ju_min', { min: judiciary.min_judges_per_race }) }}</p>
        </FrameCard>

        <!-- ===================================== creation act ========== -->
        <FrameCard :title="t('c_institutions.judiciary_home.created_title', 'How this court was created')">
            <template v-if="creation">
                <p class="ju-chips">
                    <a class="frame-chip frame-chip--muted" :href="creation.act.href" data-no-i18n>{{ creation.act.act_number }}</a>
                    <span v-if="creation.act.effective_on" class="civ-note">{{ t('c_institutions.judiciary_home.effective_on', { date: creation.act.effective_on }) }}</span>
                    <span v-else-if="creation.act.enacted_at" class="civ-note">{{ t('c_institutions.judiciary_home.enacted_at', { at: creation.act.enacted_at }) }}</span>
                </p>
                <div v-if="creation.vote" class="frame-card-foot">
                    <h3 class="civ-section-title">{{ t('c_institutions.judiciary_home.chartered_eyebrow', 'The supermajority that chartered the court') }}</h3>
                    <VoteTally
                        :mode="creation.vote.mode"
                        :stage="creation.vote.stage"
                        :threshold-class="creation.vote.thresholdClass"
                        :serving="creation.vote.serving"
                        :required-yes="creation.vote.requiredYes"
                        :tallies="creation.vote.tallies"
                        :quorum="creation.vote.quorum"
                        :kinds="creation.vote.kinds"
                        :outcome="creation.vote.outcome"
                        :closes-at="creation.vote.closesAt"
                        :speaker-tiebreak="creation.vote.speakerTiebreak"
                    />
                    <p class="civ-note">{{ t('c_civic_frame.ju_supermajority') }}</p>
                </div>
                <h3 class="civ-section-title frame-card-foot">{{ t('c_institutions.judiciary_home.nomination_heading', 'Nomination') }}</h3>
                <p v-if="nominationModeLabel">
                    {{ t('c_institutions.judiciary_home.nomination_intro', { count: creation.judge_count, s: creation.judge_count === 1 ? '' : 's', mode: nominationModeLabel }) }} {{ t('c_institutions.judiciary_home.nomination_intro_after', "Equal numbers from each constituent jurisdiction are mandatory; where a constituent declines, the legislature's judicial committee supplies the nomination in its stead.") }}
                </p>
            </template>
            <template v-else-if="opening">
                <p class="civ-note" data-opening>{{ t('c_institutions.opening.court_body', { residents: opening.residents, setting: opening.setting, breakpoint: opening.breakpoint }) }}</p>
                <p v-if="opening.opened_at" class="civ-note">{{ t('c_institutions.opening.opened_at', { at: opening.opened_at }) }}</p>
            </template>
            <EmptyState v-else icon="scale" :title="t('c_civic_frame.ju_no_creation')" :body="t('c_civic_frame.ju_no_creation_body')">
                <Link v-if="creationDeepLink" :href="creationDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ju_propose_creation') }}</Link>
            </EmptyState>
        </FrameCard>

        <JudicialNominations :judiciary="judiciary" :context="nominationContext" :seats="vacantSeats" :committees="judicialCommittees" :proposals="judicialProposals" :nominees="judicialNominees" />
        <FlowLaunchCards surface="judiciary.home.nominate" :subject="'judiciary:' + judiciary.id" :level="3" />
        <JudicialConfirmations :judiciary="judiciary" :nominations="nominations" :pages="confirmationPages" :context="confirmationContext" />

        <!-- ===================================== conversion =========== -->
        <FrameCard :title="t('c_institutions.judiciary_home.conversion_title', 'Conversion to an elected judiciary')">
            <p>{{ t('c_civic_frame.ju_conversion') }}</p>
            <div v-if="conversion && conversion.process" class="frame-card-foot">
                <ConstituentConsentPanel
                    :legislature-vote="conversion.legislatureVote"
                    :legislature-label="judiciary.legislature?.name ?? t('c_institutions.judiciary_home.the_legislature', 'The legislature')"
                    :process="conversion.process"
                    :subject-label="conversion.subjectLabel"
                    :basis="t('c_institutions.judiciary_home.conversion_basis', 'Art. IV §3 · Art. VII')"
                />
            </div>
            <template v-else-if="conversion">
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ju_conversion_alone') }}</p>
                <div v-if="conversion.legislatureVote" class="frame-card-foot">
                    <h3 class="civ-section-title">{{ t('c_institutions.judiciary_home.chamber_super_eyebrow', 'The chamber supermajority') }}</h3>
                    <VoteTally
                        :mode="conversion.legislatureVote.mode"
                        :stage="conversion.legislatureVote.stage"
                        :threshold-class="conversion.legislatureVote.thresholdClass"
                        :serving="conversion.legislatureVote.serving"
                        :required-yes="conversion.legislatureVote.requiredYes"
                        :tallies="conversion.legislatureVote.tallies"
                        :quorum="conversion.legislatureVote.quorum"
                        :kinds="conversion.legislatureVote.kinds"
                        :outcome="conversion.legislatureVote.outcome"
                        :closes-at="conversion.legislatureVote.closesAt"
                        :speaker-tiebreak="conversion.legislatureVote.speakerTiebreak"
                    />
                </div>
            </template>
            <div v-else-if="conversionDeepLink" class="civ-actions frame-card-foot">
                <Link :href="conversionDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ju_propose_elected') }}</Link>
            </div>
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ju_min', { min: judiciary.min_judges_per_race }) }}</p>
        </FrameCard>

        <!-- ===================================== term ================== -->
        <FrameCard :title="t('c_institutions.judiciary_home.term_title', 'Term length: judicial appointments')">
            <AmendableSetting
                :value="t('c_institutions.judiciary_home.term_years', { years: term.years })"
                setting-key="judicial_appointment_years"
                :default-value="10"
            />
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ju_term') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ju-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
</style>

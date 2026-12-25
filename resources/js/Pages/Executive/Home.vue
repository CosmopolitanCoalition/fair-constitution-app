<script setup>
/**
 * Executive/Home — FE-D2 (PHASE_D_DESIGN_frontend.md §B.1; surface
 * executive/executive-home).
 *
 * The LIVE model of one executive office, rendered by type + status
 * (ESM-16). The mockup's 3-way model toggle is a demo affordance; in
 * product the model card renders ONE model, driven by `executive.type` +
 * `executive.status`:
 *   forming   → honest empty state (stub awaits the F-LEG-014 delegation act)
 *   delegated → Westminster panel — member rows are ex-officio legislators
 *               (each carries "remains a seated legislator · seat {n}")
 *   elected individual → principal + R-17 advisors by rank (succession order)
 *   elected committee  → officer rows, equal decision-making power
 *
 * Every threshold/required number on this page is an engine snapshot read
 * by the controller from the chamber_votes / multi_jurisdiction_votes rows
 * (ChamberVotePresenter); nothing is computed in the Vue. Public read —
 * institution acts link to their source legislature's filing workspace; this page
 * renders the conversion process, it never originates a vote.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import OrgChip from '@/Components/Ui/OrgChip.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import ConstituentConsentPanel from '@/Components/Legislature/ConstituentConsentPanel.vue';
import DepartmentCard from '@/Components/Executive/DepartmentCard.vue';
// Lane exec-articles (W-0686): alterations of an elected office.
import OfficeAlterationCard from '@/Components/Executive/OfficeAlterationCard.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /**
     * { id, type:'committee'|'individual', status (ESM-16),
     *   scope_text, member_count,
     *   jurisdiction:{id,name,href}|null,
     *   legislature:{id,name,chamber_href}|null,
     *   term:{starts_on, ends_on, days_remaining, number} }
     */
    executive: { type: Object, required: true },
    /** ESM-16 legend (PHP-owned), current highlighted by status. */
    machine: { type: Array, default: () => [] },
    /** { act:{act_number,href,enacted_at}, scope_text, vote: VoteTallyProps|null } | null. */
    delegation: { type: Object, default: null },
    /* Work row W-1073: the opening at the population breakpoint, when no act delegated the office. */
    opening: { type: Object, default: null },
    /** { subjectLabel, act, legislatureVote: VoteTallyProps|null, process: ConstituentConsentPanelProps|null } | null. */
    conversion: { type: Object, default: null },
    /** ex-officio / elected member rows. */
    members: { type: Array, default: () => [] },
    /** { cards:[DepartmentCardProps], total, href }. */
    departmentsSummary: { type: Object, default: () => ({ cards: [], total: 0, href: '' }) },
    can: { type: Object, default: () => ({ proposeDelegationBill: false, proposeConversionBill: false }) },
    /** Lane exec-articles (W-0686): { rows, can_propose, propose_url, current_type }. */
    alterations: { type: Object, default: () => ({ rows: [], can_propose: false, propose_url: '', current_type: null }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* ---------------------------------------------------- live model mode --- */
const status = computed(() => props.executive.status);
const isForming = computed(() => status.value === 'forming');
const isDelegated = computed(() => status.value === 'delegated');
const isElected = computed(() => status.value === 'elected');
const isIndividual = computed(() => props.executive.type === 'individual');

const principals = computed(() => props.members.filter((m) => m.role === 'principal'));
const advisors = computed(() =>
    props.members.filter((m) => m.role === 'advisor').slice().sort((a, b) => a.rank - b.rank),
);

/* Institution proposals use their existing constitutional handlers. */
const conversionDeepLink = computed(
    () => props.executive.legislature ? `/legislatures/${props.executive.legislature.id}/institution-acts?action=elect-executive` : null,
);
const delegationDeepLink = computed(
    () => props.executive.legislature ? `/legislatures/${props.executive.legislature.id}/institution-acts?action=delegate-executive` : null,
);


const TYPE_LABELS = { committee: t('c_institutions.executive_home.type_committee', 'Committee'), individual: t('c_institutions.executive_home.type_individual', 'Individual') };
const typeLabel = computed(() => TYPE_LABELS[props.executive.type] ?? props.executive.type);

/* The office's state in words, and its path as the step line (lane R4). */
const EXEC = {
    forming: () => t('c_civic_frame.ex_forming'),
    delegated: () => t('c_civic_frame.ex_delegated'),
    conversion_voted: () => t('c_civic_frame.ex_conversion_voted'),
    elected: () => t('c_civic_frame.ex_elected'),
    dissolved: () => t('c_civic_frame.ex_dissolved'),
    reverted: () => t('c_civic_frame.ex_reverted'),
};
const execWord = (s) => (Object.prototype.hasOwnProperty.call(EXEC, s) ? EXEC[s]() : t('c_civic_frame.stage_unknown'));
const execSteps = computed(() => props.machine.map((key) => ({ key, label: execWord(key) })));
</script>

<template>
    <CivicPage
        :surface="surface"
        :title="executive.jurisdiction ? t('c_institutions.executive_home.page_title', { name: executive.jurisdiction.name }) : t('c_institutions.executive_home.page_title_fallback', 'Executive')"
    >
        <template #intro>{{ t('c_civic_frame.ex_intro') }}</template>
        <template #actions>
            <Link :href="`/executives/${executive.id}/actions`" class="btn btn--primary">{{ t('c_civic_frame.ex_orders') }}</Link>
            <Link :href="departmentsSummary.href" class="btn btn--ghost">{{ t('c_institutions.executive_home.departments_title', 'Departments') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_institutions.executive_home.intro', "The executive is the government's doing arm. It carries out the laws, runs the departments, and answers to the legislature that created it. Every executive starts as a committee delegated by the legislature. A supermajority, plus a supermajority of the places that make it up, where they exist, can convert it to a directly elected office, as either a committee of five or more equal officers, or a single individual with four advisors. Executive terms always equal the legislative term.") }}</p>
            <p>{{ t('c_civic_frame.ex_how') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- ===================================== where it stands ======= -->
        <FrameCard :title="t('c_institutions.executive_home.office_today_title', 'The office today')">
            <CivicSteps :steps="execSteps" :current="status" :finished="isElected" :stopped="['dissolved', 'reverted'].includes(status)" :label="t('c_civic_frame.ex_steps_label')" />
            <p class="frame-card-foot ex-chips">
                <CivicChip tone="muted" icon="users">{{ typeLabel }}</CivicChip>
                <CivicChip :tone="isElected ? 'ok' : isDelegated ? 'info' : 'muted'" icon="landmark">{{ execWord(status) }}</CivicChip>
            </p>
            <dl v-if="executive.jurisdiction || executive.legislature" class="civ-facts frame-card-foot">
                <template v-if="executive.jurisdiction"><dt>{{ t('c_civic_frame.ju_serves') }}</dt><dd><Link :href="executive.jurisdiction.href">{{ executive.jurisdiction.name }}</Link></dd></template>
                <template v-if="executive.legislature"><dt>{{ t('c_civic_frame.ju_made_by') }}</dt><dd><Link :href="executive.legislature.chamber_href">{{ executive.legislature.name }}</Link></dd></template>
            </dl>

            <EmptyState v-if="isForming" icon="landmark" :title="t('c_civic_frame.ex_forming_title')" :body="t('c_civic_frame.ex_forming_body')" />

            <template v-else-if="isDelegated">
                <dl class="civ-stats frame-card-foot">
                    <div><dt>{{ t('c_institutions.executive_home.delegated_members', 'delegated members') }}</dt><dd>{{ members.length }}</dd></div>
                    <div v-if="executive.member_count != null"><dt>{{ t('c_civic_frame.ex_size') }}</dt><dd>{{ executive.member_count }}</dd></div>
                </dl>
                <p class="civ-note">{{ t('c_civic_frame.ex_delegated_note') }}</p>
                <ul class="frame-list frame-card-foot">
                    <li v-for="member in principals" :key="member.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ member.name }}</span>
                            <span class="frame-row-s">
                                <template v-if="member.legislature_member">
                                    {{ t('c_institutions.executive_home.remains_legislator', 'Remains a seated legislator') }}<template v-if="member.legislature_member.seat_no != null"> · {{ t('c_civic_frame.ch_seat', { n: member.legislature_member.seat_no }) }}</template>
                                </template>
                                <template v-else>{{ t('c_civic_frame.ex_ex_officio') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end ex-end">
                            <CivicChip tone="info" icon="landmark">{{ t('c_civic_frame.ex_equal') }}</CivicChip>
                            <Link v-if="member.legislature_member" :href="member.legislature_member.href" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ch_record') }}</Link>
                        </span>
                    </li>
                </ul>
            </template>

            <template v-else-if="isElected">
                <p v-if="!isIndividual" class="civ-note frame-card-foot">{{ t('c_civic_frame.ex_committee_note') }}</p>
                <ul class="frame-list frame-card-foot">
                    <li v-for="member in principals" :key="member.id" class="frame-row ex-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ member.name }}</span>
                            <span v-if="member.endorsements.length" class="ex-orgs">
                                <OrgChip v-for="org in member.endorsements" :key="org.name" :name="org.name" :org-type="org.org_type" />
                            </span>
                        </span>
                        <span class="frame-row-end ex-end">
                            <CivicChip tone="ok" icon="check">{{ isIndividual ? t('c_civic_frame.ex_principal') : t('c_civic_frame.ex_equal') }}</CivicChip>
                            <Link v-if="member.elected_in_race" :href="member.elected_in_race.href" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ex_election') }}</Link>
                        </span>
                    </li>
                </ul>
                <template v-if="isIndividual && advisors.length">
                    <h3 class="civ-section-title frame-card-foot">{{ t('c_institutions.executive_home.advisory_heading', 'Advisory') }}</h3>
                    <p class="civ-note">{{ t('c_civic_frame.ex_advisors_note') }}</p>
                    <ol class="frame-list">
                        <li v-for="advisor in advisors" :key="advisor.id" class="frame-row ex-row">
                            <span class="civ-row-mark" aria-hidden="true">{{ advisor.rank }}</span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ advisor.name }}</span>
                                <span class="frame-row-s">{{ t('c_institutions.executive_home.rank_n', { n: advisor.rank }) }}</span>
                                <span v-if="advisor.endorsements.length" class="ex-orgs">
                                    <OrgChip v-for="org in advisor.endorsements" :key="org.name" :name="org.name" :org-type="org.org_type" />
                                </span>
                            </span>
                        </li>
                    </ol>
                </template>
            </template>

            <p v-else class="civ-note frame-card-foot">{{ t('c_institutions.executive_home.transitional_body', 'The office is in a transitional state. See the conversion record below for where it stands in the dual-supermajority process.') }}</p>
        </FrameCard>

        <!-- ===================================== creation act ========== -->
        <FrameCard :title="t('c_institutions.executive_home.creation_title', 'Creation act: delegation by the legislature')">
            <template v-if="delegation">
                <p class="ex-chips">
                    <a class="frame-chip frame-chip--muted" :href="delegation.act.href" data-no-i18n>{{ delegation.act.act_number }}</a>
                    <span v-if="delegation.act.enacted_at" class="civ-note">{{ t('c_institutions.executive_home.enacted_at', { at: delegation.act.enacted_at }) }}</span>
                </p>
                <p v-if="delegation.scope_text" class="civ-note frame-card-foot">{{ t('c_institutions.executive_home.delegated_scope', 'Delegated scope:') }} {{ delegation.scope_text }}</p>
                <div v-if="delegation.vote" class="frame-card-foot">
                    <h3 class="civ-section-title">{{ t('c_institutions.executive_home.delegated_super_eyebrow', 'The supermajority that delegated the office') }}</h3>
                    <VoteTally
                        :mode="delegation.vote.mode"
                        :stage="delegation.vote.stage"
                        :threshold-class="delegation.vote.thresholdClass"
                        :serving="delegation.vote.serving"
                        :required-yes="delegation.vote.requiredYes"
                        :tallies="delegation.vote.tallies"
                        :quorum="delegation.vote.quorum"
                        :kinds="delegation.vote.kinds"
                        :outcome="delegation.vote.outcome"
                        :closes-at="delegation.vote.closesAt"
                        :speaker-tiebreak="delegation.vote.speakerTiebreak"
                    />
                </div>
            </template>
            <template v-else-if="opening">
                <p class="civ-note" data-opening>{{ t('c_institutions.opening.executive_body', { residents: opening.residents, count: opening.residents, setting: opening.setting, breakpoint: opening.breakpoint }) }}</p>
                <p v-if="opening.opened_at" class="civ-note">{{ t('c_institutions.opening.opened_at', { at: opening.opened_at }) }}</p>
            </template>
            <EmptyState v-else icon="file-text" :title="t('c_civic_frame.ex_no_delegation')" :body="t('c_civic_frame.ex_no_delegation_body')">
                <Link v-if="delegationDeepLink" :href="delegationDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ex_propose_delegation') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- ===================================== conversion act ======== -->
        <FrameCard :title="t('c_institutions.executive_home.conversion_title', 'Conversion to elected office: dual supermajority')">
            <ConstituentConsentPanel
                v-if="conversion && conversion.process"
                :legislature-vote="conversion.legislatureVote"
                :legislature-label="executive.legislature?.name ?? t('c_institutions.executive_home.the_legislature', 'The legislature')"
                :process="conversion.process"
                :subject-label="conversion.subjectLabel"
                :basis="t('c_institutions.executive_home.conversion_basis', 'Art. III §3 · Art. VII')"
            />
            <template v-else-if="conversion">
                <p><a class="frame-chip frame-chip--muted" :href="conversion.act.href" data-no-i18n>{{ conversion.act.act_number }}</a></p>
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ex_conversion_alone') }}</p>
                <div v-if="conversion.legislatureVote" class="frame-card-foot">
                    <h3 class="civ-section-title">{{ t('c_institutions.executive_home.chamber_super_eyebrow', 'The chamber supermajority') }}</h3>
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
            <EmptyState v-else icon="vote" :title="t('c_civic_frame.ex_no_conversion')" :body="t('c_civic_frame.ex_no_conversion_body')">
                <Link v-if="conversionDeepLink" :href="conversionDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ex_propose_elected') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- Lane exec-articles (W-0686): changes to an elected office -->
        <OfficeAlterationCard v-if="isElected || alterations.rows.length" :alterations="alterations" />

        <!-- ===================================== term =================== -->
        <FrameCard :title="t('c_civic_frame.ex_term_title')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_civic_frame.ch_days_left') }}</dt><dd>{{ executive.term.days_remaining ?? noneWord() }}</dd></div>
            </dl>
            <p class="civ-note frame-card-foot">
                <template v-if="executive.term.ends_on">{{ t('c_civic_frame.ch_term_ends', { date: executive.term.ends_on }) }}</template>
                {{ isDelegated ? t('c_civic_frame.ex_term_delegated') : t('c_civic_frame.ex_term_elected') }}
            </p>
        </FrameCard>

        <!-- ===================================== departments ========== -->
        <FrameCard :title="t('c_institutions.executive_home.departments_title', 'Departments')" :more="departmentsSummary.cards.length ? departmentsSummary.href : null" :more-label="t('c_institutions.executive_home.all_departments_n', { count: departmentsSummary.total }, departmentsSummary.total)">
            <div v-if="departmentsSummary.cards.length" class="frame-grid">
                <DepartmentCard v-for="dept in departmentsSummary.cards" :key="dept.id" :department="dept" />
            </div>
            <EmptyState v-else icon="building" :title="t('c_civic_frame.ex_no_departments')" :body="t('c_civic_frame.ex_no_departments_body')">
                <Link :href="departmentsSummary.href" class="btn btn--ghost btn--sm">{{ t('c_institutions.executive_home.departments_title', 'Departments') }}</Link>
            </EmptyState>
            <div v-if="executive.legislature" class="civ-actions frame-card-foot">
                <Link :href="`/legislatures/${executive.legislature.id}/institution-acts?action=create-department`" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ex_propose_department') }}</Link>
            </div>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ex-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.ex-row { align-items: flex-start; }
.ex-end { display: flex; flex-wrap: wrap; gap: var(--space-1); }
.ex-orgs { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block-start: var(--space-1); }
</style>

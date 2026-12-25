<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Elections/BoardConsole — FE-B7 (PHASE_B_DESIGN_frontend.md §B.7).
 *
 * R-08 surface (route gate `access-board`: seated board member, or the
 * operator driving an active bootstrap board). Panels map 1:1 to the
 * mockup contract table: Scheduling (F-ELB-001) · Validation queue
 * (F-ELB-002) · District-map oversight (F-ELB-003 prereq) · Certification
 * (F-ELB-004) + Recount (F-ELB-006) · Signature audit (F-ELB-005 — live
 * since FE-C10: petitions at threshold render with the run-audit action;
 * the Phase B empty state is retired) · Vacancies. The bootstrap banner
 * renders from the REAL board.is_bootstrap flag (the mockup's toggle was
 * a scenario control, not product UI).
 *
 * Lane R4: in the one frame. Cards and rows replace the tables; codes left the visible text;
 * petition and vacancy states read in words. Every person reads the page; the actions stay
 * disabled unless can_act.
 */
import { computed, reactive, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { useI18n } from 'vue-i18n';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { writtenText } from '@/lib/numberText.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    board: { type: Object, default: null },
    can_act: { type: Boolean, default: false },
    boards: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
    schedulable: { type: Array, default: () => [] },
    validationQueue: { type: Array, default: () => [] },
    districtOversight: { type: Array, default: () => [] },
    certifiable: { type: Array, default: () => [] },
    petitionAudits: { type: Array, default: () => [] },
    vacancies: { type: Array, default: () => [] },
});

const { t } = useI18n();
const words = civicWords(t);
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
/* Art. II §7 — an emergency cannot disrupt an election; the shell shows which
   powers are live, this console adds the board-specific reassurance. */
const emergenciesActive = computed(() => (page.props.app?.activeEmergencies?.length ?? 0) > 0);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

function switchBoard(event) {
    router.get('/board', { board: event.target.value });
}

/* ----------------------------------------------- scheduling (F-ELB-001) */

/** ISO → datetime-local value, kept in UTC ("stored as UTC" hint). */
function toLocalInput(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    return d.toISOString().slice(0, 16);
}

const schedForm = useForm({
    election_id: props.schedulable[0]?.election_id ?? '',
    finalist_cutoff_at: toLocalInput(props.schedulable[0]?.finalist_cutoff_at),
    ranked_opens_at: toLocalInput(props.schedulable[0]?.ranked_opens_at),
    ranked_closes_at: toLocalInput(props.schedulable[0]?.ranked_closes_at),
});

watch(
    () => schedForm.election_id,
    (id) => {
        const election = props.schedulable.find((e) => e.election_id === id);
        if (!election) return;
        schedForm.finalist_cutoff_at = toLocalInput(election.finalist_cutoff_at);
        schedForm.ranked_opens_at = toLocalInput(election.ranked_opens_at);
        schedForm.ranked_closes_at = toLocalInput(election.ranked_closes_at);
    },
);

const selectedElection = computed(() =>
    props.schedulable.find((e) => e.election_id === schedForm.election_id) ?? null,
);

function submitSchedule() {
    schedForm.post('/board/scheduling-orders', { preserveScroll: true });
}

/* -------------------------------------------- validation (F-ELB-002) --- */

const decidedRows = ref([]); // rows decided this session — kept visible with badges
const decideBusy = reactive({});

function decide(row, decision) {
    decideBusy[row.candidacy_id] = true;
    router.post(
        `/board/validations/${row.candidacy_id}`,
        { decision },
        {
            preserveScroll: true,
            onSuccess: () => {
                decidedRows.value = [
                    ...decidedRows.value.filter((r) => r.candidacy_id !== row.candidacy_id),
                    { ...row, decision },
                ];
            },
            onFinish: () => {
                decideBusy[row.candidacy_id] = false;
            },
        },
    );
}

const queueRows = computed(() => {
    const pendingIds = new Set(props.validationQueue.map((r) => r.candidacy_id));
    return [
        ...props.validationQueue,
        ...decidedRows.value.filter((r) => !pendingIds.has(r.candidacy_id)),
    ];
});

/* ----------------------------------- certification + recount (F-ELB-00x) */

const certBusy = reactive({});
const recountFor = ref(null); // election_id with the cause form open
const recountCause = ref('');

function certify(electionId) {
    certBusy[electionId] = true;
    router.post(`/elections/${electionId}/certify`, {}, {
        preserveScroll: true,
        onFinish: () => {
            certBusy[electionId] = false;
        },
    });
}

function orderRecount(electionId) {
    certBusy[electionId] = true;
    router.post(`/elections/${electionId}/recount`, { cause: recountCause.value }, {
        preserveScroll: true,
        onSuccess: () => {
            recountFor.value = null;
            recountCause.value = '';
        },
        onFinish: () => {
            certBusy[electionId] = false;
        },
    });
}

/* ------------------------------------- petition audit (F-ELB-005) ------ */
const auditingPetition = ref(null);

function runPetitionAudit(row) {
    auditingPetition.value = row.petition_id;
    router.post(row.audit_url, { form_id: 'F-ELB-005' }, {
        preserveScroll: true,
        onFinish: () => {
            auditingPetition.value = null;
        },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="board ? t('c_elections.board.console_title', 'Election board console: {name}', { named: { name: board.jurisdiction_name } }) : t('c_elections.board.console_title_none', 'Election board console')">
        <template #intro>
            {{ t('c_elections.board.intro', 'The board is an independent, politically neutral office. It schedules, validates, oversees boundaries, certifies, audits, and orders recounts. It never counts by hand. Tabulation runs in protected code.') }}
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.bc_about') }}</p>
        </template>

        <!-- Bootstrap posture (the real board.is_bootstrap flag). -->
        <Banner v-if="board && board.is_bootstrap" tone="warning" role="status" :title="t('c_elections.board.bootstrap_title', 'Bootstrap election board: temporary · replacement queued.')">
            {{ t('c_elections.board.bootstrap_body', 'This board exists only to run the first election. The seated legislature must appoint a proper, politically neutral board as part of its first sessions.') }}
        </Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>
        <!-- Art. II §7: the board's work cannot be disrupted by an emergency. -->
        <Banner v-if="emergenciesActive" tone="info" role="status" :title="t('c_elections.board.emergency_title', 'Elections cannot be disrupted. The board proceeds.')">
            {{ t('c_elections.board.emergency_body', 'An emergency cannot suspend an election or the board work. Certification, seating and the countback run on their clocks regardless.') }}
        </Banner>

        <FrameCard :title="t('c_civic_frame.bc_board')">
            <p v-if="!board" class="civ-note">{{ t('c_civic_frame.bc_no_board') }}</p>
            <p v-else-if="!can_act"><CivicChip tone="muted" icon="search">{{ t('c_civic_frame.bc_viewing') }}</CivicChip></p>
            <p v-else><CivicChip tone="ok" icon="shield">{{ t('c_civic_frame.bc_member') }}</CivicChip></p>
            <p v-if="board" class="civ-note frame-card-foot">
                {{ t('c_elections.board.members_label', 'Board members:') }}
                <template v-for="(member, i) in board.members" :key="i">
                    <template v-if="i > 0"> · </template>{{ member.name }}
                </template>
            </p>
            <label v-if="boards.length > 1" class="field frame-card-foot bc-picker">
                <span class="field-label">{{ t('c_elections.board.board_label', 'Board') }}</span>
                <select id="board-picker" class="select" :value="board?.id" @change="switchBoard">
                    <option v-for="b in boards" :key="b.id" :value="b.id">
                        {{ b.jurisdiction_name }}{{ b.is_bootstrap ? t('c_elections.board.bootstrap_suffix', ' (bootstrap)') : '' }}
                    </option>
                </select>
            </label>
            <dl class="civ-stats frame-card-foot">
                <div><dt>{{ t('c_elections.board.stat_elections', 'elections under administration') }}</dt><dd>{{ stats.electionsAdministered }}</dd></div>
                <div><dt>{{ t('c_elections.board.stat_validations', 'validations pending') }}</dt><dd>{{ stats.validationsPending }}</dd></div>
                <div><dt>{{ t('c_elections.board.stat_countbacks', 'countbacks running') }}</dt><dd>{{ stats.countbacksRunning }}</dd></div>
                <div><dt>{{ t('c_elections.board.stat_audits_due', 'petition audits due') }}</dt><dd>{{ stats.petitionAuditsDue }}</dd></div>
            </dl>
        </FrameCard>

        <!-- ======================================= scheduling ============ -->
        <FormCard
            v-if="schedulable.length && formMeta('F-ELB-001')"
            :form="formMeta('F-ELB-001')"
            :inertia-form="schedForm"
            :submit-label="t('c_elections.board.issue_order', 'Issue scheduling order')"
            :processing-label="t('c_elections.board.issuing', 'Issuing…')"
            :disabled="!can_act"
            @submit="submitSchedule"
        >
            <div class="civ-split">
                <div>
                    <Field :label="t('c_elections.board.election_label', 'Election')" :error="schedForm.errors.election_id">
                        <template #control="{ id }">
                            <select :id="id" v-model="schedForm.election_id" class="select">
                                <option v-for="e in schedulable" :key="e.election_id" :value="e.election_id">{{ e.label }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field
                        :label="t('c_elections.board.finalist_cutoff', 'Finalist cutoff')"
                        :hint="selectedElection
                            ? t('c_civic_frame.bc_cutoff_hint_sel', { races: selectedElection.races.map((r) => t('c_civic_frame.bc_race_finalists', { race: r.label, n: r.finalist_count })).join(' · ') })
                            : t('c_civic_frame.bc_cutoff_hint')"
                        :error="schedForm.errors.finalist_cutoff_at"
                    >
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="schedForm.finalist_cutoff_at" class="field-input" type="datetime-local" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>
                <div>
                    <Field :label="t('c_elections.board.ranked_opens', 'Ranked window opens')" :error="schedForm.errors.ranked_opens_at">
                        <template #control="{ id }">
                            <input :id="id" v-model="schedForm.ranked_opens_at" class="field-input" type="datetime-local" />
                        </template>
                    </Field>
                    <Field
                        :label="t('c_elections.board.ranked_closes', 'Ranked window closes')"
                        :hint="t('c_elections.board.ranked_closes_hint', 'Entered and stored as UTC. The engine validates window ordering and phase lengths.')"
                        :error="schedForm.errors.ranked_closes_at || schedForm.errors.constitution"
                    >
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="schedForm.ranked_closes_at" class="field-input" type="datetime-local" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>
            </div>
        </FormCard>

        <!-- ======================================= validation queue ====== -->
        <FrameCard :title="t('c_elections.board.queue_title', 'Validation queue')">
            <p class="civ-note">{{ t('c_elections.board.queue_body', 'Residency association is the only permissible check. A rejection is appealable in court.') }}</p>
            <ul v-if="queueRows.length" class="frame-list frame-card-foot" :aria-label="t('c_elections.board.queue_caption', 'Pending candidacy registrations')">
                <li v-for="row in queueRows" :key="row.candidacy_id" class="frame-row bc-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.name }}</span>
                        <span class="frame-row-s">{{ row.office }}</span>
                        <span class="bc-chips">
                            <CivicChip v-if="row.residency.found" tone="ok" icon="check">{{ t('c_civic_frame.bc_res_found') }}</CivicChip>
                            <CivicChip v-else tone="bad" icon="alert-triangle">{{ t('c_elections.board.res_not_found', 'not found in jurisdiction') }}</CivicChip>
                            <CivicChip v-if="row.residency.duplicate" tone="warn" icon="copy">{{ t('c_civic_frame.bc_res_dup') }}</CivicChip>
                        </span>
                    </span>
                    <span class="frame-row-end bc-end">
                        <CivicChip v-if="row.decision === 'validate'" tone="ok" icon="check">{{ t('c_elections.board.dec_validated', 'validated · in approval pool') }}</CivicChip>
                        <template v-else-if="row.decision === 'reject'">
                            <CivicChip tone="bad" icon="x">{{ t('c_civic_frame.bc_rejected') }}</CivicChip>
                            <Link href="/judiciary/docket" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.bc_court') }}</Link>
                        </template>
                        <template v-else>
                            <Btn variant="secondary" size="sm" :disabled="!can_act || !!decideBusy[row.candidacy_id]" @click="decide(row, 'validate')">{{ t('c_elections.board.validate_btn', 'Validate') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="!can_act || !!decideBusy[row.candidacy_id]" @click="decide(row, 'reject')">{{ t('c_elections.board.reject_btn', 'Reject') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="list-checks" :title="t('c_elections.board.queue_empty', 'No registrations awaiting validation.')" />
        </FrameCard>

        <!-- Lane GF6-B: the guided flow of the board's checks and certification. -->
        <FlowLaunchCards surface="elections.board" :subject="board?.id ? 'election_board:' + board.id : ''" :level="3" />

        <!-- ======================================= certification ========= -->
        <FrameCard :title="t('c_elections.board.cert_title', 'Certification')">
            <p class="civ-note">{{ t('c_civic_frame.bc_cert_body') }}</p>
            <ul v-if="certifiable.length" class="frame-list frame-card-foot">
                <li v-for="row in certifiable" :key="row.election_id" class="frame-row bc-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.label }}</span>
                        <span class="frame-row-s">
                            {{ t('c_elections.board.cert_summary', '{r} round · {s} seats | {r} rounds · {s} seats', { named: { r: row.rounds, count: row.rounds, s: row.seats } }) }} ·
                            {{ row.tabulation_complete ? t('c_elections.board.tab_complete', 'tabulation complete') : t('c_elections.board.tab_progress', 'tabulation in progress') }}
                        </span>
                        <span class="bc-chips">
                            <CivicChip v-if="row.certified" tone="ok" icon="check">{{ t('c_elections.board.certified_badge', 'Certified: winners granted roles') }}</CivicChip>
                            <CivicChip v-if="row.recount.ordered" tone="warn" icon="refresh-cw">{{ t('c_civic_frame.bc_recount_open') }}</CivicChip>
                        </span>
                        <div v-if="recountFor === row.election_id" class="field bc-cause">
                            <label class="field-label" :for="`cause-${row.election_id}`">{{ t('c_elections.board.recount_cause_label', 'Cause for the audit re-run (required)') }}</label>
                            <textarea :id="`cause-${row.election_id}`" v-model="recountCause" class="field-input" rows="2"></textarea>
                            <span class="field-hint">{{ t('c_elections.board.recount_cause_hint', 'The engine rejects an order without a stated cause.') }}</span>
                            <div class="civ-actions bc-cause-actions">
                                <Btn variant="danger" size="sm" :disabled="!can_act || !recountCause.trim() || !!certBusy[row.election_id]" @click="orderRecount(row.election_id)">{{ t('c_elections.board.recount_confirm', 'Confirm recount order') }}</Btn>
                                <Btn variant="ghost" size="sm" @click="recountFor = null; recountCause = ''">{{ t('c_elections.board.cancel', 'Cancel') }}</Btn>
                            </div>
                        </div>
                    </span>
                    <span class="frame-row-end bc-end">
                        <Link :href="`/elections/${row.election_id}/results`" class="btn btn--secondary btn--sm">{{ t('c_elections.board.review_record', 'Review the count record') }}</Link>
                        <Btn v-if="!row.certified" variant="primary" size="sm" :disabled="!can_act || !row.tabulation_complete || !!certBusy[row.election_id]" @click="certify(row.election_id)">{{ t('c_elections.board.certify_results', 'Certify results') }}</Btn>
                        <Btn v-else-if="!row.recount.ordered && recountFor !== row.election_id" variant="danger" size="sm" :disabled="!can_act" @click="recountFor = row.election_id">{{ t('c_elections.board.order_recount', 'Order recount') }}</Btn>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="bar-chart" :title="t('c_elections.board.cert_empty', 'Nothing awaiting certification. Counts appear here the moment a ranked window closes.')" />
            <p v-if="certifiable.length" class="civ-note frame-card-foot">{{ t('c_civic_frame.bc_recount_note') }}</p>
        </FrameCard>

        <!-- ======================================= district oversight ==== -->
        <FrameCard :title="t('c_elections.board.district_title', 'District-map oversight')" more="/legislatures" :more-label="t('c_elections.board.open_leg_browser', 'Open the legislature browser')">
            <ul v-if="districtOversight.length" class="frame-list" :aria-label="t('c_elections.board.district_caption', 'District map plans under oversight')">
                <li v-for="row in districtOversight" :key="row.map_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.name }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.bc_districts', { n: row.district_count, seats: row.seat_string }) }}</span>
                    </span>
                    <CivicChip v-if="row.status === 'active'" tone="ok" icon="check">{{ t('c_civic_frame.bc_map_active') }}</CivicChip>
                    <CivicChip v-else-if="row.status === 'draft'" tone="info" icon="map">{{ t('c_civic_frame.bc_map_draft') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="minus">{{ t('c_civic_frame.bc_map_archived') }}</CivicChip>
                </li>
            </ul>
            <EmptyState v-else icon="map" :title="t('c_civic_frame.bc_no_maps')" :body="t('c_civic_frame.bc_no_maps_body')" />
        </FrameCard>

        <!-- ======================================= signature audit ======= -->
        <FrameCard :title="t('c_elections.board.sig_title', 'Signature audit')">
            <ul v-if="petitionAudits.length" class="frame-list">
                <li v-for="row in petitionAudits" :key="row.petition_id" class="frame-row bc-row">
                    <span class="frame-row-main">
                        <a :href="row.href" class="frame-row-t">{{ row.title }}</a>
                        <span class="frame-row-s">{{ t('c_elections.board.sig_counts', '{live} live signature · threshold {threshold} | {live} live signatures · threshold {threshold}', { named: { live: localeFmt.number(row.signatures), count: localeFmt.number(row.signatures), threshold: localeFmt.number(row.threshold_count) } }) }}</span>
                        <span v-if="row.result" class="frame-row-s">
                            {{ t('c_elections.board.sig_result', '{valid} of {checked} valid ({pct}%)', { named: { valid: localeFmt.number(row.result.valid), checked: localeFmt.number(row.result.checked), pct: writtenText(row.result.pct_valid) } }) }} ·
                            {{ row.result.still_above ? t('c_elections.board.still_above', 'still above threshold') : t('c_civic_frame.bc_below') }}
                        </span>
                    </span>
                    <span class="frame-row-end bc-end">
                        <CivicChip :tone="row.due ? 'warn' : row.result?.still_above ? 'ok' : row.result ? 'bad' : 'info'">{{ words.petition(row.state) }}</CivicChip>
                        <Btn v-if="row.due" variant="primary" size="sm" :disabled="!can_act || auditingPetition === row.petition_id" @click="runPetitionAudit(row)">{{ t('c_civic_frame.bc_run_audit') }}</Btn>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="t('c_elections.board.sig_empty', 'No petitions at threshold.')" />
        </FrameCard>

        <!-- ======================================= vacancies ============= -->
        <FrameCard :title="t('c_elections.board.vac_title', 'Vacancies')">
            <ul v-if="vacancies.length" class="frame-list">
                <li v-for="vacancy in vacancies" :key="vacancy.vacancy_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ vacancy.label }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.bc_vac_note') }}</span>
                    </span>
                    <span class="frame-row-end bc-end">
                        <CivicChip :tone="vacancy.status === 'filled' ? 'ok' : vacancy.status === 'countback_failed' ? 'bad' : 'warn'">{{ words.vacancy(vacancy.status) }}</CivicChip>
                        <Link :href="`/vacancies/${vacancy.vacancy_id}`" class="btn btn--secondary btn--sm">{{ t('c_elections.board.open_countback', 'Open the countback view') }}</Link>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="users" :title="t('c_elections.board.vac_empty', 'No vacancies. Every seat in the jurisdiction is held.')" />
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.bc-row { align-items: flex-start; flex-wrap: wrap; }
.bc-end { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.bc-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block-start: var(--space-1); }
.bc-picker { max-inline-size: 28rem; }
.bc-cause { margin-block-start: var(--space-2); }
.bc-cause-actions { margin-block-start: var(--space-2); }
</style>

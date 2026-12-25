<script setup>
/**
 * Judiciary/CaseDetail — the public record of one case, in the one frame (lane R4c).
 *
 * Where the case stands: its path as one step line, filing to opinion, with the
 * appeal as the last step while a party may still ask for one. The content of
 * the current stage follows (the judges and their conflict screening, the
 * motions, the evidence, the jury draw, the closed deliberation rooms, the
 * judgement, the opinion), then the appeal, then the court's own controls.
 *
 * Everyone reads the record. The court's controls render only for the court
 * (`can.orderCourt`) and are disabled, not hidden, at a state where the act is
 * not legal; the engine re-asserts the edge on every filing. The appeal control
 * renders for every reader of a decided case and is disabled with a reason for
 * anyone who is not a party. What each reader sees is what the server sends.
 * In a demo world the step line can be previewed with Back and Next; the record
 * itself never changes from here.
 *
 * `panel.panelSize` / `panel.isFullCourt` are engine snapshots, passed straight
 * to PanelTable, never recomputed here.
 */
import { computed, ref, watchEffect } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import PanelTable from '@/Components/Judiciary/PanelTable.vue';
import FilingFiles from '@/Components/Judiciary/FilingFiles.vue';
// Lane GF4: the guided hearing, for a judge of this court (resources/flows/court-hearing.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { useDemoMode } from '@/composables/useDemoMode';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    /** §B.3 case block — see CaseController::caseProps. */
    case: { type: Object, required: true },
    /** Case ESM (config/cga/state_machines.php 'case'). */
    machine: { type: Array, default: () => [] },
    /** [{ index, title }] — the 10 ordinal lifecycle stages. */
    stages: { type: Array, default: () => [] },
    /** STAGE_STATE: 1-based stage → ESM state (server-authored). */
    stageStateMap: { type: Array, default: () => [] },
    /** PanelTable props (engine snapshots) — null until the case is paneled. */
    panel: { type: Object, default: null },
    /** [{ title, filed_by, ruling, ruling_reason }] — the motions docket. */
    motions: { type: Array, default: () => [] },
    /** [{ title, filed_by, ruling, ruling_reason }] — the evidence docket. */
    evidence: { type: Array, default: () => [] },
    /** Work row W-0936: [{ id, title, filed_by, attachments }] — the briefs of the case, each with its file. */
    briefs: { type: Array, default: () => [] },
    /** { drawn, jurors, alternates, pool_size, pool_label, seed_audit_href } | null. */
    jury: { type: Object, default: null },
    /** Ruling 2026-12-19: { by_jury, size, cast, votes:[{ judge, is_presiding, outcome, reason }], on_panel, has_voted, can_vote }. */
    /** Ruling 2026-12-19: [{ id, title, body }]: the testimony the court recorded in the hearing. */
    testimony: { type: Array, default: () => [] },
    /** Ruling 2026-12-19: { joined, pending, can_request, can_invite, options }: the advocates of the case. */
    advocates: { type: Object, default: () => ({ joined: [], pending: [], can_request: false, can_invite: false, options: [] }) },
    judgment: { type: Object, default: () => ({ by_jury: false, size: 0, cast: 0, votes: [], on_panel: false, has_voted: false, can_vote: false }) },
    /** Ruling 2026-12-19, typed: { takes_claim, can_file, waiting, claims:[{ id, status, reason, filed_by, filed_as, filed_at, decided_at, votes_for, votes_against, cast, size, has_voted, can_vote }] }: the double jeopardy claims on the case. */
    jeopardy: { type: Object, default: () => ({ takes_claim: false, can_file: false, waiting: false, claims: [] }) },
    can: { type: Object, default: () => ({ orderCourt: false }) },
    /* Lane court-paths: { type:'executive_order'|'organization', label, title, status, in_force, struck_at, href } | null. */
    subject: { type: Object, default: null },
});

const page = usePage();
const { t } = useI18n();
/* Demo-mode worlds get the playable Back/Advance cursor (D6, §10 item 4 —
   world-keyed via instance.sandbox, never build-keyed). Display-only either
   way: the cursor previews stages; the record still never POSTs from here. */
const { isDemoMode } = useDemoMode();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const surfaceForm = (id) => props.surface.forms.find((f) => f.id === id) ?? null;

/* `case` is a reserved JS word — template expressions cannot dereference the
   prop directly, so alias it. The PROP stays named `case` (the parent passes
   it, and CaseLifecycle's contract names it `case`). */
const kase = computed(() => props.case);

const isCriminal = computed(() => props.case.kind_raw === 'criminal');
const isFullCourt = computed(() => Boolean(props.panel?.isFullCourt));

/* The court's next action by live status — the form renders where the engine
   will accept it (the same posture the chamber's first-sessions checklist
   takes). The engine re-asserts the legal ESM edge on every POST. */
const state = computed(() => props.case.current_state);
const canAccept = computed(() => props.can.orderCourt && state.value === 'filed');
const canOrderJury = computed(
    () => props.can.orderCourt && state.value === 'paneled' && props.case.jury_entitled && !props.jury,
);
const canSentence = computed(() => props.can.orderCourt && ['decided', 'sentenced'].includes(state.value));
const canWarrant = computed(
    () => props.can.orderCourt && ['accepted', 'paneled', 'jury_empaneled', 'heard', 'decided', 'sentenced'].includes(state.value),
);
const canOpine = computed(() => props.can.orderCourt && ['decided', 'sentenced'].includes(state.value));
const hasCourtAction = computed(
    () => canAccept.value || canOrderJury.value || canSentence.value || canWarrant.value || canOpine.value,
);

/* IO-1 lifecycle controls (operator ruling 2026-09-13). These render whenever
   the viewer is the court (`orderCourt`) and are DISABLED, not hidden, at the
   wrong state — the engine re-asserts the legal ESM edge on every POST. A
   non-court viewer never sees them. */
const isCourt = computed(() => props.can.orderCourt);
/* Ruling 2026-12-19: a judge on the panel of the case files its orders and its rulings. */
const onPanel = computed(() => props.judgment.on_panel === true);
const canAdvanceHearing = computed(() => isCourt.value && onPanel.value && ['paneled', 'jury_empaneled'].includes(state.value));
const canDeliberate = computed(() => isCourt.value && onPanel.value && state.value === 'heard');
const canRecordVerdict = computed(() => isCourt.value && state.value === 'deliberation');
const canDismiss = computed(() => isCourt.value && ['filed', 'accepted'].includes(state.value));
const canRecordTestimony = computed(() => isCourt.value && onPanel.value && state.value === 'heard');
const canRuleFilings = computed(() => isCourt.value && onPanel.value && ['accepted', 'paneled', 'jury_empaneled', 'heard'].includes(state.value));

/* The kind/severity header badge tone (mockup case-detail.html header). */
const SEVERITY_TONE = {
    Minor: 'muted',
    Moderate: 'info',
    Serious: 'warn',
    'Major constitutional question': 'bad',
};
const severityTone = computed(() => {
    const base = (props.case.severity ?? '').replace(' (claimed)', '');
    return SEVERITY_TONE[base] ?? 'muted';
});

const RULING_TONE = {
    granted: 'ok',
    admitted: 'ok',
    denied: 'bad',
    excluded: 'bad',
};
const RULING_LABEL = computed(() => ({
    granted: t('c_institutions.case_detail.ruling_granted', 'Granted'),
    denied: t('c_institutions.case_detail.ruling_denied', 'Denied'),
    admitted: t('c_institutions.case_detail.ruling_admitted', 'Admitted'),
    excluded: t('c_institutions.case_detail.ruling_excluded', 'Excluded'),
}));

/* ------------------------------------------- where the case stands ----- */
/* The live record's stage drives the page. In a demo world, Back and Next
   preview the same stage list; the record never changes from here. */
const cursor = ref(props.case.current_stage);
watchEffect(() => { cursor.value = props.case.current_stage; });
const activeStage = computed(() => (isDemoMode.value ? cursor.value : props.case.current_stage));
const isDemo = computed(() => Boolean(isDemoMode.value));
function previewBack() { if (cursor.value > 1) cursor.value -= 1; }
function previewNext() { if (cursor.value < props.stages.length) cursor.value += 1; }

/* The path as one step line, filing to opinion; the appeal is the last step
   while a party may still ask for one. */
/* Ruling 2026-12-19: a closed case can be appealed, so its step line keeps the appeal step
   until the time to appeal has ended (the setting appeal_period_days; no limit by default). */
const appealPeriod = computed(() => props.case.appeal_period ?? { days: null, last_day: null, ended: false });
const showAppealStep = computed(() => !props.case.is_appeal && state.value !== 'dismissed' && !appealPeriod.value.ended);
const caseSteps = computed(() => {
    const rows = props.stages.map((s) => ({ key: String(s.index), label: s.title }));
    if (showAppealStep.value) rows.push({ key: 'appeal', label: t('c_civic_courts.cp_appeal') });
    return rows;
});
const stepCurrent = computed(() => (['appealed', 'closed', 'verdict_stands'].includes(state.value) && showAppealStep.value && !isDemo.value ? 'appeal' : String(activeStage.value)));
/* Row W-1009: a case whose appeal ended with the verdict in force is finished. */
const stepFinished = computed(() => ((state.value === 'closed' && !showAppealStep.value) || state.value === 'verdict_stands') && !isDemo.value);
const stageTitle = computed(() => props.stages.find((s) => s.index === activeStage.value)?.title ?? '');

/* The case state as a chip with a word and a shape. */
const CASE_STATE = {
    filed: ['muted', 'file-text', () => t('c_civic_courts.cs_filed')],
    accepted: ['info', 'check', () => t('c_civic_courts.cs_accepted')],
    paneled: ['info', 'users', () => t('c_civic_courts.cs_paneled')],
    jury_empaneled: ['info', 'users', () => t('c_civic_courts.cs_jury_empaneled')],
    heard: ['info', 'scale', () => t('c_civic_courts.cs_heard')],
    deliberation: ['info', 'lock', () => t('c_civic_courts.cs_deliberation')],
    decided: ['warn', 'scale', () => t('c_civic_courts.cs_decided')],
    sentenced: ['warn', 'scale', () => t('c_civic_courts.cs_sentenced')],
    closed: ['ok', 'check', () => t('c_civic_courts.cs_closed')],
    dismissed: ['muted', 'x', () => t('c_civic_courts.cs_dismissed')],
    appealed: ['warn', 'flag', () => t('c_civic_courts.cs_appealed')],
    verdict_stands: ['ok', 'scale', () => t('c_civic_courts.cs_verdict_stands')],
};
function caseState(s) {
    const e = CASE_STATE[s];
    return e ? { tone: e[0], icon: e[1], text: e[2]() } : { tone: 'muted', icon: 'minus', text: t('c_civic_frame.stage_unknown') };
}
const stateChip = computed(() => caseState(state.value));
function longDate(value) {
    if (!value) return '';
    try { return new Intl.DateTimeFormat(page.props.locale ?? undefined, { dateStyle: 'long' }).format(new Date(value)); } catch { return value; }
}

/* ---------------------------------------------- court action forms ----- */
const acceptForm = useForm({ court_severity: 'serious', jury_waived: false });
function submitAccept() {
    acceptForm.post(`/cases/${props.case.id}/acceptance`, { preserveScroll: true });
}

const juryForm = useForm({ seats: 12, alternates: 2 });
function submitJury() {
    juryForm.post(`/cases/${props.case.id}/jury-orders`, { preserveScroll: true });
}

/* IO-2 — on an appeal case the opinion also records the appellate outcome
   (civil affirm/reverse/remand, criminal affirm/vacate). `appeal_outcomes` is
   the server's lawful list for this case's kind; empty on a first-instance case. */
const isAppeal = computed(() => Boolean(props.case.is_appeal));
const appealOutcomes = computed(() => props.case.appeal_outcomes ?? []);
const APPEAL_OUTCOME_LABEL = computed(() => ({
    affirm: t('c_institutions.case_detail.outcome_affirm', 'Affirm the judgement'),
    reverse: t('c_institutions.case_detail.outcome_reverse', 'Reverse the judgement'),
    remand: t('c_institutions.case_detail.outcome_remand', 'Remand for further proceedings'),
    vacate: t('c_institutions.case_detail.outcome_vacate', 'Vacate the conviction (the accused is acquitted)'),
}));
const opinionForm = useForm({
    kind: 'majority',
    title: '',
    body: '',
    appeal_outcome: isAppeal.value ? appealOutcomes.value[0] ?? '' : '',
});
function submitOpinion() {
    opinionForm.post(`/cases/${props.case.id}/opinions`, {
        preserveScroll: true,
        onSuccess: () => opinionForm.reset('title', 'body'),
    });
}

const sentenceForm = useForm({ terms: '' });
function submitSentence() {
    sentenceForm.post(`/cases/${props.case.id}/sentencing`, {
        preserveScroll: true,
        onSuccess: () => sentenceForm.reset('terms'),
    });
}

const warrantForm = useForm({ kind: 'arrest', stated_reason: '', max_hold_duration_hours: 72 });
function submitWarrant() {
    warrantForm.post(`/cases/${props.case.id}/warrants`, {
        preserveScroll: true,
        onSuccess: () => warrantForm.reset('stated_reason'),
    });
}

/* ---------------------------------- IO-1 lifecycle controls ------------ */
const hearingForm = useForm({});
function submitHearing() {
    hearingForm.post(`/cases/${props.case.id}/hearing`, { preserveScroll: true });
}

/* Row W-1007: in a jury case the judge may give the jury a time to vote, in days. */
const deliberationForm = useForm({ jury_vote_days: '' });
function submitDeliberation() {
    deliberationForm.post(`/cases/${props.case.id}/deliberation`, { preserveScroll: true });
}

const dismissForm = useForm({ reason: '' });
function submitDismiss() {
    dismissForm.post(`/cases/${props.case.id}/dismissal`, {
        preserveScroll: true,
        onSuccess: () => dismissForm.reset('reason'),
    });
}

/* ---------------------------------- IO-2 appeal (F-IND-027) ------------ */
/* A party to a decided/sentenced judgement may appeal. The control renders on
   a decided/sentenced original and is DISABLED (not hidden) with a status
   reason when the viewer is not a party. An appealed original shows its appeal
   link(s); an appeal case shows a link back to the original + the en-banc note. */
const canAppeal = computed(() => Boolean(props.can.appeal));
/* Ruling 2026-12-19: a closed case can be appealed too. */
const isDecidedOrSentenced = computed(() => ['decided', 'sentenced', 'closed'].includes(state.value));
const showAppealFiling = computed(() => !isAppeal.value && isDecidedOrSentenced.value);
const appealReason = computed(() => {
    if (appealPeriod.value.ended) return t('c_civic_courts.cd_appeal_ended', { date: longDate(appealPeriod.value.last_day), days: appealPeriod.value.days, count: appealPeriod.value.days });
    return canAppeal.value ? '' : t('c_institutions.case_detail.appeal_reason', 'Only a party to this case may appeal this judgement.');
});
const appealLinks = computed(() => props.case.appeals ?? []);
const APPEAL_OUTCOME_BADGE = computed(() => ({
    affirm: t('c_institutions.case_detail.badge_affirm', 'Affirmed'),
    reverse: t('c_institutions.case_detail.badge_reverse', 'Reversed'),
    remand: t('c_institutions.case_detail.badge_remand', 'Remanded'),
    vacate: t('c_institutions.case_detail.badge_vacate', 'Vacated, acquitted'),
}));
const appealForm = useForm({ grounds: '', statement: '' });
function submitAppeal() {
    appealForm.post(`/cases/${props.case.id}/appeals`, {
        preserveScroll: true,
        onSuccess: () => appealForm.reset('grounds', 'statement'),
    });
}

/* Ruling 2026-12-19: each judge of the panel files one vote on the judgment
   (F-JDG-015). The app counts the votes; nobody types a count. Outcomes are
   keyed on the case kind. A case with a jury is decided by its jurors. */
const outcomeOptions = computed(() => (isCriminal.value
    ? [
        { value: 'guilty', label: t('c_institutions.case_detail.verdict_guilty', 'Guilty') },
        { value: 'not_guilty', label: t('c_institutions.case_detail.verdict_not_guilty', 'Not guilty') },
    ]
    : [
        { value: 'liable', label: t('c_institutions.case_detail.verdict_liable', 'Liable') },
        { value: 'not_liable', label: t('c_institutions.case_detail.verdict_not_liable', 'Not liable') },
        { value: 'for_petitioner', label: t('c_institutions.case_detail.verdict_for_petitioner', 'For the petitioner') },
        { value: 'for_respondent', label: t('c_institutions.case_detail.verdict_for_respondent', 'For the respondent') },
        { value: 'dismissed', label: t('c_institutions.case_detail.verdict_dismissed', 'Dismissed') },
    ]));
const verdictForm = useForm({
    outcome: isCriminal.value ? 'guilty' : 'liable',
    summary: '',
});
const outcomeLabel = (value) => outcomeOptions.value.find((o) => o.value === value)?.label ?? value;
function submitVerdict() {
    verdictForm.post(`/cases/${props.case.id}/verdict`, {
        preserveScroll: true,
        onSuccess: () => verdictForm.reset('summary'),
    });
}

/* Testimony (ruling 2026-12-19): a judge of the panel files what a witness said in the hearing. */
const testimonyForm = useForm({ witness_name: '', body: '' });
function submitTestimony() {
    testimonyForm.post(`/cases/${props.case.id}/testimony`, { preserveScroll: true, onSuccess: () => testimonyForm.reset() });
}

/* The jury (ruling 2026-12-19): a judge of the panel clears or excuses each juror and seats the jury. */
const juryBusy = ref(false);
const juryError = ref('');
function juryAct(data) {
    if (juryBusy.value) {
        return;
    }
    router.post(`/cases/${props.case.id}/jury-seating`, data, {
        preserveScroll: true,
        onStart: () => { juryBusy.value = true; juryError.value = ''; },
        onFinish: () => { juryBusy.value = false; },
        onError: (errors) => { juryError.value = Object.values(errors)[0] || t('c_civic_courts.cd_adv_error'); },
    });
}

/* The judge tools for a jury that does not agree (ruling 2026-12-19, typed; F-JDG-018):
   more time, a new jury, or the end of the trial with no verdict. */
const jurySplit = computed(() => Boolean(props.jury?.split));
/* Row W-1007: the three orders also cover a juror who has not voted after the time the judge set.
   `not_agreed` is true for votes that differ and for that juror. With no time set, a judge of the
   panel sets the first time with the order for more time. */
const juryNotAgreed = computed(() => Boolean(props.jury?.not_agreed));
const jurySilent = computed(() => juryNotAgreed.value && !jurySplit.value);
const juryCanSetTime = computed(() => Boolean(props.jury?.can_set_time));
const juryOrderBusy = ref(false);
const juryOrderError = ref('');
const juryOrderReason = ref('');
const juryOrderDays = ref('');
function juryOrder(action) {
    if (juryOrderBusy.value) {
        return;
    }
    const data = { action, reason: juryOrderReason.value };
    if (action === 'more_time' && String(juryOrderDays.value).trim() !== '') {
        data.jury_vote_days = juryOrderDays.value;
    }
    router.post(`/cases/${props.case.id}/jury-disagreement`, data, {
        preserveScroll: true,
        onStart: () => { juryOrderBusy.value = true; juryOrderError.value = ''; },
        onFinish: () => { juryOrderBusy.value = false; },
        onSuccess: () => { juryOrderReason.value = ''; juryOrderDays.value = ''; },
        onError: (errors) => { juryOrderError.value = Object.values(errors)[0] || t('c_civic_courts.cd_adv_error'); },
    });
}

/* A double jeopardy claim (ruling 2026-12-19, typed): a party or a joined advocate files it
   (F-IND-029); each judge of the panel votes on it (F-JDG-019). */
const jeopardyBusy = ref(false);
const jeopardyError = ref('');
const jeopardyReason = ref('');
const jeopardyVoteReason = ref('');
const JEOPARDY_STATE = {
    pending: ['warn', 'clock', () => t('c_civic_courts.cd_djc_pending')],
    sustained: ['ok', 'check', () => t('c_civic_courts.cd_djc_sustained')],
    refused: ['muted', 'x', () => t('c_civic_courts.cd_djc_refused')],
};
function jeopardyState(s) {
    const e = JEOPARDY_STATE[s];
    return e ? { tone: e[0], icon: e[1], text: e[2]() } : { tone: 'muted', icon: 'minus', text: t('c_civic_frame.stage_unknown') };
}
function jeopardyPost(path, data, done) {
    if (jeopardyBusy.value) {
        return;
    }
    router.post(`/cases/${props.case.id}/${path}`, data, {
        preserveScroll: true,
        onStart: () => { jeopardyBusy.value = true; jeopardyError.value = ''; },
        onFinish: () => { jeopardyBusy.value = false; },
        onSuccess: done,
        onError: (errors) => { jeopardyError.value = Object.values(errors)[0] || t('c_civic_courts.cd_adv_error'); },
    });
}
function fileJeopardyClaim() {
    jeopardyPost('double-jeopardy-claims', { reason: jeopardyReason.value }, () => { jeopardyReason.value = ''; });
}
function voteJeopardyClaim(claim, decision) {
    jeopardyPost('double-jeopardy-votes', { claim_id: claim.id, decision, reason: jeopardyVoteReason.value }, () => { jeopardyVoteReason.value = ''; });
}

/* The advocates of the case (ruling 2026-12-19): ask to join, invite, accept, decline. */
const advocateBusy = ref(false);
const advocateError = ref('');
const inviteChoice = ref(props.advocates.options[0]?.id ?? '');
function advocateAct(data) {
    if (advocateBusy.value) {
        return;
    }
    router.post(`/cases/${props.case.id}/advocates`, data, {
        preserveScroll: true,
        onStart: () => { advocateBusy.value = true; advocateError.value = ''; },
        onFinish: () => { advocateBusy.value = false; },
        onError: (errors) => { advocateError.value = Object.values(errors)[0] || t('c_civic_courts.cd_adv_error'); },
    });
}

/* Motion / evidence rulings (F-JDG-014) — a single inline draft, targeted at
   the row being ruled (JudicialNominations' router.post pattern). */
const rulingRow = ref(null);
const rulingChoice = ref('granted');
const rulingReason = ref('');
const rulingBusy = ref(false);
const rulingError = ref('');
const rulingNotice = ref('');
/* Lane court-paths: on an executive order review, a granted motion may suspend or restore the order. */
const rulingOrderEffect = ref('');
function openRuling(row, kind) {
    rulingRow.value = { key: `${kind}:${row.id ?? row.title}`, id: row.id ?? null, kind };
    rulingChoice.value = kind === 'evidence' ? 'admitted' : 'granted';
    rulingOrderEffect.value = '';
    rulingReason.value = '';
    rulingError.value = '';
    rulingNotice.value = '';
}
function submitRuling() {
    if (rulingBusy.value || !rulingRow.value || !rulingReason.value.trim()) {
        return;
    }
    router.post(
        `/cases/${props.case.id}/rulings`,
        {
            filing_kind: rulingRow.value.kind,
            references_filing_id: rulingRow.value.id,
            ruling: rulingChoice.value,
            ruling_reason: rulingReason.value.trim(),
            ...(rulingRow.value.kind === 'motion' && rulingChoice.value === 'granted' && rulingOrderEffect.value
                ? { order_effect: rulingOrderEffect.value }
                : {}),
        },
        {
            preserveScroll: true,
            onStart: () => { rulingBusy.value = true; rulingError.value = ''; rulingNotice.value = ''; },
            onFinish: () => { rulingBusy.value = false; },
            onError: (errors) => { rulingError.value = Object.values(errors)[0] || t('c_institutions.case_detail.ruling_error', 'The ruling could not be filed. Please retry.'); },
            onSuccess: () => { rulingNotice.value = t('c_institutions.case_detail.ruling_filed', 'Ruling filed to the docket.'); rulingRow.value = null; rulingReason.value = ''; },
        },
    );
}
</script>

<template>
    <CivicPage :surface="surface" :title="kase.title">
        <template #intro>{{ t('c_civic_courts.cd_intro') }}</template>
        <template #actions>
            <Link :href="'/rooms/court/' + kase.id" class="btn btn--primary">{{ t('c_rooms.open_court', 'Enter live courtroom') }}</Link>
            <Link :href="`/judiciaries/${kase.judiciary_id}/docket`" class="btn btn--ghost">{{ t('c_civic_courts.cd_docket') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.cd_about') }}</p>
        </template>

        <Banner v-if="constitutionError" tone="emergency" role="alert" :title="t('c_institutions.case_detail.rejected_title', 'The court action was rejected.')">
            {{ constitutionError }}
        </Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- ============================================ where it stands === -->
        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps :steps="caseSteps" :current="stepCurrent" :finished="stepFinished" :stopped="state === 'dismissed'" :label="t('c_civic_courts.cd_steps_label')" />
            <div v-if="isDemo" class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--ghost btn--sm" :disabled="cursor <= 1" @click="previewBack">{{ t('c_civic_courts.cd_preview_back') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" :disabled="cursor >= stages.length" @click="previewNext">{{ t('c_civic_courts.cd_preview_next') }}</button>
                <span class="cj-reason">{{ t('c_civic_courts.cd_preview_note') }}</span>
            </div>
            <p class="cj-chips frame-card-foot">
                <CivicChip :tone="stateChip.tone" :icon="stateChip.icon">{{ stateChip.text }}</CivicChip>
                <CivicChip tone="muted" icon="scale">{{ kase.kind }}</CivicChip>
                <CivicChip :tone="severityTone" icon="alert-triangle">{{ kase.severity }}</CivicChip>
                <CivicChip v-if="isFullCourt" tone="info" icon="users">{{ t('c_institutions.case_detail.full_court', 'Full court') }}</CivicChip>
                <CivicChip v-else-if="kase.jury_entitled" tone="info" icon="users">{{ t('c_institutions.case_detail.panel_jury', 'Panel + jury') }}</CivicChip>
            </p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_civic_courts.cd_docket_no') }}</dt>
                <dd data-no-i18n>{{ kase.docket_no }}</dd>
                <dt>{{ t('c_civic_courts.cd_court') }}</dt>
                <dd>{{ kase.court.name }}</dd>
                <template v-if="kase.filed_at">
                    <dt>{{ t('c_civic_courts.cd_filed') }}</dt>
                    <dd>{{ longDate(kase.filed_at) }}</dd>
                </template>
            </dl>
            <p v-if="kase.accusation" class="cj-prewrap frame-card-foot">{{ kase.accusation }}</p>
            <p class="civ-note frame-card-foot">
                {{ t('c_civic_courts.cd_panel_rule') }}
                <template v-if="isCriminal"> {{ t('c_civic_courts.cd_dj_note') }}</template>
            </p>
        </FrameCard>

        <!-- Lane court-paths: what this case is about, and its state now. -->
        <FrameCard v-if="subject" :title="subject.type === 'executive_order' ? t('c_personal.cpa_subject_order', 'The executive order under review') : t('c_personal.cpa_subject_org', 'The organization in this case')">
            <p>
                <Link :href="subject.href">{{ subject.label }}</Link>
                <span v-if="subject.type === 'executive_order' && subject.label !== subject.title"> {{ subject.title }}</span>
            </p>
            <p v-if="subject.type === 'executive_order'" class="civ-note">
                <template v-if="subject.struck_at">{{ t('c_personal.cpa_subject_struck', 'Struck by the court on {date}. It has no effect from that day.', { named: { date: subject.struck_at } }) }}</template>
                <template v-else-if="subject.in_force">{{ t('c_personal.cpa_subject_in_force', 'The order is in force while the court reviews it.') }}</template>
                <template v-else>{{ t('c_personal.cpa_subject_not_in_force', 'The order is not in force.') }}</template>
            </p>
            <p v-else class="civ-note">
                {{ subject.status === 'dissolved' ? t('c_personal.cpa_subject_org_dissolved', 'The organization is dissolved.') : t('c_personal.cpa_subject_org_active', 'The organization is still active. Only the panel can order its dissolution.') }}
            </p>
        </FrameCard>

        <!-- ============================================ this stage ======= -->
        <FrameCard :title="stageTitle ? t('c_civic_courts.cd_stage_title', { n: activeStage, total: stages.length, title: stageTitle }) : t('c_civic_courts.cd_stage_fallback')">
            <!-- Stage 3: the judges and their conflict screening (engine snapshots) -->
            <template v-if="activeStage === 3">
                <PanelTable v-if="panel" :seats="panel.seats" :severity="panel.severity" :panel-size="panel.panelSize" :is-full-court="panel.isFullCourt" :rule="panel.rule" />
                <!-- Ruling 2026-12-19 (panel-odd): a judge left the court after the panel formed -->
                <p v-if="panel && panel.open_reason" class="cj-reason" role="status" data-testid="panel-open-seat">{{ panel.open_reason }}</p>
                <EmptyState v-else icon="users" :title="t('c_civic_courts.cd_panel_pending')" :body="t('c_civic_courts.cd_panel_pending_body')" />
            </template>

            <!-- Stage 4: motions before the hearing -->
            <template v-else-if="activeStage === 4">
                <ul v-if="motions.length" class="frame-list" :aria-label="t('c_institutions.case_detail.motions_caption', 'Pre-trial motions and rulings')">
                    <li v-for="row in motions" :key="'m' + (row.id ?? row.title)" class="cj-block">
                        <div class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ row.title }}</span>
                                <span class="frame-row-s">{{ t('c_civic_courts.cd_filed_by', { who: row.filed_by }) }}</span>
                                <span v-if="row.ruling_reason" class="frame-row-s cj-measure">{{ row.ruling_reason }}</span>
                            </span>
                            <span class="frame-row-end">
                                <CivicChip v-if="row.ruling" :tone="RULING_TONE[row.ruling] ?? 'muted'" :icon="RULING_TONE[row.ruling] === 'ok' ? 'check' : 'x'">{{ RULING_LABEL[row.ruling] ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                                <CivicChip v-else tone="muted" icon="clock">{{ t('c_institutions.case_detail.pending', 'pending') }}</CivicChip>
                                <button
                                    v-if="canRuleFilings && !row.ruling && !row.ruled && (!rulingRow || rulingRow.key !== 'motion:' + (row.id ?? row.title))"
                                    type="button"
                                    class="btn btn--ghost btn--sm"
                                    @click="openRuling(row, 'motion')"
                                >{{ t('c_institutions.case_detail.rule_motion', 'Rule on this motion') }}</button>
                            </span>
                        </div>
                        <!-- The court rules on this motion (appends a follow-up) -->
                        <form v-if="canRuleFilings && !row.ruling && !row.ruled && rulingRow && rulingRow.key === 'motion:' + (row.id ?? row.title)" class="cj-form" :aria-busy="rulingBusy" @submit.prevent="submitRuling">
                            <label :for="'motion-ruling-' + (row.id ?? row.title)">{{ t('c_institutions.case_detail.ruling_label', 'Ruling') }}</label>
                            <select :id="'motion-ruling-' + (row.id ?? row.title)" v-model="rulingChoice" class="select">
                                <option value="granted">{{ t('c_institutions.case_detail.opt_grant', 'Grant') }}</option>
                                <option value="denied">{{ t('c_institutions.case_detail.opt_deny', 'Deny') }}</option>
                            </select>
                            <!-- Lane court-paths: a granted motion on an order review may suspend or restore the order. -->
                            <template v-if="subject?.type === 'executive_order' && rulingChoice === 'granted'">
                                <label :for="'motion-effect-' + (row.id ?? row.title)">{{ t('c_personal.cpa_order_effect', 'Effect on the order') }}</label>
                                <select :id="'motion-effect-' + (row.id ?? row.title)" v-model="rulingOrderEffect" class="select">
                                    <option value="">{{ t('c_personal.cpa_effect_none', 'No change') }}</option>
                                    <option value="suspend">{{ t('c_personal.cpa_effect_suspend', 'Suspend the order while the case is open') }}</option>
                                    <option value="restore">{{ t('c_personal.cpa_effect_restore', 'Restore the order') }}</option>
                                </select>
                            </template>
                            <label :for="'motion-reason-' + (row.id ?? row.title)">{{ t('c_institutions.case_detail.written_reason', 'Written reason') }}</label>
                            <textarea :id="'motion-reason-' + (row.id ?? row.title)" v-model="rulingReason" class="field-input" rows="3" required />
                            <div class="civ-actions">
                                <button type="submit" class="btn btn--primary btn--sm" :disabled="rulingBusy || !rulingReason.trim()">{{ t('c_institutions.case_detail.file_ruling', 'File ruling') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" @click="rulingRow = null">{{ t('c_personal.cpa_cancel', 'Cancel') }}</button>
                            </div>
                        </form>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_civic_courts.cd_no_motions')" :body="t('c_civic_courts.cd_no_motions_body')" />
                <p v-if="rulingNotice" role="status" class="civ-note frame-card-foot">{{ rulingNotice }}</p>
                <p v-if="rulingError" role="alert" class="frame-card-foot">{{ rulingError }}</p>
            </template>

            <!-- Stage 5: the evidence -->
            <template v-else-if="activeStage === 5">
                <ul v-if="evidence.length" class="frame-list" :aria-label="t('c_institutions.case_detail.evidence_caption', 'Exhibits with admissibility rulings')">
                    <li v-for="row in evidence" :key="'e' + (row.id ?? row.title)" class="cj-block">
                        <div class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ row.title }}</span>
                                <span class="frame-row-s">{{ t('c_civic_courts.cd_submitted_by', { who: row.filed_by }) }}</span>
                                <span v-if="row.ruling_reason" class="frame-row-s cj-measure">{{ row.ruling_reason }}</span>
                                <!-- W-0936: the photo or the file of this exhibit. -->
                                <FilingFiles :files="row.attachments ?? []" />
                            </span>
                            <span class="frame-row-end">
                                <CivicChip v-if="row.ruling" :tone="RULING_TONE[row.ruling] ?? 'muted'" :icon="RULING_TONE[row.ruling] === 'ok' ? 'check' : 'x'">{{ RULING_LABEL[row.ruling] ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                                <CivicChip v-else tone="muted" icon="clock">{{ t('c_institutions.case_detail.pending', 'pending') }}</CivicChip>
                                <button
                                    v-if="canRuleFilings && !row.ruling && !row.ruled && (!rulingRow || rulingRow.key !== 'evidence:' + (row.id ?? row.title))"
                                    type="button"
                                    class="btn btn--ghost btn--sm"
                                    @click="openRuling(row, 'evidence')"
                                >{{ t('c_institutions.case_detail.rule_admissibility', 'Rule on admissibility') }}</button>
                            </span>
                        </div>
                        <!-- The court rules on this exhibit -->
                        <form v-if="canRuleFilings && !row.ruling && !row.ruled && rulingRow && rulingRow.key === 'evidence:' + (row.id ?? row.title)" class="cj-form" :aria-busy="rulingBusy" @submit.prevent="submitRuling">
                            <label :for="'evidence-ruling-' + (row.id ?? row.title)">{{ t('c_institutions.case_detail.admissibility_label', 'Admissibility') }}</label>
                            <select :id="'evidence-ruling-' + (row.id ?? row.title)" v-model="rulingChoice" class="select">
                                <option value="admitted">{{ t('c_institutions.case_detail.opt_admit', 'Admit') }}</option>
                                <option value="excluded">{{ t('c_institutions.case_detail.opt_exclude', 'Exclude') }}</option>
                            </select>
                            <label :for="'evidence-reason-' + (row.id ?? row.title)">{{ t('c_institutions.case_detail.written_reason', 'Written reason') }}</label>
                            <textarea :id="'evidence-reason-' + (row.id ?? row.title)" v-model="rulingReason" class="field-input" rows="3" required />
                            <div class="civ-actions">
                                <button type="submit" class="btn btn--primary btn--sm" :disabled="rulingBusy || !rulingReason.trim()">{{ t('c_institutions.case_detail.file_ruling', 'File ruling') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" @click="rulingRow = null">{{ t('c_personal.cpa_cancel', 'Cancel') }}</button>
                            </div>
                        </form>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_civic_courts.cd_no_evidence')" :body="t('c_civic_courts.cd_no_evidence_body')" />
                <!-- W-0936: the briefs of the case, each with the file its advocate attached. -->
                <template v-if="briefs.length">
                    <h3 class="frame-card-foot">{{ t('c_civic_courts.ff_briefs') }}</h3>
                    <ul class="frame-list" :aria-label="t('c_civic_courts.ff_briefs')">
                        <li v-for="row in briefs" :key="'b' + (row.id ?? row.title)" class="cj-block">
                            <div class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ row.title }}</span>
                                    <span class="frame-row-s">{{ t('c_civic_courts.cd_submitted_by', { who: row.filed_by }) }}</span>
                                    <FilingFiles :files="row.attachments ?? []" />
                                </span>
                            </div>
                        </li>
                    </ul>
                </template>
                <p v-if="rulingNotice" role="status" class="civ-note frame-card-foot">{{ rulingNotice }}</p>
                <p v-if="rulingError" role="alert" class="frame-card-foot">{{ rulingError }}</p>
            </template>

            <!-- Stage 6: the jury draw -->
            <template v-else-if="activeStage === 6">
                <template v-if="jury">
                    <p class="cj-measure">{{ t('c_institutions.case_detail.jury_drawn_lead', { jurors: jury.jurors, count: jury.jurors, alternates: jury.alternates, pool: jury.pool_label }) }}</p>
                    <p class="civ-note">
                        {{ t('c_civic_courts.cd_jury_seed') }}
                        <Link :href="jury.seed_audit_href">{{ t('c_civic_courts.cd_check_draw') }}</Link>
                    </p>
                    <!-- Ruling 2026-12-19: a judge of the panel clears or excuses each juror and seats the jury -->
                    <p class="civ-note">{{ jury.status === 'voir_dire' ? t('c_civic_courts.cd_jury_screening') : t('c_civic_courts.cd_jury_seated', { n: jury.seated, cast: jury.votes_cast }) }}</p>
                    <template v-if="isCourt && jury.members && jury.members.length">
                        <ul class="frame-list">
                            <li v-for="m in jury.members" :key="m.id" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t" data-no-i18n>{{ m.name }}</span>
                                    <span class="frame-row-s">{{ t('c_civic_courts.cd_juror_' + m.seat_kind) }} · {{ t('c_civic_courts.cd_juror_status_' + m.status) }}</span>
                                </span>
                                <span v-if="onPanel && jury.status === 'voir_dire'" class="frame-row-end">
                                    <button v-if="m.status === 'screening'" type="button" class="btn btn--primary btn--sm" :disabled="juryBusy" @click="juryAct({ action: 'clear', member_id: m.id })">{{ t('c_civic_courts.cd_juror_clear') }}</button>
                                    <template v-if="['summoned', 'screening', 'cleared'].includes(m.status)">
                                        <button type="button" class="btn btn--ghost btn--sm" :disabled="juryBusy" @click="juryAct({ action: 'excuse', member_id: m.id, reason: 'conflict' })">{{ t('c_civic_courts.cd_juror_excuse_conflict') }}</button>
                                        <button type="button" class="btn btn--ghost btn--sm" :disabled="juryBusy" @click="juryAct({ action: 'excuse', member_id: m.id, reason: 'hardship' })">{{ t('c_civic_courts.cd_juror_excuse_hardship') }}</button>
                                    </template>
                                </span>
                            </li>
                        </ul>
                        <p v-if="onPanel && jury.status === 'voir_dire'" class="civ-actions frame-card-foot">
                            <button type="button" class="btn btn--primary btn--sm" :disabled="juryBusy" @click="juryAct({ action: 'seat' })">{{ t('c_civic_courts.cd_jury_seat') }}</button>
                        </p>
                        <p v-if="juryError" class="cj-reason" role="alert">{{ juryError }}</p>
                    </template>
                </template>
                <EmptyState v-else-if="kase.jury_entitled" icon="users" :title="t('c_civic_courts.cd_jury_pending')" :body="t('c_civic_courts.cd_jury_pending_body')" />
                <p v-else class="civ-note">{{ t('c_civic_courts.cd_no_jury') }}</p>
                <p class="civ-actions frame-card-foot">
                    <Link href="/judiciary/jury" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.cd_your_summons') }}</Link>
                </p>
            </template>

            <!-- Stage 7: the hearing, with the testimony the court recorded (ruling 2026-12-19) -->
            <template v-else-if="activeStage === 7">
                <p class="cj-measure">{{ t('c_civic_courts.cd_testimony_about') }}</p>
                <ul v-if="testimony.length" class="frame-list">
                    <li v-for="row in testimony" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t" data-no-i18n>{{ row.title }}</span>
                            <span v-if="row.body" class="frame-row-s cj-measure" data-no-i18n>{{ row.body }}</span>
                        </span>
                    </li>
                </ul>
                <p v-else class="civ-note">{{ t('c_civic_courts.cd_testimony_none') }}</p>
            </template>

            <!-- Stage 8: the closed deliberation rooms -->
            <template v-else-if="activeStage === 8">
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">⚖</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_institutions.case_detail.chambers_title', 'Judges\' chambers') }}</span>
                            <span class="frame-row-s">{{ t('c_institutions.case_detail.chambers_body', 'Access-controlled room for the panel judges only. Parties and advocates cannot enter.') }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip tone="muted" icon="lock">{{ t('c_civic_courts.cd_judges_only') }}</CivicChip></span>
                    </li>
                    <li class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">⚖</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_institutions.case_detail.jury_room_title', 'Jury room') }}</span>
                            <span class="frame-row-s">{{ t('c_civic_courts.cd_jury_room_body') }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip tone="muted" icon="lock">{{ t('c_civic_courts.cd_jurors_only') }}</CivicChip></span>
                    </li>
                </ul>
            </template>

            <!-- Stage 9: judgement -->
            <template v-else-if="activeStage === 9">
                <!-- Ruling 2026-12-19: the vote of each judge of the panel is public record -->
                <template v-if="!judgment.by_jury && judgment.cast > 0">
                    <p class="cj-measure">{{ t('c_civic_courts.cd_vote_record') }}</p>
                <ul class="cd-votes">
                    <li v-for="(vote, i) in judgment.votes" :key="i">
                        <strong>{{ vote.judge }}</strong>
                        <span v-if="vote.is_presiding"> ({{ t('c_civic_courts.cd_vote_presiding') }})</span>:
                        <span v-if="vote.outcome">{{ outcomeLabel(vote.outcome) }}</span>
                        <span v-else>{{ t('c_civic_courts.cd_vote_waiting') }}</span>
                        <span v-if="vote.reason" class="cj-reason"> {{ vote.reason }}</span>
                    </li>
                </ul>
                </template>
                <p v-if="isCriminal" class="cj-measure">{{ t('c_civic_courts.cd_dj_body') }}</p>
                <p class="cj-measure">{{ t('c_civic_courts.cd_sentence_note') }}</p>
            </template>

            <!-- Stage 10: the opinion -->
            <template v-else-if="activeStage === 10">
                <p class="cj-measure">{{ t('c_civic_courts.cd_opinion_body') }}</p>
                <p class="civ-actions frame-card-foot">
                    <Link :href="`/judiciaries/${kase.judiciary_id}/challenges`" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.cd_challenges') }}</Link>
                </p>
            </template>

            <!-- Stages without their own record: what happens in them -->
            <p v-else class="cj-measure">{{ activeStage === 1 ? t('c_civic_courts.cd_stage1') : activeStage === 2 ? t('c_civic_courts.cd_stage2') : t('c_civic_courts.cd_stage7') }}</p>
        </FrameCard>

        <!-- ============================================ appeal ============ -->
        <FrameCard v-if="isAppeal || showAppealFiling || appealLinks.length" :title="t('c_institutions.case_detail.appeal_title', 'Appeal')">
            <!-- This case IS an appeal: link back to the original, and the en-banc note -->
            <template v-if="isAppeal">
                <p class="cj-measure">
                    {{ t('c_institutions.case_detail.appeal_of_before', 'This case is an appeal of') }}
                    <Link v-if="kase.appeal_of" :href="kase.appeal_of.href">{{ kase.appeal_of.docket_number }}</Link><span v-else>{{ t('c_institutions.case_detail.appeal_of_fallback', 'the original case') }}</span>.
                    <template v-if="kase.en_banc"> {{ t('c_institutions.case_detail.appeal_enbanc', 'It is heard by the same court sitting en banc. There is no parent court.') }}</template>
                    <template v-else> {{ t('c_institutions.case_detail.appeal_parent', 'It is heard by the parent court.') }}</template>
                </p>
                <p class="civ-note">{{ t('c_civic_courts.cd_appeal_criminal') }}</p>
            </template>

            <!-- A decided original: a party's appeal; disabled with a reason for anyone else -->
            <template v-else-if="showAppealFiling">
                <p class="cj-measure">{{ t('c_civic_courts.cd_appeal_body') }}</p>
                <!-- Ruling 2026-12-19 (appeal-time-limit): the last day to appeal, when a limit is in force -->
                <p v-if="appealPeriod.last_day && !appealPeriod.ended" class="civ-note" data-testid="appeal-last-day">{{ t('c_civic_courts.cd_appeal_last_day', { date: longDate(appealPeriod.last_day), days: appealPeriod.days, count: appealPeriod.days }) }}</p>
                <form class="cj-form frame-card-foot" novalidate :aria-busy="appealForm.processing" @submit.prevent="submitAppeal">
                    <Field :label="t('c_institutions.case_detail.grounds_label', 'Grounds for appeal')" :hint="t('c_institutions.case_detail.grounds_hint', 'The contradiction in law, or the error in the case.')" :error="appealForm.errors.grounds">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="appealForm.grounds" class="field-input" rows="4" :aria-describedby="describedBy" :disabled="!canAppeal" />
                        </template>
                    </Field>
                    <Field :label="t('c_institutions.case_detail.statement_label', 'Statement (optional)')" :error="appealForm.errors.statement">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="appealForm.statement" class="field-input" rows="3" :aria-describedby="describedBy" :disabled="!canAppeal" />
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="!canAppeal || appealForm.processing || !appealForm.grounds.trim()">
                            {{ appealForm.processing ? t('c_institutions.case_detail.filing', 'Filing…') : t('c_institutions.case_detail.appeal_submit', 'Appeal this judgement') }}
                        </button>
                    </div>
                    <p v-if="appealReason" class="cj-reason" role="status">{{ appealReason }}</p>
                </form>
                <!-- Lane GF6-A: a party appeals with a guide, or practises on a sample case. -->
                <FlowLaunchCards surface="judiciary.case.appeal" :subject="'case:' + kase.id" />
            </template>

            <!-- An appealed original: its appeal cases -->
            <template v-if="appealLinks.length">
                <h3 class="civ-section-title frame-card-foot">{{ t('c_institutions.case_detail.appealed_label', 'This judgement has been appealed:') }}</h3>
                <ul class="frame-list">
                    <li v-for="a in appealLinks" :key="a.id">
                        <Link :href="a.href" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t" data-no-i18n>{{ a.docket_number }}</span></span>
                            <span class="frame-row-end">
                                <CivicChip :tone="caseState(a.status).tone" :icon="caseState(a.status).icon">{{ caseState(a.status).text }}</CivicChip>
                                <CivicChip v-if="a.outcome" tone="info" icon="scale">{{ APPEAL_OUTCOME_BADGE[a.outcome] ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                            </span>
                            <span class="civ-row-chev" aria-hidden="true">›</span>
                        </Link>
                    </li>
                </ul>
                <p v-if="state === 'verdict_stands'" class="cj-reason" role="status" data-testid="verdict-stands">{{ t('c_civic_courts.cd_verdict_stands_note') }}</p>
            </template>
        </FrameCard>

        <!-- ======== a double jeopardy claim (ruling 2026-12-19, typed) ======== -->
        <FrameCard v-if="jeopardy.takes_claim || jeopardy.claims.length" :title="t('c_civic_courts.cd_djc_title')" data-testid="double-jeopardy">
            <p class="civ-note">{{ t('c_civic_courts.cd_djc_note') }}</p>
            <ul v-if="jeopardy.claims.length" class="frame-list">
                <li v-for="c in jeopardy.claims" :key="c.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ c.reason }}</span>
                        <span class="frame-row-s">
                            <span data-no-i18n>{{ c.filed_by }}</span> · {{ c.filed_as === 'advocate' ? t('c_civic_courts.cd_djc_by_advocate') : t('c_civic_courts.cd_djc_by_party') }} · {{ longDate(c.filed_at) }}
                        </span>
                        <span v-if="c.status === 'pending'" class="frame-row-s">{{ t('c_civic_courts.cd_djc_count', { cast: c.cast, size: c.size }) }}</span>
                        <span v-else class="frame-row-s">{{ c.status === 'sustained' ? t('c_civic_courts.cd_djc_result_sustained', { yes: c.votes_for, no: c.votes_against }) : t('c_civic_courts.cd_djc_result_refused', { yes: c.votes_for, no: c.votes_against }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="jeopardyState(c.status).tone" :icon="jeopardyState(c.status).icon">{{ jeopardyState(c.status).text }}</CivicChip>
                        <template v-if="c.can_vote">
                            <button type="button" class="btn btn--primary btn--sm" :disabled="jeopardyBusy" @click="voteJeopardyClaim(c, 'sustain')">{{ t('c_civic_courts.cd_djc_sustain') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="jeopardyBusy" @click="voteJeopardyClaim(c, 'refuse')">{{ t('c_civic_courts.cd_djc_refuse') }}</button>
                        </template>
                        <span v-else-if="c.has_voted" class="civ-note">{{ t('c_civic_courts.cd_vote_done') }}</span>
                    </span>
                </li>
            </ul>
            <Field v-if="jeopardy.claims.some((c) => c.can_vote)" :label="t('c_civic_courts.cd_vote_reason_label')">
                <template #control="{ id, describedBy }">
                    <textarea :id="id" v-model="jeopardyVoteReason" class="field-input" rows="2" :aria-describedby="describedBy" />
                </template>
            </Field>
            <form v-if="jeopardy.can_file" class="cj-form frame-card-foot" novalidate :aria-busy="jeopardyBusy" @submit.prevent="fileJeopardyClaim">
                <Field :label="t('c_civic_courts.cd_djc_reason_label')" :hint="t('c_civic_courts.cd_djc_reason_hint')">
                    <template #control="{ id, describedBy }">
                        <textarea :id="id" v-model="jeopardyReason" class="field-input" rows="4" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="jeopardyBusy || !jeopardyReason.trim()">{{ t('c_civic_courts.cd_djc_file') }}</button>
                </div>
            </form>
            <p v-else-if="jeopardy.takes_claim && !jeopardy.waiting" class="cj-reason" role="status">{{ t('c_civic_courts.cd_djc_who') }}</p>
            <p v-if="jeopardyError" class="cj-reason" role="alert">{{ jeopardyError }}</p>
        </FrameCard>

        <!-- ================= the advocates of the case (ruling 2026-12-19) === -->
        <FrameCard :title="t('c_civic_courts.cd_adv_title')">
            <p class="civ-note">{{ t('c_civic_courts.cd_adv_note') }}</p>
            <ul v-if="advocates.joined.length" class="frame-list">
                <li v-for="a in advocates.joined" :key="a.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t" data-no-i18n>{{ a.name }}</span></span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ t('c_civic_courts.cd_adv_joined') }}</CivicChip></span>
                </li>
            </ul>
            <p v-else class="cj-reason">{{ t('c_civic_courts.cd_adv_none') }}</p>
            <ul v-if="advocates.pending.length" class="frame-list frame-card-foot">
                <li v-for="j in advocates.pending" :key="j.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t" data-no-i18n>{{ j.name }}</span>
                        <span class="frame-row-s">{{ j.origin === 'invitation' ? t('c_civic_courts.cd_adv_invited') : t('c_civic_courts.cd_adv_asked') }}</span>
                    </span>
                    <span v-if="j.can_answer" class="frame-row-end">
                        <button type="button" class="btn btn--primary btn--sm" :disabled="advocateBusy" @click="advocateAct({ action: 'accept', joinder_id: j.id })">{{ t('c_civic_courts.cd_adv_accept') }}</button>
                        <button type="button" class="btn btn--ghost btn--sm" :disabled="advocateBusy" @click="advocateAct({ action: 'decline', joinder_id: j.id })">{{ t('c_civic_courts.cd_adv_decline') }}</button>
                    </span>
                </li>
            </ul>
            <p v-if="advocates.can_request" class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--primary btn--sm" :disabled="advocateBusy" @click="advocateAct({ action: 'request' })">{{ t('c_civic_courts.cd_adv_ask') }}</button>
            </p>
            <form v-if="advocates.can_invite && advocates.options.length" class="cj-form frame-card-foot" @submit.prevent="advocateAct({ action: 'invite', advocate_id: inviteChoice })">
                <label for="cd-adv-invite">{{ t('c_civic_courts.cd_adv_invite_label') }}</label>
                <select id="cd-adv-invite" v-model="inviteChoice" class="select">
                    <option v-for="o in advocates.options" :key="o.id" :value="o.id" data-no-i18n>{{ o.name }}</option>
                </select>
                <button type="submit" class="btn btn--primary btn--sm" :disabled="advocateBusy || !inviteChoice">{{ t('c_civic_courts.cd_adv_invite') }}</button>
            </form>
            <p v-if="advocateError" class="cj-reason" role="alert">{{ advocateError }}</p>
        </FrameCard>

        <!-- ================= the court moves the case (the court only) === -->
        <FrameCard v-if="isCourt" :title="t('c_institutions.case_detail.proceedings_title', 'Case proceedings')">
            <p class="civ-note">{{ t('c_civic_courts.cd_proceedings_note') }}</p>
            <p v-if="!onPanel" class="civ-note" role="status">{{ t('c_civic_courts.cd_panel_only') }}</p>
            <div class="cd-stack frame-card-foot">
                <!-- Open the hearing (paneled/jury seated → hearing) -->
                <FormCard
                    v-if="surfaceForm('F-JDG-011')"
                    :form="surfaceForm('F-JDG-011')"
                    :inertia-form="hearingForm"
                    :disabled="!canAdvanceHearing"
                    :submit-label="t('c_institutions.case_detail.open_hearing', 'Open the hearing')"
                    @submit="submitHearing"
                >
                    <p class="cj-reason">{{ t('c_institutions.case_detail.open_hearing_cite', 'Opens arguments once the panel (and any jury) is seated · Art. IV §4.') }}</p>
                    <p v-if="!canAdvanceHearing" class="cj-reason" role="status">{{ t('c_institutions.case_detail.open_hearing_gloss', 'Available once the case is paneled (and any jury empaneled).') }}</p>
                </FormCard>

                <!-- Testimony of a witness (F-JDG-017): on the docket of the case -->
                <FormCard
                    v-if="surfaceForm('F-JDG-017')"
                    :form="surfaceForm('F-JDG-017')"
                    :inertia-form="testimonyForm"
                    :disabled="!canRecordTestimony"
                    :submit-label="t('c_civic_courts.cd_testimony_button')"
                    @submit="submitTestimony"
                >
                    <p class="cj-reason">{{ t('c_civic_courts.cd_testimony_note') }}</p>
                    <Field :label="t('c_civic_courts.cd_testimony_witness')" :error="testimonyForm.errors.witness_name">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="testimonyForm.witness_name" type="text" class="input" maxlength="200" :aria-describedby="describedBy" :disabled="!canRecordTestimony" />
                        </template>
                    </Field>
                    <Field :label="t('c_civic_courts.cd_testimony_text')" :error="testimonyForm.errors.body">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="testimonyForm.body" class="textarea" rows="4" :aria-describedby="describedBy" :disabled="!canRecordTestimony"></textarea>
                        </template>
                    </Field>
                    <p v-if="!canRecordTestimony" class="cj-reason" role="status">{{ t('c_civic_courts.cd_testimony_when') }}</p>
                </FormCard>

                <!-- Send to deliberation (hearing → deliberation) -->
                <FormCard
                    v-if="surfaceForm('F-JDG-012')"
                    :form="surfaceForm('F-JDG-012')"
                    :inertia-form="deliberationForm"
                    :disabled="!canDeliberate"
                    :submit-label="t('c_institutions.case_detail.send_deliberation', 'Send to deliberation')"
                    @submit="submitDeliberation"
                >
                    <p class="cj-reason">{{ t('c_civic_courts.cd_deliberation_note') }}</p>
                    <Field v-if="jury" :label="t('c_civic_courts.cd_jtime_days_label')" :hint="t('c_civic_courts.cd_jtime_days_hint')" :error="deliberationForm.errors.jury_vote_days">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="deliberationForm.jury_vote_days" type="number" min="1" step="1" inputmode="numeric" class="input" :aria-describedby="describedBy" :disabled="!canDeliberate" />
                        </template>
                    </Field>
                    <p v-if="!canDeliberate" class="cj-reason" role="status">{{ t('c_institutions.case_detail.send_deliberation_gloss', 'Available once the hearing is under way.') }}</p>
                </FormCard>

                <!-- The judgment: each judge of the panel files one vote (F-JDG-015); the app counts -->
                <section class="cd-verdict">
                    <h3 class="civ-section-title">{{ t('c_civic_courts.cd_vote_title') }}</h3>
                    <p class="cj-reason">{{ t('c_civic_courts.cd_verdict_note') }}</p>
                    <p v-if="judgment.by_jury" class="cj-reason" role="status">{{ t('c_civic_courts.cd_vote_by_jury') }}</p>
                    <template v-else>
                        <p class="cj-reason" role="status">{{ t('c_civic_courts.cd_vote_count', { cast: judgment.cast, size: judgment.size }) }}</p>
                        <form v-if="judgment.on_panel" class="cj-form frame-card-foot" novalidate :aria-busy="verdictForm.processing" @submit.prevent="submitVerdict">
                            <div class="cj-form-row">
                                <Field :label="t('c_civic_courts.cd_vote_outcome_label')" :error="verdictForm.errors.outcome">
                                    <template #control="{ id, describedBy }">
                                        <select :id="id" v-model="verdictForm.outcome" class="select" :aria-describedby="describedBy">
                                            <option v-for="opt in outcomeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                                        </select>
                                    </template>
                                </Field>
                            </div>
                            <Field :label="t('c_civic_courts.cd_vote_reason_label')" :error="verdictForm.errors.summary">
                                <template #control="{ id, describedBy }">
                                    <textarea :id="id" v-model="verdictForm.summary" class="field-input" rows="3" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                            <div class="civ-actions">
                                <button type="submit" class="btn btn--primary" :disabled="!judgment.can_vote || verdictForm.processing">
                                    {{ verdictForm.processing ? t('c_institutions.case_detail.recording', 'Recording…') : t('c_civic_courts.cd_vote_button') }}
                                </button>
                            </div>
                            <p v-if="judgment.has_voted" class="cj-reason" role="status">{{ t('c_civic_courts.cd_vote_done') }}</p>
                            <p v-else-if="!canRecordVerdict" class="cj-reason" role="status">{{ t('c_institutions.case_detail.verdict_gloss', 'Available once the case is in deliberation.') }}</p>
                        </form>
                        <p v-else-if="isCourt" class="cj-reason" role="status">{{ t('c_civic_courts.cd_vote_not_panel') }}</p>
                    </template>
                    <!-- Ruling 2026-12-19, typed (jury-not-agree): the judge tools for a jury that does not agree -->
                    <p v-if="judgment.by_jury && jury && jury.vote_due_at && !juryNotAgreed && state === 'deliberation'" class="cj-reason" role="status" data-testid="jury-time">{{ t('c_civic_courts.cd_jtime_until', { date: longDate(jury.vote_due_at), cast: jury.votes_cast, n: jury.seated }) }}</p>
                    <!-- Row W-1007: a jury with no time. A judge of the panel sets the first time. -->
                    <div v-if="judgment.by_jury && juryCanSetTime && onPanel" class="cj-form frame-card-foot" data-testid="jury-set-time">
                        <p class="cj-reason">{{ t('c_civic_courts.cd_jtime_none') }}</p>
                        <Field :label="t('c_civic_courts.cd_jtime_days_label')" :hint="t('c_civic_courts.cd_jtime_days_hint')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="juryOrderDays" type="number" min="1" step="1" inputmode="numeric" class="input" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div class="civ-actions">
                            <button type="button" class="btn btn--primary btn--sm" :disabled="juryOrderBusy || !String(juryOrderDays).trim()" @click="juryOrder('more_time')">{{ t('c_civic_courts.cd_jtime_set') }}</button>
                        </div>
                        <p v-if="juryOrderError" class="cj-reason" role="alert">{{ juryOrderError }}</p>
                    </div>
                    <div v-if="judgment.by_jury && juryNotAgreed" class="cj-form frame-card-foot" data-testid="jury-not-agree">
                        <p v-if="jurySilent" class="cj-reason" role="status">{{ t('c_civic_courts.cd_jsilent_note', { cast: jury.votes_cast, n: jury.seated, date: longDate(jury.vote_due_at) }) }}</p>
                        <p v-else class="cj-reason" role="status">{{ t('c_civic_courts.cd_jsplit_note', { cast: jury.votes_cast, n: jury.seated }) }}</p>
                        <template v-if="onPanel">
                            <Field :label="t('c_civic_courts.cd_jtime_days_label')" :hint="jurySilent ? t('c_civic_courts.cd_jtime_days_needed') : t('c_civic_courts.cd_jtime_days_hint')">
                                <template #control="{ id, describedBy }">
                                    <input :id="id" v-model="juryOrderDays" type="number" min="1" step="1" inputmode="numeric" class="input" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                            <Field :label="t('c_civic_courts.cd_jsplit_reason_label')">
                                <template #control="{ id, describedBy }">
                                    <textarea :id="id" v-model="juryOrderReason" class="field-input" rows="2" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                            <div class="civ-actions">
                                <button type="button" class="btn btn--primary btn--sm" :disabled="juryOrderBusy || (jurySilent && !String(juryOrderDays).trim())" @click="juryOrder('more_time')">{{ t('c_civic_courts.cd_jsplit_more_time') }}</button>
                                <button type="button" class="btn btn--secondary btn--sm" :disabled="juryOrderBusy" @click="juryOrder('new_jury')">{{ t('c_civic_courts.cd_jsplit_new_jury') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" :disabled="juryOrderBusy" @click="juryOrder('end')">{{ t('c_civic_courts.cd_jsplit_end') }}</button>
                            </div>
                            <p class="civ-note">{{ t('c_civic_courts.cd_jsplit_rule') }}</p>
                        </template>
                        <p v-else class="cj-reason" role="status">{{ t('c_civic_courts.cd_vote_not_panel') }}</p>
                        <p v-if="juryOrderError" class="cj-reason" role="alert">{{ juryOrderError }}</p>
                    </div>
                    <!-- Lane GF6-A: a judge of the panel deliberates and records the verdict with a guide. -->
                    <FlowLaunchCards surface="judiciary.case.verdict" :subject="'case:' + kase.id" />
                </section>

                <!-- Dismiss (filed/accepted → dismissed) -->
                <FormCard
                    v-if="surfaceForm('F-JDG-013')"
                    :form="surfaceForm('F-JDG-013')"
                    :inertia-form="dismissForm"
                    :disabled="!canDismiss"
                    :submit-label="t('c_institutions.case_detail.dismiss_case', 'Dismiss the case')"
                    @submit="submitDismiss"
                >
                    <Field :label="t('c_institutions.case_detail.dismiss_reason_label', 'Reason for dismissal')" :hint="t('c_institutions.case_detail.dismiss_reason_hint', 'The public record names why the case ended.')" :error="dismissForm.errors.reason">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="dismissForm.reason" class="field-input" rows="3" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <p v-if="!canDismiss" class="cj-reason" role="status">{{ t('c_institutions.case_detail.dismiss_gloss', 'Available before the panel is seated (filed or accepted).') }}</p>
                </FormCard>
            </div>
            <!-- Lane GF4: hold this hearing with a guide, or practise one on a sample case. -->
            <FlowLaunchCards surface="judiciary.case.court" :subject="'case:' + kase.id" />
            <!-- Lane GF5-B: an advocate files a motion and evidence on this case with a guide. -->
            <FlowLaunchCards surface="judiciary.case.advocate" :subject="'case:' + kase.id" />
        </FrameCard>

        <!-- ====================== court actions at this state =========== -->
        <FrameCard v-if="hasCourtAction" :title="t('c_institutions.case_detail.court_actions_title', 'Court actions')">
            <p class="civ-note">{{ t('c_civic_courts.cd_actions_note') }}</p>
            <div class="cd-stack frame-card-foot">
                <!-- Accept, set the severity and seat the judges -->
                <FormCard
                    v-if="canAccept && surfaceForm('F-JDG-001')"
                    :form="surfaceForm('F-JDG-001')"
                    :inertia-form="acceptForm"
                    :submit-label="t('c_institutions.case_detail.accept_panel', 'Accept and seat the panel')"
                    @submit="submitAccept"
                >
                    <Field :label="t('c_institutions.case_detail.severity_label', 'Court severity classification')" :hint="t('c_civic_courts.cd_severity_hint')" :error="acceptForm.errors.court_severity">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="acceptForm.court_severity" class="select" :aria-describedby="describedBy">
                                <option value="minor">{{ t('c_institutions.case_detail.sev_minor', 'Minor') }}</option>
                                <option value="moderate">{{ t('c_institutions.case_detail.sev_moderate', 'Moderate') }}</option>
                                <option value="serious">{{ t('c_institutions.case_detail.sev_serious', 'Serious') }}</option>
                                <option value="constitutional_major">{{ t('c_institutions.case_detail.sev_major', 'Major constitutional question') }}</option>
                            </select>
                        </template>
                    </Field>
                </FormCard>

                <!-- Order the random jury draw -->
                <FormCard
                    v-if="canOrderJury && surfaceForm('F-JDG-002')"
                    :form="surfaceForm('F-JDG-002')"
                    :inertia-form="juryForm"
                    :submit-label="t('c_institutions.case_detail.order_jury', 'Order the jury draw')"
                    @submit="submitJury"
                >
                    <div class="cj-form-row">
                        <Field :label="t('c_institutions.case_detail.jurors_label', 'Jurors')" :error="juryForm.errors.seats">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model.number="juryForm.seats" type="number" min="1" class="field-input" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <Field :label="t('c_institutions.case_detail.alternates_label', 'Alternates')" :error="juryForm.errors.alternates">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model.number="juryForm.alternates" type="number" min="0" class="field-input" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                    </div>
                    <p class="cj-reason">{{ t('c_civic_courts.cd_jury_seed') }}</p>
                </FormCard>

                <!-- Sentencing order (guilty criminal verdict only) -->
                <FormCard
                    v-if="canSentence && surfaceForm('F-JDG-009')"
                    :form="surfaceForm('F-JDG-009')"
                    :inertia-form="sentenceForm"
                    :submit-label="t('c_institutions.case_detail.issue_sentence', 'Issue sentencing order')"
                    @submit="submitSentence"
                >
                    <Field :label="t('c_institutions.case_detail.sentence_terms_label', 'Sentence terms')" :error="sentenceForm.errors.terms">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="sentenceForm.terms" class="field-input" rows="4" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <p class="cj-reason">{{ t('c_civic_courts.cd_sentence_only') }}</p>
                </FormCard>

                <!-- Warrant: every warrant states its reason; an arrest states its longest hold -->
                <FormCard
                    v-if="canWarrant && surfaceForm('F-JDG-010')"
                    :form="surfaceForm('F-JDG-010')"
                    :inertia-form="warrantForm"
                    :submit-label="t('c_institutions.case_detail.issue_warrant', 'Issue warrant')"
                    @submit="submitWarrant"
                >
                    <div class="cj-form-row">
                        <Field :label="t('c_institutions.case_detail.warrant_kind_label', 'Warrant kind')" :error="warrantForm.errors.kind">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="warrantForm.kind" class="select" :aria-describedby="describedBy">
                                    <option value="arrest">{{ t('c_institutions.case_detail.warrant_arrest', 'Arrest') }}</option>
                                    <option value="search">{{ t('c_institutions.case_detail.warrant_search', 'Search') }}</option>
                                    <option value="seizure">{{ t('c_institutions.case_detail.warrant_seizure', 'Seizure') }}</option>
                                </select>
                            </template>
                        </Field>
                        <Field v-if="warrantForm.kind === 'arrest'" :label="t('c_institutions.case_detail.max_hold_label', 'Max hold (hours)')" :hint="t('c_civic_courts.cd_hold_hint')" :error="warrantForm.errors.max_hold_duration_hours">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model.number="warrantForm.max_hold_duration_hours" type="number" min="1" class="field-input" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                    </div>
                    <Field :label="t('c_institutions.case_detail.stated_reason_label', 'Stated reason')" :hint="t('c_civic_courts.cd_reason_hint')" :error="warrantForm.errors.stated_reason">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="warrantForm.stated_reason" class="field-input" rows="3" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </FormCard>

                <!-- The opinion: commentary on the law; it closes the case -->
                <FormCard
                    v-if="canOpine && surfaceForm('F-JDG-003')"
                    :form="surfaceForm('F-JDG-003')"
                    :inertia-form="opinionForm"
                    :submit-label="t('c_institutions.case_detail.publish_opinion', 'Publish opinion')"
                    @submit="submitOpinion"
                >
                    <div class="cj-form-row">
                        <Field :label="t('c_institutions.case_detail.opinion_kind_label', 'Opinion kind')" :error="opinionForm.errors.kind">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="opinionForm.kind" class="select" :aria-describedby="describedBy">
                                    <option value="majority">{{ t('c_institutions.case_detail.opinion_majority', 'Majority') }}</option>
                                    <option value="concurrence">{{ t('c_institutions.case_detail.opinion_concurrence', 'Concurrence') }}</option>
                                    <option value="dissent">{{ t('c_institutions.case_detail.opinion_dissent', 'Dissent') }}</option>
                                </select>
                            </template>
                        </Field>
                        <Field :label="t('c_institutions.case_detail.opinion_title_label', 'Title')" :error="opinionForm.errors.title">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="opinionForm.title" class="field-input" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                    </div>
                    <Field :label="t('c_institutions.case_detail.opinion_body_label', 'Opinion body')" :error="opinionForm.errors.body">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="opinionForm.body" class="field-input" rows="8" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <!-- On an appeal case the opinion records the appeal's outcome. -->
                    <Field v-if="isAppeal" :label="t('c_institutions.case_detail.appellate_outcome_label', 'Appellate outcome')" :hint="t('c_civic_courts.cd_outcome_hint')" :error="opinionForm.errors.appeal_outcome">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="opinionForm.appeal_outcome" class="select" :aria-describedby="describedBy">
                                <option v-for="o in appealOutcomes" :key="o" :value="o">{{ APPEAL_OUTCOME_LABEL[o] ?? t('c_civic_frame.stage_unknown') }}</option>
                            </select>
                        </template>
                    </Field>
                    <p class="cj-reason">{{ t('c_civic_courts.cd_opinion_note') }}</p>
                </FormCard>
            </div>
        </FrameCard>

        <!-- The item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="case" :item-id="kase.id" :item-title="kase.title" />
    </CivicPage>
</template>

<style scoped>
.cd-stack { flex-direction: column; flex-wrap: nowrap; gap: var(--space-4); }
.cd-votes { margin: 0; padding-inline-start: var(--space-4); display: flex; flex-direction: column; gap: var(--space-1); }
.cd-verdict { display: flex; flex-direction: column; gap: var(--space-2); padding: var(--space-4); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); }
</style>

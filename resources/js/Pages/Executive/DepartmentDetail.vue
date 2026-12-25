<script setup>
import { jointText } from '@/lib/listText.js';
/**
 * Executive/DepartmentDetail — one department, in the one frame (lane R4c).
 *
 * Where it stands (the department's path as a step line), its charter and who
 * oversees it, the board (BoardStrip: appointed governors on 10-year terms beside
 * the worker-elected seats on the legislature's term), the governor appointments
 * (each a step line: nominated, consent vote, seated; the chamber's consent tally
 * on demand; the term with its end date in words), removal requests (a majority
 * of all serving members, not two thirds), and reporting.
 *
 * Pure renderer: composition, the consent tallies and the seat terms are engine
 * snapshots off the boards / chamber_votes / board_seats rows. Casting happens in
 * the legislature; this page shows the same vote and never starts one. Everyone
 * reads the page; the forms say who may use them.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import PersonPicker from '@/Components/Community/PersonPicker.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import BoardStrip from '@/Components/Organizations/BoardStrip.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    /** The department block. */
    department: { type: Object, required: true },
    /** The department's lifecycle (PHP-owned). */
    machine: { type: Array, default: () => [] },
    /** { compositionValid, requiredWorkerSeats, owner_seats, worker_seats, seats:[BoardStrip rows], chair } | null */
    board: { type: Object, default: null },
    /** [{ id, nominee, status, consent_vote:{tally, casts}|null, term, stepper }] */
    nominations: { type: Array, default: () => [] },
    /** [{ id, subject, grounds_published, vote:{tally, casts}|null, outcome }] */
    removals: { type: Array, default: () => [] },
    reporting: { type: Object, default: null },
    can: { type: Object, default: () => ({ nominate: false, requestRemoval: false }) },
    /** GET endpoint of the nominee search (residents of the department's place). */
    nomineeSearchUrl: { type: String, default: null },
});

const page = usePage();
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const text = (key, fallback) => t('c_references.department.' + key, fallback);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const formMeta = (id) => props.surface.forms?.find((f) => f.id === id) ?? null;

const KIND_LABELS = computed(() => ({
    chief_executive: text('kind_chief_executive', 'Chief Executive'),
    treasury: text('kind_treasury', 'Treasury'),
    defense: text('kind_defense', 'Defense'),
    state: text('kind_state', 'State'),
    justice: text('kind_justice', 'Justice'),
    other: text('kind_other', 'Custom'),
}));
const kindLabel = computed(() => KIND_LABELS.value[props.department.kind] ?? props.department.kind);

const governorCount = computed(() => (props.board?.owner_seats ?? 0));
const workerSeatCount = computed(() => (props.board?.worker_seats ?? 0));

/* The department's state in words, and its path as the step line. */
const STATUS = computed(() => ({
    chartered: ['info', 'file-text', text('status_chartered', 'Chartered')],
    oversight_assigned: ['info', 'shield', text('status_oversight_assigned', 'Oversight assigned')],
    governors_nominated: ['info', 'clock', text('status_governors_nominated', 'Governors nominated')],
    consented: ['info', 'check', text('status_consented', 'Consented')],
    operating: ['ok', 'check', text('status_operating', 'Operating')],
    reporting: ['ok', 'bar-chart', text('status_reporting', 'Reporting')],
    removal_requested: ['warn', 'alert-triangle', text('status_removal_requested', 'Removal requested')],
    rechartered: ['muted', 'refresh-cw', text('status_rechartered', 'Re-chartered')],
    dissolved: ['muted', 'minus', text('status_dissolved', 'Dissolved')],
}));
const statusWord = (s) => STATUS.value[s]?.[2] ?? t('c_civic_frame.stage_unknown');
const statusChip = computed(() => {
    const e = STATUS.value[props.department.status] ?? ['muted', 'minus', t('c_civic_frame.stage_unknown')];
    return { tone: e[0], icon: e[1], text: e[2] };
});
const SIDE = ['reporting', 'removal_requested', 'rechartered', 'dissolved'];
const pathSteps = computed(() => props.machine.filter((s) => !SIDE.includes(s)).map((key) => ({ key, label: statusWord(key) })));
const pathCurrent = computed(() => {
    const s = props.department.status;
    if (pathSteps.value.some((p) => p.key === s)) return s;
    return pathSteps.value.at(-1)?.key ?? null;
});
const pathFinished = computed(() => ['operating', 'reporting', 'removal_requested', 'rechartered'].includes(props.department.status));

/* A governor's path: nominated, consent vote, seated. */
const govSteps = computed(() => [
    { key: '0', label: t('c_civic_courts.dp_step_nominated') },
    { key: '1', label: t('c_civic_courts.dp_step_consent') },
    { key: '2', label: t('c_civic_courts.dp_step_seated') },
]);
function stepNow(stepper) {
    const list = stepper ?? [];
    const active = list.findIndex((s) => s.state === 'active');
    if (active >= 0) return String(active);
    const pending = list.findIndex((s) => s.state === 'pending');
    return pending >= 0 ? String(pending) : null;
}
const allDone = (stepper) => (stepper ?? []).length > 0 && stepper.every((s) => s.state === 'done');

const NOM = computed(() => ({
    nominated: ['info', 'clock', text('nom_nominated', 'Nominated · consent pending')],
    consented: ['ok', 'check', text('nom_consented', 'Consented')],
    seated: ['ok', 'check', text('nom_seated', 'Seated')],
    rejected: ['bad', 'x', text('nom_rejected', 'Consent failed · nomination reopened')],
    ended: ['muted', 'minus', text('nom_ended', 'Ended')],
}));
function nomBadge(status) {
    const e = NOM.value[status] ?? ['muted', 'minus', t('c_civic_frame.stage_unknown')];
    return { tone: e[0], icon: e[1], text: e[2] };
}
const REMOVAL = computed(() => ({
    pending: ['warn', 'clock', text('removal_pending', 'Removal vote open')],
    removed: ['bad', 'x', text('removal_removed', 'Removed by majority')],
    retained: ['ok', 'check', text('removal_retained', 'Retained')],
}));
function removalBadge(outcome) {
    const e = REMOVAL.value[outcome] ?? ['muted', 'minus', t('c_civic_frame.stage_unknown')];
    return { tone: e[0], icon: e[1], text: e[2] };
}
const SEAT_CLASS = computed(() => ({
    governor: t('c_institutions.department_reporting.seat_governor', 'Governor'),
    worker_elected: t('c_institutions.department_reporting.seat_worker_elected', 'Worker-elected'),
    owner_elected: t('c_institutions.department_reporting.seat_owner_elected', 'Owner-elected'),
}));

/* ---------------------------------------------------- nominate ----- */
const nomination = useForm({
    nominee_user_id: '',
    dossier: '',
});
function submitNomination() {
    nomination.post(`/departments/${props.department.id}/nominations`, {
        preserveScroll: true,
        onSuccess: () => nomination.reset(),
    });
}

/* ----------------------------------------------------- removal ----- */
const removal = useForm({
    board_seat_id: '',
    grounds: '',
});
function submitRemoval() {
    removal.post(`/departments/${props.department.id}/removal-requests`, {
        preserveScroll: true,
        onSuccess: () => removal.reset(),
    });
}

/* Seats a removal request may name: the currently seated members. */
const removableSeats = computed(() =>
    (props.board?.seats ?? []).filter((s) => s.status === 'seated'),
);

/* Who may act, in words. Removal is open to any seated member of the
   overseeing executive; a nomination also needs a vacant governor seat. */
const nominateReason = computed(() => {
    if (props.can.nominate) return '';
    return props.can.requestRemoval ? t('c_civic_courts.dd_no_vacancy') : t('c_civic_courts.dd_who_nominates');
});
const removalReason = computed(() => {
    if (!props.can.requestRemoval) return t('c_civic_courts.dd_who_removes');
    return removableSeats.value.length ? '' : text('no_seated_body', 'There is no currently seated board member to file a removal against.');
});

const hasReportingInterval = computed(() => props.department.charter?.reporting_interval_months != null);
const DUE = {
    due: ['info', 'clock', () => t('c_institutions.department_reporting.report_due', 'Due')],
    due_soon: ['warn', 'clock', () => t('c_institutions.department_reporting.report_due_soon', 'Due soon')],
    overdue: ['bad', 'alert-triangle', () => t('c_institutions.department_reporting.report_overdue', 'Overdue')],
    filed: ['ok', 'check', () => t('c_institutions.department_reporting.report_filed', 'Filed')],
};
const dueChip = (status) => {
    const e = DUE[status] ?? ['muted', 'minus', () => t('c_civic_frame.stage_unknown')];
    return { tone: e[0], icon: e[1], text: e[2]() };
};

function longDate(value) {
    if (!value) return '';
    try { return localeFmt.date(new Date(value), { dateStyle: 'long' }); } catch { return value; }
}
</script>

<template>
    <CivicPage :surface="surface" :title="department.name">
        <template #intro>{{ t('c_civic_courts.dd_intro') }}</template>
        <template #actions>
            <Link v-if="reporting" :href="reporting.reporting_href" class="btn btn--primary">{{ t('c_civic_courts.dd_rules_reports') }}</Link>
            <Link :href="`${department.executive.href}/departments`" class="btn btn--ghost">{{ t('c_civic_courts.dp_list_title') }}</Link>
            <Link :href="department.executive.href" class="btn btn--ghost">{{ department.executive.name }}</Link>
        </template>
        <template #about>
            <p>{{ text('board_explained', 'Workers gain board representation as the workforce grows, under the same rules used by other organizations. The board’s membership must match that scale. Appointed governors and worker-elected members follow their respective term schedules.') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert">{{ constitutionError }}</Banner>

        <!-- ============================================ where it stands === -->
        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps v-if="pathSteps.length" :steps="pathSteps" :current="pathCurrent" :finished="pathFinished" :stopped="department.status === 'dissolved'" :label="t('c_civic_courts.dd_steps_label')" />
            <p class="cj-chips frame-card-foot">
                <CivicChip tone="muted" icon="building">{{ kindLabel }}</CivicChip>
                <CivicChip :tone="statusChip.tone" :icon="statusChip.icon">{{ statusChip.text }}</CivicChip>
                <CivicChip tone="muted" icon="users">{{ t('c_references.department.workers', { count: department.worker_count }) }}</CivicChip>
                <CivicChip v-if="board" tone="muted" icon="landmark">{{ t('c_references.department.gov_worker_line', { gov: governorCount, count: governorCount, worker: workerSeatCount }) }}</CivicChip>
            </p>
        </FrameCard>

        <!-- ============================================ charter ========== -->
        <FrameCard :title="text('charter_oversight', 'Charter & oversight')">
            <dl class="civ-facts">
                <template v-if="department.charter.act">
                    <dt>{{ t('c_civic_courts.dd_charter_act') }}</dt>
                    <dd><Link :href="department.charter.act.href">{{ department.charter.act.act_number }}</Link></dd>
                </template>
                <dt>{{ text('overseen_by', 'Overseen by') }}</dt>
                <dd><Link :href="department.executive.href">{{ department.executive.name }}</Link></dd>
                <dt>{{ t('c_civic_courts.dd_oversees') }}</dt>
                <dd>
                    <template v-if="department.oversees_cgcs.length">
                        <template v-for="(cgc, i) in department.oversees_cgcs" :key="cgc.name"><template v-if="i > 0">{{ jointText(i, department.oversees_cgcs.length) }}</template><Link :href="cgc.href">{{ cgc.name }}</Link></template>
                    </template>
                    <template v-else>{{ t('c_civic_courts.dd_no_cgcs') }}</template>
                </dd>
            </dl>
            <p v-if="department.charter.text_summary" class="cj-prewrap frame-card-foot">{{ department.charter.text_summary }}</p>
            <p class="civ-note frame-card-foot">{{ t('c_civic_courts.dd_oversight_note') }}</p>
            <p v-if="department.oversees_cgcs.length" class="civ-note">{{ t('c_civic_courts.dd_cgc_note') }}</p>
        </FrameCard>

        <!-- ============================================ board ============ -->
        <FrameCard :title="text('board_of_governors', 'Board of Governors')">
            <template v-if="board">
                <BoardStrip :seats="board.seats" :composition-valid="board.compositionValid" :required-worker-seats="board.requiredWorkerSeats" />
                <p class="civ-note frame-card-foot">{{ t('c_civic_courts.dd_board_terms') }}</p>
            </template>
            <EmptyState v-else icon="users" :title="text('board_not_formed_title', 'No board constituted yet.')" :body="text('board_not_formed', 'The department charter creates the board and its governor seats. Governors take their seats after nomination and legislative consent.')" />
        </FrameCard>

        <!-- ============================================ appointments ===== -->
        <FrameCard :title="t('c_civic_courts.dp_pipeline_title')">
            <p class="civ-note">{{ t('c_civic_courts.dp_pipeline_note') }}</p>
            <ul v-if="nominations.length" class="frame-list frame-card-foot">
                <li v-for="nom in nominations" :key="nom.id" class="cj-block">
                    <div class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ nom.nominee.name }}</span>
                            <span v-if="nom.term" class="frame-row-s">
                                {{ t('c_civic_courts.dd_term_line', { from: longDate(nom.term.starts_on), to: longDate(nom.term.ends_on) }) }}
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="nomBadge(nom.status).tone" :icon="nomBadge(nom.status).icon">{{ nomBadge(nom.status).text }}</CivicChip>
                        </span>
                    </div>
                    <CivicSteps :steps="govSteps" :current="stepNow(nom.stepper)" :finished="allDone(nom.stepper)" :stopped="nom.status === 'rejected'" :label="t('c_civic_courts.dp_steps_label', { name: nom.nominee.name })" />
                    <details v-if="nom.consent_vote" class="cj-more">
                        <summary>{{ t('c_civic_courts.dd_see_consent') }}</summary>
                        <VoteTally v-bind="nom.consent_vote.tally" :basis="t('c_civic_courts.dp_tally_basis')" />
                        <VoteCastList v-if="nom.consent_vote.casts.length" :casts="nom.consent_vote.casts" />
                    </details>
                    <p v-if="nom.status === 'rejected'" class="civ-note">{{ text('nomination_reopened', 'Consent failed. The seat is open for a new nomination.') }}</p>
                </li>
            </ul>
            <EmptyState v-else icon="users" :title="t('c_civic_courts.dp_no_nominations')" :body="t('c_civic_courts.dd_no_nominations_body')" />
        </FrameCard>

        <!-- Lane GF9: nominate a governor with a guide, or practise it on a sample first. -->
        <FlowLaunchCards surface="executive.department.governors" :subject="'department:' + department.id" :level="3" />

        <FormCard
            v-if="formMeta('F-EXE-001')"
            :form="formMeta('F-EXE-001')"
            :inertia-form="nomination"
            :disabled="!can.nominate"
            :submit-label="text('nominate_submit', 'File nomination dossier')"
            :processing-label="text('filing', 'Filing…')"
            @submit="submitNomination"
        >
            <p v-if="nominateReason" class="cj-reason" role="status">{{ nominateReason }}</p>
            <Field :label="t('c_civic_courts.dd_nominee_label')" :hint="t('c_civic_courts.dd_nominee_hint')" :error="nomination.errors.nominee_user_id" required>
                <template #control="{ id, invalid, describedBy }">
                    <PersonPicker v-if="nomineeSearchUrl" :id="id" v-model="nomination.nominee_user_id" :search-url="nomineeSearchUrl" :invalid="invalid" :described-by="describedBy" :disabled="!can.nominate" />
                    <input v-else :id="id" v-model="nomination.nominee_user_id" class="field-input" type="text" autocomplete="off" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_civic_courts.dd_dossier_label')" :hint="t('c_civic_courts.dd_dossier_hint')" :error="nomination.errors.dossier">
                <template #control="{ id, invalid, describedBy }">
                    <textarea :id="id" v-model="nomination.dossier" class="field-input" rows="5" maxlength="20000" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                </template>
            </Field>
            <p class="cj-reason">{{ t('c_civic_courts.dd_nominate_note') }}</p>
        </FormCard>

        <!-- ============================================ removals ========= -->
        <FrameCard :title="text('removal_requests', 'Removal requests')">
            <p class="civ-note">{{ t('c_civic_courts.dp_removal_body') }}</p>
            <ul v-if="removals.length" class="frame-list frame-card-foot">
                <li v-for="rem in removals" :key="rem.id" class="cj-block">
                    <div class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ rem.subject.name }}</span></span>
                        <span class="frame-row-end">
                            <CivicChip :tone="removalBadge(rem.outcome).tone" :icon="removalBadge(rem.outcome).icon">{{ removalBadge(rem.outcome).text }}</CivicChip>
                        </span>
                    </div>
                    <p class="cj-prewrap">{{ rem.grounds_published }}</p>
                    <details v-if="rem.vote" class="cj-more">
                        <summary>{{ t('c_civic_courts.dd_see_removal_vote') }}</summary>
                        <VoteTally v-bind="rem.vote.tally" :basis="t('c_civic_courts.dp_tally_basis')" />
                        <VoteCastList v-if="rem.vote.casts.length" :casts="rem.vote.casts" />
                    </details>
                </li>
            </ul>
            <EmptyState v-else icon="shield" :title="t('c_civic_courts.dd_no_removals')" :body="t('c_civic_courts.dd_no_removals_body')" />
        </FrameCard>

        <FormCard
            v-if="formMeta('F-EXE-003')"
            :form="formMeta('F-EXE-003')"
            :inertia-form="removal"
            :submit-label="text('removal_submit', 'Request removal')"
            :processing-label="text('filing', 'Filing…')"
            :disabled="!can.requestRemoval || !removableSeats.length"
            @submit="submitRemoval"
        >
            <p v-if="removalReason" class="cj-reason" role="status">{{ removalReason }}</p>
            <Field :label="text('board_member_label', 'Board member')" :hint="text('board_member_hint', 'Removal runs against a currently seated board member.')" :error="removal.errors.board_seat_id" required>
                <template #control="{ id, invalid, describedBy }">
                    <select :id="id" v-model="removal.board_seat_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                        <option value="" disabled>{{ text('select_seat', 'Select a seated member…') }}</option>
                        <option v-for="seat in removableSeats" :key="seat.id" :value="seat.id">
                            {{ seat.holder?.name ?? text('seat_fallback', 'Seat') }} · {{ SEAT_CLASS[seat.seat_class] ?? t('c_civic_frame.stage_unknown') }}
                        </option>
                    </select>
                </template>
            </Field>
            <Field :label="text('grounds_label', 'Grounds')" :hint="t('c_civic_courts.dd_grounds_hint')" :error="removal.errors.grounds" required>
                <template #control="{ id, invalid, describedBy }">
                    <textarea :id="id" v-model="removal.grounds" class="field-input" rows="5" maxlength="20000" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                </template>
            </Field>
        </FormCard>

        <!-- ============================================ reporting ======== -->
        <FrameCard v-if="reporting" :title="text('reporting_title', 'Reporting')" :more="reporting.reporting_href" :more-label="t('c_civic_courts.dd_rules_reports')">
            <ul class="frame-list">
                <li v-if="reporting.last_filed" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.dd_last_filed') }}</span>
                        <span class="frame-row-s">{{ longDate(reporting.last_filed.at) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <a v-if="reporting.last_filed.record_href" :href="reporting.last_filed.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dd_public_record') }}</a>
                    </span>
                </li>
                <li v-if="reporting.next_due" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.dd_next_due') }}</span>
                        <span class="frame-row-s">{{ longDate(reporting.next_due.on) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="dueChip(reporting.next_due.status).tone" :icon="dueChip(reporting.next_due.status).icon">{{ dueChip(reporting.next_due.status).text }}</CivicChip>
                    </span>
                </li>
            </ul>
            <p v-if="!reporting.next_due && !hasReportingInterval" class="civ-note">{{ t('c_civic_courts.dd_no_interval') }}</p>
            <p v-else-if="!reporting.last_filed && !reporting.next_due" class="civ-note">{{ t('c_civic_courts.dd_no_reports') }}</p>
        </FrameCard>
    </CivicPage>
</template>

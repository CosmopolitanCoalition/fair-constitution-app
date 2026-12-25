<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/CommitteeDetail — one committee and its hearing, in the one frame (lane R4b).
 *
 * The members (chair and alternate named, seat kind in words) · the meeting with its
 * life as a step line (called, in session, adjourned) and its agenda · the bills before
 * the committee, each with its committee vote and the refer-to-floor action, which
 * stays off until the committee vote passes (the engine also refuses an early referral)
 * · the published reports · testimony from any resident · the chair's report form.
 */
import { computed, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { legWords } from '@/Components/Community/legWords.js';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const lw = legWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    committee: { type: Object, required: true },
    meeting: { type: Object, default: null },
    meetingContext: { type: Object, default: () => ({}) },
    /* A committee vote is cast only while a meeting of the committee is open (the server holds the rule). */
    meetingOpen: { type: Boolean, default: false },
    /* Ruling committee-no-chair: the members present today, and whether a member presides for the day. */
    presence: { type: Object, default: () => ({}) },
    alternateOnly: { type: Boolean, default: false },
    bills: { type: Array, default: () => [] },
    billPages: { type: Object, default: () => ({}) },
    reports: { type: Array, default: () => [] },
    reportPages: { type: Object, default: () => ({}) },
    selectedReport: { type: Object, default: null },
    testimony: { type: Array, default: () => [] },
    testimonyPages: { type: Object, default: () => ({}) },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const page = usePage();
// Refresh every record link so alternating pagers cannot restore another list's stale cursor.
const recordPageProps = ['bills', 'billPages', 'reports', 'reportPages', 'selectedReport', 'testimonyPages'];
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

const bicameral = computed(() => props.committee.by_kind != null);
const seatKindWord = (k) => (k === 'type_b' ? t('c_civic_frame.ch_panel_seat') : t('c_civic_frame.ch_district_seat'));
const VIA = {
    algorithm: () => t('c_civic_leg.cd_via_algorithm'),
    tie_break: () => t('c_civic_leg.cd_via_tie_break'),
    whole_house_rcv: () => t('c_civic_leg.cd_via_rcv'),
};
const viaWord = (v) => (Object.prototype.hasOwnProperty.call(VIA, v) ? VIA[v]() : '');

/* A bill's state in words and as a chip. */
const BILL = {
    introduced: () => t('c_civic_frame.bill_introduced'),
    referred: () => t('c_civic_frame.bill_referred'),
    in_committee: () => t('c_civic_frame.bill_in_committee'),
    reported: () => t('c_civic_frame.bill_reported'),
    on_floor: () => t('c_civic_frame.bill_on_floor'),
    passed: () => t('c_civic_frame.bill_passed'),
    enacted: () => t('c_civic_frame.bill_enacted'),
    tabled: () => t('c_civic_frame.bill_tabled'),
    failed: () => t('c_civic_frame.bill_failed'),
    withdrawn: () => t('c_civic_frame.bill_withdrawn'),
};
const billWord = (s) => (Object.prototype.hasOwnProperty.call(BILL, s) ? BILL[s]() : t('c_civic_frame.stage_unknown'));
const BILL_CHIP = {
    in_committee: ['info', 'users'], reported: ['ok', 'check'], tabled: ['muted', 'minus'], on_floor: ['warn', 'vote'],
    passed: ['ok', 'check'], enacted: ['ok', 'check'], failed: ['bad', 'x'],
};
const billChip = (s) => BILL_CHIP[s] ?? ['muted', 'minus'];

/* The life of a meeting as the step line. */
const meetingSteps = computed(() => [
    { key: 'scheduled', label: t('c_civic_leg.cd_mt_called') },
    { key: 'open', label: lw.meeting('open') },
    { key: 'adjourned', label: lw.meeting('adjourned') },
]);

/* --------------------------------------------- meeting and agenda ------ */
const meetingForm = useForm({ scheduled_for: '', agenda: [], agenda_text: '' });
function submitMeeting() {
    meetingForm
        .transform((data) => ({
            form_id: 'F-CHR-001',
            scheduled_for: data.scheduled_for || null,
            agenda: data.agenda_text.split('\n').map((s) => s.trim()).filter(Boolean),
        }))
        .post(props.urls.meetings, { preserveScroll: true, onSuccess: () => meetingForm.reset() });
}

const agendaForm = useForm({ agenda_text: '' });
function submitAgenda() {
    agendaForm
        .transform((data) => ({
            form_id: 'F-CHR-002',
            agenda: data.agenda_text.split('\n').map((s) => s.trim()).filter(Boolean),
        }))
        .post(`/meetings/${props.meeting.id}/agenda`, { preserveScroll: true });
}

/* F-CHR-005 / F-CHR-006: the chair gavels a called meeting in, and an open one out with its minutes. */
const openForm = useForm({});
function submitOpen() {
    openForm
        .transform(() => ({ form_id: 'F-CHR-005' }))
        .post(`/meetings/${props.meeting.id}/open`, { preserveScroll: true });
}

/* F-CHR-005 with no called meeting: the chair opens a meeting now, also only for a vote. */
const openNowForm = useForm({});
function submitOpenNow() {
    openNowForm
        .transform(() => ({ form_id: 'F-CHR-005', chair_unavailable: props.alternateOnly }))
        .post(props.urls.openNow, { preserveScroll: true });
}

/* Ruling committee-no-chair: a member marks presence for today (F-LEG-002); with a majority present and
   the chair and the alternate absent, the next member in rank order opens the meeting (F-CHR-005). */
const presentForm = useForm({});
function submitPresent() {
    presentForm.transform(() => ({ form_id: 'F-LEG-002' })).post(props.urls.present, { preserveScroll: true });
}
function submitOpenAsChairForDay() {
    openNowForm.transform(() => ({ form_id: 'F-CHR-005' })).post(props.urls.openNow, { preserveScroll: true });
}

const adjournForm = useForm({ minutes_title: '', minutes_body: '' });
function submitAdjourn() {
    adjournForm
        .transform((data) => ({
            form_id: 'F-CHR-006',
            minutes_title: data.minutes_title.trim() || null,
            minutes_body: data.minutes_body,
        }))
        .post(`/meetings/${props.meeting.id}/adjourn`, { preserveScroll: true, onSuccess: () => adjournForm.reset() });
}

/* ----------------------------------------------- bill votes ------------ */
const castingBill = ref(null);
function castBillVote(bill, { value, explanation }) {
    castingBill.value = bill.id;
    router.post(bill.vote.cast_url, { value, explanation }, {
        preserveScroll: true,
        onFinish: () => {
            castingBill.value = null;
        },
    });
}

/* -------------------------------------------- refer to floor ----------- */
const referring = ref(null);
function referToFloor(bill) {
    referring.value = bill.id;
    router.post(bill.refer_url, {}, {
        preserveScroll: true,
        onFinish: () => {
            referring.value = null;
        },
    });
}

/* ------------------------------------------------- testimony ----------- */
const testimonyForm = useForm({ text: '' });
function submitTestimony() {
    testimonyForm.post(`/meetings/${props.meeting.id}/testimony`, {
        preserveScroll: true,
        onSuccess: () => testimonyForm.reset(),
    });
}

/* --------------------------------------------------- report ------------ */
const reportForm = useForm({ title: '', body: '', bill_id: '' });
const selectedReportBill = ref(null);
watch(() => reportForm.bill_id, (id) => {
    selectedReportBill.value = props.bills.find(bill => bill.id === id)
        ?? (selectedReportBill.value?.id === id ? selectedReportBill.value : null);
});
const reportBillOptions = computed(() => selectedReportBill.value && !props.bills.some(bill => bill.id === selectedReportBill.value.id)
    ? [selectedReportBill.value, ...props.bills] : props.bills);
function submitReport() {
    reportForm
        .transform((data) => ({
            form_id: 'F-CHR-004',
            title: data.title,
            body: data.body,
            bill_id: data.bill_id || null,
        }))
        .post(props.urls.reports, { preserveScroll: true, onSuccess: () => reportForm.reset() });
}
</script>

<template>
    <CivicPage :surface="surface" :title="committee.name">
        <template #intro>
            {{ t('c_civic_leg.cd_intro') }}<template v-if="bicameral"> {{ t('c_civic_leg.cd_intro_both') }}</template>
        </template>
        <template v-if="urls.room || meetingContext.explicit" #actions>
            <Link v-if="urls.room" :href="urls.room" class="btn btn--primary">{{ t('c_legislature_pages.committee_detail.open_room', 'Open this hearing’s room') }}</Link>
            <Link v-if="meetingContext.explicit" :href="urls.current" class="btn btn--secondary">{{ t('c_legislature_pages.committee_detail.current_work', 'Current committee work') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.cd_about') }}</p>
        </template>

        <Banner v-if="meetingContext.readOnly" tone="info" role="status">{{ t('c_legislature_pages.committee_detail.read_only', 'You are reading a closed hearing or committee. Filing controls are unavailable in this view.') }}</Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ================================== members =================== -->
        <FrameCard :title="t('c_civic_leg.cd_members_title')" :more="committee.legislature.href" :more-label="t('c_civic_leg.cd_all_committees')">
            <p class="cd-chips">
                <CivicChip :tone="committee.status === 'seated' ? 'ok' : 'info'" :icon="committee.status === 'seated' ? 'check' : 'clock'">{{ lw.committee(committee.status) }}</CivicChip>
                <span class="civ-note">
                    {{ t('c_legislature_pages.committees.reg_seats', { n: committee.seats }) }}
                    <template v-if="committee.by_kind"> · {{ t('c_civic_leg.cm_by_kind', { a: committee.by_kind.type_a, b: committee.by_kind.type_b }) }}</template>
                </span>
            </p>
            <p v-if="committee.by_kind" class="civ-note">
                {{ committee.split_basis
                    ? t('c_personal.cmr_split_line', { a: committee.by_kind.type_a, count: committee.by_kind.type_a, b: committee.by_kind.type_b, ca: committee.split_basis.type_a, cb: committee.split_basis.type_b })
                    : t('c_personal.cmr_split_line_unrecorded', { a: committee.by_kind.type_a, count: committee.by_kind.type_a, b: committee.by_kind.type_b }) }}
            </p>

            <ul v-if="committee.members.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_leg.cd_members_title')">
                <li v-for="member in committee.members" :key="member.member_id" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">{{ (member.name ?? '?').slice(0, 1) }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ member.name ?? t('c_legislature_pages.committee_detail.member_fallback', 'Member') }}</span>
                        <span class="frame-row-s">
                            <template v-if="member.seat_kind">{{ seatKindWord(member.seat_kind) }}</template>
                            <template v-if="member.seat_kind && viaWord(member.assigned_via)"> · </template>{{ viaWord(member.assigned_via) }}
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="member.is_chair" tone="info" icon="landmark">{{ t('c_civic_leg.cd_chair') }}</CivicChip>
                        <CivicChip v-else-if="committee.alternate && member.member_id === committee.alternate.member_id" tone="muted" icon="user">{{ t('c_civic_leg.cd_alternate') }}</CivicChip>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="users" :title="t('c_civic_leg.cd_no_members')" :body="t('c_civic_leg.cd_no_members_body')">
                <a :href="committee.legislature.href" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.cd_all_committees') }}</a>
            </EmptyState>
        </FrameCard>

        <!-- ================================== meeting =================== -->
        <FrameCard id="committee-meeting" :title="t('c_legislature_pages.committee_detail.meeting_title', 'Meeting')">
            <p class="civ-note">{{ t('c_civic_leg.cd_meeting_rule') }}</p>
            <!-- Ruling committee-no-chair: a quorum of the members meets with the next member in rank order as chair for the day. -->
            <p v-if="presence.members" class="civ-note">{{ t('c_civic_leg.cd_presence', { count: presence.members, present: presence.present, members: presence.members, needed: presence.needed }) }}</p>
            <!-- Work row W-1060: presence is the own mark of each member. Nobody confirms a mark. The page names who marked. -->
            <p v-if="presence.members" class="civ-note" data-presence-rule>{{ t('c_civic_leg.cd_presence_own_mark') }}</p>
            <p v-if="presence.marked && presence.marked.length" class="civ-note" data-presence-marked>{{ t('c_civic_leg.cd_presence_marked_today', { names: listText(presence.marked) }) }}</p>
            <p v-if="presence.chair_for_day" class="civ-note">{{ t('c_civic_leg.cd_chair_for_day') }}</p>
            <div v-if="can.markPresent || can.openAsChairForDay" class="civ-actions">
                <Btn v-if="can.markPresent" variant="secondary" size="sm" :disabled="presentForm.processing" @click="submitPresent">{{ t('c_civic_leg.cd_mark_present') }}</Btn>
                <Btn v-if="can.openAsChairForDay" variant="primary" size="sm" :disabled="openNowForm.processing" @click="submitOpenAsChairForDay">{{ t('c_civic_leg.cd_open_no_chair') }}</Btn>
            </div>
            <p v-if="can.openAsChairForDay" class="civ-note">{{ t('c_civic_leg.cd_open_no_chair_rule') }}</p>
            <template v-if="meeting">
                <CivicSteps :steps="meetingSteps" :current="meeting.status === 'adjourned' ? null : meeting.status" :finished="meeting.status === 'adjourned'" :label="t('c_civic_leg.cd_mt_steps')" />
                <p class="civ-note frame-card-foot">
                    {{ t('c_civic_leg.cd_mt_when', { when: fmt(meeting.scheduled_for) }) }} {{ t('c_civic_leg.cd_public') }}
                </p>
                <!-- Work row W-1060: the record of the meeting names the members who marked their own presence that day. -->
                <p v-if="meeting.marked_present" class="civ-note" data-meeting-marked>
                    {{ meeting.marked_present.names.length
                        ? t('c_civic_leg.cd_mt_marked', { on: meeting.marked_present.on, names: listText(meeting.marked_present.names) })
                        : t('c_civic_leg.cd_mt_marked_none', { on: meeting.marked_present.on }) }}
                </p>
                <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_leg.cd_agenda') }}</h3>
                <ol v-if="meeting.agenda.length" class="frame-list">
                    <li v-for="(item, i) in meeting.agenda" :key="i" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ item }}</span></span>
                    </li>
                </ol>
                <p v-else class="civ-note">{{ t('c_civic_leg.cd_no_agenda') }}</p>

                <div v-if="can.setAgenda && formMeta('F-CHR-002')" class="frame-card-foot cd-block">
                    <FormCard :form="formMeta('F-CHR-002')" :inertia-form="agendaForm" :submit-label="t('c_legislature_pages.committee_detail.set_agenda', 'Set agenda')" @submit="submitAgenda">
                        <Field :label="t('c_legislature_pages.committee_detail.agenda_items', 'Agenda items (one per line)')" :hint="t('c_civic_leg.cd_agenda_hint')" :error="agendaForm.errors.agenda ?? agendaForm.errors.constitution">
                            <template #control="{ id, invalid, describedBy }">
                                <textarea :id="id" v-model="agendaForm.agenda_text" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            </template>
                        </Field>
                    </FormCard>
                </div>

                <div v-if="can.open && formMeta('F-CHR-005')" class="frame-card-foot cd-block">
                    <FormCard :form="formMeta('F-CHR-005')" :inertia-form="openForm" :submit-label="t('c_legislature_pages.committee_detail.open_meeting', 'Open the meeting')" @submit="submitOpen" />
                </div>
                <div v-if="can.adjourn && formMeta('F-CHR-006')" class="frame-card-foot cd-block">
                    <FormCard :form="formMeta('F-CHR-006')" :inertia-form="adjournForm" :submit-label="t('c_legislature_pages.committee_detail.adjourn_meeting', 'Adjourn the meeting')" @submit="submitAdjourn">
                        <Field :label="t('c_legislature_pages.committee_detail.minutes_title', 'Minutes title (optional)')" :error="adjournForm.errors.minutes_title">
                            <template #control="{ id, invalid, describedBy }">
                                <input :id="id" v-model="adjournForm.minutes_title" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <Field :label="t('c_legislature_pages.committee_detail.minutes_body', 'Minutes')" :hint="t('c_legislature_pages.committee_detail.minutes_hint')" :error="adjournForm.errors.minutes_body ?? adjournForm.errors.constitution" required>
                            <template #control="{ id, invalid, describedBy }">
                                <textarea :id="id" v-model="adjournForm.minutes_body" class="field-input" rows="4" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            </template>
                        </Field>
                    </FormCard>
                </div>
            </template>
            <template v-else>
                <EmptyState icon="clock" :title="t('c_legislature_pages.committee_detail.no_meeting', 'No meeting scheduled.')" :body="can.call ? t('c_civic_leg.cd_call_body') : t('c_civic_leg.cd_who_calls')" />
                <div v-if="can.call && formMeta('F-CHR-001')" class="frame-card-foot cd-block">
                    <FormCard :form="formMeta('F-CHR-001')" :inertia-form="meetingForm" :submit-label="t('c_legislature_pages.committee_detail.call_meeting', 'Call meeting')" @submit="submitMeeting">
                        <Field :label="t('c_legislature_pages.committee_detail.scheduled_for', 'Scheduled for')" :error="meetingForm.errors.scheduled_for ?? meetingForm.errors.constitution">
                            <template #control="{ id, invalid, describedBy }">
                                <input :id="id" v-model="meetingForm.scheduled_for" class="field-input" type="datetime-local" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <Field :label="t('c_legislature_pages.committee_detail.agenda_items', 'Agenda items (one per line)')">
                            <template #control="{ id }">
                                <textarea :id="id" v-model="meetingForm.agenda_text" class="field-input" rows="3"></textarea>
                            </template>
                        </Field>
                    </FormCard>
                </div>
            </template>
            <FlowLaunchCards surface="legislature.committee.chair" :subject="'committee:' + committee.id" :level="3" />
        </FrameCard>

        <!-- ================================== bills ===================== -->
        <FrameCard :title="t('c_legislature_pages.committee_detail.bills_title', 'Bills before the committee')">
            <p v-if="meetingContext.explicit" class="civ-note">{{ t('c_legislature_pages.committee_detail.bills_scope', 'These bills and reports belong to the committee as a whole. The hearing and testimony shown here belong to the selected meeting.') }}</p>
            <EmptyState v-if="!bills.length" icon="file-text" :title="t('c_civic_leg.cd_no_bills')" :body="t('c_civic_leg.cd_no_bills_body')" />
            <ul v-else class="frame-list" :aria-label="t('c_legislature_pages.committee_detail.bills_title', 'Bills before the committee')">
                <li v-for="bill in bills" :key="bill.id" class="frame-row cd-bill">
                    <span class="frame-row-main">
                        <Link :href="bill.href ?? `/bills/${bill.id}`" class="frame-row-t">{{ bill.title }}</Link>
                        <span class="cd-chips">
                            <CivicChip :tone="billChip(bill.status)[0]" :icon="billChip(bill.status)[1]">{{ billWord(bill.status) }}</CivicChip>
                            <CivicChip v-if="bill.report" tone="ok" icon="file-text">{{ t('c_legislature_pages.committee_detail.latest_report', { when: fmt(bill.report.filed_at) }) }}</CivicChip>
                            <Link v-if="bill.report?.href" class="cd-link" :href="bill.report.href" preserve-state preserve-scroll>{{ t('c_civic_leg.cd_read_report') }}</Link>
                        </span>

                        <span v-if="bill.vote" class="cd-vote">
                            <VoteTally
                                v-bind="bill.vote.tally"
                                stage="committee"
                                :can-cast="can.vote && meetingOpen && bill.vote.open && !bill.vote.my_cast"
                                :casting="castingBill === bill.id"
                                @cast="castBillVote(bill, $event)"
                            />
                            <span v-if="bill.vote.my_cast && bill.vote.open"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.cm_cast_recorded') }}</CivicChip></span>
                            <span v-else-if="bill.vote.open && !can.vote" class="civ-note">{{ t('c_civic_leg.cd_who_votes') }}</span>
                            <span v-if="bill.vote.open && !meetingOpen" class="civ-note" role="status">
                                {{ t('c_civic_leg.cd_vote_needs_meeting') }}
                                <a v-if="!can.openNow" class="cd-link" href="#committee-meeting">{{ t('c_civic_leg.cd_vote_meeting_link') }}</a>
                            </span>
                            <span v-if="bill.vote.open && !meetingOpen && can.openNow">
                                <Btn variant="primary" size="sm" :disabled="openNowForm.processing" @click="submitOpenNow">{{ t('c_civic_leg.cd_open_for_vote') }}</Btn>
                            </span>
                            <details v-if="bill.vote.casts.length">
                                <summary class="cd-summary">{{ t('c_legislature_pages.committee_detail.published_casts', { count: bill.vote.casts.length }) }}</summary>
                                <div class="civ-scroll"><VoteCastList :casts="bill.vote.casts" :group-by-kind="bicameral" /></div>
                            </details>
                        </span>
                        <span v-else-if="bill.status === 'in_committee'" class="frame-row-s">{{ t('c_civic_leg.cd_vote_opens') }}</span>
                        <span v-if="can.refer && !bill.referable" class="frame-row-s">{{ t('c_civic_leg.cd_refer_wait') }}</span>
                    </span>
                    <span v-if="can.refer" class="frame-row-end">
                        <Btn variant="primary" size="sm" :disabled="!bill.referable || referring === bill.id" @click="referToFloor(bill)">{{ t('c_civic_leg.cd_refer') }}</Btn>
                    </span>
                </li>
            </ul>
            <p v-if="bills.length" class="civ-note frame-card-foot">{{ t('c_legislature_pages.committee_detail.bills_showing', { count: bills.length }) }}</p>
            <HistoryPager cursor-key="bills_cursor" :pages="billPages" :only="recordPageProps" :first="billPages.first ?? urls.current" :label="t('c_legislature_pages.committee_detail.bill_pages', 'Committee bill pages')" />
            <p v-if="bills.length && !can.refer" class="civ-note frame-card-foot">{{ t('c_civic_leg.cd_who_refers') }}</p>
        </FrameCard>

        <!-- ================================== reports =================== -->
        <FrameCard id="committee-reports" :title="t('c_legislature_pages.committee_detail.reports_title', 'Published committee reports')">
            <ul v-if="reports.length" class="frame-list" :aria-label="t('c_legislature_pages.committee_detail.reports_title', 'Published committee reports')">
                <li v-for="report in reports" :key="report.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="report.href" class="frame-row-t" preserve-state preserve-scroll>{{ report.title }}</Link>
                        <span v-if="report.excerpt" class="frame-row-s">{{ report.excerpt }}</span>
                        <span class="frame-row-s">
                            {{ t('c_legislature_pages.committee_detail.filed', { when: fmt(report.filed_at) }) }}
                            <template v-if="report.bill"> · <Link :href="report.bill.href">{{ report.bill.title }}</Link></template>
                            <template v-else> · {{ t('c_civic_leg.cd_report_whole') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <Link :href="report.href" class="btn btn--ghost btn--sm" preserve-state preserve-scroll :aria-label="t('c_civic_leg.cd_read_aria', { title: report.title })">{{ t('c_civic_leg.cd_read') }}</Link>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="t('c_civic_leg.cd_no_reports')" :body="t('c_civic_leg.cd_no_reports_body')" />
            <HistoryPager cursor-key="reports_cursor" :pages="reportPages" :only="recordPageProps" :first="reportPages.first ?? urls.current" :label="t('c_legislature_pages.committee_detail.report_pages', 'Committee report pages')" />
        </FrameCard>

        <FrameCard v-if="selectedReport" id="committee-report-detail" :title="selectedReport.title">
            <p class="civ-note">{{ t('c_legislature_pages.committee_detail.filed', { when: fmt(selectedReport.filed_at) }) }}<template v-if="selectedReport.actor"> · {{ selectedReport.actor }}</template></p>
            <p v-if="selectedReport.body" class="cd-body">{{ selectedReport.body }}</p>
            <p v-else class="civ-note">{{ t('c_legislature_pages.committee_detail.report_unavailable', 'The report publication is unavailable.') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link v-if="selectedReport.bill" :href="selectedReport.bill.href" class="btn btn--secondary btn--sm">{{ t('c_legislature_pages.committee_detail.read_bill', { title: selectedReport.bill.title }) }}</Link>
                <Link :href="selectedReport.close_href" class="btn btn--ghost btn--sm" preserve-state preserve-scroll>{{ t('c_legislature_pages.committee_detail.close_report', 'Close report') }}</Link>
            </div>
            <p v-if="selectedReport.seq" class="civ-note frame-card-foot">{{ t('c_civic_leg.cd_in_record') }}</p>
        </FrameCard>

        <div class="civ-split">
            <!-- ============================== testimony ================ -->
            <FrameCard :title="meetingContext.explicit ? t('c_legislature_pages.committee_detail.testimony_hearing', 'Testimony for this hearing') : t('c_legislature_pages.committee_detail.testimony_committee', 'Committee testimony')">
                <p class="civ-note">{{ t('c_civic_leg.cd_testimony_note') }}</p>
                <ul v-if="testimony.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_leg.cd_testimony_list')">
                    <li v-for="row in testimony" :key="row.seq" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.who }}</span>
                            <span class="cd-body">{{ row.text }}</span>
                            <span class="frame-row-s">{{ fmt(row.recorded_at) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <a :href="row.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.cd_record') }}</a>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="message-square" :title="t('c_legislature_pages.committee_detail.no_testimony', 'No testimony recorded yet.')" />
                <nav v-if="testimonyPages.previous || testimonyPages.next" class="civ-actions frame-card-foot" :aria-label="t('c_legislature_pages.committee_detail.testimony_pages', 'Testimony pages')">
                    <Link v-if="testimonyPages.previous" :href="testimonyPages.previous" class="btn btn--ghost btn--sm" preserve-scroll preserve-state>{{ t('c_legislature_pages.committee_detail.newer_testimony', 'Newer testimony') }}</Link>
                    <Link v-if="testimonyPages.next" :href="testimonyPages.next" class="btn btn--ghost btn--sm" preserve-scroll preserve-state>{{ t('c_legislature_pages.committee_detail.older_testimony', 'Older testimony') }}</Link>
                </nav>

                <div v-if="meeting && can.testify" class="civ-form frame-card-foot">
                    <Field :label="t('c_legislature_pages.committee_detail.submit_testimony', 'Submit testimony')" :hint="t('c_civic_leg.cd_testimony_hint')" :error="testimonyForm.errors.text ?? testimonyForm.errors.constitution">
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="testimonyForm.text" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <Btn variant="secondary" size="sm" :disabled="testimonyForm.processing || !testimonyForm.text.trim()" @click="submitTestimony">{{ t('c_legislature_pages.committee_detail.enter_record', 'Enter into the record') }}</Btn>
                    </div>
                </div>
                <p v-else-if="!meeting" class="civ-note frame-card-foot">{{ t('c_civic_leg.cd_testimony_needs') }}</p>
                <p v-else-if="!meetingContext.readOnly" class="civ-note frame-card-foot">{{ t('c_civic_leg.cd_who_testifies') }}</p>
            </FrameCard>

            <!-- ============================== report form =============== -->
            <FrameCard :title="t('c_legislature_pages.committee_detail.report_h2', 'Committee report')">
                <FormCard v-if="can.fileReport && formMeta('F-CHR-004')" :form="formMeta('F-CHR-004')" :inertia-form="reportForm" :submit-label="t('c_legislature_pages.committee_detail.file_report', 'File report')" @submit="submitReport">
                    <Field :label="t('c_legislature_pages.committee_detail.field_title', 'Title')" :error="reportForm.errors.title" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="reportForm.title" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages.committee_detail.report_body', 'Report body')" :error="reportForm.errors.body ?? reportForm.errors.constitution" required>
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="reportForm.body" class="field-input" rows="4" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages.committee_detail.about_bill', 'About bill (optional)')" :hint="t('c_legislature_pages.committee_detail.report_choose', 'Choose a bill from the current bill page, or page through the bills above. Your chosen bill stays selected while you browse.')">
                        <template #control="{ id }">
                            <select :id="id" v-model="reportForm.bill_id" class="select">
                                <option value="">{{ t('c_civic_leg.cd_bill_none') }}</option>
                                <option v-for="bill in reportBillOptions" :key="bill.id" :value="bill.id">{{ bill.title }}</option>
                            </select>
                        </template>
                    </Field>
                </FormCard>
                <p v-else class="civ-note">{{ t('c_civic_leg.cd_who_reports') }}</p>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.cd-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0; }
.cd-bill { align-items: flex-start; }
.cd-vote { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-2); min-inline-size: 0; }
.cd-link { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); }
.cd-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.cd-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.cd-block { display: block; }
</style>

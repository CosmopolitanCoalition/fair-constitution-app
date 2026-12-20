<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/SessionConsole — FE-C3 (PHASE_C_DESIGN_frontend.md §B.2;
 * surface legislature/session-console).
 *
 * Call & open (F-SPK-001) · attendance + the PEG quorum meter(s)
 * (F-LEG-002 / F-SPK-003 — two meters per kind in bicameral chambers,
 * q-ledger #q7) · the locked AgendaStrip (F-SPK-002) · motions with
 * VoteTally + VoteCastList (F-LEG-007 / F-LEG-004 / F-SPK-004) ·
 * statements (F-LEG-006) · adjourn & minutes (F-SPK-009 — re-arms CLK-02,
 * the receipt renders in the flash).
 *
 * Public gallery with role-scoped controls; every POST is one engine
 * filing — 422s surface verbatim as errors.constitution.
 */
import { computed, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
// Work row W-0921: on a shared display the ballot and the vote are marked on the person's own phone.
import OwnPhoneCard from '@/Components/Frame/OwnPhoneCard.vue';
import { useI18n } from 'vue-i18n';
import LegislatureWorkspaceNav from '@/Components/Legislature/LegislatureWorkspaceNav.vue';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import AgendaStrip from '@/Components/Legislature/AgendaStrip.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import RankList from '@/Components/Electoral/RankList.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue'; // lane civic-endorse (W-0700)
// Lane GF4: the guided flow of a floor vote, beside the open vote (resources/flows/chamber-vote.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';

// The prop ownPhone ({ url, note }) is set on a TV kiosk session only (App\Support\OwnPhone).
const ownPhone = computed(() => { const own = usePage().props?.ownPhone; return own && typeof own.url === 'string' && own.url !== '' ? own : null; });

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    workspace: { type: Object, required: true },
    legislature: { type: Object, required: true },
    session: { type: Object, default: null },
    dueBanner: { type: Object, default: null },
    motions: { type: Array, default: () => [] },
    /* The hours a floor vote stays open here (a setting), and the range the Speaker may set. */
    voteClosing: { type: Object, default: () => ({ hours: null, min: 1, max: 1 }) },
    speakerBallot: { type: Object, default: null },
    myAttendanceMarked: { type: Boolean, default: false },
    can: { type: Object, required: true },
});

const page = usePage();
const { t } = useI18n();
const text = key => t('c_legislature_workspace.' + key);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

const live = computed(
    () => props.session !== null && ['scheduled', 'open', 'failed_quorum'].includes(props.session.status),
);
const bicameral = computed(() => props.legislature.mode === 'bicameral');
const noSpeaker = computed(() => !props.workspace.hasSpeaker);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

/* ------------------------------------------------------------- call ---- */
const callForm = useForm({ open_now: true });
function callSession() {
    callForm.post(`/legislatures/${props.legislature.id}/sessions`, { preserveScroll: true });
}

/* ------------------------------------------------- speaker balloting --- */
const launching = ref(false);
function launchBallot() {
    launching.value = true;
    router.post(`/legislatures/${props.legislature.id}/speaker-ballot`, {}, {
        preserveScroll: true,
        onFinish: () => {
            launching.value = false;
        },
    });
}

const speakerRanking = ref(
    (props.speakerBallot?.candidates ?? []).map((c) => ({ id: c.id, name: c.name, chips: [] })),
);
const castingBallot = ref(false);
function castSpeakerRanking() {
    const ballot = props.speakerBallot?.vote;
    if (!ballot) return;
    castingBallot.value = true;
    router.post(`/votes/${ballot.vote_id}/cast`, {
        rankings: speakerRanking.value.map((c) => c.id),
    }, {
        preserveScroll: true,
        onFinish: () => {
            castingBallot.value = false;
        },
    });
}

/* ------------------------------------------------------- attendance ---- */
const marking = ref(false);
function markPresent() {
    marking.value = true;
    router.post(`/sessions/${props.session.id}/attendance`, {}, {
        preserveScroll: true,
        onFinish: () => {
            marking.value = false;
        },
    });
}

const publishing = ref(false);
function publishQuorum() {
    publishing.value = true;
    router.post(`/sessions/${props.session.id}/quorum`, {}, {
        preserveScroll: true,
        onFinish: () => {
            publishing.value = false;
        },
    });
}

const compelling = ref(false);
function compel() {
    compelling.value = true;
    router.post(`/sessions/${props.session.id}/compel`, {}, {
        preserveScroll: true,
        onFinish: () => {
            compelling.value = false;
        },
    });
}

/* Per-kind live presence (display only — the engine recounts at F-SPK-003). */
const presentCount = computed(() => props.session?.present ?? 0);
function kindPresent(kind) {
    const seatKind = kind === 'type_a' ? 'type_a' : 'type_b';
    return (props.session?.attendance ?? []).filter(
        (row) => row.seat_kind === seatKind && ['present', 'compelled'].includes(row.status),
    ).length;
}

/* Session and motion states in words (lane R4). */
const SESSION_WORD = {
    scheduled: () => t('c_civic_frame.ses_scheduled'),
    open: () => t('c_civic_frame.ses_open'),
    adjourned: () => t('c_civic_frame.ses_adjourned'),
    failed_quorum: () => t('c_civic_frame.ses_failed_quorum'),
    cancelled: () => t('c_civic_frame.ses_cancelled'),
};
const sessionWord = (s) => (Object.prototype.hasOwnProperty.call(SESSION_WORD, s) ? SESSION_WORD[s]() : t('c_civic_frame.stage_unknown'));
const MOTION_WORD = {
    submitted: () => t('c_civic_frame.mot_submitted'),
    recognized: () => t('c_civic_frame.mot_recognized'),
    debated: () => t('c_civic_frame.mot_debated'),
    voted: () => t('c_civic_frame.mot_pending'),
    adopted: () => t('c_civic_frame.mot_adopted'),
    failed: () => t('c_civic_frame.mot_failed'),
    withdrawn: () => t('c_civic_frame.mot_withdrawn'),
};
const motionWord = (s) => (Object.prototype.hasOwnProperty.call(MOTION_WORD, s) ? MOTION_WORD[s]() : t('c_civic_frame.stage_unknown'));
const MOTION_KIND = {
    procedural: () => t('c_legislature_workspace.session_console.motion_procedural', 'procedural'),
    adjourn: () => t('c_legislature_workspace.session_console.motion_adjourn', 'adjourn'),
    replace_speaker: () => t('c_legislature_workspace.session_console.motion_replace_speaker', 'replace speaker'),
    other: () => t('c_legislature_workspace.session_console.motion_other', 'other'),
    transcript_power: () => t('c_transcript.motion_power'),
    transcript_power_end: () => t('c_transcript.motion_power_end'),
    transcript_service: () => t('c_transcript.motion_service'),
};
const motionKind = (k) => (Object.prototype.hasOwnProperty.call(MOTION_KIND, k) ? MOTION_KIND[k]() : t('c_civic_frame.mot_kind_other'));

const attendanceBadges = computed(() => ({
    present: { tone: 'ok', icon: 'check', text: t('c_legislature_workspace.session_console.badge_present', 'Present') },
    absent: { tone: 'warn', icon: 'alert-triangle', text: t('c_legislature_workspace.session_console.badge_absent', 'Absent') },
    compelled: { tone: 'info', icon: 'shield', text: t('c_legislature_workspace.session_console.badge_compelled', 'Compelled') },
    excused: { tone: 'muted', icon: 'minus', text: t('c_legislature_workspace.session_console.badge_excused', 'Excused') },
}));

/* ------------------------------------------------------------ agenda --- */
function reorderAgenda(from, to) {
    const unlocked = props.session.agenda.filter((item) => !item.locked);
    const lockedCount = props.session.agenda.length - unlocked.length;
    const a = from - lockedCount;
    const b = to - lockedCount;
    if (a < 0 || b < 0) return;
    const next = [...unlocked];
    const [moved] = next.splice(a, 1);
    next.splice(b, 0, moved);
    router.post(`/sessions/${props.session.id}/agenda`, {
        items: next.map((item) => ({
            kind: item.raw_kind ?? 'general',
            title: item.title,
            ref_type: item.subject?.type ?? null,
            ref_id: item.ref_id,
            status: item.status,
        })),
    }, { preserveScroll: true });
}

/* ------------------------------------------------------------ motion --- */
const motionForm = useForm({ kind: 'procedural', text: '', wait_for_speaker: false, speech_offer_id: '', translation_offer_id: '' });
/* Work rows W-1019 and W-1020: the chamber decides on its transcript by a motion. A motion that
   sets the transcript services names accounts volunteers offered to this community, or none. */
const serviceOffers = ref(null);
watch(() => motionForm.kind, async (kind) => {
    if (kind !== 'transcript_service' || serviceOffers.value !== null || !props.legislature.jurisdiction_id) return;
    try {
        const r = await fetch('/transcript-services/offers?jurisdiction_id=' + encodeURIComponent(props.legislature.jurisdiction_id), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        serviceOffers.value = r.ok ? ((await r.json()).offers || []) : [];
    } catch { serviceOffers.value = []; }
});
const offersOf = (kind) => (serviceOffers.value || []).filter(o => o.kind === kind);

/* F-SPK-011 / F-SPK-012: the Speaker puts a waiting question to the vote, and closes a vote that is due. */
const putHours = ref(props.voteClosing?.hours ?? null);
const putting = ref(null);
function putQuestion(motionId) {
    putting.value = motionId;
    router.post(`/motions/${motionId}/put`, { closes_in_hours: putHours.value || null }, {
        preserveScroll: true,
        onFinish: () => { putting.value = null; },
    });
}
/* Ruling speaker-early-close: the Speaker ends an open vote now, or sets a new closing time (F-SPK-012). */
const moveHours = ref(props.voteClosing?.hours ?? null);
function endVote(voteId) {
    closingVote.value = voteId;
    router.post(`/votes/${voteId}/end`, {}, { preserveScroll: true, onFinish: () => { closingVote.value = null; } });
}
function moveVote(voteId) {
    closingVote.value = voteId;
    router.post(`/votes/${voteId}/move`, { closes_in_hours: moveHours.value || null }, { preserveScroll: true, onFinish: () => { closingVote.value = null; } });
}
/* Ruling waiting-question-timer: a member asks that a waiting question be put (F-LEG-053); the Speaker
   joins waiting questions and sets their order (F-SPK-013). */
const arranging = ref(false);
const joinPicked = ref([]);
function demandQuestion(motionId) {
    putting.value = motionId;
    router.post(`/motions/${motionId}/demand`, {}, { preserveScroll: true, onFinish: () => { putting.value = null; } });
}
function arrange(payload) {
    arranging.value = true;
    router.post(`/legislatures/${props.legislature.id}/waiting-questions`, payload, {
        preserveScroll: true,
        onSuccess: () => { joinPicked.value = []; },
        onFinish: () => { arranging.value = false; },
    });
}
function joinQuestions() {
    arrange({ join: joinPicked.value });
}
function moveFirst(motionId) {
    const waiting = props.motions.filter((m) => m.demands_needed != null).map((m) => m.id);
    arrange({ order: [motionId, ...waiting.filter((id) => id !== motionId)] });
}
const closingVote = ref(null);
function closeVote(voteId) {
    closingVote.value = voteId;
    router.post(`/votes/${voteId}/close`, {}, {
        preserveScroll: true,
        onFinish: () => { closingVote.value = null; },
    });
}
function submitMotion() {
    motionForm.post(`/sessions/${props.session.id}/motions`, {
        preserveScroll: true,
        onSuccess: () => motionForm.reset('text'),
    });
}

const castingVote = ref(null);
function castOnVote(voteId, payload) {
    castingVote.value = voteId;
    router.post(`/votes/${voteId}/cast`, payload, {
        preserveScroll: true,
        onFinish: () => {
            castingVote.value = null;
        },
    });
}

const tiebreakValue = ref('yes');
const breaking = ref(null);
function breakTie(voteId) {
    breaking.value = voteId;
    router.post(`/votes/${voteId}/tiebreak`, { value: tiebreakValue.value }, {
        preserveScroll: true,
        onFinish: () => {
            breaking.value = null;
        },
    });
}

/* --------------------------------------------------------- statement --- */
const statementForm = useForm({ body: '' });
function submitStatement() {
    statementForm.post(`/sessions/${props.session.id}/statements`, {
        preserveScroll: true,
        onSuccess: () => statementForm.reset(),
    });
}

/* ----------------------------------------------------------- adjourn --- */
/* Lane minutes-rooms (W-0692): the adjourn form opens with a draft built from the record.
   The Speaker adds an addendum. The counts are read again from the record when the
   minutes are published, so the draft shown here cannot change them. */
const adjournForm = useForm({ minutes_body: '', from_record: true, addendum: '' });
const minutesDraft = ref(null);
const draftLoading = ref(false);
const draftError = ref(null);
async function loadMinutesDraft() {
    if (!props.session) return;
    draftLoading.value = true;
    draftError.value = null;
    try {
        const r = await fetch(`/sessions/${props.session.id}/minutes-draft`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(String(r.status));
        minutesDraft.value = (await r.json()).draft ?? null;
    } catch {
        draftError.value = t('c_personal.mnr_draft_failed');
    } finally {
        draftLoading.value = false;
    }
}
if (props.can.adjourn) loadMinutesDraft();
function adjourn() {
    adjournForm.post(`/sessions/${props.session.id}/adjourn`, { preserveScroll: true });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_workspace.session_console.title', { name: legislature.name }, 'Session console: {name}')">
        <template #intro>{{ t('c_civic_frame.ses_intro') }}</template>
        <template #actions>
            <Link :href="`/legislatures/${legislature.id}/sessions`" class="btn btn--ghost">{{ t('c_legislature_workspace.session_console.all_sessions', 'All sessions') }}</Link>
            <Link v-if="session" :href="`/legislatures/${legislature.id}/session?session=${session.id}`" class="btn btn--ghost">{{ t('c_legislature_workspace.session_console.browse_full', 'Browse this session’s full record') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ses_about') }}</p>
        </template>

        <LegislatureWorkspaceNav :workspace="workspace" active="session" />
        <nav v-if="session && live" class="civ-actions" :aria-label="text('session_sections')">
            <a href="#session-attendance">{{ text('attendance') }}</a>
            <a href="#session-agenda">{{ text('agenda') }}</a>
            <a href="#session-motions">{{ text('motions') }}</a>
            <a href="#session-minutes">{{ text('minutes') }}</a>
        </nav>

        <!-- §10-1 gallery: a session is a civic proceeding, public to watch. -->
        <Banner v-if="can.isGallery" tone="info" role="status">
            {{ text('gallery') }}
        </Banner>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- ============================================ CLK-02 due ====== -->
        <Banner v-if="dueBanner" :tone="dueBanner.days_left <= 14 ? 'warning' : 'info'" role="status">
            {{ t('c_legislature_workspace.session_console.due_banner', { days: dueBanner.days_left, unit: dueBanner.days_left === 1 ? t('c_legislature_workspace.session_console.day', 'day') : t('c_legislature_workspace.session_console.days', 'days'), due: dueBanner.due_at }, 'Session due in {days} {unit} (by {due}). Discretion can never produce "no session"; the scheduler compels it.') }}
        </Banner>

        <!-- ================================== speaker balloting ========= -->
        <FrameCard v-if="noSpeaker" :title="text('speaker_election')">
            <p>{{ text('speaker_election_waiting') }}</p>

            <template v-if="speakerBallot?.vote && speakerBallot.vote.status === 'open'">
                <p class="civ-note ses-gap">
                    {{ t('c_legislature_workspace.session_console.balloting_open', { cast: speakerBallot.cast_count, serving: legislature.serving }, 'balloting open: {cast} of {serving} serving have cast · closes at full participation') }}
                </p>
                <VoteTally
                    mode="unicameral"
                    threshold-class="rcv"
                    :serving="speakerBallot.vote.serving"
                    :required-yes="speakerBallot.vote.requiredYes"
                    :tallies="speakerBallot.vote.tallies"
                    :quorum="speakerBallot.vote.quorum"
                    :outcome="speakerBallot.vote.outcome"
                    :closes-at="speakerBallot.vote.closesAt"
                />
                <OwnPhoneCard v-if="can.vote && ownPhone" :card="ownPhone" />
                <h3 v-if="can.vote && !ownPhone" class="civ-section-title frame-card-foot">{{ t('c_legislature_workspace.session_console.your_ranking', 'Your ranking') }}</h3>
                <RankList v-if="can.vote && !ownPhone" v-model="speakerRanking" :seats="speakerRanking.length" :removable="false" />
                <div v-if="can.vote && !ownPhone" class="civ-actions">
                    <Btn variant="primary" :disabled="castingBallot" @click="castSpeakerRanking">{{ t('c_civic_frame.ses_file_ranking') }}</Btn>
                    <span class="civ-note">{{ t('c_civic_frame.ses_public_rankings') }}</span>
                </div>
            </template>

            <template v-else>
                <div v-if="can.launchSpeakerBallot" class="civ-actions ses-gap">
                    <Btn variant="primary" :disabled="launching" @click="launchBallot">{{ t('c_legislature_workspace.session_console.open_balloting', 'Open the speaker balloting') }}</Btn>
                </div>
                <template v-if="speakerBallot?.vote && speakerBallot.vote.status === 'closed'">
                    <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ses_last_ballot') }}</p>
                </template>
            </template>

            <template v-if="speakerBallot?.rounds?.rounds?.length">
                <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_frame.ses_rounds') }}</h3>
                <div v-for="round in speakerBallot.rounds.rounds" :key="round.round" class="ses-round">
                    <span class="frame-row-t">{{ t('c_legislature_workspace.session_console.round_label', { n: round.round }, 'round {n}') }}: {{ round.action }}{{ round.subject ? ` · ${round.subject}` : '' }}</span>
                    <p class="civ-note mono" data-no-i18n>
                        <template v-for="tally in round.tallies" :key="tally.member_id">
                            {{ tally.name }}: {{ tally.votes }}&ensp;
                        </template>
                    </p>
                </div>
                <p v-if="speakerBallot.rounds.winner"><CivicChip tone="ok" icon="check">{{ t('c_civic_frame.ses_winner', { name: speakerBallot.rounds.winner }) }}</CivicChip></p>
            </template>
        </FrameCard>

        <!-- ======================================== call & open ========= -->
        <FrameCard v-if="!live" :title="t('c_legislature_workspace.session_console.call_open_title', 'Call & open a session')">
            <EmptyState v-if="!session" icon="landmark" :title="t('c_civic_frame.ses_never_title')" :body="t('c_civic_frame.ses_never_body')">
                <Link :href="`/legislatures/${legislature.id}/chamber#first-sessions`" class="btn btn--ghost btn--sm">{{ t('c_legislature_workspace.session_console.chamber_checklist', 'Chamber checklist') }}</Link>
            </EmptyState>
            <FormCard
                v-if="can.isSpeaker && formMeta('F-SPK-001')"
                :form="formMeta('F-SPK-001')"
                :inertia-form="callForm"
                :submit-label="t('c_legislature_workspace.session_console.call_open_submit', 'Call & open session')"
                :processing-label="t('c_legislature_workspace.session_console.calling', 'Calling…')"
                @submit="callSession"
            >
                <p class="field-hint">
                    {{ t('c_legislature_workspace.session_console.call_hint', 'Opens immediately: serving + quorum snapshot through the protected functions; attendance rows materialize absent until members register.') }}
                </p>
            </FormCard>
            <p v-else-if="!noSpeaker" class="civ-note">{{ t('c_civic_frame.ses_called_by') }}</p>
            <FlowLaunchCards surface="legislature.session.speaker" :subject="'legislature:' + legislature.id" :level="3" />
            <!-- Work rows W-0889 and W-0890: the member's guide and the clerk's guide of the same sitting. -->
            <FlowLaunchCards surface="legislature.session.member" :subject="'legislature:' + legislature.id" :level="3" />
            <FlowLaunchCards surface="legislature.session.clerk" :subject="'legislature:' + legislature.id" :level="3" />
        </FrameCard>

        <!-- ===================================== the live session ======= -->
        <template v-if="session && live">
            <FrameCard :title="t('c_legislature_workspace.session_console.session_no', { n: session.session_no }, 'Session {n}')">
                <p><CivicChip :tone="session.status === 'open' ? 'ok' : session.status === 'failed_quorum' ? 'bad' : 'info'">{{ sessionWord(session.status) }}</CivicChip></p>
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ses_opened', { opened: fmt(session.opened_at), serving: session.serving_at_open }) }}</p>
            </FrameCard>

            <!-- ================================ attendance & quorum ===== -->
            <FrameCard id="session-attendance" :title="t('c_legislature_workspace.session_console.attendance_title', 'Attendance & the quorum call')">
                <div class="civ-actions ses-gap-end">
                    <Btn
                        v-if="can.attendance && !myAttendanceMarked"
                        variant="primary"
                        size="sm"
                        :disabled="marking"
                        @click="markPresent"
                    >{{ t('c_civic_frame.ses_present') }}</Btn>
                    <CivicChip v-else-if="myAttendanceMarked" tone="ok" icon="check">{{ t('c_legislature_workspace.session_console.attendance_registered', 'Your attendance is registered') }}</CivicChip>
                    <span class="civ-note">{{ t('c_civic_frame.ses_attendance_note') }}</span>
                </div>

                <ul class="frame-list ses-gap-end" :aria-label="t('c_legislature_workspace.session_console.attendance_record', 'Attendance record')">
                    <li v-for="row in session.attendance" :key="row.member_id" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">{{ row.seat_no }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.name }}</span>
                            <span v-if="bicameral" class="frame-row-s">{{ row.seat_kind === 'type_b' ? t('c_civic_frame.ch_panel_seat') : t('c_civic_frame.ch_district_seat') }}</span>
                        </span>
                        <CivicChip :tone="attendanceBadges[row.status]?.tone ?? 'muted'" :icon="attendanceBadges[row.status]?.icon ?? undefined">{{ attendanceBadges[row.status]?.text ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                    </li>
                </ul>

                <!-- The quorum meter(s): unicameral = one; bicameral = one
                     PER KIND — each kind meets its own peg quorum (q7). -->
                <template v-if="!bicameral">
                    <ThresholdMeter
                        :value="presentCount"
                        :max="session.serving_at_open"
                        :threshold="session.quorum_required"
                        :label="t('c_legislature_workspace.session_console.quorum_label', 'Quorum: present of all serving')"
                    >
                        {{ t('c_legislature_workspace.session_console.present_of', { present: presentCount, serving: session.serving_at_open }, '{present} of {serving} serving present') }}
                        <template #note>
                            {{ t('c_civic_frame.ses_quorum_note', { req: session.quorum_required, serving: session.serving_at_open }) }}
                        </template>
                    </ThresholdMeter>
                </template>
                <div v-else class="frame-grid">
                    <div
                        v-for="(req, kind) in session.quorum_required_by_kind"
                        :key="kind"
                        class="tally-kind"
                        :class="{ 'tally-kind--type-b': kind === 'type_b' }"
                    >
                        <span class="frame-row-t">{{ kind === 'type_a' ? t('c_civic_frame.ses_kind_a') : t('c_civic_frame.ses_kind_b') }}</span>
                        <ThresholdMeter
                            :value="kindPresent(kind)"
                            :max="session.serving_by_kind?.[kind] ?? 0"
                            :threshold="req"
                            :label="kind === 'type_a' ? t('c_civic_frame.ses_kind_a') : t('c_civic_frame.ses_kind_b')"
                        >
                            {{ t('c_legislature_workspace.session_console.present_of', { present: kindPresent(kind), serving: session.serving_by_kind?.[kind] ?? 0 }, '{present} of {serving} serving present') }}
                            <template #note>
                                {{ t('c_civic_frame.ses_quorum_note', { req, serving: session.serving_by_kind?.[kind] ?? 0 }) }}
                            </template>
                        </ThresholdMeter>
                    </div>
                </div>

                <div class="civ-actions frame-card-foot">
                    <Btn
                        v-if="can.publishQuorum"
                        variant="primary"
                        size="sm"
                        :disabled="publishing"
                        @click="publishQuorum"
                    >{{ t('c_civic_frame.ses_publish_quorum') }}</Btn>
                    <CivicChip v-if="session.quorum_met === true" tone="ok" icon="check">{{ t('c_legislature_workspace.session_console.quorum_met', 'Quorum met, published') }}</CivicChip>
                    <CivicChip v-else-if="session.quorum_met === false" tone="bad" icon="alert-triangle">{{ t('c_civic_frame.ses_quorum_not_met') }}</CivicChip>
                </div>

                <!-- WF-LEG-20 failure branch. -->
                <template v-if="session.status === 'failed_quorum'">
                    <Banner tone="warning" class="frame-card-foot" :title="t('c_civic_frame.ses_failed_title')">{{ t('c_civic_frame.ses_failed_body') }}</Banner>
                    <div v-if="can.compel" class="civ-actions ses-gap">
                        <Btn variant="secondary" size="sm" :disabled="compelling" @click="compel">{{ t('c_civic_frame.ses_compel') }}</Btn>
                    </div>
                </template>
            </FrameCard>

            <!-- ============================================ agenda ====== -->
            <FrameCard id="session-agenda" :title="t('c_legislature_workspace.session_console.agenda_title', 'Agenda: constitutional order')">
                <p class="civ-note">{{ t('c_civic_frame.ses_agenda_note') }}</p>
                <AgendaStrip
                    :items="session.agenda"
                    :editable="can.setAgenda && session.status === 'open'"
                    @reorder="reorderAgenda"
                />
            </FrameCard>

            <!-- =========================================== motions ====== -->
            <FrameCard id="session-motions" :title="t('c_legislature_workspace.session_console.motions_title', 'Motions')">
                <ul v-if="motions.length" class="frame-list ses-motions">
                    <li v-for="motion in motions" :key="motion.id" class="ses-motion">
                        <div class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ motion.text }}</span>
                                <span class="frame-row-s">
                                    {{ motionKind(motion.kind) }} · {{ t('c_legislature_workspace.session_console.moved_by', { name: motion.moved_by }, 'moved by {name}') }}
                                    <template v-if="motion.bill_id"> · <Link :href="`/bills/${motion.bill_id}`">{{ t('c_civic_frame.ses_the_bill') }}</Link></template>
                                </span>
                            </span>
                            <CivicChip :tone="motion.status === 'adopted' ? 'ok' : motion.status === 'failed' ? 'bad' : 'info'">{{ motionWord(motion.status) }}</CivicChip>
                        </div>

                        <template v-if="motion.vote">
                            <VoteTally
                                :mode="motion.vote.mode"
                                :stage="motion.vote.stage"
                                :threshold-class="motion.vote.thresholdClass"
                                :serving="motion.vote.serving"
                                :required-yes="motion.vote.requiredYes"
                                :tallies="motion.vote.tallies"
                                :quorum="motion.vote.quorum"
                                :kinds="motion.vote.kinds"
                                :outcome="motion.vote.outcome"
                                :closes-at="motion.vote.closesAt"
                                :speaker-tiebreak="motion.vote.speakerTiebreak"
                                :can-cast="can.vote && motion.vote.outcome === 'pending' && !can.isSpeaker"
                                :casting="castingVote === motion.vote.vote_id"
                                @cast="(payload) => castOnVote(motion.vote.vote_id, payload)"
                            />
                            <!-- F-SPK-004 — the only Speaker vote, tie-state only. -->
                            <div
                                v-if="motion.vote.outcome === 'tied' && can.isSpeaker && !ownPhone"
                                class="civ-actions ses-gap"
                            >
                                <label class="field-label ses-inline-label" for="tiebreak-value">{{ t('c_legislature_workspace.session_console.tiebreak_label', 'Tie-breaking vote') }}</label>
                                <select id="tiebreak-value" v-model="tiebreakValue" class="select ses-auto">
                                    <option value="yes">{{ t('c_legislature_workspace.session_console.opt_yes', 'yes') }}</option>
                                    <option value="no">{{ t('c_legislature_workspace.session_console.opt_no', 'no') }}</option>
                                </select>
                                <Btn variant="primary" size="sm" :disabled="breaking === motion.vote.vote_id" @click="breakTie(motion.vote.vote_id)">
                                    {{ t('c_civic_frame.ses_break_tie') }}
                                </Btn>
                            </div>
                            <!-- F-SPK-012: the Speaker closes a vote that is due. The clock closes it too. -->
                            <div v-if="motion.can_close" class="civ-actions ses-gap">
                                <span class="civ-note">{{ t('c_civic_frame.ses_close_due') }}</span>
                                <Btn variant="primary" size="sm" :disabled="closingVote === motion.vote.vote_id" @click="closeVote(motion.vote.vote_id)">
                                    {{ t('c_civic_frame.ses_close_vote') }}
                                </Btn>
                            </div>
                            <!-- Ruling speaker-early-close: the Speaker ends an open vote or moves its closing time. -->
                            <div v-if="(motion.can_end || motion.can_move) && !motion.can_close" class="civ-actions ses-gap">
                                <Btn v-if="motion.can_end" variant="secondary" size="sm" :disabled="closingVote === motion.vote.vote_id" @click="endVote(motion.vote.vote_id)">
                                    {{ t('c_civic_frame.ses_end_vote') }}
                                </Btn>
                                <template v-if="motion.can_move">
                                    <label class="field-label ses-inline-label" :for="'move-hours-' + motion.id">{{ t('c_civic_frame.ses_move_hours') }}</label>
                                    <input :id="'move-hours-' + motion.id" v-model.number="moveHours" class="field-input ses-auto" type="number" inputmode="numeric" min="1" :max="voteClosing.max" />
                                    <Btn variant="secondary" size="sm" :disabled="closingVote === motion.vote.vote_id || !moveHours" @click="moveVote(motion.vote.vote_id)">
                                        {{ t('c_civic_frame.ses_move_vote') }}
                                    </Btn>
                                </template>
                            </div>
                            <p v-if="(motion.can_end || motion.can_move) && !motion.can_close" class="civ-note">{{ t('c_civic_frame.ses_end_rule') }}</p>
                            <!-- Lane GF4: vote on this motion with a guide, or practise a floor vote on a sample. -->
                            <FlowLaunchCards v-if="motion.vote.outcome === 'pending'" surface="legislature.session.open-vote" :subject="'vote:' + motion.vote.vote_id" :level="4" />
                            <details v-if="motion.casts?.length" class="about-surface ses-gap">
                                <summary>{{ t('c_legislature_workspace.session_console.published_casts', { n: motion.casts.length }, 'Published casts ({n})') }}</summary>
                                <div class="civ-scroll"><VoteCastList :casts="motion.casts" :group-by-kind="bicameral" /></div>
                            </details>
                            <!-- Lane civic-endorse (W-0700): public endorsements of this vote. They change no count. -->
                            <CivicEndorsements kind="chamber_vote" :subject-id="motion.vote.vote_id" collapsed />
                        </template>
                        <!-- F-SPK-011: a question with no vote waits for the Speaker. -->
                        <template v-else-if="motion.waiting">
                            <p class="civ-note ses-gap">{{ t('c_civic_frame.ses_waiting') }}</p>
                            <!-- Ruling waiting-question-timer: the day it expires, and the members who ask that it be put. -->
                            <p v-if="motion.expires_on" class="civ-note">{{ t('c_civic_frame.ses_expires', { date: motion.expires_on }) }}</p>
                            <p v-if="motion.demands_needed" class="civ-note">{{ t('c_civic_frame.ses_demands', { n: motion.demands, needed: motion.demands_needed }) }}</p>
                            <div v-if="motion.can_demand && can.vote" class="civ-actions ses-gap">
                                <Btn variant="secondary" size="sm" :disabled="putting === motion.id" @click="demandQuestion(motion.id)">{{ t('c_civic_frame.ses_demand') }}</Btn>
                            </div>
                            <div v-if="motion.can_arrange" class="civ-actions ses-gap">
                                <label v-if="motion.can_join" class="field-label ses-inline-label">
                                    <input v-model="joinPicked" type="checkbox" :value="motion.id" /> {{ t('c_civic_frame.ses_join_pick') }}
                                </label>
                                <Btn variant="secondary" size="sm" :disabled="arranging" @click="moveFirst(motion.id)">{{ t('c_civic_frame.ses_move_first') }}</Btn>
                                <Btn v-if="joinPicked.length > 1 && joinPicked.includes(motion.id)" variant="primary" size="sm" :disabled="arranging" @click="joinQuestions">{{ t('c_civic_frame.ses_join') }}</Btn>
                            </div>
                            <p v-if="motion.can_arrange" class="civ-note">{{ t('c_civic_frame.ses_join_rule') }}</p>
                            <div v-if="motion.can_put" class="civ-actions ses-gap">
                                <label class="field-label ses-inline-label" :for="'put-hours-' + motion.id">{{ t('c_civic_frame.ses_put_hours', { min: voteClosing.min, max: voteClosing.max }) }}</label>
                                <input :id="'put-hours-' + motion.id" v-model.number="putHours" class="field-input ses-auto" type="number" inputmode="numeric" :min="voteClosing.min" :max="voteClosing.max" />
                                <Btn variant="primary" size="sm" :disabled="putting === motion.id" @click="putQuestion(motion.id)">
                                    {{ t('c_civic_frame.ses_put_question') }}
                                </Btn>
                            </div>
                        </template>
                        <p v-else-if="motion.status === 'consolidated'" class="civ-note ses-gap">{{ t('c_civic_frame.ses_joined') }}</p>
                        <p v-else-if="motion.status === 'expired'" class="civ-note ses-gap">{{ t('c_civic_frame.ses_expired') }}</p>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_legislature_workspace.session_console.no_motions', 'No motions this session.')" />

                <FormCard
                    v-if="can.submitMotion && formMeta('F-LEG-007')"
                    :form="formMeta('F-LEG-007')"
                    :inertia-form="motionForm"
                    :submit-label="t('c_legislature_workspace.session_console.submit_motion', 'Submit motion')"
                    :processing-label="t('c_legislature_workspace.session_console.submitting', 'Submitting…')"
                    @submit="submitMotion"
                >
                    <Field :label="t('c_legislature_workspace.session_console.kind_label', 'Kind')" :error="motionForm.errors.kind">
                        <template #control="{ id }">
                            <select :id="id" v-model="motionForm.kind" class="select">
                                <option value="procedural">{{ t('c_legislature_workspace.session_console.motion_procedural', 'procedural') }}</option>
                                <option value="adjourn">{{ t('c_legislature_workspace.session_console.motion_adjourn', 'adjourn') }}</option>
                                <option value="replace_speaker">{{ t('c_legislature_workspace.session_console.motion_replace_speaker', 'replace speaker') }}</option>
                                <option value="other">{{ t('c_legislature_workspace.session_console.motion_other', 'other') }}</option>
                                <option value="transcript_power">{{ t('c_transcript.motion_power') }}</option>
                                <option value="transcript_power_end">{{ t('c_transcript.motion_power_end') }}</option>
                                <option value="transcript_service">{{ t('c_transcript.motion_service') }}</option>
                            </select>
                        </template>
                    </Field>
                    <p v-if="motionForm.kind === 'transcript_power'" class="civ-note">{{ t('c_transcript.motion_power_note') }}</p>
                    <template v-if="motionForm.kind === 'transcript_service'">
                        <p class="civ-note">{{ t('c_transcript.motion_service_note') }}</p>
                        <label class="ses-check">
                            <span>{{ t('c_transcript.motion_service_speech') }}</span>
                            <select v-model="motionForm.speech_offer_id" class="select">
                                <option value="">{{ t('c_transcript.means_built_in') }}</option>
                                <option v-for="o in offersOf('speech_to_text')" :key="o.id" :value="o.id">{{ t('c_transcript.motion_service_offer', { name: o.by || t('c_transcript.unknown_speaker') }) }}</option>
                            </select>
                        </label>
                        <label class="ses-check">
                            <span>{{ t('c_transcript.motion_service_translation') }}</span>
                            <select v-model="motionForm.translation_offer_id" class="select">
                                <option value="">{{ t('c_transcript.means_built_in') }}</option>
                                <option v-for="o in offersOf('translation')" :key="o.id" :value="o.id">{{ t('c_transcript.motion_service_offer', { name: o.by || t('c_transcript.unknown_speaker') }) }}</option>
                            </select>
                        </label>
                    </template>
                    <Field
                        :label="t('c_legislature_workspace.session_console.motion_text_label', 'Motion text')"
                        :error="motionForm.errors.text ?? motionForm.errors.constitution"
                        :hint="t('c_legislature_workspace.session_console.motion_text_hint', 'The deciding vote opens in the same filing: ordinary majority of all serving.')"
                    >
                        <template #control="{ id, invalid, describedBy }">
                            <textarea
                                :id="id"
                                v-model="motionForm.text"
                                class="field-input"
                                rows="2"
                                :aria-invalid="invalid ? 'true' : undefined"
                                :aria-describedby="describedBy"
                            ></textarea>
                        </template>
                    </Field>
                    <label class="ses-check">
                        <input v-model="motionForm.wait_for_speaker" type="checkbox" />
                        <span>{{ t('c_civic_frame.ses_wait_for_speaker') }}</span>
                    </label>
                    <p class="civ-note">{{ t('c_civic_frame.ses_vote_closes', { hours: voteClosing.hours }) }}</p>
                </FormCard>
                <p v-else-if="can.isSpeaker" class="civ-note frame-card-foot">{{ t('c_civic_frame.ses_speaker_presides') }}</p>
            </FrameCard>

            <!-- =========================== statements + adjournment ===== -->
            <div id="session-minutes" class="frame-grid">
                <FrameCard :title="t('c_legislature_workspace.session_console.statements_title', 'Statements: into the public record')">
                    <FormCard
                        v-if="can.statement && formMeta('F-LEG-006')"
                        :form="formMeta('F-LEG-006')"
                        :inertia-form="statementForm"
                        :submit-label="t('c_legislature_workspace.session_console.publish_statement', 'Publish statement')"
                        :processing-label="t('c_legislature_workspace.session_console.publishing', 'Publishing…')"
                        @submit="submitStatement"
                    >
                        <Field
                            :label="t('c_legislature_workspace.session_console.statement_label', 'Statement')"
                            :hint="t('c_civic_frame.ses_statement_hint')"
                            :error="statementForm.errors.body ?? statementForm.errors.constitution"
                        >
                            <template #control="{ id, invalid, describedBy }">
                                <textarea
                                    :id="id"
                                    v-model="statementForm.body"
                                    class="field-input"
                                    rows="3"
                                    :aria-invalid="invalid ? 'true' : undefined"
                                    :aria-describedby="describedBy"
                                ></textarea>
                            </template>
                        </Field>
                    </FormCard>
                    <p v-else class="civ-note">{{ text('statement_empty') }}</p>
                </FrameCard>

                <FrameCard :title="t('c_legislature_workspace.session_console.adjourn_title', 'Adjourn & seal the minutes')">
                    <FormCard
                        v-if="can.adjourn && formMeta('F-SPK-009')"
                        :form="formMeta('F-SPK-009')"
                        :inertia-form="adjournForm"
                        :submit-label="t('c_legislature_workspace.session_console.adjourn_submit', 'Adjourn & publish minutes')"
                        :processing-label="t('c_legislature_workspace.session_console.adjourning', 'Adjourning…')"
                        @submit="adjourn"
                    >
                        <!-- Lane minutes-rooms (W-0692): the draft from the record, then the Speaker's addendum. -->
                        <div class="mnr-draft" role="region" :aria-label="t('c_personal.mnr_draft_title')">
                            <p class="gloss">{{ t('c_personal.mnr_draft_hint') }}</p>
                            <p v-if="draftLoading" role="status">{{ t('c_personal.mnr_draft_loading') }}</p>
                            <p v-else-if="draftError" role="alert">{{ draftError }}</p>
                            <pre v-else-if="minutesDraft" class="mnr-draft-text civ-scroll-stop" tabindex="0" role="region" :aria-label="t('c_personal.mnr_draft_title')">{{ minutesDraft.text }}</pre>
                            <Btn type="button" variant="secondary" :disabled="draftLoading" @click="loadMinutesDraft">{{ t('c_personal.mnr_draft_refresh') }}</Btn>
                        </div>
                        <Field
                            :label="t('c_personal.mnr_addendum_label')"
                            :hint="t('c_personal.mnr_addendum_hint')"
                            :error="adjournForm.errors.addendum ?? adjournForm.errors.minutes_body ?? adjournForm.errors.constitution"
                        >
                            <template #control="{ id, invalid, describedBy }">
                                <textarea
                                    :id="id"
                                    v-model="adjournForm.addendum"
                                    class="field-input"
                                    rows="4"
                                    :aria-invalid="invalid ? 'true' : undefined"
                                    :aria-describedby="describedBy"
                                ></textarea>
                            </template>
                        </Field>
                    </FormCard>
                    <p v-else class="civ-note">{{ t('c_civic_frame.ses_adjourn_by') }}</p>
                </FrameCard>
            </div>
        </template>

        <!-- ============================== last adjourned session ======== -->
        <FrameCard v-else-if="session && !live" :title="t('c_legislature_workspace.session_console.record_no', { n: session.session_no }, 'Session {n}: record')">
            <p><CivicChip :tone="session.status === 'adjourned' ? 'muted' : 'bad'">{{ sessionWord(session.status) }}</CivicChip></p>
            <p class="frame-card-foot">
                {{ t('c_legislature_workspace.session_console.record_summary', { opened: fmt(session.opened_at), adjourned: fmt(session.adjourned_at), quorum: session.quorum_met ? t('c_legislature_workspace.session_console.q_met', 'met') : t('c_legislature_workspace.session_console.q_not_met', 'not met'), present: session.present, serving: session.serving_at_open, required: session.quorum_required }, 'Opened {opened} · adjourned {adjourned} · quorum {quorum} ({present} of {serving} serving present; required {required}).') }}
            </p>
            <p v-if="session.minutes_record_href" class="civ-actions">
                <a :href="session.minutes_record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ses_minutes_sealed') }}</a>
            </p>
            <ul class="frame-list frame-card-foot" :aria-label="t('c_legislature_workspace.session_console.attendance_record', 'Attendance record')">
                <li v-for="row in session.attendance" :key="row.member_id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ row.name }}</span></span>
                    <CivicChip :tone="attendanceBadges[row.status]?.tone ?? 'muted'" :icon="attendanceBadges[row.status]?.icon ?? undefined">{{ attendanceBadges[row.status]?.text ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                </li>
            </ul>
            <h3 class="civ-section-title frame-card-foot">{{ text('agenda') }}</h3>
            <AgendaStrip :items="session.agenda" :editable="false" />
            <h3 class="civ-section-title frame-card-foot">{{ text('motions') }}</h3>
            <p v-if="!motions.length" class="civ-note">{{ t('c_legislature_workspace.session_console.no_motions', 'No motions this session.') }}</p>
            <details v-for="motion in motions" :key="motion.id" class="session-record-motion">
                <summary>{{ motion.text }} · {{ motionWord(motion.status) }}</summary>
                <p class="civ-note">{{ motion.moved_by }} <Link v-if="motion.bill_id" :href="`/bills/${motion.bill_id}`"> · {{ t('c_civic_frame.ses_the_bill') }}</Link></p>
                <VoteTally
                    v-if="motion.vote"
                    :mode="motion.vote.mode"
                    :stage="motion.vote.stage"
                    :threshold-class="motion.vote.thresholdClass"
                    :serving="motion.vote.serving"
                    :required-yes="motion.vote.requiredYes"
                    :tallies="motion.vote.tallies"
                    :quorum="motion.vote.quorum"
                    :kinds="motion.vote.kinds"
                    :outcome="motion.vote.outcome"
                    :closes-at="motion.vote.closesAt"
                    :speaker-tiebreak="motion.vote.speakerTiebreak"
                    :can-cast="false"
                />
                <VoteCastList v-if="motion.casts?.length" :casts="motion.casts" :group-by-kind="bicameral" />
            </details>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ses-gap { margin-block-start: var(--space-2); }
.ses-gap-end { margin-block-end: var(--space-3); }
.ses-round { margin-block-end: var(--space-2); }
.ses-round p { margin: var(--space-1) 0 0; }
.ses-motions { display: grid; gap: var(--space-4); }
.ses-motion { list-style: none; }
.ses-inline-label { margin-block-end: 0; }
.ses-auto { inline-size: auto; }
.ses-check { display: flex; gap: var(--space-2); align-items: center; min-block-size: var(--frame-target, 2.75rem); }
[id^="session-"] { scroll-margin-block-start: 8rem; }
/* Lane minutes-rooms (W-0692): the draft minutes in the adjourn form. */
.mnr-draft { display: grid; gap: var(--space-2); margin-block-end: var(--space-3); }
.mnr-draft-text { white-space: pre-wrap; overflow-wrap: anywhere; max-block-size: 24rem; overflow: auto; padding: var(--space-2); border: 1px solid var(--gov-border); border-radius: var(--radius-md); }
.session-record-motion { margin-block: var(--space-3); }
.session-record-motion summary { cursor: pointer; padding-block: var(--space-2); min-block-size: var(--frame-target, 2.75rem); }
</style>

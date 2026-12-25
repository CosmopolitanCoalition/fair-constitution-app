<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Organizations/BoardElections — FE-D8 (PHASE_D_DESIGN_frontend.md §B.9;
 * surface organizations/board-elections).
 *
 * Owner + worker STV tracks reuse the Phase B election machinery wholesale
 * (elections.kind org_board_owner|org_board_worker, races.electorate_type
 * owners|workers) — this page RENDERS counts (StvBar final-round rows + the
 * Droop line) and links OUT to the Phase B ballot surfaces; it never forks a
 * ballot UI. The joint CHAIR card composes Legislature/VoteTally
 * (body_type='board', full-board majority) + the RCV round record, exactly
 * as the speaker ballot renders in the session console.
 *
 * CONSTITUTIONAL POSTURE — pure renderer: ownerSeats / workerSeats /
 * compositionValid / the Droop quota / the chair vote's required & board
 * size are ENGINE SNAPSHOTS off rows (boards / tabulations /
 * chamber_vote_tallies). Nothing is computed here.
 */
import { computed, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StvRound from '@/Components/Electoral/StvRound.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import BoardStrip from '@/Components/Organizations/BoardStrip.vue';
import StateStrip from '@/Components/Ui/StateStrip.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import CgcGovernors from '@/Components/Organizations/CgcGovernors.vue';
// Lane GF4: the guided chair vote, after the chair ballot (resources/flows/board-chair-vote.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { useI18n } from 'vue-i18n';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    organization: { type: Object, required: true },
    /** Engine snapshot off the boards row; null = no board constituted yet. */
    composition: { type: Object, default: null },
    ownerTrack: { type: Object, required: true },
    workerTrack: { type: Object, required: true },
    chair: { type: Object, default: null },
    seated: { type: Object, default: null },
    roomHref: { type: String, default: null },
    /** The current board of the organization (W-0892): its meeting guides and its proceedings page. */
    boardId: { type: String, default: null },
    can: { type: Object, default: () => ({ administerOwner: false, administerWorker: false }) },
    /** The open-nomination window dial (org setting) — read-only on this surface. */
    nominationWindow: { type: Object, default: () => ({ window_days: null, is_set: false, min: 1, max: 90, settings_href: '#' }) },
    appointmentContext: { type: Object, default: null },
    governorAppointments: { type: Array, default: () => [] },
    governorPages: { type: Object, default: () => ({}) },
    nomineeDirectory: { type: Object, default: () => ({ query: '', by: 'name', candidates: [], searched: false }) },
});

const page = usePage();
const { t } = useI18n();
const text = (key, fallback) => t('c_references.board_elections.' + key, fallback);
const isCgc = computed(() => Boolean(props.organization.is_cgc));
const ownerSeatLabel = computed(() => isCgc.value
    ? text('governor_seats', 'Appointed governor seats')
    : text('owner_seats', 'Owner-elected seats'));
const intro = computed(() => isCgc.value
    ? text('cgc_intro', 'Appointed governors and elected worker representatives serve together on this board. Follow worker elections, view the seated members, and see how the entire board elects its chair.')
    : text('intro', 'Follow elections for the owner and worker seats, view the seated members, and see how the entire board elects its chair. Open an active election to vote on its ballot.'));
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const profileHref = (id) => (id ? `/candidates/${id}` : null);

/* Final-round StvBar rows: the certified count's last round (same §C
   presenter shape the public Results page renders). */
function finalRound(result) {
    if (!result?.display?.length) return null;
    const keyed = result.display.filter((r) => r.tallies);
    return keyed[keyed.length - 1] ?? null;
}

const ownerFinal = computed(() => finalRound(props.ownerTrack.result));
const workerFinal = computed(() => finalRound(props.workerTrack.result));

function electedRoundMap(result) {
    return Object.fromEntries((result?.elected ?? []).map((e) => [e.name, e.round]));
}

/* ----------------------------------------------------------- POST ------ */
const ownerForm = useForm({ track: 'owner', action: 'open_owner_election' });
const workerForm = useForm({ track: 'worker', action: 'open_worker_election' });
const ownerCertification = useForm({ track: 'owner', action: 'certify', election_id: '' });
const workerCertification = useForm({ track: 'worker', action: 'certify', election_id: '' });
const provisionForm = useForm({ track: 'owner', action: 'provision_board', owner_seats: '', cycle_months: '' });
const chairOpen = useForm({ action: 'open' });
const chairBallot = useForm({ action: 'cast', vote_id: props.chair?.id, board_seat_id: '', rankings: [], explanation: '' });
watch(() => props.chair?.id, (id) => {
    chairBallot.reset();
    chairBallot.vote_id = id;
    chairBallot.clearErrors();
});
const pendingChairSeats = computed(() => (props.chair?.memberSeats ?? []).filter((seat) => !seat.submitted));
const submittedChairSeats = computed(() => (props.chair?.memberSeats ?? []).filter((seat) => seat.submitted));
watch(pendingChairSeats, (seats) => {
    if (!seats.some((seat) => seat.id === chairBallot.board_seat_id)) {
        chairBallot.board_seat_id = seats[0]?.id ?? '';
        chairBallot.rankings = [];
        chairBallot.explanation = '';
    }
}, { immediate: true });
const chairSeatLabel = (seat) => `${text('seat', 'Seat')} ${seat.seatNumber} · ${seat.seatClass === 'worker_elected'
    ? text('worker_representative', 'Worker representative') : seat.seatClass === 'governor'
        ? text('appointed_governor', 'Appointed governor') : text('owner_representative', 'Owner representative')}`;
const chairCandidates = computed(() => props.chair?.candidates ?? []);
const unrankedChairCandidates = computed(() => chairCandidates.value.filter((member) => !chairBallot.rankings.includes(member.id)));
const chairName = (id) => {
    const member = chairCandidates.value.find((candidate) => candidate.id === id);
    return member ? `${member.name} · ${chairSeatLabel(member)}` : text('board_member', 'Board member');
};
function moveChairRank(index, offset) {
    const next = index + offset;
    if (next < 0 || next >= chairBallot.rankings.length) return;
    const ranks = [...chairBallot.rankings];
    [ranks[index], ranks[next]] = [ranks[next], ranks[index]];
    chairBallot.rankings = ranks;
}
function submitChair(form) {
    form.post(`/organizations/${props.organization.id}/board-chair`, { preserveScroll: true });
}

function certify(track, form) {
    if (!track.canCertify || !track.election?.id || form.processing) return;
    form.election_id = track.election.id;
    form.post(`/organizations/${props.organization.id}/board-elections`, { preserveScroll: true });
}

function provisionBoard() {
    provisionForm.transform((data) => ({ ...data, cycle_months: data.cycle_months === '' ? null : data.cycle_months }))
        .post(`/organizations/${props.organization.id}/board-elections`, { preserveScroll: true });
}

function scheduleOwner() {
    ownerForm.post(`/organizations/${props.organization.id}/board-elections`, { preserveScroll: true });
}
function scheduleWorker() {
    workerForm.post(`/organizations/${props.organization.id}/board-elections`, { preserveScroll: true });
}

/* Chair RCV round record — the same shape the speaker ballot renders. */
const chairRounds = computed(() => props.chair?.rounds?.rounds ?? []);
/* A round's step in plain words; an unknown step shows only the round number (never a raw code). */
function roundStep(action) {
    if (action === 'elect' || action === 'elected') return t('c_orgspace_gov.round_elected');
    if (action === 'eliminate' || action === 'eliminated' || action === 'exclude') return t('c_orgspace_gov.round_eliminated');
    return '';
}

/* ------------------------------------ open-nomination window (v3.2 0d) -- */
const WINDOW_PHASES = ['nominations', 'ranking', 'count'];
const WINDOW_LABELS = computed(() => ({
    nominations: text('window_nominations_open', 'Nominations open'),
    ranking: text('window_ranking_open', 'Ranking open'),
    count: text('window_count', 'Count & seating'),
}));

/* A one-line date summary off the election row. The dates are engine
   snapshots (the controller read them straight off the row); this only
   formats what it was handed. */
function windowDates(nom) {
    if (!nom) return null;
    const d = (iso) => (iso ? localeFmt.date(new Date(iso)) : null);
    const parts = [];
    if (d(nom.nominations_open_at) && d(nom.nominations_close_at)) {
        parts.push(`${text('window_nominations', 'nominations')} ${d(nom.nominations_open_at)} → ${d(nom.nominations_close_at)}`);
    }
    if (d(nom.ranking_open_at) && d(nom.ranking_close_at)) {
        parts.push(`${text('window_ranking', 'ranking')} ${d(nom.ranking_open_at)} → ${d(nom.ranking_close_at)}`);
    }
    return parts.length ? parts.join(' · ') : null;
}

/* One phase strip per track that has an election on record. */
const nominationStrips = computed(() => {
    const out = [];
    for (const [key, label, track] of [
        ['owner', text('owner_track', 'Owner track'), props.ownerTrack],
        ['worker', text('worker_track', 'Worker track'), props.workerTrack],
    ]) {
        if (track?.nomination) {
            out.push({ key, label, phase: track.nomination.phase, dates: windowDates(track.nomination) });
        }
    }
    return out;
});
</script>

<template>
    <div class="frame-page">
        <OrganizationNav :organization="organization" current="board" :intro="intro">
            <Link v-if="roomHref" :href="roomHref" class="btn btn--primary btn--sm">{{ t('c_rooms.open_board', 'Enter boardroom') }}</Link>
        </OrganizationNav>

        <p v-if="flashStatus" class="og-note og-note--ok" role="status"><Icon name="check" size="sm" /><ReferenceText>{{ flashStatus }}</ReferenceText></p>
        <p v-if="constitutionError" class="og-note og-note--warn" role="alert"><Icon name="alert-triangle" size="sm" /><ReferenceText>{{ constitutionError }}</ReferenceText></p>

        <CgcGovernors v-if="isCgc && appointmentContext" :organization="organization" :context="appointmentContext" :appointments="governorAppointments" :pages="governorPages" :directory="nomineeDirectory" />

        <!-- ===================================== no board yet =========== -->
        <FrameCard v-if="!composition" :title="text('no_board_title', 'No board constituted')">
            <EmptyState icon="users" :title="text('no_board_banner', 'This organization has no board yet.')"
                :body="isCgc
                    ? text('cgc_no_board', 'No governing board has been established for this organization yet. Governor appointments and worker elections will appear here when available.')
                    : text('no_board', 'No governing board has been established for this organization yet. Worker seats become available as the workforce reaches the required size.')" />
            <form v-if="can.provisionBoard" class="og-form" @submit.prevent="provisionBoard">
                <label for="board-owner-seats">{{ text('initial_owner_seats', 'Owner or member seats') }}</label>
                <input id="board-owner-seats" v-model="provisionForm.owner_seats" class="input" type="number" min="1" max="99" step="1" inputmode="numeric" required :aria-invalid="Boolean(provisionForm.errors.owner_seats)" aria-describedby="board-owner-seats-error" />
                <p v-if="provisionForm.errors.owner_seats" id="board-owner-seats-error" class="og-err" role="alert">{{ provisionForm.errors.owner_seats }}</p>
                <label for="board-cycle-months">{{ text('board_cycle_months', 'Board election cycle in months (optional)') }}</label>
                <input id="board-cycle-months" v-model="provisionForm.cycle_months" class="input" type="number" min="1" step="1" inputmode="numeric" :aria-invalid="Boolean(provisionForm.errors.cycle_months)" aria-describedby="board-cycle-hint board-cycle-error" />
                <p id="board-cycle-hint" class="og-muted">{{ text('board_cycle_default', 'Leave blank to use the default board election cycle.') }}</p>
                <p v-if="provisionForm.errors.cycle_months" id="board-cycle-error" class="og-err" role="alert">{{ provisionForm.errors.cycle_months }}</p>
                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="provisionForm.processing">{{ provisionForm.processing ? text('establishing_board', 'Establishing board…') : text('establish_board', 'Establish board') }}</Btn>
                </div>
            </form>
        </FrameCard>

        <template v-else>
            <div class="frame-grid">
                <!-- ====================================== the board ========= -->
                <FrameCard :title="text('the_board', 'The board')">
                    <dl class="og-stats">
                        <div><dt>{{ ownerSeatLabel }}</dt><dd class="frame-big">{{ composition.ownerSeats }}</dd></div>
                        <div><dt>{{ text('worker_seats', 'Worker-elected seats') }}</dt><dd class="frame-big">{{ composition.workerSeats }}</dd></div>
                        <div><dt>{{ text('chair', 'Board chair') }}</dt><dd class="og-stat-word">{{ composition.chair?.name ?? text('unfilled', 'Unfilled') }}</dd></div>
                    </dl>
                    <p v-if="!composition.compositionValid" class="og-chipline">
                        <span class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_orgspace_gov.composition_invalid') }}</span>
                    </p>
                </FrameCard>

                <!-- ============================== nomination window ========= -->
                <FrameCard :title="text('nominations', 'Nominations and schedule')">
                    <p class="og-text">{{ text('nominations_intro', 'Candidates are nominated before voting begins. Each scheduled election shows its nomination, ranking, and counting stages below.') }}</p>
                    <!-- Ruling 2026-12-19: a board election has the same open period as a legislature election. -->
                    <p class="og-text">{{ text('default_schedule', 'This organization uses the jurisdiction’s election schedule.') }}</p>
                    <template v-if="nominationStrips.length">
                        <div v-for="strip in nominationStrips" :key="strip.key" class="og-strip">
                            <p class="og-label">{{ strip.label }}</p>
                            <StateStrip :states="WINDOW_PHASES" :current="strip.phase" :labels="WINDOW_LABELS" />
                            <p v-if="strip.dates" class="og-muted" data-no-i18n>{{ strip.dates }}</p>
                        </div>
                    </template>
                    <p v-else class="og-muted">{{ t('c_orgspace_gov.no_election_scheduled') }}</p>
                </FrameCard>
            </div>

            <!-- ======================================= owner track ====== -->
            <FrameCard v-if="!isCgc || ownerTrack.election" :title="text('owner_election', 'Owner-seat election')">
                <p class="og-muted">
                    {{ isCgc
                        ? text('appointments_explained', 'Appointed governors hold the common-good side of this board. The seated board shows the current appointments; any election records below are preserved for reference.')
                        : text('owner_election_explained', 'Eligible owners or members elect these seats by proportional ranked-choice voting, according to the organization’s structure.') }}
                </p>
                <dl class="og-stats">
                    <div><dt>{{ text('eligible_owners', 'Eligible owners or members') }}</dt><dd class="frame-big">{{ ownerTrack.electorate_count }}</dd></div>
                    <div v-if="ownerTrack.result"><dt>{{ text('quota', 'Votes needed for election') }}</dt><dd class="frame-big">{{ localeFmt.number(ownerTrack.result.quota) }}</dd></div>
                </dl>

                <div v-if="ownerTrack.election?.live" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t"><span class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_orgspace_gov.election_open') }}</span></span>
                        <span class="frame-row-s">{{ text('owners_see_ballot', 'eligible owners see the race on their ballot surface') }}</span>
                    </span>
                    <span class="frame-row-end"><Link :href="ownerTrack.election.href" class="btn btn--primary btn--sm">{{ t('c_orgspace_gov.open_ballot') }}</Link></span>
                </div>

                <template v-if="ownerTrack.result && ownerFinal">
                    <p class="og-muted">{{ t('c_orgspace_gov.final_round_note') }}</p>
                    <span class="visually-hidden">{{ t('c_references.board_elections.droop_quota', { quota: localeFmt.number(ownerTrack.result.quota) }) }}</span>
                    <div class="og-scroll">
                        <StvRound :round="ownerFinal" :quota="ownerTrack.result.quota" :scale="ownerTrack.result.scale" :elected-round="electedRoundMap(ownerTrack.result)" :profile-href="profileHref" default-open />
                    </div>
                    <p v-if="ownerTrack.result.certified_at" class="og-muted">{{ t('c_orgspace_gov.certified_on', { at: localeFmt.dateTime(new Date(ownerTrack.result.certified_at)) }) }}</p>
                </template>
                <p v-else-if="!ownerTrack.election" class="og-muted">
                    {{ isCgc
                        ? text('no_owner_election_record', 'No owner-seat election is on record. Governor appointments appear in the seated board below.')
                        : text('no_owner_election', 'No owner-seat election is on record yet.') }}
                </p>

                <div v-if="can.administerOwner && !ownerTrack.election?.live" class="frame-card-foot">
                    <Btn variant="primary" size="sm" :disabled="ownerForm.processing" @click="scheduleOwner">{{ text('schedule_owner', 'Schedule owner-seat election') }}</Btn>
                </div>
                <form v-if="ownerTrack.canCertify" class="og-form" @submit.prevent="certify(ownerTrack, ownerCertification)">
                    <p class="og-muted">{{ text('certification_explained', 'Review the count before certifying. Certification records the result and seats the elected representatives.') }}</p>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="ownerCertification.processing">{{ ownerCertification.processing ? text('certifying', 'Certifying…') : text('certify_owner', 'Certify owner-seat result') }}</Btn>
                    </div>
                    <p v-for="(error, key) in ownerCertification.errors" :key="key" class="og-err" role="alert"><ReferenceText>{{ error }}</ReferenceText></p>
                </form>
            </FrameCard>

            <!-- ===================================== worker track ======= -->
            <FrameCard :title="text('worker_election', 'Worker-seat election')">
                <template v-if="workerTrack.exists">
                    <p class="og-muted">{{ t('c_references.board_elections.worker_seats_explained', { count: composition.workerSeats }, 'The workforce currently has {count} board seat. | The workforce currently has {count} board seats.') }}</p>
                    <dl class="og-stats">
                        <div><dt>{{ text('eligible_workers', 'Eligible workers') }}</dt><dd class="frame-big">{{ workerTrack.electorate_count }}</dd></div>
                        <div v-if="workerTrack.result"><dt>{{ text('quota', 'Votes needed for election') }}</dt><dd class="frame-big">{{ localeFmt.number(workerTrack.result.quota) }}</dd></div>
                    </dl>

                    <div v-if="workerTrack.election?.live" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><span class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_orgspace_gov.election_open') }}</span></span>
                            <span class="frame-row-s">{{ text('workers_see_ballot', 'eligible workers see the race on their ballot surface') }}</span>
                        </span>
                        <span class="frame-row-end"><Link :href="workerTrack.election.href" class="btn btn--primary btn--sm">{{ t('c_orgspace_gov.open_ballot') }}</Link></span>
                    </div>

                    <template v-if="workerTrack.result && workerFinal">
                        <p class="og-muted">{{ text('worker_final_round', 'Final round of the certified worker-track count.') }}</p>
                        <span class="visually-hidden">{{ t('c_references.board_elections.droop_quota', { quota: localeFmt.number(workerTrack.result.quota) }) }}</span>
                        <div class="og-scroll">
                            <StvRound :round="workerFinal" :quota="workerTrack.result.quota" :scale="workerTrack.result.scale" :elected-round="electedRoundMap(workerTrack.result)" :profile-href="profileHref" default-open />
                        </div>
                        <p v-if="workerTrack.result.certified_at" class="og-muted">{{ t('c_orgspace_gov.certified_on', { at: localeFmt.dateTime(new Date(workerTrack.result.certified_at)) }) }}</p>
                    </template>
                    <p v-else-if="!workerTrack.election" class="og-muted">{{ text('no_worker_election', 'No worker-seat election is on record yet. An election opens when growth in the workforce requires a new seat.') }}</p>

                    <div v-if="can.administerWorker && !workerTrack.election?.live" class="frame-card-foot">
                        <Btn variant="primary" size="sm" :disabled="workerForm.processing" @click="scheduleWorker">{{ text('schedule_worker', 'Schedule worker-seat election') }}</Btn>
                    </div>
                </template>
                <EmptyState v-else icon="users" :title="text('no_worker_seats', 'No worker seats yet')" :body="t('c_orgspace_gov.worker_threshold')">
                    <Link :href="organization.codet_href" class="btn btn--ghost btn--sm">{{ text('worker_representation', 'Worker representation') }}</Link>
                </EmptyState>
                <div v-if="workerTrack.exists" class="frame-card-foot">
                    <Link :href="organization.codet_href" class="btn btn--ghost btn--sm">{{ text('worker_representation', 'Worker representation') }}</Link>
                </div>
                <form v-if="workerTrack.canCertify" class="og-form" @submit.prevent="certify(workerTrack, workerCertification)">
                    <p class="og-muted">{{ text('certification_explained', 'Review the count before certifying. Certification records the result and seats the elected representatives.') }}</p>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="workerCertification.processing">{{ workerCertification.processing ? text('certifying', 'Certifying…') : text('certify_worker', 'Certify worker-seat result') }}</Btn>
                    </div>
                    <p v-for="(error, key) in workerCertification.errors" :key="key" class="og-err" role="alert"><ReferenceText>{{ error }}</ReferenceText></p>
                </form>
            </FrameCard>

            <!-- ===================================== joint chair ======== -->
            <FrameCard :title="text('chair_election', 'Board chair election')">
                <p class="og-muted">{{ t('c_orgspace_gov.chair_joint') }}</p>

                <p v-if="chair?.pending_reason === 'composition_changed'" class="og-note og-note--warn" role="status">
                    <Icon name="alert-triangle" size="sm" />
                    <span><strong>{{ text('composition_changed_title', 'Composition changed. A fresh joint chair election is required before the board acts.') }}</strong>
                        {{ text('chair_re_election', 'When the board’s membership changes, the entire board elects its chair again.') }}</span>
                </p>

                <template v-if="chair?.vote">
                    <form v-if="chair.canCast" class="chair-ballot" @submit.prevent="submitChair(chairBallot)">
                        <h3>{{ text('your_chair_ranking', 'Your choice of board chair') }}</h3>
                        <p class="og-text">{{ text('rank_chair_help', 'Add members in your preferred order, starting with your first choice. You may rank one, several, or all members.') }}</p>
                        <p class="og-muted">{{ text('public_chair_ballot', 'Your ranking and explanation are public. A submitted ranking cannot be changed. The result is counted when every seated member has voted.') }}</p>
                        <fieldset :disabled="chairBallot.processing">
                            <legend>{{ text('add_to_ranking', 'Add to your ranking') }}</legend>
                            <label for="chair-member-seat">{{ text('voting_seat', 'Seat you are voting for') }}</label>
                            <select id="chair-member-seat" v-model="chairBallot.board_seat_id" class="select">
                                <option v-for="seat in pendingChairSeats" :key="seat.id" :value="seat.id">{{ chairSeatLabel(seat) }}</option>
                            </select>
                            <div class="chair-candidates">
                                <button v-for="member in unrankedChairCandidates" :key="member.id" type="button" class="btn btn--ghost" @click="chairBallot.rankings.push(member.id)">
                                    <Icon name="plus" size="sm" />{{ text('rank_member', 'Rank') }} {{ chairName(member.id) }}
                                </button>
                            </div>
                            <ol class="chair-ranking" aria-live="polite">
                                <li v-for="(id, index) in chairBallot.rankings" :key="id">
                                    <span class="chair-name">{{ index + 1 }}. {{ chairName(id) }}</span>
                                    <button type="button" class="btn btn--ghost" :disabled="index === 0" :aria-label="text('move_up', 'Move up') + ': ' + chairName(id)" @click="moveChairRank(index, -1)"><Icon name="arrow-up" size="sm" /></button>
                                    <button type="button" class="btn btn--ghost" :disabled="index === chairBallot.rankings.length - 1" :aria-label="text('move_down', 'Move down') + ': ' + chairName(id)" @click="moveChairRank(index, 1)"><Icon name="arrow-down" size="sm" /></button>
                                    <button type="button" class="btn btn--ghost" :aria-label="text('remove', 'Remove') + ': ' + chairName(id)" @click="chairBallot.rankings.splice(index, 1)">{{ text('remove', 'Remove') }}</button>
                                </li>
                            </ol>
                            <label for="chair-explanation">{{ text('explanation_optional', 'Explanation (optional, public)') }}</label>
                            <textarea id="chair-explanation" v-model="chairBallot.explanation" class="input" maxlength="2000" rows="3" />
                            <div class="frame-card-foot">
                                <Btn type="submit" variant="primary" :disabled="chairBallot.processing || !chairBallot.rankings.length">{{ chairBallot.processing ? text('submitting', 'Submitting…') : text('submit_ranking', 'Submit public ranking') }}</Btn>
                            </div>
                        </fieldset>
                        <p v-for="(error, key) in chairBallot.errors" :key="key" class="og-err" role="alert"><ReferenceText>{{ error }}</ReferenceText></p>
                    </form>
                    <div v-if="chair.submitted" role="status" class="og-submitted">
                        <p class="og-note og-note--ok"><Icon name="check" size="sm" />{{ text('chair_ranking_recorded', 'Your ranking is recorded.') }}</p>
                        <div v-for="seat in submittedChairSeats" :key="seat.id">
                            <p class="og-label">{{ chairSeatLabel(seat) }}</p>
                            <ol><li v-for="id in seat.rankings" :key="id">{{ chairName(id) }}</li></ol>
                        </div>
                    </div>
                    <p class="og-muted">
                        <template v-if="chair.required != null">{{ t('c_orgspace_gov.chair_needs', { required: chair.required, size: chair.board_size, count: chair.board_size }) }}</template>
                        <template v-else>{{ t('c_orgspace_gov.chair_needs_majority') }}</template>
                    </p>
                    <div class="og-scroll">
                        <VoteTally mode="unicameral" threshold-class="rcv" :serving="chair.vote.serving" :required-yes="chair.vote.requiredYes" :tallies="chair.vote.tallies" :quorum="chair.vote.quorum" :outcome="chair.vote.outcome" basis="Art. III §6" />
                    </div>

                    <template v-if="chairRounds.length">
                        <h3>{{ text('count_rounds', 'Counting rounds') }}</h3>
                        <ul class="frame-list">
                            <li v-for="round in chairRounds" :key="round.round" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ t('c_orgspace_gov.round_n', { n: round.round }) }}<template v-if="roundStep(round.action)"> · {{ roundStep(round.action) }}</template><template v-if="round.subject"> · {{ round.subject }}</template></span>
                                    <span class="frame-row-s" data-no-i18n><template v-for="(tally, ti) in round.tallies" :key="tally.member_id">{{ ti ? ' · ' : '' }}{{ tally.name }} {{ tally.votes }}</template></span>
                                </span>
                            </li>
                        </ul>
                        <p v-if="chair.rounds?.winner" class="og-chipline">
                            <span class="frame-chip frame-chip--ok"><Icon name="award" size="sm" />{{ text('chair', 'Board chair') }}: {{ chair.rounds.winner }}</span>
                        </p>
                    </template>
                </template>

                <EmptyState v-else-if="chair && !chair.pending_reason" icon="vote" :title="text('no_chair_election_title', 'No chair election on record yet.')" :body="t('c_orgspace_gov.no_chair_body')" />
                <form v-if="chair?.canOpen" class="og-form" @submit.prevent="submitChair(chairOpen)">
                    <p class="og-text">{{ text('chair_retry_help', 'The chair is unfilled. Open a ballot so all seated members can submit a new ranking.') }}</p>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="chairOpen.processing">{{ chairOpen.processing ? text('opening_ballot', 'Opening ballot…') : text('open_chair_ballot', 'Open chair ballot') }}</Btn>
                    </div>
                    <p v-for="(error, key) in chairOpen.errors" :key="key" class="og-err" role="alert"><ReferenceText>{{ error }}</ReferenceText></p>
                </form>
                <!-- Lane GF4: vote for the chair with a guide, or practise it on a sample board. -->
                <FlowLaunchCards surface="organizations.board" />
                <!-- W-0892: a real meeting of the board, with a guide for the chair and one for each member. -->
                <template v-if="boardId">
                    <FlowLaunchCards surface="organizations.board.chair" :subject="'board:' + boardId" />
                    <FlowLaunchCards surface="organizations.board.member" :subject="'board:' + boardId" />
                    <div class="frame-card-foot">
                        <Link :href="`/organizations/${organization.id}/board-proceedings`" class="btn btn--secondary">{{ t('c_personal.opr_board_link') }}</Link>
                    </div>
                </template>
            </FrameCard>

            <!-- ===================================== seated board ======= -->
            <FrameCard :title="text('seated_board_title', 'The seated board')">
                <template v-if="seated && seated.seats.length">
                    <div class="og-scroll">
                        <BoardStrip :seats="seated.seats" :composition-valid="seated.compositionValid" :required-worker-seats="seated.requiredWorkerSeats" />
                    </div>
                    <p class="og-muted">{{ text('chair_re_election', 'When the board’s membership changes, the entire board elects its chair again.') }}</p>
                </template>
                <EmptyState v-else icon="users" :title="t('c_orgspace_gov.no_seated_title')" :body="text('no_seated_members', 'No seats have been filled yet. Members appear here after their election or appointment.')" />
            </FrameCard>
        </template>

        <p class="og-muted og-about">{{ text('elections_explained', 'Board-seat elections use proportional ranked-choice voting. All seated board members take part in choosing the chair, who must receive a majority of the full board.') }}</p>
    </div>
</template>

<style scoped>
.og-text { margin: 0 0 var(--space-2); }
.og-muted { margin: var(--space-2) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-about { max-inline-size: 46rem; }
.og-label { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-xs); font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--gov-fg-muted); }
.og-err { margin: var(--space-1) 0 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-chipline { margin: var(--space-3) 0 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--gov-border-strong); background: var(--gov-surface); overflow-wrap: anywhere; }
.og-note--ok { border-color: var(--status-success); background: color-mix(in oklch, var(--status-success) 14%, var(--gov-surface)); color: var(--status-success-fg, var(--gov-fg)); }
.og-note--warn { border-color: var(--status-warning); background: color-mix(in oklch, var(--status-warning) 14%, var(--gov-surface)); color: var(--status-warning-fg, var(--gov-fg)); }
.og-stats { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-6, 2rem); margin: 0 0 var(--space-2); }
.og-stats > div { min-inline-size: 7rem; }
.og-stats dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.og-stats dd { margin: 0; }
.og-stat-word { font-size: var(--text-xl); font-weight: 700; overflow-wrap: anywhere; }
.og-strip { margin-block-start: var(--space-2); }
.og-scroll { overflow-x: auto; max-inline-size: 100%; }
.og-form { display: grid; gap: var(--space-2); margin-block-start: var(--space-3); max-inline-size: 36rem; }
.og-form .input, .chair-ballot .input, .chair-ballot .select { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; }
.chair-ballot { margin-block: var(--space-3); }
.chair-ballot h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.chair-ballot fieldset { border: 0; padding: 0; margin: 0; display: grid; gap: var(--space-2); min-inline-size: 0; }
.chair-ballot legend { font-weight: 600; margin-block-end: var(--space-1); }
.chair-candidates { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.chair-candidates .btn { white-space: normal; text-align: start; }
.chair-ranking { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; }
.chair-ranking li { display: flex; align-items: center; gap: var(--space-2); padding-block: var(--space-1); border-block-start: 1px solid var(--gov-border); flex-wrap: wrap; }
.chair-ranking li:first-child { border-block-start: 0; }
.chair-name { flex: 1; min-inline-size: 10rem; overflow-wrap: anywhere; }
.chair-ballot .btn, .og-form .btn, .frame-card-foot :deep(.btn), .frame-card-foot .btn { min-block-size: var(--frame-target, 2.75rem); min-inline-size: var(--frame-target, 2.75rem); }
.chair-ballot .btn:focus-visible, .og-form .btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.og-submitted ol { margin: 0; padding-inline-start: var(--space-5); }
h3 { font-size: var(--text-base); margin: var(--space-3) 0 var(--space-1); }
</style>

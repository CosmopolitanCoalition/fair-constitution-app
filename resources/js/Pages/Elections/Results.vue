<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Elections/Results — FE-B6 (PHASE_B_DESIGN_frontend.md §B.6 + §C).
 *
 * Renders StvRoundPresenter's §C contract: key rounds (1–3, every elect
 * round, the final) inline with full tallies; mid rounds collapsed into
 * one "Rounds a–b" disclosure (heading + transfer breakdown only — same
 * StvRound component, parent decides placement). The CSV button streams
 * the full-precision count record. `tabulation.status === 'running'`
 * renders the instant-count banner and polls by partial reload.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { useI18n } from 'vue-i18n';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import PersonaChip from '@/Components/Ui/PersonaChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
import StvRound from '@/Components/Electoral/StvRound.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    election: { type: Object, required: true },
    race: { type: Object, required: true },
    races: { type: Array, default: () => [] },
    tabulation: { type: Object, required: true },
    stv: { type: Object, default: null },
    auditStv: { type: Object, default: null },
    audits: { type: Array, default: () => [] },
    observers: { type: Array, default: () => [] },
    certification: { type: Object, default: null },
    can: { type: Object, default: () => ({ certify: false, recount: false }) },
    csvHref: { type: String, required: true },
    /** W-0760: the published count record, or null for a count of an earlier version. */
    recordHref: { type: String, default: null },
});

const { t } = useI18n();
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

/* -------------------------------------------------- tabulating poll ---- */

let pollTimer = null;
onMounted(() => {
    pollTimer = setInterval(() => {
        if (props.tabulation.status === 'running') {
            router.reload({
                only: ['tabulation', 'stv', 'auditStv', 'election', 'certification', 'can', 'audits'],
            });
        }
    }, 5000);
});
onBeforeUnmount(() => clearInterval(pollTimer));

/* -------------------------------------------------- rounds split (§C) -- */

function splitRounds(stv) {
    if (!stv) return null;
    const key = stv.display.filter((r) => r.tallies);
    const mid = stv.display.filter((r) => !r.tallies);
    return {
        opening: key.slice(0, -1),
        final: key[key.length - 1] ?? null,
        mid,
        midLabel: mid.length
            ? t('c_elections.results.mid_label', 'Rounds {a} to {b}: expand any round for its vote transfers', { named: { a: mid[0].n, b: mid[mid.length - 1].n } })
            : null,
        electedRound: Object.fromEntries(stv.elected.map((e) => [e.name, e.round])),
    };
}

const main = computed(() => splitRounds(props.stv));
const rerun = computed(() => splitRounds(props.auditStv));

const profileHref = (id) => (id ? `/candidates/${id}` : null);

/* Write-ins that took part in the count (footnote, §B.6). */
const writeIns = computed(() => {
    if (!props.stv) return [];
    const names = new Set();
    const scan = (ref) => {
        if (ref && typeof ref === 'object' && ref.write_in) names.add(ref.name);
    };
    props.stv.display.forEach((round) => {
        (round.tallies ?? []).forEach(([ref]) => scan(ref));
        (round.transfer?.to ?? []).forEach(([ref]) => scan(ref));
        if (round.transfer) scan(round.transfer.from);
    });
    props.stv.elected.forEach((e) => e.write_in && names.add(e.name));
    return [...names];
});

/* Write-in footnote as one sentence per plurality (§B.6). */
const writeInNote = computed(() => {
    const names = writeIns.value.join(', ');
    return writeIns.value.length === 1
        ? t('c_elections.results.write_in_note_one', '{names} entered as a write-in and was tabulated identically. Transfers flow onward like any other.', { named: { names } })
        : t('c_elections.results.write_in_note_other', '{names} entered as write-ins and were tabulated identically. Transfers flow onward like any other.', { named: { names } });
});

const words = civicWords(t);
const stageSteps = computed(() => words.electionStages());
const stageNow = computed(() => (props.election.certSubStep === 'certified' ? 'seated' : 'count'));
/* A recount's outcome in words: reaffirmed or changed. */
const outcomeWords = (o) => (o === 'reaffirmed' ? t('c_civic_frame.rs_reaffirmed') : t('c_civic_frame.rs_changed'));

/* -------------------------------------------------- recount (cause) ---- */

const recountOpen = ref(false);
const recountCause = ref('');
const posting = ref(false);

function certify() {
    posting.value = true;
    router.post(`/elections/${props.election.id}/certify`, {}, {
        preserveScroll: true,
        onFinish: () => (posting.value = false),
    });
}

function orderRecount() {
    posting.value = true;
    router.post(`/elections/${props.election.id}/recount`, { cause: recountCause.value }, {
        preserveScroll: true,
        onSuccess: () => {
            recountOpen.value = false;
            recountCause.value = '';
        },
        onFinish: () => (posting.value = false),
    });
}

function switchRace(event) {
    router.get(`/elections/${props.election.id}/results`, { race: event.target.value });
}

const phaseBadge = computed(() => ({
    tabulating: { tone: 'info', icon: 'clock', label: t('c_elections.results.phase_tabulating', 'Tabulating') },
    certified: { tone: 'ok', icon: 'check-circle', label: t('c_elections.results.phase_certified', 'Certified') },
    recount: { tone: 'warn', icon: 'refresh-cw', label: t('c_elections.results.phase_recount', 'Recount: audit re-run') },
}[props.election.certSubStep] ?? { tone: 'info', icon: 'clock', label: t('c_elections.results.phase_certifying', 'Certifying') }));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_elections.results.title', 'Results: {race}', { named: { race: race.label } })">
        <template #intro>
            {{ t('c_elections.results.intro', 'Every seat fills in this single count. Your vote moves to your next choice when your favorite either wins with room to spare or is eliminated, so no vote is wasted. Write-ins are counted exactly like finalists, and the full record below is public and auditable.') }}
        </template>
        <template #actions>
            <Link :href="`/elections/${election.id}`" class="btn btn--ghost">{{ t('c_civic_frame.ballot_back_election') }}</Link>
            <a v-if="stv" :href="csvHref" class="btn btn--secondary civ-tv-skip"><Icon name="file-text" size="sm" />{{ t('c_elections.results.download_csv', 'Download full count record (CSV)') }}</a>
            <a v-if="stv && recordHref" :href="recordHref" class="btn btn--secondary civ-tv-skip" data-count-record><Icon name="check" size="sm" />{{ t('c_elections.results.download_record', 'Download the ballots to recount (JSON)') }}</a>
        </template>
        <template #about>
            <p v-if="recordHref">{{ t('c_elections.results.recount_how', 'Anybody can recount this race. The ballot file holds every ranking and how many ballots carry it. It names no voter. The command elections:recount of this software reads the file alone and gives the winners.') }}</p>
            <p>{{ t('c_elections.results.cite_method', 'STV with Droop quota · fractional (Gregory) surplus transfers · hardened · Art. II §2') }}</p>
            <p v-if="race.seat_kind === 'single'">{{ t('c_elections.results.rcv_body', 'Single-winner ranked-choice voting applies only to the individual executive office model. The top 4 runners-up become the executive advisors and alternates automatically, derived by sequential exclusion.') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps :steps="stageSteps" :current="stageNow" :finished="election.certSubStep === 'certified' && !!certification" :label="t('c_civic_frame.el_steps_label')" />
            <p class="frame-card-foot"><CivicChip :tone="phaseBadge.tone" :icon="phaseBadge.icon">{{ phaseBadge.label }}</CivicChip></p>
            <label v-if="races.length > 1" class="civ-actions frame-card-foot">
                <span class="civ-note">{{ t('c_elections.results.race_label', 'Race') }}</span>
                <select id="race-picker" class="select" :value="race.id" @change="switchRace">
                    <option v-for="r in races" :key="r.id" :value="r.id">{{ r.label }}</option>
                </select>
            </label>
            <dl v-if="stv" class="civ-stats frame-card-foot">
                <div><dt>{{ t('c_elections.results.stat_valid_ballots', 'valid ballots') }}</dt><dd>{{ localeFmt.number(stv.total) }}</dd></div>
                <div><dt>{{ t('c_civic_frame.rs_quota') }}</dt><dd>{{ localeFmt.number(stv.quota) }}</dd></div>
                <div><dt>{{ t('c_elections.results.stat_seats', 'seats, all filled in one count') }}</dt><dd>{{ stv.seats }}</dd></div>
                <div><dt>{{ t('c_elections.results.stat_rounds', 'counting rounds') }}</dt><dd>{{ stv.rounds }}</dd></div>
            </dl>
        </FrameCard>

        <!-- ===================================== tabulating poll state === -->
        <Banner v-if="tabulation.status === 'running'" tone="info" icon="clock" role="status" :title="t('c_elections.results.tab_running_title', 'Tabulating: instant count in progress.')">
            {{ t('c_civic_frame.rs_running') }}
        </Banner>
        <EmptyState v-else-if="tabulation.status === 'none'" icon="bar-chart"
                    :title="t('c_elections.results.tab_none_title', 'No count record exists for this race yet.')"
                    :body="t('c_elections.results.tab_none_body', 'Tabulation dispatches automatically when the ranked window closes. No official can start, stop, or skip it.')" />

        <template v-if="stv">
            <!-- ===================================== elected ============= -->
            <FrameCard :title="t('c_elections.results.elected_title', 'Elected: {n} of {total} seats', { named: { n: stv.elected.length, total: stv.seats } })">
                <ul class="frame-list">
                    <li v-for="winner in stv.elected" :key="winner.candidacy_id" class="frame-row">
                        <PersonaChip :name="winner.name" />
                        <span class="frame-row-main">
                            <Link v-if="profileHref(winner.candidacy_id)" :href="profileHref(winner.candidacy_id)" class="frame-row-t">{{ winner.name }}</Link>
                            <span v-else class="frame-row-t">{{ winner.name }}</span>
                            <span class="frame-row-s">{{ t('c_elections.results.seat_no', 'seat {no}', { named: { no: winner.seat_no } }) }}<template v-if="winner.write_in"> · {{ t('c_elections.results.write_in_tag', 'write-in') }}</template></span>
                        </span>
                        <CivicChip tone="ok" icon="check-circle">{{ t('c_elections.results.elected_round', 'elected · round {round}', { named: { round: winner.round } }) }}</CivicChip>
                    </li>
                </ul>
                <p class="civ-note frame-card-foot">
                    {{ certification ? t('c_civic_frame.rs_certified', { when: fmt(certification.certified_at) }) : t('c_civic_frame.rs_cert_pending') }}
                </p>
            </FrameCard>

            <!-- ===================================== the count =========== -->
            <FrameCard :title="t('c_elections.results.count_title', 'The count, round by round')">
                <p class="civ-note">{{ t('c_civic_frame.rs_count_gloss') }}</p>
                <span class="visually-hidden">{{ t('c_elections.results.droop_quota_sr', 'Droop quota {n}', { named: { n: localeFmt.number(stv.quota) } }) }}</span>
                <div class="civ-scroll">
                    <StvRound v-for="round in main.opening" :key="round.n" :round="round" :quota="stv.quota" :scale="stv.scale" :elected-round="main.electedRound" :profile-href="profileHref" />
                    <details v-if="main.mid.length" class="about-surface rs-mid">
                        <summary>{{ main.midLabel }}</summary>
                        <div class="about-surface-body">
                            <StvRound v-for="round in main.mid" :key="round.n" :round="round" :quota="stv.quota" :scale="stv.scale" :elected-round="main.electedRound" :profile-href="profileHref" />
                        </div>
                    </details>
                    <StvRound v-if="main.final" :round="main.final" :quota="stv.quota" :scale="stv.scale" :elected-round="main.electedRound" :profile-href="profileHref" default-open />
                </div>
                <p v-if="writeIns.length" class="civ-note frame-card-foot">{{ writeInNote }}</p>
            </FrameCard>

            <!-- ===================================== audit re-run ======== -->
            <FrameCard v-if="auditStv" :title="t('c_elections.results.audit_title', 'Audit re-run (recount)')">
                <ul class="frame-list">
                    <li v-for="audit in audits" :key="audit.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ audit.cause }}</span>
                            <span class="frame-row-s">{{ t('c_civic_frame.rs_ordered', { when: fmt(audit.ordered_at) }) }}</span>
                        </span>
                        <CivicChip v-if="audit.outcome" :tone="audit.outcome === 'reaffirmed' ? 'ok' : 'warn'" :icon="audit.outcome === 'reaffirmed' ? 'check-circle' : 'alert-triangle'">{{ outcomeWords(audit.outcome) }}</CivicChip>
                        <CivicChip v-else tone="info" icon="clock">{{ t('c_elections.results.audit_rerun_progress', 're-run in progress') }}</CivicChip>
                    </li>
                </ul>
                <p class="civ-note frame-card-foot">{{ t('c_elections.results.audit_gloss', 'A recount is an audit re-run of the stored ballots through the same protected engine. There is no hand count. Identical inputs reproduce an identical record hash.') }}</p>
                <details class="about-surface frame-card-foot">
                    <summary>{{ t('c_elections.results.rerun_summary', 'Re-run record: {n} rounds', { named: { n: auditStv.rounds } }) }}</summary>
                    <div class="about-surface-body civ-scroll">
                        <span class="visually-hidden">{{ t('c_elections.results.droop_quota_sr', 'Droop quota {n}', { named: { n: localeFmt.number(auditStv.quota) } }) }}</span>
                        <StvRound v-for="round in [...rerun.opening, ...rerun.mid, ...(rerun.final ? [rerun.final] : [])]" :key="round.n" :round="round" :quota="auditStv.quota" :scale="auditStv.scale" :elected-round="rerun.electedRound" :profile-href="profileHref" />
                        <p class="civ-note">{{ t('c_civic_frame.rs_record_hash') }} <code>{{ auditStv.tabulation.record_hash }}</code></p>
                    </div>
                </details>
            </FrameCard>
        </template>

        <!-- ===================================== certification =========== -->
        <FrameCard :title="t('c_elections.results.cert_title', 'Certification and chain of custody')">
            <p class="civ-note">{{ t('c_elections.results.cert_body', 'The count ran under a public chain of custody. Observation and audit standing belongs to the endorsing organizations and to the candidates themselves. Any voter can verify their own ballot by receipt hash.') }}</p>
            <h3 class="frame-card-foot">{{ t('c_elections.results.observers_caption', 'Observers of record') }}</h3>
            <ul v-if="observers.length" class="frame-list">
                <li v-for="row in observers" :key="row.name + row.standing" class="frame-row">
                    <span class="frame-row-main">
                        <Link v-if="row.href" :href="row.href" class="frame-row-t">{{ row.name }}</Link>
                        <span v-else class="frame-row-t">{{ row.name }}</span>
                        <span class="frame-row-s">{{ words.orgType(row.standing) }}</span>
                    </span>
                    <CivicChip v-if="row.attested" tone="ok" icon="check-circle">{{ t('c_elections.results.attested', 'attested') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="eye">{{ t('c_elections.results.observing', 'observing') }}</CivicChip>
                </li>
            </ul>
            <p v-else class="civ-note">{{ t('c_civic_frame.rs_no_observers') }}</p>
            <p class="civ-note frame-card-foot">{{ t('c_elections.results.recount_gloss', 'The count runs in-system, so a recount is an audit review. Tabulation re-runs and the chain of custody is re-verified. There is no hand count.') }}</p>
            <p v-if="certification" class="civ-note">{{ t('c_civic_frame.rs_certified_by', { by: certification.by }) }} <code>{{ certification.count_record_hash }}</code></p>

            <template v-if="can.certify || can.recount">
                <h3 class="frame-card-foot">{{ t('c_civic_frame.el_board') }}</h3>
                <div class="civ-actions">
                    <Btn v-if="can.certify" variant="primary" :disabled="posting" @click="certify">{{ t('c_institutions.election_detail.certify_results', 'Certify results') }}</Btn>
                    <Btn v-if="can.recount && !recountOpen" variant="danger" @click="recountOpen = true">{{ t('c_institutions.election_detail.order_recount', 'Order recount') }}</Btn>
                </div>
                <div v-if="recountOpen" class="field frame-card-foot">
                    <label class="field-label" for="recount-cause">{{ t('c_elections.results.recount_cause_label', 'Cause for the audit re-run (required)') }}</label>
                    <textarea id="recount-cause" v-model="recountCause" class="field-input" rows="2"></textarea>
                    <span class="field-hint">{{ t('c_civic_frame.el_recount_hint') }}</span>
                    <div class="civ-actions frame-card-foot">
                        <Btn variant="danger" :disabled="posting || !recountCause.trim()" @click="orderRecount">{{ t('c_elections.results.recount_confirm_btn', 'Confirm recount order') }}</Btn>
                        <Btn variant="ghost" @click="recountOpen = false; recountCause = ''">{{ t('c_elections.results.cancel_btn', 'Cancel') }}</Btn>
                    </div>
                </div>
            </template>
        </FrameCard>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="race" :item-id="race.id" :item-title="[race.label, election.jurisdiction_name].filter(Boolean).join(' · ')" />
    </CivicPage>
</template>

<style scoped>
.rs-mid { margin-block: var(--space-4); }
</style>

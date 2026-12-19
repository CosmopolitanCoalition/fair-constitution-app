<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/BillDetail — FE-C4 (PHASE_C_DESIGN_frontend.md §B.4;
 * surface legislature/bill-detail).
 *
 * LifecycleTracker over the PHP-owned ESM-07 machine · scale & scope
 * (fixed at introduction) · law text + server-computed LawDiff on
 * amendments · committee-stage and floor-stage VoteTally cards (per-kind
 * lanes natively in bicameral chambers — q7 binds at BOTH stages) ·
 * VoteCastList once decided · constituent-consent meter for
 * dual_supermajority acts · the enactment card (act number, effective
 * date, setting_changes receipt, audit-chain seal).
 *
 * Every meter renders chamber_vote_tallies snapshots; the page never
 * computes a threshold.
 */
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import LawDiff from '@/Components/Ui/LawDiff.vue';
import BillWorkspaceNav from '@/Components/Legislature/BillWorkspaceNav.vue';
import ConstituentConsentPanel from '@/Components/Legislature/ConstituentConsentPanel.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue'; // lane civic-endorse (W-0700)

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    workspace: { type: Object, required: true },
    legislature: { type: Object, required: true },
    bill: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    /* Ruling 2026-12-19 (bill-readings): [{ no, status, recorded_at, objections }] and the next reading due. */
    readings: { type: Array, default: () => [] },
    nextReading: { type: Number, default: null },
    versions: { type: Array, default: () => [] },
    diff: { type: Object, default: null },
    lawText: { type: String, default: '' },
    committeeVote: { type: Object, default: null },
    floorVote: { type: Object, default: null },
    constituentProcess: { type: Object, default: null },
    enactment: { type: Object, default: null },
    openSession: { type: Object, default: null },
    committees: { type: Array, default: () => [] },
    can: { type: Object, required: true },
});

const page = usePage();
const { t } = useI18n();
const text = (key) => t('c_bill.' + key);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const bicameral = computed(() => props.legislature.mode === 'bicameral');

/* The lifecycle strip shows the happy path; branch states splice in. */
const HAPPY_PATH = ['introduced', 'referred', 'in_committee', 'reported', 'on_floor', 'passed', 'enacted'];
const lifecycle = computed(() =>
    HAPPY_PATH.includes(props.bill.status)
        ? HAPPY_PATH
        : [...HAPPY_PATH.slice(0, 5), props.bill.status],
);

/* A bill's state in words, and its path as the step line. A side end (tabled, failed,
   withdrawn) shows as the stopped last step. */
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
const billSteps = computed(() => lifecycle.value.map((key) => ({ key, label: billWord(key) })));
const billStopped = computed(() => ['tabled', 'failed', 'withdrawn'].includes(props.bill.status));
const CHANGE = {
    introduction: () => t('c_civic_frame.bill_v_intro'),
    committee_amendment: () => t('c_civic_frame.bill_v_committee'),
    floor_amendment: () => t('c_civic_frame.bill_v_floor'),
};
const changeWord = (k) => (Object.prototype.hasOwnProperty.call(CHANGE, k) ? CHANGE[k]() : k);

/* The readings of the bill as a step line: each reading with its state in words. A reading is
   read, waived by the body, moved past by the Speaker, or carried from before readings existed. */
const READING = {
    1: () => t('c_civic_frame.bill_reading_1'),
    2: () => t('c_civic_frame.bill_reading_2'),
    3: () => t('c_civic_frame.bill_reading_3'),
};
const READING_STATE = {
    read: () => t('c_civic_frame.bill_reading_read'),
    waived: () => t('c_civic_frame.bill_reading_waived'),
    passed_over: () => t('c_civic_frame.bill_reading_passed'),
    carried: () => t('c_civic_frame.bill_reading_carried'),
};
const readingName = (no) => (READING[no] ? READING[no]() : String(no));
const readingState = (r) => (r.status && READING_STATE[r.status] ? READING_STATE[r.status]() : t('c_civic_frame.bill_reading_due'));
const readingSteps = computed(() => props.readings.map((r) => ({ key: 'r' + r.no, label: readingName(r.no) })));
const readingCurrent = computed(() => {
    const due = props.readings.find((r) => !r.status);
    return due ? 'r' + due.no : null;
});
const readingsDone = computed(() => props.readings.length > 0 && props.readings.every((r) => r.status));
const readingBusy = ref(false);
function readingAct(action) {
    readingBusy.value = true;
    router.post(`/bills/${props.bill.id}/readings`, { action }, { preserveScroll: true, onFinish: () => { readingBusy.value = false; } });
}
function moveToWaive() {
    readingBusy.value = true;
    router.post(`/bills/${props.bill.id}/refer`, { mode: 'waive' }, { preserveScroll: true, onFinish: () => { readingBusy.value = false; } });
}

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

/* ----------------------------------------------------------- casting --- */
const castingStage = ref(null);
function castOn(stage, vote, payload) {
    castingStage.value = stage;
    router.post(`/votes/${vote.tally.vote_id}/cast`, payload, {
        preserveScroll: true,
        onFinish: () => {
            castingStage.value = null;
        },
    });
}

/* ----------------------------------------------------------- referral -- */
const referForm = useForm({ mode: 'floor', committee_id: '' });
function refer() {
    referForm.post(`/bills/${props.bill.id}/refer`, { preserveScroll: true });
}

const referringToFloor = ref(false);
function chairReferToFloor() {
    referringToFloor.value = true;
    router.post(`/bills/${props.bill.id}/refer`, { mode: 'chair' }, {
        preserveScroll: true,
        onFinish: () => {
            referringToFloor.value = false;
        },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="bill.title">
        <template #intro>{{ t('c_civic_frame.bill_intro', { place: legislature.name }) }}</template>
        <template #about>
            <p>{{ t('c_civic_frame.bill_about') }}</p>
        </template>

        <BillWorkspaceNav :workspace="workspace" active="record" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ======================================== where it stands ====== -->
        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps :steps="billSteps" :current="bill.status" :finished="bill.status === 'enacted'" :stopped="billStopped" :label="t('c_civic_frame.bill_steps_label')" />
            <p v-if="bill.status === 'failed'" class="frame-card-foot"><CivicChip tone="bad" icon="x">{{ t('c_civic_frame.bill_failed_note') }}</CivicChip></p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_bill.bill_detail.scale_eyebrow', 'Scale: jurisdictions bound') }}</dt>
                <dd>
                    <span v-if="bill.scale.length" class="bd-tags"><span v-for="entry in bill.scale" :key="entry.id" class="frame-chip frame-chip--muted">{{ entry.name }}</span></span>
                    <template v-else>{{ t('c_bill.bill_detail.own_jurisdiction', 'own jurisdiction') }}</template>
                </dd>
                <dt>{{ t('c_bill.bill_detail.scope_eyebrow', 'Scope: judiciary') }}</dt>
                <dd>{{ bill.scope.label }}</dd>
            </dl>
            <p class="civ-note">{{ t('c_civic_frame.bill_fixed') }}</p>
        </FrameCard>

        <!-- ============================================ readings ======== -->
        <FrameCard v-if="readings.length" id="bill-readings" :title="t('c_civic_frame.bill_readings_title')">
            <CivicSteps :steps="readingSteps" :current="readingCurrent" :finished="readingsDone" :label="t('c_civic_frame.bill_readings_label')" />
            <dl class="civ-facts frame-card-foot">
                <template v-for="r in readings" :key="r.no">
                    <dt>{{ readingName(r.no) }}</dt>
                    <dd>
                        {{ readingState(r) }}<template v-if="r.recorded_at"> · {{ fmt(r.recorded_at) }}</template>
                        <template v-if="!r.status && r.objections"> · {{ t('c_civic_frame.bill_reading_objected', { n: r.objections }) }}</template>
                    </dd>
                </template>
            </dl>
            <p class="civ-note">{{ t('c_civic_frame.bill_readings_rule') }}</p>
            <div v-if="can.readingRead || can.readingPass || can.readingObject || can.readingWaive" class="civ-actions frame-card-foot">
                <Btn v-if="can.readingRead" variant="primary" size="sm" :disabled="readingBusy" @click="readingAct('read')">{{ t('c_civic_frame.bill_reading_do_read', { reading: readingName(nextReading) }) }}</Btn>
                <Btn v-if="can.readingPass" variant="ghost" size="sm" :disabled="readingBusy" @click="readingAct('pass')">{{ t('c_civic_frame.bill_reading_do_pass') }}</Btn>
                <Btn v-if="can.readingWaive" variant="ghost" size="sm" :disabled="readingBusy" @click="moveToWaive">{{ t('c_civic_frame.bill_reading_do_waive') }}</Btn>
                <Btn v-if="can.readingObject" variant="ghost" size="sm" :disabled="readingBusy" @click="readingAct('object')">{{ t('c_civic_frame.bill_reading_do_object') }}</Btn>
            </div>
        </FrameCard>

        <!-- ============================================ law text ======== -->
        <FrameCard id="bill-text" class="bill-record-section" :title="t('c_bill.law_text', { version: bill.current_version_no })">
            <div v-if="lawText" class="civ-scroll" tabindex="0" role="region" :aria-label="t('c_bill.law_text', { version: bill.current_version_no })"><pre class="mono bill-law-text" data-no-i18n>{{ lawText }}</pre></div>
            <p v-else class="civ-note">{{ text('no_text') }}</p>
        </FrameCard>

        <!-- ============================== committee + floor stages ====== -->
        <div id="bill-votes" class="frame-grid bill-record-section">
            <FrameCard :title="t('c_bill.bill_detail.committee_stage', 'Committee stage')">
                <p v-if="bill.committee" class="civ-note">
                    <Link :href="bill.committee.href">{{ bill.committee.name }}</Link> ·
                    {{ t('c_civic_frame.bill_committee_rule') }}
                    <template v-if="bicameral"> {{ t('c_civic_frame.bill_both_kinds') }}</template>
                </p>
                <template v-if="committeeVote">
                    <VoteTally
                        :mode="committeeVote.tally.mode"
                        stage="committee"
                        :threshold-class="committeeVote.tally.thresholdClass"
                        :serving="committeeVote.tally.serving"
                        :required-yes="committeeVote.tally.requiredYes"
                        :tallies="committeeVote.tally.tallies"
                        :quorum="committeeVote.tally.quorum"
                        :kinds="committeeVote.tally.kinds"
                        :outcome="committeeVote.tally.outcome"
                        :closes-at="committeeVote.tally.closesAt"
                        :speaker-tiebreak="committeeVote.tally.speakerTiebreak"
                        :can-cast="can.castCommittee"
                        :casting="castingStage === 'committee'"
                        @cast="(payload) => castOn('committee', committeeVote, payload)"
                    />
                    <details v-if="committeeVote.casts?.length" class="about-surface frame-card-foot">
                        <summary>{{ t('c_bill.bill_detail.published_casts', { n: committeeVote.casts.length }, 'Published casts ({n})') }}</summary>
                        <div class="civ-scroll"><VoteCastList :casts="committeeVote.casts" :group-by-kind="bicameral" /></div>
                    </details>
                    <div v-if="can.referToFloor" class="civ-actions frame-card-foot">
                        <Btn variant="primary" size="sm" :disabled="referringToFloor" @click="chairReferToFloor">{{ t('c_civic_frame.bill_to_floor') }}</Btn>
                        <span class="civ-note">{{ t('c_civic_frame.bill_to_floor_note') }}</span>
                    </div>
                </template>
                <p v-else class="civ-note">{{ t('c_bill.bill_detail.no_committee_vote', 'No committee vote. Direct-to-floor bills skip this stage by adopted motion.') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_bill.bill_detail.floor_vote', 'Floor vote')">
                <template v-if="floorVote">
                    <VoteTally
                        :mode="floorVote.tally.mode"
                        stage="floor"
                        :threshold-class="floorVote.tally.thresholdClass"
                        :serving="floorVote.tally.serving"
                        :required-yes="floorVote.tally.requiredYes"
                        :tallies="floorVote.tally.tallies"
                        :quorum="floorVote.tally.quorum"
                        :kinds="floorVote.tally.kinds"
                        :outcome="floorVote.tally.outcome"
                        :closes-at="floorVote.tally.closesAt"
                        :speaker-tiebreak="floorVote.tally.speakerTiebreak"
                        :can-cast="can.castFloor"
                        :casting="castingStage === 'floor'"
                        @cast="(payload) => castOn('floor', floorVote, payload)"
                    />
                    <details v-if="floorVote.casts?.length" class="about-surface frame-card-foot">
                        <summary>{{ t('c_bill.bill_detail.published_casts', { n: floorVote.casts.length }, 'Published casts ({n})') }}</summary>
                        <div class="civ-scroll"><VoteCastList :casts="floorVote.casts" :group-by-kind="bicameral" /></div>
                    </details>
                </template>

                <template v-else-if="can.refer">
                    <p class="civ-note">
                        {{ openSession ? t('c_civic_frame.bill_move_open', { n: openSession.session_no }) : t('c_civic_frame.bill_move_closed') }}
                    </p>
                    <form novalidate class="civ-form frame-card-foot" @submit.prevent="refer">
                        <div class="field">
                            <label class="field-label" for="refer-mode">{{ t('c_bill.bill_detail.path_label', 'Path') }}</label>
                            <select id="refer-mode" v-model="referForm.mode" class="select">
                                <option value="floor">{{ t('c_civic_frame.bill_path_floor') }}</option>
                                <option value="committee" :disabled="!committees.length">{{ t('c_bill.bill_detail.opt_refer_committee', 'refer to committee') }}</option>
                            </select>
                        </div>
                        <div v-if="referForm.mode === 'committee'" class="field">
                            <label class="field-label" for="refer-committee">{{ t('c_bill.bill_detail.committee_label', 'Committee') }}</label>
                            <select id="refer-committee" v-model="referForm.committee_id" class="select">
                                <option value="">{{ t('c_bill.bill_detail.opt_pick', 'Pick one') }}</option>
                                <option v-for="committee in committees" :key="committee.id" :value="committee.id">{{ committee.name }}</option>
                            </select>
                        </div>
                        <p v-if="referForm.errors.constitution" class="field-error">{{ referForm.errors.constitution }}</p>
                        <div class="civ-actions">
                            <Btn type="submit" variant="primary" size="sm" :disabled="referForm.processing">{{ t('c_civic_frame.bill_move') }}</Btn>
                        </div>
                    </form>
                </template>
                <EmptyState v-else icon="vote" :title="t('c_civic_frame.bill_no_floor')" :body="t('c_bill.bill_detail.floor_opens', 'The floor vote opens when an adopted motion (or the committee chair) moves the bill.')" />
            </FrameCard>
        </div>

        <!-- ================================ constituent consents ======== -->
        <FrameCard v-if="constituentProcess" :title="t('c_bill.bill_detail.constituent_title', 'Constituent jurisdictions: dual supermajority')">
            <ConstituentConsentPanel
                :legislature-vote="floorVote?.tally ?? null"
                :legislature-label="legislature.name"
                :process="constituentProcess"
                basis="Art. V §6"
            />
        </FrameCard>

        <!-- ============================================ history ========= -->
        <FrameCard id="bill-history" class="bill-record-section" :title="text('history_title')">
            <ul v-if="versions.length" class="frame-list" :aria-label="text('version_caption')">
                <li v-for="row in versions" :key="row.version_no" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">{{ row.version_no }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_frame.bill_version', { n: row.version_no }) }} · {{ changeWord(row.change_kind) }}</span>
                        <span class="frame-row-s">{{ row.changed_by }} · {{ fmt(row.created_at) }}</span>
                    </span>
                </li>
            </ul>
            <p v-else class="civ-note">{{ text('no_versions') }}</p>
            <template v-if="diff">
                <h3 class="civ-section-title frame-card-foot">{{ t('c_bill.changes', { from: diff.from_version, to: diff.to_version }) }}</h3>
                <div class="civ-scroll"><LawDiff :segments="diff.segments" :label="t('c_bill.changes', { from: diff.from_version, to: diff.to_version })" /></div>
            </template>
        </FrameCard>

        <!-- ===================================== enactment ============== -->
        <FrameCard v-if="enactment" :title="t('c_bill.bill_detail.enacted_title', 'Enacted')">
            <p>
                <CivicChip tone="ok" icon="check"><span data-no-i18n>{{ enactment.law.act_number }}</span></CivicChip>
                {{ t('c_civic_frame.bill_effective', { date: fmt(enactment.effective_at) }) }}
            </p>
            <div class="civ-actions frame-card-foot">
                <Link :href="enactment.law.href" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.bill_law') }}</Link>
                <a :href="enactment.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.bill_sealed') }}</a>
            </div>
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.bill_challenge') }}</p>
            <div v-if="enactment.setting_change" class="frame-card-foot">
                <h3 class="civ-section-title">{{ t('c_civic_frame.bill_setting_changed') }}</h3>
                <p data-no-i18n>
                    <span class="mono">{{ enactment.setting_change.key }}</span>
                    {{ enactment.setting_change.old }} → <strong>{{ enactment.setting_change.new }}</strong>
                </p>
                <div class="civ-actions">
                    <Link :href="`/system/term-sync?legislature=${legislature.id}`" class="btn btn--ghost btn--sm">{{ t('c_term_sync.title') }}</Link>
                    <Link :href="`/legislatures/${legislature.id}/settings`" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.bill_settings') }}</Link>
                </div>
            </div>
        </FrameCard>

        <!-- Lane civic-endorse (W-0700): public endorsements of this bill, and of the law it became. -->
        <section class="frame-card">
            <CivicEndorsements kind="bill" :subject-id="bill.id" />
        </section>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="bill" :item-id="bill.id" :item-title="bill.title" />
    </CivicPage>
</template>

<style scoped>
.bill-record-section { scroll-margin-block-start: 8rem; }
.bill-law-text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; font-size: var(--text-sm); }
.bd-tags { display: inline-flex; flex-wrap: wrap; gap: var(--space-1); }
</style>

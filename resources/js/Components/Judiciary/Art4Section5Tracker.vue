<script setup>
/**
 * Judiciary/Art4Section5Tracker — THE Phase E exit-criterion component
 * (FE-E1; PHASE_E_DESIGN_frontend.md §A.3; constitutional-challenge.html
 * renderTracker()). Renders the Art. IV §5 pipeline end to end: finding →
 * remedy → window → three paths → direct law edit.
 *
 * Composes the already-ported kit — StateStrip (challenge ESM), the F-JDG
 * FormCards, a Ui/Stepper three-path overview, VoteTally (the F-LEG-035
 * supermajority override), and LawDiff (the judicial_remedy law version,
 * del/ins) + the preserved-history link.
 *
 * CONSTITUTIONAL POSTURE — the record is a pure renderer: every threshold,
 * the override `required` count, the CLK-11/CLK-12 due dates, and the
 * `applied` boolean are ENGINE snapshots from constitutional_challenges /
 * chamber_votes / clock_timers.override_value / the judicial_remedy
 * LawVersion. Feed `override.required=99` and it honestly displays 99 (the
 * VoteTally pure-renderer discipline).
 *
 * OUTCOME CONTROLS (IO-3, operator ruling 2026-09-13) — the four existing
 * handlers post from this tracker, each control enabled only in its lawful
 * state by a `can` HINT computed server-side from status + the viewer's seat
 * / membership: the finding (F-JDG-004) and the remedy recommendation
 * (F-JDG-005) for a seated judge; the supermajority override (F-LEG-035, Path
 * B) for a member of the offending law's legislature within the veto window;
 * the direct judicial remedy (F-JDG-006, Path C) for a seated judge once both
 * windows close (the CLK-11 sweep applies it automatically too); and a
 * "propose amendment bill" link (Path A) that prefills targets_challenge_id.
 * The ENGINE is the 422 boundary — the flags drive enabled state only and
 * never re-derive a threshold or a window client-side.
 *
 * Presentation (lane R4c, 2026-12-18): the community kit. The challenge's
 * path is one step line (filed, review, finding, remedy, the legislature's
 * window, resolved); the three paths are cards with a state chip each.
 */
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Banner from '@/Components/Ui/Banner.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import LawDiff from '@/Components/Ui/LawDiff.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import '../../../css/cga/community-courts.css';

const props = defineProps({
    /**
     * Live constitutional_challenges row joined to its finding/remedy/
     * override/judicial_remedy version (server-shaped). null -> empty state.
     * Shape:
     *   id, name, law:{id, name, href}, filed_by_label, filed_at,
     *   court:{name}, is_major:bool, full_court_size, writing_judge:{name},
     *   state (challenge ESM resting state),
     *   finding:{ form_card, text } (F-JDG-004),
     *   remedy:{ form_card, text, timeframe_days, timeframe_due_on, clk,
     *            veto_window_days, veto_closes_on, veto_clk, tz } (F-JDG-005),
     *   override:{ form_card, vote:VoteTallyProps|null, required, serving,
     *              yes, closed:bool } (F-LEG-035),
     *   resolution: 'window_open'|'amended'|'overridden'|'applied',
     *   bill_href, enforcement:{ href },
     *   judicial_remedy_form_card (F-JDG-006),
     *   remedy_diff:{ segments:[LawDiff segs], applied:bool, version_no,
     *                 prior_version_no, history_href }
     */
    challenge: { type: Object, default: null },
    /** Challenge ESM states (config/cga/state_machines.php). Required for the strip. */
    machine: { type: Array, default: () => [] },
    /** Empty-state filing FormCard record (F-IND-016) — from SurfaceMeta. */
    fileForm: { type: Object, default: null },
    /**
     * IO-3 outcome gate hints (server-computed, enabled-state only):
     * { isSeatedJudge, isLegislatureMember, finding, recommend, override,
     *   remedy, proposeAmendment }. The engine remains the 422 boundary.
     */
    can: { type: Object, default: () => ({}) },
});

const { t } = useI18n();

const STAGE_GLOSS = computed(() => t('c_civic_courts.tr_priority'));

const ch = computed(() => props.challenge);
const remedy = computed(() => ch.value?.remedy ?? {});
const override = computed(() => ch.value?.override ?? {});
const diff = computed(() => ch.value?.remedy_diff ?? null);
const resolution = computed(() => ch.value?.resolution ?? 'window_open');

/* ------------------------------------------ IO-3 outcome controls --------- */
const can = computed(() => props.can ?? {});
const base = computed(() => `/constitutional-challenges/${ch.value?.id}`);

const findingForm = reactive({ finds_contradiction: 'true', opinion_text: '', full_court: false });
const recommendForm = reactive({ remedy_kind: 'modify', recommended_text: '', rationale_text: '', remedy_timeframe_days: 30, veto_window_days: 30 });
const overrideForm = reactive({ dissent_text: '' });

const busy = ref('');
const error = ref('');
const notice = ref('');

function post(action, url, data) {
    if (busy.value) return;
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => { busy.value = action; error.value = ''; notice.value = ''; },
        onFinish: () => { busy.value = ''; },
        onError: (errs) => { error.value = errs.constitution || Object.values(errs)[0] || t('c_institution_components.art4_section5_tracker.action_refused', 'The action was refused. Please retry.'); },
        onSuccess: () => { notice.value = t('c_institution_components.art4_section5_tracker.recorded_notice', 'Recorded on the public register. The tracker reflects the new state.'); },
    });
}

function submitFinding() {
    post('finding', `${base.value}/finding`, {
        finds_contradiction: findingForm.finds_contradiction === 'true',
        opinion_text: findingForm.opinion_text,
        full_court: findingForm.full_court,
    });
}
function submitRecommend() {
    post('recommend', `${base.value}/remedy-recommendation`, {
        remedy_kind: recommendForm.remedy_kind,
        recommended_text: recommendForm.remedy_kind === 'modify' ? recommendForm.recommended_text : '',
        rationale_text: recommendForm.rationale_text,
        remedy_timeframe_days: recommendForm.remedy_timeframe_days,
        veto_window_days: recommendForm.veto_window_days,
    });
}
function submitOverride() {
    post('override', `${base.value}/override`, { dissent_text: overrideForm.dissent_text });
}
function submitRemedy() {
    post('remedy', `${base.value}/remedy`, {});
}

/* The challenge's path as one step line, from its resting state. */
const PATH_KEYS = ['filed', 'under_review', 'finding_issued', 'remedy_recommended', 'legislative_window_open', 'resolved'];
const steps = computed(() => [
    { key: 'filed', label: t('c_civic_courts.tr_step_filed') },
    { key: 'under_review', label: t('c_civic_courts.tr_step_review') },
    { key: 'finding_issued', label: t('c_civic_courts.tr_step_finding') },
    { key: 'remedy_recommended', label: t('c_civic_courts.tr_step_remedy') },
    { key: 'legislative_window_open', label: t('c_civic_courts.tr_step_window') },
    { key: 'resolved', label: t('c_civic_courts.tr_step_resolved') },
]);
const stepNow = computed(() => {
    const st = ch.value?.state;
    return PATH_KEYS.includes(st) ? st : 'resolved';
});
const stepsFinished = computed(() => ['amended_by_legislature', 'overridden', 'judicial_remedy_applied', 'closed'].includes(ch.value?.state));
const stepsStopped = computed(() => ch.value?.state === 'dismissed');
const windowOpen = computed(() => resolution.value === 'window_open' && Boolean(remedy.value.veto_closes_on));

/* Per-path status badge: the engine's resolution decides, never the UI. */
function pathBadge(path) {
    const r = resolution.value;
    const resolved = { tone: 'ok', icon: 'check', text: t('c_institution_components.art4_section5_tracker.badge_resolved', 'Resolved') };
    const open = { tone: 'info', icon: 'clock', text: t('c_institution_components.art4_section5_tracker.badge_open', 'Open') };
    const closed = { tone: 'muted', icon: 'x', text: t('c_institution_components.art4_section5_tracker.badge_closed', 'Closed: resolved on another path') };
    if (path === 'A') {
        return r === 'amended' ? resolved : r === 'window_open' ? open : closed;
    }
    if (path === 'B') {
        return r === 'overridden' ? resolved : r === 'window_open' ? open : closed;
    }
    return r === 'applied'
        ? resolved
        : r === 'window_open'
          ? { tone: 'muted', icon: 'clock', text: t('c_institution_components.art4_section5_tracker.badge_pending_window', 'Pending window close') }
          : closed;
}
</script>

<template>
    <!-- =================================================== EMPTY STATE === -->
    <FrameCard v-if="!challenge" :title="t('c_civic_courts.tr_none_title')">
        <EmptyState icon="scale" :title="t('c_institution_components.art4_section5_tracker.no_open_challenge', 'No open challenge')" :body="t('c_civic_courts.tr_none_body')" />
        <div v-if="fileForm" class="frame-card-foot">
            <FormCard :form="fileForm">
                <slot name="file-fields" />
            </FormCard>
        </div>
    </FrameCard>

    <!-- ====================================================== TRACKER ==== -->
    <div v-else class="a4-stack">
        <!-- 1 · Where the challenge stands -->
        <FrameCard :title="ch.name">
            <CivicSteps :steps="steps" :current="stepNow" :finished="stepsFinished" :stopped="stepsStopped" :label="t('c_civic_courts.tr_steps_label')" />
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_civic_courts.tr_law') }}</dt>
                <dd>
                    <a v-if="ch.law?.href" :href="ch.law.href">{{ ch.law?.name }}</a>
                    <template v-else>{{ ch.law?.name }}</template>
                </dd>
                <dt>{{ t('c_civic_courts.tr_filed') }}</dt>
                <dd>{{ ch.filed_at }}</dd>
                <dt>{{ t('c_civic_courts.tr_heard_by') }}</dt>
                <dd>
                    <template v-if="ch.is_major">{{ t('c_civic_courts.tr_full_court', { n: ch.full_court_size, judge: ch.writing_judge?.name }) }}</template>
                    <template v-else>{{ t('c_civic_courts.tr_panel', { court: ch.court?.name, judge: ch.writing_judge?.name }) }}</template>
                </dd>
            </dl>
            <p class="civ-note frame-card-foot cj-measure">{{ t('c_civic_courts.tr_anyone_files') }}</p>
            <div v-if="fileForm" class="frame-card-foot">
                <FormCard :form="fileForm">
                    <slot name="file-fields" />
                </FormCard>
            </div>
        </FrameCard>

        <!-- 2 · The legislature's two windows -->
        <Banner
            v-if="windowOpen"
            tone="warning"
            role="status"
            :title="t('c_civic_courts.tr_window_title', { date: remedy.veto_closes_on })"
        >
            {{ t('c_civic_courts.tr_window_body', { days: remedy.timeframe_days, count: remedy.timeframe_days, due: remedy.timeframe_due_on, vetoDays: remedy.veto_window_days, vetoDue: remedy.veto_closes_on }) }}
        </Banner>

        <!-- 3 · Finding & remedy (the court's record) -->
        <FrameCard :title="t('c_institution_components.art4_section5_tracker.finding_remedy_title', 'Finding & recommended remedy')">
            <ul v-if="ch.finding?.text || remedy.text" class="frame-list">
                <li v-if="ch.finding?.text" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.tr_finding') }}</span>
                        <span class="frame-row-s a4-text">{{ ch.finding.text }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ t('c_civic_courts.tr_recorded') }}</CivicChip></span>
                </li>
                <li v-if="remedy.text" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.tr_remedy') }}</span>
                        <span class="frame-row-s a4-text">{{ remedy.text }}</span>
                        <span v-if="remedy.timeframe_days" class="frame-row-s">{{ t('c_civic_courts.tr_remedy_days', { days: remedy.timeframe_days, count: remedy.timeframe_days, vetoDays: remedy.veto_window_days }) }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ t('c_civic_courts.tr_recorded') }}</CivicChip></span>
                </li>
            </ul>
            <p v-else class="civ-note">{{ t('c_civic_courts.tr_no_finding') }}</p>
            <p class="civ-note frame-card-foot cj-measure">{{ STAGE_GLOSS }}</p>

            <!-- A seated judge records the finding, then the remedy -->
            <div v-if="can.isSeatedJudge" class="a4-controls">
                <form class="cj-form" :aria-busy="busy === 'finding'" @submit.prevent="submitFinding">
                    <h3 class="civ-section-title">{{ t('c_institution_components.art4_section5_tracker.record_finding_h', 'Record the constitutional finding') }}</h3>
                    <label :for="`a4-finds-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.determination', 'Determination') }}</label>
                    <select :id="`a4-finds-${ch.id}`" v-model="findingForm.finds_contradiction" class="select">
                        <option value="true">{{ t('c_institution_components.art4_section5_tracker.opt_contradiction_found', 'A contradiction is found (opens the remedy step)') }}</option>
                        <option value="false">{{ t('c_institution_components.art4_section5_tracker.opt_no_contradiction', 'No contradiction (dismiss the challenge)') }}</option>
                    </select>
                    <label :for="`a4-opinion-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.opinion', 'Opinion') }}</label>
                    <textarea :id="`a4-opinion-${ch.id}`" v-model="findingForm.opinion_text" class="field-input" rows="4" maxlength="10000" />
                    <label class="a4-check"><input v-model="findingForm.full_court" type="checkbox" /> {{ t('c_institution_components.art4_section5_tracker.heard_full_court', 'Heard by the full court') }}</label>
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="busy !== '' || !can.finding">{{ t('c_institution_components.art4_section5_tracker.record_finding_btn', 'Record finding') }}</button>
                    </div>
                    <p v-if="!can.finding" role="status" class="cj-reason">{{ t('c_institution_components.art4_section5_tracker.finding_gate', 'A finding is recorded while the challenge is under review (Art. IV §5.2).') }}</p>
                </form>

                <form class="cj-form" :aria-busy="busy === 'recommend'" @submit.prevent="submitRecommend">
                    <h3 class="civ-section-title">{{ t('c_institution_components.art4_section5_tracker.recommend_h', 'Recommend the remedy and set the windows') }}</h3>
                    <label :for="`a4-kind-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.remedy', 'Remedy') }}</label>
                    <select :id="`a4-kind-${ch.id}`" v-model="recommendForm.remedy_kind" class="select">
                        <option value="modify">{{ t('c_institution_components.art4_section5_tracker.opt_modify', 'Modify the law (provide replacement text)') }}</option>
                        <option value="remove">{{ t('c_institution_components.art4_section5_tracker.opt_remove', 'Remove the law (repeal)') }}</option>
                    </select>
                    <template v-if="recommendForm.remedy_kind === 'modify'">
                        <label :for="`a4-text-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.replacement_text', 'Replacement text') }}</label>
                        <textarea :id="`a4-text-${ch.id}`" v-model="recommendForm.recommended_text" class="field-input" rows="4" maxlength="20000" />
                    </template>
                    <label :for="`a4-rationale-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.rationale', 'Why this makes the law non-contradictory') }}</label>
                    <textarea :id="`a4-rationale-${ch.id}`" v-model="recommendForm.rationale_text" class="field-input" rows="3" maxlength="10000" />
                    <div class="cj-form-row">
                        <span class="a4-field">
                            <label :for="`a4-tf-${ch.id}`">{{ t('c_civic_courts.tr_days_to_fix') }}</label>
                            <input :id="`a4-tf-${ch.id}`" v-model.number="recommendForm.remedy_timeframe_days" class="field-input" type="number" min="1" />
                        </span>
                        <span class="a4-field">
                            <label :for="`a4-veto-${ch.id}`">{{ t('c_civic_courts.tr_days_to_override') }}</label>
                            <input :id="`a4-veto-${ch.id}`" v-model.number="recommendForm.veto_window_days" class="field-input" type="number" min="1" />
                        </span>
                    </div>
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="busy !== '' || !can.recommend">{{ t('c_institution_components.art4_section5_tracker.recommend_btn', 'Recommend remedy') }}</button>
                    </div>
                    <p v-if="!can.recommend" role="status" class="cj-reason">{{ t('c_institution_components.art4_section5_tracker.recommend_gate', 'A remedy is recommended after a contradiction is found (Art. IV §5.3).') }}</p>
                </form>
                <p v-if="error" role="alert">{{ error }}</p>
                <p v-if="notice" role="status" class="civ-note">{{ notice }}</p>
            </div>
        </FrameCard>

        <!-- 4 · The three paths -->
        <h2 class="civ-section-title">{{ t('c_civic_courts.tr_paths_title') }}</h2>
        <div class="a4-paths" role="group" :aria-label="t('c_civic_courts.tr_paths_title')">
            <!-- Path 1 — the legislature changes or removes the law -->
            <FrameCard :title="t('c_civic_courts.tr_path1')">
                <p class="cj-chips"><CivicChip :tone="pathBadge('A').tone" :icon="pathBadge('A').icon">{{ pathBadge('A').text }}</CivicChip></p>
                <p class="cj-measure frame-card-foot">{{ t('c_civic_courts.tr_path1_body', { days: remedy.timeframe_days ?? '' }) }}</p>
                <p v-if="ch.bill_href" class="frame-card-foot"><a :href="ch.bill_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.tr_bill_link') }}</a></p>
                <!-- A member of the law's legislature opens path 1 -->
                <p v-if="can.isLegislatureMember && can.proposeAmendment && ch.amendment_bill_new_href" class="frame-card-foot">
                    <a :href="ch.amendment_bill_new_href" class="btn btn--primary btn--sm">{{ t('c_institution_components.art4_section5_tracker.propose_amendment_bill', 'Propose amendment bill →') }}</a>
                </p>
                <p v-else-if="can.isLegislatureMember" role="status" class="cj-reason frame-card-foot">
                    {{ t('c_civic_courts.tr_bill_gate') }}
                </p>
                <p v-else class="cj-reason frame-card-foot">{{ t('c_civic_courts.tr_who_bills') }}</p>
            </FrameCard>

            <!-- Path 2 — a two-thirds override inside the window -->
            <FrameCard :title="t('c_civic_courts.tr_path2')">
                <p class="cj-chips"><CivicChip :tone="pathBadge('B').tone" :icon="pathBadge('B').icon">{{ pathBadge('B').text }}</CivicChip></p>
                <p class="cj-measure frame-card-foot">{{ t('c_institution_components.art4_section5_tracker.override_gloss', 'Supermajority of all serving members, not just those present, recorded within the veto window.') }}</p>
                <div class="frame-card-foot">
                    <VoteTally
                        v-if="override.vote"
                        mode="unicameral"
                        threshold-class="supermajority"
                        :serving="override.vote.serving"
                        :required-yes="override.vote.requiredYes"
                        :tallies="override.vote.tallies"
                        :outcome="override.vote.outcome"
                        :closes-at="override.vote.closesAt"
                    />
                    <ThresholdMeter
                        v-else-if="override.serving"
                        :value="override.yes"
                        :max="override.serving"
                        :threshold="override.required"
                        :label="t('c_institution_components.art4_section5_tracker.override_meter_label', 'Override: votes in favor of all serving')"
                    >
                        {{ t('c_institution_components.art4_section5_tracker.override_in_favor', '{yes} of {serving} serving members in favor', { named: { yes: override.yes, serving: override.serving } }) }}
                        <template #note>{{ t('c_civic_courts.tr_override_needs', { required: override.required, serving: override.serving }) }}</template>
                    </ThresholdMeter>
                </div>

                <!-- A member of the law's legislature opens the override -->
                <form v-if="can.isLegislatureMember" class="cj-form frame-card-foot" :aria-busy="busy === 'override'" @submit.prevent="submitOverride">
                    <label :for="`a4-dissent-${ch.id}`">{{ t('c_institution_components.art4_section5_tracker.dissent_label', 'Dissent (optional, public)') }}</label>
                    <textarea :id="`a4-dissent-${ch.id}`" v-model="overrideForm.dissent_text" class="field-input" rows="3" maxlength="10000" />
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="busy !== '' || !can.override">{{ t('c_institution_components.art4_section5_tracker.open_override_btn', 'Open override vote') }}</button>
                    </div>
                    <p v-if="!can.override" role="status" class="cj-reason">{{ t('c_civic_courts.tr_override_gate') }}</p>
                    <p v-if="error && busy === ''" role="alert">{{ error }}</p>
                </form>
                <p v-else class="cj-reason frame-card-foot">{{ t('c_civic_courts.tr_who_overrides') }}</p>

                <Banner v-if="resolution === 'overridden'" tone="info" role="status" :title="t('c_institution_components.art4_section5_tracker.overruled_title', 'Judgement overruled')">
                    {{ t('c_institution_components.art4_section5_tracker.overruled_body', 'The law stands as written; the finding, the override vote, and every member’s position are on the public record.') }}
                </Banner>
            </FrameCard>

            <!-- Path 3 — the window closes and the court edits the law -->
            <FrameCard :title="t('c_civic_courts.tr_path3')">
                <p class="cj-chips"><CivicChip :tone="pathBadge('C').tone" :icon="pathBadge('C').icon">{{ pathBadge('C').text }}</CivicChip></p>
                <p class="cj-measure frame-card-foot">{{ t('c_institution_components.art4_section5_tracker.path_c_body', 'If the window closes with neither amendment nor override, the judiciary applies its remedy directly to the law’s text. Version history is preserved.') }}</p>
                <div v-if="diff" class="frame-card-foot a4-text">
                    <LawDiff
                        :segments="diff.segments"
                        :label="t('c_institution_components.art4_section5_tracker.law_diff_label', '{name}: {state}', { named: { name: ch.law?.name, state: diff.applied ? t('c_institution_components.art4_section5_tracker.diff_as_edited', 'as edited by the judiciary') : t('c_institution_components.art4_section5_tracker.diff_remedy_preview', 'remedy preview') } })"
                    />
                </div>
                <!-- A seated judge applies the remedy once both windows close -->
                <form v-if="can.isSeatedJudge" class="cj-form frame-card-foot" :aria-busy="busy === 'remedy'" @submit.prevent="submitRemedy">
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="busy !== '' || !can.remedy">{{ t('c_institution_components.art4_section5_tracker.apply_remedy_btn', 'Apply the remedy now') }}</button>
                    </div>
                    <p v-if="!can.remedy" role="status" class="cj-reason">{{ t('c_civic_courts.tr_remedy_gate', 'Available once both the remedy timeframe and the veto window have closed. If no judge applies it, the system applies it when the windows close.') }}</p>
                    <p v-if="error && busy === ''" role="alert">{{ error }}</p>
                </form>
                <p v-else class="cj-reason frame-card-foot">{{ t('c_civic_courts.tr_who_applies') }}</p>

                <Banner v-if="resolution === 'applied'" tone="info" role="status" :title="t('c_institution_components.art4_section5_tracker.applied_title', 'Remedy applied directly')">
                    {{ t('c_institution_components.art4_section5_tracker.applied_body', '{name} is edited to the text above; a new law version is published with the prior version retained in history.', { named: { name: ch.law?.name } }) }}
                    <a v-if="diff?.history_href" :href="diff.history_href">
                        {{ t('c_institution_components.art4_section5_tracker.version_link', 'Version {n} (prior: {prior}) →', { named: { n: diff.version_no, prior: diff.prior_version_no } }) }}
                    </a>
                </Banner>
            </FrameCard>
        </div>

        <!-- 5 · Enforcement -->
        <FrameCard :title="t('c_institution_components.art4_section5_tracker.enforce_title', 'Executives enforce the outcome, whichever path resolves')">
            <p class="cj-measure">{{ t('c_institution_components.art4_section5_tracker.enforce_body', 'Enforcement aligns to the final state of the law: amended, upheld by override, or edited by the court.') }}</p>
            <p v-if="ch.enforcement?.href" class="frame-card-foot"><a :href="ch.enforcement.href" class="btn btn--ghost btn--sm">{{ t('c_institution_components.art4_section5_tracker.executive_actions', 'Executive actions') }}</a></p>
        </FrameCard>
    </div>
</template>

<style scoped>
.a4-stack { display: flex; flex-direction: column; gap: var(--space-5); min-inline-size: 0; }
.a4-controls { display: flex; flex-direction: column; gap: var(--space-5); margin-block-start: var(--space-4); border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-4); }
.a4-paths { display: grid; gap: var(--space-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); }
.a4-check { display: flex; align-items: center; gap: var(--space-2); min-block-size: var(--frame-target, 2.75rem); }
.a4-field { display: flex; flex-direction: column; gap: var(--space-1); min-inline-size: 0; }
.a4-text { white-space: pre-line; max-inline-size: 65ch; overflow-wrap: anywhere; }
</style>

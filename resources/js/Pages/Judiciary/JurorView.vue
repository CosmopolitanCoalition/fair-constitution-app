<script setup>
/**
 * Judiciary/JurorView — a summoned juror's page, in the one frame (lane R4c).
 *
 * The juror's service path as one step line, the summons facts (when drawn,
 * from which pool, how anyone checks the draw, when and where to report), the
 * conflict questions (JurorScreening), the two protections of jury service,
 * and the deliberation room.
 *
 * The case this summons belongs to is public record; the page links to it.
 * The questions bind to the holder of THIS summons (`can.submitScreening`):
 * nobody answers another juror's questions. The answers ride a thin endpoint
 * (POST /judiciary/jury/{summons}/screening); the component never posts. The
 * room's `unlocked` flag and every date are server snapshots.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import JurorScreening from '@/Components/Judiciary/JurorScreening.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** The summons block: jury_members joined to its jury and case. */
    summons: { type: Object, required: true },
    /** [{ id, text }] — the server-authored conflict questions. */
    questions: { type: Array, required: true },
    /** jury_members.screening_status → the position on the service path. */
    serviceState: {
        type: String,
        default: 'summoned',
        validator: (v) =>
            ['summoned', 'conflict_screening', 'empaneled', 'trial', 'deliberation', 'discharged'].includes(v),
    },
    /** Server snapshot: the room unlocks only at the case's deliberation state. */
    deliberationRoom: { type: Object, default: () => ({ unlocked: false }) },
    /** Previously recorded answers (read-only once screened). */
    recordedAnswers: { type: Object, default: null },
    /** null (unanswered) | 'flagged' | 'clean' — the juror's own self-report echo. */
    recordedOutcome: { type: String, default: null },
    /** { submitScreening } — the holder of THIS summons only. */
    /** Ruling 2026-12-19: { seated, cast, is_seated_juror, can_vote, my_vote, outcomes }: the vote of a seated juror. */
    juryVote: { type: Object, default: () => ({ seated: 0, cast: 0, is_seated_juror: false, can_vote: false, my_vote: null, outcomes: [] }) },
    can: { type: Object, default: () => ({ submitScreening: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);

/* Ruling 2026-12-19: a seated juror records a vote; the app computes the verdict of the jury. */
const voteBusy = ref(false);
const voteError = ref('');
const voteLabel = (o) => t('c_civic_courts.jv_vote_outcome_' + o);
function castVote(outcome) {
    if (voteBusy.value) {
        return;
    }
    router.post(`/judiciary/jury/${props.summons.id}/vote`, { outcome }, {
        preserveScroll: true,
        onStart: () => { voteBusy.value = true; voteError.value = ''; },
        onFinish: () => { voteBusy.value = false; },
        onError: (errors) => { voteError.value = Object.values(errors)[0] || t('c_civic_courts.cd_adv_error'); },
    });
}

/* The juror's service path, positioned from the server `serviceState`. */
const STEPS = computed(() => [
    { key: 'summoned', label: t('c_institutions.juror_view.step_summoned', 'Summoned') },
    { key: 'conflict_screening', label: t('c_institutions.juror_view.step_conflict_screening', 'Conflict screening') },
    { key: 'empaneled', label: t('c_civic_courts.jv_step_seated') },
    { key: 'trial', label: t('c_institutions.juror_view.step_trial', 'Trial') },
    { key: 'deliberation', label: t('c_institutions.juror_view.step_deliberation', 'Deliberation') },
    { key: 'discharged', label: t('c_civic_courts.jv_step_done') },
]);
const finished = computed(() => props.serviceState === 'discharged');

function longDate(value) {
    if (!value) return '';
    try {
        return new Intl.DateTimeFormat(page.props.locale ?? undefined, { dateStyle: 'long', timeStyle: String(value).length > 10 ? 'short' : undefined }).format(new Date(value));
    } catch {
        return value;
    }
}

/* ---------------------------------------------------- screening submit --- */
const screeningSubmitting = ref(false);

function submitScreening({ answers }) {
    if (!props.can.submitScreening) return;
    screeningSubmitting.value = true;
    router.post(`/judiciary/jury/${props.summons.id}/screening`, { answers }, {
        preserveScroll: true,
        onFinish: () => {
            screeningSubmitting.value = false;
        },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_institutions.juror_view.heading', { title: summons.case.title })">
        <template #intro>{{ t('c_civic_courts.jv_intro') }}</template>
        <template #actions>
            <Link :href="summons.case.href" class="btn btn--ghost">{{ t('c_institutions.juror_view.see_case', 'See the case this summons belongs to') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.jv_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- ============================================ where it stands === -->
        <FrameCard :title="t('c_institutions.juror_view.service_status_title', 'Your service status')">
            <CivicSteps :steps="STEPS" :current="serviceState" :finished="finished" :label="t('c_institutions.juror_view.service_status_title', 'Your service status')" />
        </FrameCard>

        <!-- ============================================ the summons ======= -->
        <FrameCard :title="t('c_institutions.juror_view.summons_title', 'The summons')">
            <dl class="civ-facts">
                <dt>{{ t('c_civic_courts.jv_drawn') }}</dt>
                <dd>{{ summons.drawn_at ? longDate(summons.drawn_at) : t('c_civic_courts.jv_not_yet') }}</dd>
                <dt>{{ t('c_civic_courts.jv_pool') }}</dt>
                <dd>{{ summons.pool_label }}</dd>
                <dt>{{ t('c_civic_courts.jv_report') }}</dt>
                <dd>{{ summons.report_at ? longDate(summons.report_at) : t('c_civic_courts.jv_not_set') }}</dd>
                <dt>{{ t('c_civic_courts.jv_where') }}</dt>
                <dd>{{ summons.location || t('c_civic_courts.jv_not_set') }}</dd>
            </dl>
            <p class="civ-note frame-card-foot cj-measure">
                {{ t('c_civic_courts.jv_draw_check') }}
                <Link :href="summons.seed_audit_href">{{ t('c_civic_courts.cd_check_draw') }}</Link>
            </p>
        </FrameCard>

        <!-- ============================================ the questions ===== -->
        <FrameCard :title="t('c_institutions.juror_view.screening_title', 'Conflict screening questionnaire')">
            <p v-if="!can.submitScreening && !recordedOutcome" class="cj-reason" role="status">{{ t('c_civic_courts.jv_who_answers') }}</p>
            <JurorScreening
                :summons="summons"
                :questions="questions"
                :answers="recordedAnswers"
                :outcome="recordedOutcome"
                :submitting="screeningSubmitting"
                :can="can"
                @submit="submitScreening"
            />
            <!-- Lane GF6-A: answer the screening and follow the service with a guide, or practise on a sample case. -->
            <FlowLaunchCards surface="judiciary.jury.summons" :subject="'case:' + summons.case.id" />
        </FrameCard>

        <!-- ============================================ protections ======= -->
        <FrameCard :title="t('c_institutions.juror_view.protected_title', 'Your service is protected')">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_institutions.juror_view.no_interference_label', 'No interference.') }}</span>
                        <span class="frame-row-s cj-measure">{{ t('c_institutions.juror_view.no_interference_body', 'Your employer cannot penalize, dismiss, or obstruct you for serving; nobody, public or private, may impede a civic obligation.') }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="shield">{{ t('c_civic_courts.jv_protected') }}</CivicChip></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_institutions.juror_view.no_fees_label', 'No fees, ever.') }}</span>
                        <span class="frame-row-s cj-measure">{{ t('c_institutions.juror_view.no_fees_body', 'No payment, fee, or fine can be required of you to exercise a civic right or fulfill this obligation. Attendance, filings, and verification cost you nothing.') }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="shield">{{ t('c_civic_courts.jv_protected') }}</CivicChip></span>
                </li>
            </ul>
            <p class="civ-note frame-card-foot cj-measure">{{ t('c_civic_courts.jv_protected_note') }}</p>
        </FrameCard>

        <!-- ============================================ the vote ========== -->
        <FrameCard v-if="juryVote.is_seated_juror" :title="t('c_civic_courts.jv_vote_title')">
            <p class="cj-measure">{{ t('c_civic_courts.jv_vote_note') }}</p>
            <p class="civ-note">{{ t('c_civic_courts.jv_vote_count', { cast: juryVote.cast, n: juryVote.seated }) }}</p>
            <p v-if="juryVote.my_vote" class="civ-note" role="status">{{ t('c_civic_courts.jv_vote_mine', { outcome: voteLabel(juryVote.my_vote) }) }}</p>
            <div v-if="juryVote.can_vote" class="civ-actions frame-card-foot">
                <button v-for="o in juryVote.outcomes" :key="o" type="button" class="btn" :class="o === juryVote.my_vote ? 'btn--primary' : 'btn--ghost'" :disabled="voteBusy" @click="castVote(o)">{{ voteLabel(o) }}</button>
            </div>
            <p v-else class="cj-reason" role="status">{{ t('c_civic_courts.jv_vote_when') }}</p>
            <p v-if="voteError" class="cj-reason" role="alert">{{ voteError }}</p>
        </FrameCard>

        <!-- ============================================ the room ========== -->
        <FrameCard :title="t('c_institutions.juror_view.room_title', 'Jury deliberation room')">
            <p class="cj-chips">
                <CivicChip :tone="deliberationRoom.unlocked ? 'ok' : 'muted'" :icon="deliberationRoom.unlocked ? 'check' : 'lock'">
                    {{ deliberationRoom.unlocked ? t('c_civic_courts.jv_room_open') : t('c_civic_courts.jv_room_locked') }}
                </CivicChip>
            </p>
            <p class="cj-measure frame-card-foot">{{ t('c_civic_courts.jv_room_body') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link v-if="deliberationRoom.unlocked" :href="'/rooms/court/' + summons.case.id" class="btn btn--primary">{{ t('c_rooms.open_court', 'Enter live courtroom') }}</Link>
                <template v-else>
                    <button type="button" class="btn btn--ghost" disabled>{{ t('c_rooms.open_court', 'Enter live courtroom') }}</button>
                    <span class="cj-reason">{{ t('c_civic_courts.jv_room_when') }}</span>
                </template>
            </div>
        </FrameCard>
    </CivicPage>
</template>

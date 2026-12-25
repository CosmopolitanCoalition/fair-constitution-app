<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Elections/VacancyCountback — a vacant seat and its countback in the one frame (lane R4).
 *
 * The vacancy and its path (CivicSteps), the re-run of the prior ballots with the
 * vacated member removed (StvBar rows, shown as the count produced them), and the two
 * outcomes: a winner the election board certifies, or exhausted ballots and a special
 * election the board schedules inside the lawful window. The engine rejects a date
 * outside the window and the page shows that refusal on the date field. Counting,
 * ballot secrecy, props and endpoints are unchanged.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import StvBar from '@/Components/Electoral/StvBar.vue';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    vacancy: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    rerun: { type: Object, required: true },
    certification: { type: Object, default: null },
    specialElection: { type: Object, default: null },
    can: { type: Object, default: () => ({ certify: false, schedule: false }) },
});

const { t } = useI18n();
const words = civicWords(t);
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : t('c_civic_frame.not_yet');
}

const running = computed(() => props.rerun.outcome === 'running');
const winnerFound = computed(() => props.rerun.outcome === 'winner');
const exhausted = computed(() => props.rerun.outcome === 'exhausted');

/* The vacancy as a chip: tone and icon, and always the word. */
const STATUS_CHIP = {
    detected: ['info', 'info'],
    declared: ['info', 'flag'],
    countback_running: ['warn', 'clock'],
    filled: ['ok', 'check'],
    countback_failed: ['bad', 'alert-triangle'],
    special_election_scheduled: ['info', 'vote'],
    seat_ended: ['muted', 'minus'],
};
const statusChip = computed(() => STATUS_CHIP[props.vacancy.status] ?? ['muted', 'minus']);

/* The path: the countback line, or the special-election line once the ballots ran out. */
const FAILED_BRANCH = ['countback_failed', 'special_election_scheduled'];
const pathSteps = computed(() => {
    const base = props.machine.filter((s) => s !== 'filled' && !FAILED_BRANCH.includes(s));
    if (props.vacancy.status === 'seat_ended') return [...base, 'seat_ended'].map((key) => ({ key, label: words.vacancy(key) }));
    const tail = FAILED_BRANCH.includes(props.vacancy.status) ? props.machine.filter((s) => FAILED_BRANCH.includes(s)) : props.machine.filter((s) => s === 'filled');
    return [...base, ...tail].map((key) => ({ key, label: words.vacancy(key) }));
});
const pathFinished = computed(() => ['filled', 'special_election_scheduled'].includes(props.vacancy.status) && props.vacancy.status === pathSteps.value.at(-1)?.key);

/* Why the seat is empty, in words. An unknown reason reads as "left the seat". */
const REASON = {
    resigned: () => t('c_civic_frame.ra_vc_reason_resigned'),
    removed: () => t('c_civic_frame.ra_vc_reason_removed'),
    death: () => t('c_civic_frame.ra_vc_reason_death'),
    died: () => t('c_civic_frame.ra_vc_reason_death'),
    incapacity: () => t('c_civic_frame.ra_vc_reason_incapacity'),
    account_close: () => t('c_civic_frame.ra_vc_reason_account_close'),
};
const reasonWord = computed(() => (REASON[props.vacancy.reason ?? 'resigned'] ?? (() => t('c_civic_frame.ra_vc_reason_other')))());

const title = computed(() => (props.vacancy.seat_no != null
    ? t('c_elections.countback.title_seat', 'Vacancy countback — {office}, seat {no}', { named: { office: props.vacancy.office_label, no: props.vacancy.seat_no } })
    : t('c_elections.countback.title', 'Vacancy countback — {office}', { named: { office: props.vacancy.office_label } })));

/* Countback running: reload the live record until it lands. */
let pollTimer = null;
onMounted(() => {
    pollTimer = setInterval(() => {
        if (props.vacancy.status === 'countback_running') {
            router.reload({ only: ['vacancy', 'rerun', 'certification', 'specialElection', 'can'] });
        }
    }, 5000);
});
onBeforeUnmount(() => clearInterval(pollTimer));

/* StvBar rows from the presenter's countback bars. */
const bars = computed(() =>
    (props.rerun.bars ?? []).map((bar) => ({
        ...bar,
        chips: bar.removed
            ? [t('c_elections.countback.chip_removed', 'removed from the count')]
            : bar.elected
              ? [t('c_elections.countback.chip_reaches', 'reaches quota')]
              : bar.exhausted
                ? [t('c_elections.countback.chip_no_pref', 'no remaining preference')]
                : [],
    })),
);

/* --------------------------------------------- winner: certify -- */
const certifying = ref(false);
function certify() {
    certifying.value = true;
    router.post(`/vacancies/${props.vacancy.id}/certify`, {}, {
        preserveScroll: true,
        onFinish: () => {
            certifying.value = false;
        },
    });
}

/* ------------------------------------- exhausted: special election -- */
const formMeta = (id) => props.surface.forms?.find((f) => f.id === id);
const canSchedule = computed(() => props.can.schedule && !!formMeta('F-ELB-001'));

const specialForm = useForm({
    scheduled_for: props.specialElection?.scheduled_for ?? props.vacancy.window?.opens_on ?? '',
});

function submitSpecial() {
    specialForm
        .transform((data) => ({ ...data, form_id: 'F-ELB-001' }))
        .post(`/vacancies/${props.vacancy.id}/special-election`, { preserveScroll: true });
}

/* The engine refusal arrives as errors.constitution and shows on the date field. */
const dateError = computed(
    () => specialForm.errors.scheduled_for ?? specialForm.errors.constitution ?? null,
);

const minDays = computed(() => props.vacancy.window?.min_days ?? 90);
const maxDays = computed(() => props.vacancy.window?.max_days ?? 180);
</script>

<template>
    <CivicPage :surface="surface" :title="title" :area="t('c_civic_frame.area_elections')">
        <template #intro>
            {{ t('c_civic_frame.ra_vc_intro', { who: vacancy.member_name ?? t('c_elections.countback.the_member', 'The member'), reason: reasonWord }) }}
        </template>
        <template #about>
            <p>{{ t('c_elections.countback.intro', 'No new election is needed yet. The game re-runs the prior election ballots with the vacated member removed as a candidate (a vacancy countback). The voters\' original preferences decide the replacement. Only if those ballots run out does a special election follow.') }}</p>
            <p>{{ t('c_civic_frame.ra_vc_about_term') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- The vacancy and its path -->
        <FrameCard :title="t('c_civic_frame.ra_vc_vacancy')">
            <p><CivicChip :tone="statusChip[0]" :icon="statusChip[1]">{{ words.vacancy(vacancy.status) }}</CivicChip></p>
            <div class="civ-scroll ra-gap">
                <CivicSteps :steps="pathSteps" :current="vacancy.status" :finished="pathFinished" :stopped="vacancy.status === 'countback_failed'" :label="t('c_elections.countback.vacancy_machine', 'Vacancy state machine')" class="ra-line" />
            </div>
            <dl class="civ-facts ra-gap">
                <dt>{{ t('c_civic_frame.ra_vc_seat') }}</dt>
                <dd>{{ vacancy.office_label }}<template v-if="vacancy.seat_no != null"> · {{ t('c_civic_frame.ra_vc_seat_no', { no: vacancy.seat_no }) }}</template></dd>
                <dt>{{ t('c_civic_frame.ra_vc_member') }}</dt>
                <dd>{{ vacancy.member_name ?? t('c_elections.countback.the_member', 'The member') }}</dd>
                <dt>{{ t('c_civic_frame.ra_vc_reason') }}</dt>
                <dd>{{ reasonWord }}</dd>
                <dt>{{ t('c_civic_frame.ra_vc_declared') }}</dt>
                <dd>{{ fmt(vacancy.declared_at) }} · {{ vacancy.declared_by }}</dd>
            </dl>
        </FrameCard>

        <!-- The re-run of the prior ballots -->
        <FrameCard :title="t('c_elections.countback.rerun_title', 'The re-run')">
            <p>
                <CivicChip v-if="winnerFound" tone="ok" icon="check">
                    {{ rerun.winner ? t('c_civic_frame.ra_vc_winner_named', { name: rerun.winner.name }) : t('c_civic_frame.ra_vc_winner') }}
                </CivicChip>
                <CivicChip v-else-if="exhausted" tone="bad" icon="alert-triangle">{{ t('c_civic_frame.ra_vc_exhausted') }}</CivicChip>
                <CivicChip v-else-if="rerun.outcome === 'ended'" tone="muted" icon="minus">{{ words.vacancy('seat_ended') }}</CivicChip>
                <CivicChip v-else tone="warn" icon="clock">{{ t('c_elections.countback.running', 'Countback running') }}</CivicChip>
            </p>

            <dl v-if="rerun.source" class="civ-facts ra-gap">
                <dt>{{ t('c_civic_frame.ra_vc_source') }}</dt>
                <dd>{{ rerun.source.election_label }}</dd>
                <dt>{{ t('c_civic_frame.ra_vc_valid') }}</dt>
                <dd>{{ localeFmt.number(rerun.source.total_valid) }}</dd>
                <dt>{{ t('c_civic_frame.ra_vc_seats') }}</dt>
                <dd>{{ localeFmt.number(rerun.source.seats) }}</dd>
                <template v-if="rerun.quota">
                    <dt>{{ t('c_civic_frame.ra_vc_quota') }}</dt>
                    <dd>{{ localeFmt.number(rerun.quota) }}<template v-if="rerun.source.quota_formula"> <span class="civ-note" data-no-i18n>({{ rerun.source.quota_formula }})</span></template></dd>
                </template>
            </dl>
            <p v-if="rerun.source" class="civ-note ra-gap">{{ t('c_civic_frame.ra_vc_rerun_body') }}</p>

            <div v-if="bars.length && rerun.quota" class="civ-scroll ra-gap">
                <span class="visually-hidden">{{ t('c_elections.countback.droop_quota_sr', 'Droop quota {n}', { named: { n: localeFmt.number(rerun.quota) } }) }}</span>
                <StvBar
                    v-for="bar in bars"
                    :key="bar.candidacy_id ?? bar.name"
                    :name="bar.name"
                    :votes="bar.votes"
                    :quota="rerun.quota"
                    :scale="rerun.scale"
                    :elected="bar.elected"
                    :eliminated="bar.removed"
                    :transfer-fill="bar.exhausted"
                    :write-in="bar.write_in"
                    :chips="bar.chips"
                    :quota-title="t('c_elections.countback.droop_quota_sr', 'Droop quota {n}', { named: { n: localeFmt.number(rerun.quota) } })"
                />
                <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_vc_bar_key') }}</p>
            </div>
            <EmptyState v-else-if="running" icon="clock" :title="t('c_elections.countback.running', 'Countback running')" :body="t('c_elections.countback.running_body', 'The countback is re-running the stored ballots. This page refreshes itself until the record lands.')" />
        </FrameCard>

        <!-- The two outcomes -->
        <div class="civ-split">
            <FrameCard :title="t('c_civic_frame.ra_vc_branch_winner')">
                <p>
                    <CivicChip v-if="winnerFound" tone="ok" icon="check">{{ t('c_civic_frame.ra_vc_taken') }}</CivicChip>
                    <CivicChip v-else-if="exhausted" tone="muted" icon="minus">{{ t('c_civic_frame.ra_vc_not_taken') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="clock">{{ t('c_civic_frame.ra_vc_pending') }}</CivicChip>
                </p>
                <p class="ra-gap">{{ t('c_civic_frame.ra_vc_winner_body') }}</p>
                <template v-if="certification">
                    <dl class="civ-facts ra-gap">
                        <dt>{{ t('c_civic_frame.ra_vc_certified') }}</dt>
                        <dd>{{ certification.winner_name ?? t('c_civic_frame.not_yet') }}</dd>
                        <dt>{{ t('c_civic_frame.ra_vc_certified_at') }}</dt>
                        <dd>{{ fmt(certification.certified_at) }}</dd>
                    </dl>
                </template>
                <div v-else class="civ-actions frame-card-foot">
                    <Btn v-if="can.certify" variant="primary" :disabled="certifying" @click="certify">
                        {{ t('c_elections.countback.certify_btn', 'Certify countback winner') }}
                    </Btn>
                    <Btn v-else variant="secondary" disabled>{{ t('c_elections.countback.certify_btn', 'Certify countback winner') }}</Btn>
                    <span v-if="can.certify && rerun.winner" class="civ-note">{{ t('c_civic_frame.ra_vc_certifies', { name: rerun.winner.name }) }}</span>
                    <span v-else-if="!can.certify" class="civ-note">{{ exhausted ? t('c_elections.countback.no_winner', 'No winner in this countback') : t('c_civic_frame.ra_vc_who_certifies') }}</span>
                </div>
            </FrameCard>

            <FrameCard :title="t('c_civic_frame.ra_vc_branch_exhausted')">
                <p>
                    <CivicChip v-if="exhausted" tone="bad" icon="alert-triangle">{{ t('c_civic_frame.ra_vc_taken') }}</CivicChip>
                    <CivicChip v-else-if="winnerFound" tone="muted" icon="minus">{{ t('c_civic_frame.ra_vc_not_taken') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="clock">{{ t('c_civic_frame.ra_vc_pending') }}</CivicChip>
                </p>
                <p class="ra-gap">{{ t('c_civic_frame.ra_vc_exhausted_body', { min: minDays, max: maxDays, count: maxDays }) }}</p>

                <dl v-if="specialElection" class="civ-facts ra-gap">
                    <dt>{{ t('c_civic_frame.ra_vc_special') }}</dt>
                    <dd><CivicChip tone="info" icon="vote">{{ words.electionStatus(specialElection.status) }}</CivicChip></dd>
                    <dt>{{ t('c_civic_frame.ra_vc_special_opens') }}</dt>
                    <dd>{{ specialElection.scheduled_for ?? t('c_civic_frame.not_yet') }}</dd>
                </dl>
                <p v-if="specialElection?.id" class="ra-gap"><a :href="`/elections/${specialElection.id}`">{{ t('c_civic_frame.ra_vc_open_special') }}</a></p>

                <form v-if="canSchedule" class="civ-form ra-gap" novalidate @submit.prevent="submitSpecial">
                    <Field
                        :label="t('c_elections.countback.special_date_label', 'Special election date (ranked window opens)')"
                        :hint="t('c_civic_frame.ra_vc_date_hint', { opens: vacancy.window?.opens_on, closes: vacancy.window?.closes_on, latest: vacancy.window?.latest_start, days: vacancy.window?.ranked_window_days })"
                        :error="dateError"
                    >
                        <template #control="{ id, invalid, describedBy }">
                            <input
                                :id="id"
                                v-model="specialForm.scheduled_for"
                                class="field-input"
                                type="date"
                                :min="vacancy.window?.opens_on"
                                :max="vacancy.window?.latest_start"
                                :aria-invalid="invalid ? 'true' : undefined"
                                :aria-describedby="describedBy"
                            />
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <Btn type="submit" variant="primary" :disabled="specialForm.processing">
                            {{ specialForm.processing ? t('c_elections.countback.scheduling', 'Scheduling…') : t('c_elections.countback.schedule_special', 'Schedule special election') }}
                        </Btn>
                    </div>
                </form>
                <p v-else-if="!exhausted" class="civ-note ra-gap">{{ t('c_elections.countback.scheduling_gated', 'Scheduling opens only if the countback exhausts.') }}</p>
                <p v-else class="civ-note ra-gap">{{ t('c_civic_frame.ra_vc_who_schedules') }}</p>
            </FrameCard>
        </div>

        <!-- What follows the seat -->
        <FrameCard :title="t('c_elections.countback.knockon_title', 'Knock-on effects')">
            <dl class="civ-facts">
                <dt>{{ t('c_civic_frame.ra_vc_committees') }}</dt>
                <dd>{{ t('c_civic_frame.ra_vc_committees_body') }}</dd>
                <dt>{{ t('c_civic_frame.ra_vc_term') }}</dt>
                <dd>{{ t('c_civic_frame.ra_vc_term_body') }}</dd>
            </dl>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
/* The step line keeps its width on a wide screen only. A narrow screen reads the steps top to bottom. */
@media (min-width: 40.01rem) { .ra-line { min-inline-size: 32rem; } }
</style>

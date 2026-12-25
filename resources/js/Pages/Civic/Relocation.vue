<script setup>
/**
 * Civic/Relocation — FE-C10 (PHASE_C_DESIGN_frontend.md §B.14, WF-CIV-03).
 * Lane R4: in the one frame (CivicPage, cards, the step line); codes left the visible text.
 *
 * Away-pattern card (ThresholdMeter on the CLK-05 threshold) · the
 * travel-vs-move choice ("I'm travelling" POSTs the audited reset; "I'm
 * moving" is a 3-step explainer → /civic/residency — F-IND-003 reused,
 * no new form) · held-office grace card · the zero-rights-gap hardened
 * banner · in-flight move progress.
 *
 * DETECTION IS HONESTLY EMPTY in Phase C: away-pattern detection needs
 * continuous ping telemetry (Phase F mobile geofencing — deferral,
 * PHASE_C_DESIGN_votes_laws §F.2). The meter grammar is wired for the
 * day it arrives; `detection: null` renders the calm empty state.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    detection: { type: Object, default: null },
    homeClaim: { type: Object, default: null },
    heldOffices: { type: Array, default: () => [] },
    newClaim: { type: Object, default: null },
    machine: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);

/* Plain labels for the residency lifecycle strip — the raw tokens are machine
   grammar ("ping_monitoring"); the player chrome speaks plainly (S8). */
const CLAIM_LABELS = {
    declared: t('c_civic.relocation.label_declared', 'Declared'),
    ping_monitoring: t('c_civic.relocation.label_ping_monitoring', 'Confirming by presence'),
    threshold_met: t('c_civic.relocation.label_threshold_met', 'Threshold met'),
    verified: t('c_civic.relocation.label_verified', 'Verified'),
    active: t('c_civic.relocation.label_active', 'Active: home'),
    superseded: t('c_civic.relocation.label_superseded', 'Superseded'),
};

const travellingForm = useForm({});
function declareTravelling() {
    travellingForm.post(props.urls.travelling, { preserveScroll: true });
}

const currentMachineState = computed(() => props.newClaim?.status ?? props.homeClaim?.status ?? null);
const claimWord = (s) => CLAIM_LABELS[s] ?? t('c_civic_frame.stage_unknown');
const claimSteps = computed(() => props.machine.map((key) => ({ key, label: claimWord(key) })));
</script>

<template>
    <CivicPage :surface="surface" :title="detection ? t('c_civic.relocation.title_moved', 'It looks like you may have moved') : t('c_civic.relocation.title_default', 'Relocation')">
        <template #intro>
            {{ t('c_civic.relocation.intro', 'Your residency follows where you actually live. When a sustained presence pattern forms outside your home jurisdiction, the system asks. It never reassigns you silently, and it never penalizes travel.') }}
        </template>
        <template #actions>
            <Link :href="urls.residency" class="btn btn--ghost">{{ t('c_civic_frame.rel_your_home') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.rel_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- The no-gap promise: it shows always. -->
        <Banner tone="info" icon="lock" :title="t('c_civic_frame.rel_no_gap_title')">
            {{ t('c_civic.relocation.zero_gap_body', 'Voting, candidacy, and every association hold through the whole move') }}
        </Banner>

        <!-- ==================================== where you stand ========== -->
        <FrameCard :title="t('c_civic.relocation.lifecycle_title', 'Where you are in the residency lifecycle')">
            <CivicSteps :steps="claimSteps" :current="currentMachineState" :finished="currentMachineState === 'active'" :label="t('c_civic_frame.res_steps_label')" />
            <ul v-if="homeClaim || newClaim" class="frame-list frame-card-foot">
                <li v-if="homeClaim" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ homeClaim.jurisdiction.name }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.rel_home_since', { when: homeClaim.declared_at }) }}</span>
                    </span>
                    <CivicChip tone="ok" icon="home">{{ claimWord(homeClaim.status) }}</CivicChip>
                </li>
                <li v-if="newClaim" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ newClaim.jurisdiction }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.rel_new_home') }}</span>
                    </span>
                    <CivicChip tone="info" icon="clock">{{ claimWord(newClaim.status) }}</CivicChip>
                </li>
            </ul>
        </FrameCard>

        <!-- ==================================== in-flight move =========== -->
        <FrameCard v-if="newClaim" :title="t('c_civic.relocation.move_in_progress', 'Move in progress')">
            <ThresholdMeter
                :value="newClaim.qualifying_days"
                :max="newClaim.threshold_days"
                :threshold="newClaim.threshold_days"
                :label="t('c_civic_frame.rel_days_label')"
            >
                {{ t('c_civic.relocation.new_claim_meter', { days: newClaim.qualifying_days, threshold: newClaim.threshold_days, place: newClaim.jurisdiction }) }}
            </ThresholdMeter>
            <p v-if="homeClaim" class="civ-note frame-card-foot">{{ t('c_civic_frame.rel_old_holds', { name: homeClaim.jurisdiction.name }) }}</p>
        </FrameCard>

        <!-- ==================================== detection ================ -->
        <FrameCard :title="t('c_civic.relocation.detection_title', 'Away-pattern detection')">
            <template v-if="detection">
                <p><CivicChip tone="warn" icon="map-pin">{{ t('c_civic.relocation.away_banner_title', { days: detection.away_days, count: detection.away_days, near: detection.detected_near?.label ?? t('c_civic.relocation.another_jurisdiction', 'another jurisdiction'), home: homeClaim?.jurisdiction?.name ?? t('c_civic.relocation.your_home', 'your home jurisdiction') }) }}</CivicChip></p>
                <ThresholdMeter
                    class="frame-card-foot"
                    :value="detection.away_days"
                    :max="detection.threshold_days"
                    :threshold="detection.threshold_days"
                    :label="t('c_civic_frame.rel_away_label')"
                >
                    {{ t('c_civic.relocation.away_meter', { days: detection.away_days, threshold: detection.threshold_days, near: detection.detected_near?.label ?? noneWord() }) }}
                </ThresholdMeter>
                <p class="civ-note frame-card-foot">{{ t('c_civic.relocation.away_note', 'A move only completes when the away-pattern reaches the full residency threshold, the same standard your home verification used.') }}</p>
            </template>
            <EmptyState v-else icon="map-pin" :title="t('c_civic_frame.rel_detect_none_title')" :body="t('c_civic_frame.rel_detect_none_body')" />
        </FrameCard>

        <!-- ==================================== travel or move =========== -->
        <FrameCard :title="t('c_civic.relocation.travel_or_move', 'Travel, or a move?')">
            <p>{{ t('c_civic.relocation.travel_or_move_body', 'Tell the system which this is. Either answer is final only when you say so, and a move still requires the full threshold pattern before anything transfers.') }}</p>
            <div class="civ-actions frame-card-foot" role="group" :aria-label="t('c_civic.relocation.travel_or_move_aria', 'Travel or move')">
                <Btn variant="secondary" :disabled="travellingForm.processing" @click="declareTravelling">{{ t('c_civic.relocation.im_travelling', "I'm travelling, keep my residency") }}</Btn>
                <Link :href="urls.residency" class="btn btn--secondary">{{ t('c_civic.relocation.im_moving', "I'm moving, start re-association") }}</Link>
            </div>
            <p class="civ-note frame-card-foot">
                {{ detection ? t('c_civic_frame.rel_travel_reset') : t('c_civic_frame.rel_travel_standing') }}
                {{ t('c_civic_frame.rel_moving_note') }}
            </p>
            <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_frame.rel_steps_title') }}</h3>
            <ol class="frame-list">
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">1</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic.relocation.step1_action', 'Declare residency in the new jurisdiction') }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.rel_step1') }}</span>
                    </span>
                    <CivicChip v-if="newClaim" tone="ok" icon="check-circle">{{ t('c_civic_frame.step_done') }}</CivicChip>
                    <Link v-else :href="urls.residency" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.rel_declare') }}</Link>
                </li>
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">2</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_frame.rel_step2_t') }}</span>
                        <span class="frame-row-s">{{ t('c_civic.relocation.step2_outcome', 'Old associations remain fully active until then. No gap in voting or candidacy.') }}</span>
                    </span>
                </li>
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">3</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic.relocation.step3_action', 'Associations transfer; held offices resolve via the grace period') }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.rel_step3') }}</span>
                    </span>
                </li>
            </ol>
        </FrameCard>

        <!-- ==================================== held offices ============= -->
        <FrameCard :title="t('c_civic.relocation.held_offices_title', 'Held offices and the grace period')">
            <p>{{ t('c_civic.relocation.held_offices_body', 'An office tied to a jurisdiction is not dropped the instant you move. The grace period lets the institution prepare while you remain accountable.') }}</p>
            <p v-if="!heldOffices.length" class="frame-card-foot">
                <CivicChip tone="muted" icon="check">{{ t('c_civic.relocation.no_office', 'You hold no office tied to your home jurisdiction. Nothing to hand over') }}</CivicChip>
            </p>
            <ul v-else class="frame-list frame-card-foot">
                <li v-for="(office, oi) in heldOffices" :key="oi" class="frame-row rel-office">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ office.label }}</span>
                        <span class="frame-row-s">{{ t('c_civic_frame.rel_seat') }}</span>
                        <ThresholdMeter
                            v-if="office.grace"
                            class="rel-meter"
                            :value="office.grace.day"
                            :max="office.grace.of"
                            :threshold="office.grace.of"
                            :label="t('c_civic_frame.rel_grace_label')"
                        >
                            {{ t('c_civic.relocation.grace_meter', { day: office.grace.day, of: office.grace.of }) }}
                            <template #note>{{ t('c_civic.relocation.seat_vacates', { into: office.vacates_into }) }}</template>
                        </ThresholdMeter>
                    </span>
                    <CivicChip :tone="office.grace ? 'warn' : 'muted'" icon="clock">
                        {{ office.grace ? t('c_civic.relocation.grace_running', 'Grace period running') : t('c_civic.relocation.no_move', 'No move in flight. Nothing changes') }}
                    </CivicChip>
                </li>
            </ul>
            <p v-if="heldOffices.length" class="civ-note frame-card-foot">{{ t('c_civic_frame.rel_vacancy_note') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.rel-office { align-items: flex-start; }
.rel-meter { margin-block-start: var(--space-2); }
</style>

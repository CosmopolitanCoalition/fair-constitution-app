<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/Bootstrap — "How a place wakes up" (design contract:
 * mockups/v3/jurisdictions/bootstrap.html).
 *
 * Every place starts as a dormant boundary; enough verified residents cross
 * the critical-population threshold and the wake-up workflow assembles the
 * institutions. The mockup drills a 30-step registry; no materialized step
 * registry exists server-side (the gap matrix's named hole), so this page
 * renders the SEVEN STAGES derived from observable institutional facts —
 * real queries, never a simulated tracker. Focus via ?jurisdiction=<slug>,
 * default = the most recently advanced activation.
 */
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Stat from '@/Components/Ui/Stat.vue';
import { plainState } from '@/lib/plain.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    focus: { type: Object, default: null },
    activation: { type: Object, default: null },
    threshold: { type: Object, default: null },
    stages: { type: Array, default: () => [] },
    rollup: { type: Object, default: () => ({ dormant: 0, by_state: {} }) },
});

const stageBadge = (state) =>
    state === 'done' ? { tone: 'ok', icon: 'check', label: t('c_jurisdictions.bootstrap.badge_complete', 'Complete') }
        : state === 'active' ? { tone: 'info', icon: 'clock', label: t('c_jurisdictions.bootstrap.badge_in_progress', 'In progress') }
            : { tone: 'muted', icon: 'clock', label: t('c_jurisdictions.bootstrap.badge_pending', 'Pending') };

/* The place's life states as one step line (boundary loaded, critical population, waking, self-governing). */
const lifeSteps = () => (props.activation?.states ?? []).map((s) => ({ key: String(s), label: plainState(s) }));
const lifeFinished = () => {
    const states = props.activation?.states ?? [];
    return states.length > 0 && props.activation.state === states[states.length - 1];
};
/* The seven stages as one step line: the active stage is current; all done = finished. */
const stageSteps = () => props.stages.map((s, i) => ({ key: String(i), label: t('c_jurisdictions.bootstrap.stage_heading', { n: i + 1, label: s.label }) }));
const stageCurrent = () => {
    const i = props.stages.findIndex((s) => s.state !== 'done');
    return i < 0 ? null : String(i);
};
const stagesFinished = () => props.stages.length > 0 && props.stages.every((s) => s.state === 'done');

const bootstrapBoardActive = () =>
    props.activation !== null
    && props.activation.state === 'bootstrapping';
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.bootstrap.title', 'How a place wakes up')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.bootstrap.intro', 'Every place starts dormant: a boundary on the map, waiting. When enough verified residents live inside it, the first election triggers and the institutions assemble in a fixed sequence. Enough people → first election → full governance.') }}
        </template>

        <p v-if="bootstrapBoardActive()" class="civ-note" role="status">
            <CivicChip tone="warn" icon="alert-triangle"><strong>{{ t('c_jurisdictions.bootstrap.board_strong', 'First-election board: temporary, replacement queued.') }}</strong></CivicChip>
            {{ t('c_jurisdictions.bootstrap.board_rest', 'Until a legislature exists, the system itself acts as the election board using the constitutional defaults (proportional ranked vote, 5-year terms, 5 to 9 seats per district). The proper independent board replaces it as governance assembles.') }}
        </p>

        <FrameCard v-if="focus" :title="t('c_jurisdictions.bootstrap.life_title', { name: focus.name })">
            <CivicSteps v-if="activation" :steps="lifeSteps()" :current="String(activation.state)" :finished="lifeFinished()" :label="t('c_jurisdictions.bootstrap.life_title', { name: focus.name })" />
            <p v-else>
                <CivicChip tone="muted" icon="clock">{{ t('c_jurisdictions.bootstrap.dormant_badge', 'Dormant: boundary loaded') }}</CivicChip>
                {{ t('c_jurisdictions.bootstrap.dormant_note', 'This place is tracked but has not crossed its critical population yet.') }}
            </p>
        </FrameCard>

        <FrameCard v-if="focus && threshold" :title="t('c_jurisdictions.bootstrap.threshold_title', 'Critical population threshold')">
            <div class="civ-stats">
                <Stat :label="t('c_jurisdictions.bootstrap.threshold_verified', 'verified residencies')" :value="localeFmt.number(threshold.verified)" />
                <Stat :label="t('c_jurisdictions.bootstrap.threshold_note', 'critical population threshold')" :value="localeFmt.number(threshold.required)" />
            </div>
            <p>
                {{ t('c_jurisdictions.bootstrap.verified_of', { verified: localeFmt.number(threshold.verified), required: localeFmt.number(threshold.required), count: threshold.required }) }}
                <CivicChip v-if="threshold.verified >= threshold.required" tone="ok" icon="check">{{ t('c_jurisdictions.bootstrap.badge_complete', 'Complete') }}</CivicChip>
                <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.bootstrap.badge_pending', 'Pending') }}</CivicChip>
            </p>
            <p>
                {{ t('c_jurisdictions.bootstrap.threshold_before', 'The threshold counts ') }}<strong>{{ t('c_jurisdictions.bootstrap.threshold_verified', 'verified residencies') }}</strong>{{ t('c_jurisdictions.bootstrap.threshold_after', ', not raw registrations. The live census from residency verifications drives it. Activation is pegged to real population: a county can wake before its state, and every boundary is already loaded, waiting for its residents.') }}
            </p>
            <p v-if="activation && activation.critical_population_at" class="civ-note">
                {{ t('c_jurisdictions.bootstrap.crossed', { when: localeFmt.dateTime(new Date(activation.critical_population_at)) }) }}
            </p>
        </FrameCard>

        <FrameCard v-if="focus" :title="t('c_jurisdictions.bootstrap.sequence_title', 'The wake-up sequence')">
            <p>{{ t('c_jurisdictions.bootstrap.sequence_body', 'Seven stages, fixed order. Steps run automatically where the constitution allows it; elected humans take over once the legislature constitutes.') }}</p>
            <CivicSteps v-if="stages.length" :steps="stageSteps()" :current="stageCurrent()" :finished="stagesFinished()" :label="t('c_jurisdictions.bootstrap.sequence_title', 'The wake-up sequence')" />
            <ol class="frame-list">
                <li v-for="(stage, i) in stages" :key="stage.label" class="frame-row" :aria-current="stage.state === 'active' ? 'step' : undefined">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_jurisdictions.bootstrap.stage_heading', { n: i + 1, label: stage.label }) }}</span>
                        <span class="frame-row-s">{{ stage.detail }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="stageBadge(stage.state).tone" :icon="stageBadge(stage.state).icon">{{ stageBadge(stage.state).label }}</CivicChip>
                    </span>
                </li>
            </ol>
        </FrameCard>

        <FrameCard v-if="!focus" :title="t('c_jurisdictions.bootstrap.no_focus_title', 'No place in focus')">
            <EmptyState icon="map" :title="t('c_jurisdictions.bootstrap.no_focus_title', 'No place in focus')" :body="t('c_civic_frame.rd_bs_no_focus_body')">
                <a href="/jurisdictions" class="btn btn--primary btn--sm">{{ t('c_jurisdictions.bootstrap.no_focus_link', 'places browser') }}</a>
            </EmptyState>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.bootstrap.world_title', 'Across the whole world')">
            <div class="civ-stats">
                <Stat :label="t('c_jurisdictions.bootstrap.dormant_boundaries', 'Dormant boundaries')" :value="localeFmt.number(rollup.dormant)" />
                <Stat v-for="(n, state) in rollup.by_state" :key="state" :label="plainState(state)" :value="localeFmt.number(n)" />
            </div>
        </FrameCard>

        <template #about>
            <p>
                {{ t('c_jurisdictions.bootstrap.about_before', 'This page tracks the whole bootstrap sequence for one place: the dormant boundary, the critical-population crossing, the temporary first-election board, and the institutions assembling. Restoration reuses the same machinery when a government is lost: ') }}<a href="/jurisdictions/restoration" class="prose-link">{{ t('c_jurisdictions.bootstrap.about_link', 'rebuilding a lost government') }}</a>.
            </p>
        </template>
    </CivicPage>
</template>

<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Social/Reach — Phase I, the enrolment gauge.
 *
 * reach = verified residents ÷ population estimate, so a hamlet and a metropolis
 * are measured on equal footing.
 *
 * ⚑ A GAUGE, NEVER A LEVER. It changes no vote, no seat, no right. There is
 * deliberately NO action on this page — not a form, not a button that does
 * anything. A surface that could act on reach would be the first step toward
 * the thing the charter forbids.
 *
 * ⚑ NOT the Art. VI §3 legitimacy verdict. That is the wartime allegiance test
 * tied to restoration. This is a headcount ratio.
 *
 * The page switches on `gauge.state` and NEVER infers from the numbers. Four
 * honest states, and the order matters:
 *   unmeasurable — no population estimate. Never rendered as 0%: "we don't know
 *                  how many live here" and "nobody lives here" are different
 *                  claims, and collapsing them slanders the place.
 *   activating   — the count is below the k-anonymity floor, or is suppressed
 *                  because publishing it would reveal a smaller neighbour by
 *                  subtraction. No number, no curve.
 *   measured     — a real ratio.
 *   capped       — more verified residents than the estimate admits, i.e. the
 *                  ESTIMATE lags the place. Bar shows full; the raw figure is
 *                  disclosed rather than silently clamped.
 *
 * Shown in the one frame: the page head, the place picker, the gauge card with a state chip
 * (icon + word, never colour alone), the curve and the start threshold.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { tail } from '@/lib/joinText.js';
import { fixedText, percentText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    jurisdictions: { type: Array, default: () => [] },
    selected: { type: String, default: null },
    gauge: { type: Object, default: null },
    series: { type: Array, default: () => [] },
    tier: { type: Object, default: null },
});

const MICRO = 1_000_000;

const pct = computed(() => {
    if (!props.gauge?.ratio_micro) return null;
    return Math.min(100, (props.gauge.ratio_micro / MICRO) * 100);
});

const rawPct = computed(() =>
    props.gauge?.ratio_micro ? (props.gauge.ratio_micro / MICRO) * 100 : null,
);

const fmt = (n) => (n === null || n === undefined ? noneWord() : localeFmt.number(Number(n)));

/** Points only where a ratio was actually published — a gap is honest, a zero is not. */
const points = computed(() => props.series.filter((s) => s.ratio_micro !== null));

const sparkline = computed(() => {
    const pts = points.value;
    if (pts.length < 2) return null;
    const vals = pts.map((p) => p.ratio_micro);
    const max = Math.max(...vals, 1);
    return pts
        .map((p, i) => `${(i / (pts.length - 1)) * 100},${30 - (p.ratio_micro / max) * 28}`)
        .join(' ');
});

function selectJurisdiction(event) {
    router.get('/reach', { jurisdiction: event.target.value }, { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic.reach.page_title', 'Resident reach')" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_civic.reach.intro', 'How many of the people who live in a place have verified their residency here. A signal of how alive a place is, and nothing more.') }}</template>

        <FrameCard :title="t('c_civic.reach.place_label', 'Place')">
            <div class="civ-form">
                <label class="field">
                    <span class="field-label">{{ t('c_civic.reach.place_label', 'Place') }}</span>
                    <select id="reach-jurisdiction" class="select" :value="selected" @change="selectJurisdiction">
                        <option v-for="j in jurisdictions" :key="j.id" :value="j.id">
                            {{ j.name }} <template v-if="j.adm_level === 0">{{ t('c_civic.reach.the_planet', '· the planet') }}</template>
                        </option>
                    </select>
                </label>
            </div>
            <p class="civ-actions frame-card-foot">
                <CivicChip tone="info" icon="info">{{ t('c_civic_frame.rb_reach_gauge_chip') }}</CivicChip>
            </p>
            <p class="civ-note">{{ t('c_civic.reach.gauge_banner', 'A gauge, never a lever. Reach changes no vote, no seat and no right. Only places are measured, never people. It is not the Art. VI §3 legitimacy verdict, which is a question about allegiance and restoration, not a headcount.') }}</p>
        </FrameCard>

        <FrameCard v-if="gauge" :title="t('c_civic.reach.page_title', 'Resident reach')">
            <!-- No estimate: never shown as 0%. -->
            <template v-if="gauge.state === 'unmeasurable'">
                <p class="civ-actions"><CivicChip tone="muted" icon="minus">{{ t('c_civic.reach.no_estimate', 'No estimate') }}</CivicChip></p>
                <p class="civ-note">{{ t('c_civic.reach.unmeasurable_body', 'There is no population estimate for this place yet, so reach cannot be measured. That is not the same as nobody living here.') }}</p>
            </template>

            <!-- Suppressed: no number, no curve. -->
            <template v-else-if="gauge.state === 'activating'">
                <p class="civ-actions"><CivicChip tone="warn" icon="clock">{{ t('c_civic.reach.waking_up', 'Waking up') }}</CivicChip></p>
                <p class="civ-note">{{ t('c_civic.reach.activating_body', 'Too few people have verified here to show a number safely. Publishing it could point at individual people. The gauge appears once enough residents have joined.') }}</p>
            </template>

            <!-- Measured / capped. -->
            <template v-else>
                <dl class="civ-stats">
                    <div><dt>{{ t('c_civic.reach.meter_label', 'Verified residents as a share of the population estimate') }}</dt><dd>{{ rawPct !== null ? percentText(Number(rawPct.toFixed(1))) : noneWord() }}</dd></div>
                </dl>
                <p class="civ-actions">
                    <CivicChip v-if="gauge.state === 'capped'" tone="warn" icon="alert-triangle">{{ t('c_civic.reach.estimate_lags', 'Estimate lags') }}</CivicChip>
                    <CivicChip v-else tone="ok" icon="check">{{ t('c_civic_frame.rb_reach_measured') }}</CivicChip>
                </p>
                <div
                    class="reach-bar"
                    role="meter"
                    :aria-valuenow="pct ? Math.round(pct) : 0"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-label="t('c_civic.reach.meter_label', 'Verified residents as a share of the population estimate')"
                >
                    <div class="reach-bar-fill" :style="{ inlineSize: (pct ?? 0) + '%' }" />
                </div>
                <p class="civ-note frame-card-foot">
                    {{ t('c_civic.reach.verified_of', { verified: fmt(gauge.verified_residents), count: fmt(gauge.verified_residents), estimate: fmt(gauge.population_estimate) }) }}
                    <template v-if="gauge.population_year">{{ t('c_civic.reach.estimate_year', { year: gauge.population_year }) }}</template>
                    <template v-if="gauge.population_provenance">· {{ gauge.population_provenance }}</template>
                </p>
                <p v-if="gauge.state === 'capped'" class="civ-note">{{ t('c_civic.reach.capped_note', { figure: rawPct !== null ? fixedText(rawPct, 1) : noneWord() }) }}</p>
            </template>
        </FrameCard>
        <FrameCard v-else :title="t('c_civic.reach.page_title', 'Resident reach')">
            <EmptyState icon="map-pin" :title="t('c_civic_frame.rb_reach_pick')" />
        </FrameCard>

        <FrameCard v-if="sparkline" :title="t('c_civic.reach.over_time', 'Over time')">
            <svg viewBox="0 0 100 30" preserveAspectRatio="none" class="reach-spark" aria-hidden="true">
                <polyline :points="sparkline" fill="none" stroke="currentColor" stroke-width="1" />
            </svg>
            <p class="civ-note reach-sub">{{ t('c_civic.reach.over_time_note', 'Nightly snapshots. On any night the count was too small to be safe, the curve simply stops rather than showing a zero.') }}</p>
        </FrameCard>

        <FrameCard v-if="tier" :title="t('c_civic.reach.gov_start_title', 'When can a government start here?')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_civic.reach.residents_needed', 'Residents needed') }}</dt><dd>{{ fmt(tier.threshold) }}</dd></div>
                <div><dt>{{ t('c_civic.reach.verified_so_far', 'Verified so far') }}</dt><dd>{{ tier.count_hidden ? t('c_civic.reach.hidden', 'hidden') : fmt(tier.verified) }}</dd></div>
                <div><dt>{{ t('c_civic.reach.still_to_go', 'Still to go') }}</dt><dd>{{ tier.count_hidden ? t('c_civic.reach.hidden', 'hidden') : (tier.remaining === 0 ? t('c_civic.reach.threshold_met', 'threshold met') : fmt(tier.remaining)) }}</dd></div>
            </dl>
            <p class="civ-actions frame-card-foot">
                <CivicChip v-if="!tier.count_hidden && tier.remaining === 0" tone="ok" icon="check">{{ t('c_civic.reach.threshold_met', 'threshold met') }}</CivicChip>
                <CivicChip v-else-if="tier.count_hidden" tone="muted" icon="lock">{{ t('c_civic.reach.hidden', 'hidden') }}</CivicChip>
                <CivicChip v-else tone="info" icon="clock">{{ t('c_civic_frame.rb_reach_not_yet') }}</CivicChip>
            </p>
            <p v-if="tier.count_hidden" class="civ-note">{{ t('c_civic.reach.count_hidden_body', 'The count stays hidden while it is small, so this page cannot say how many more are needed without revealing how many are already here.') }}</p>
            <p class="civ-note reach-sub">
                <template v-if="tier.enabled">{{ t('c_civic.reach.threshold_enabled', { floor: tier.params.floor, cap: tier.params.cap }) }}</template>
                <template v-else>{{ t('c_civic.reach.threshold_disabled', 'Thresholds are not switched on in this world yet. A single verified resident is enough to start a government.') }}</template>
            </p>
            <p class="civ-note frame-card-foot">
                {{ t('c_civic.reach.gates_a', 'This gates only when a government may') }} <em>{{ t('c_civic.reach.gates_start', 'start') }}</em>{{ tail(t('c_civic.reach.gates_b', ", never anyone's vote or right to stand for office. Those need residency and nothing else.")) }}
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.reach-bar { block-size: .75rem; background: var(--gov-surface-2, var(--gov-border)); border-radius: var(--radius-md); overflow: hidden; margin-block-start: var(--space-3); }
.reach-bar-fill { block-size: 100%; background: var(--gov-gold); }
.reach-spark { inline-size: 100%; block-size: 4rem; color: var(--gov-gold); }
.reach-sub { color: var(--gov-fg-subtle); }
</style>

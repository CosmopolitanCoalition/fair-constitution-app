<script>
/**
 * Org/CoDetScale — the co-determination scale visual (FE-D1;
 * PHASE_D_DESIGN_frontend.md §A.2; port of
 * mockups/organizations/co-determination.html lines 27–58 +
 * workerSeats()/nextStep()).
 *
 * CONSTITUTIONAL POSTURE SPLIT — the static render shows ONLY server
 * numbers: `workerSeats` is THE ENGINE'S number (boards.worker_seats,
 * written only by CoDeterminationService), `nextStepAt` is the server
 * projection, and `thresholds` are the server-resolved
 * worker_rep_min/parity_employees (CLK-13/14 are AMENDABLE — the
 * constants 100/2000 are NEVER hardcoded client-side; everything below
 * reads props.thresholds).
 *
 * The interactive explorer is the ONE Phase D component where client
 * arithmetic is permitted, because it is explicitly an explorer of a
 * published formula, never a record: it recomputes locally with the SAME
 * server-supplied thresholds and labels everything moved off the live
 * value "projection — the engine recomputes on real headcount change ·
 * WF-ORG-04". The live readout ignores the slider entirely.
 *
 * The formula is exported for unit pinning (99→0; 100→1 — the max(1,…)
 * floor; 740/9→3; 2000/9→9 — the min(owner,…) cap) and mirrors
 * App\Services\CoDeterminationService::requiredWorkerSeats().
 */
export function workerSeatsFromThresholds(workers, ownerSeats, thresholds) {
    const { min, parity } = thresholds;
    if (workers < min) return 0;
    return Math.max(1, Math.min(ownerSeats, Math.round(((workers - min) / (parity - min)) * ownerSeats)));
}

/** Smallest headcount at which the seat count increases past `seats`
 *  (the mockup's nextStep() — explorer-only projection). */
export function nextStepFromThresholds(seats, ownerSeats, thresholds) {
    const { min, parity } = thresholds;
    if (seats >= ownerSeats) return null;
    return Math.min(Math.ceil(((seats + 0.5) / ownerSeats) * (parity - min) + min), parity);
}
</script>

<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Stat from '@/Components/Ui/Stat.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import { tail } from '@/lib/joinText.js';

const props = defineProps({
    /** Live headcount: COUNT(org_workers WHERE ended_at IS NULL) — server. */
    workers: { type: Number, required: true },
    /** boards.owner_seats. */
    ownerSeats: { type: Number, required: true },
    /** boards.worker_seats — THE ENGINE'S NUMBER, never recomputed here. */
    workerSeats: { type: Number, required: true },
    /** { min, parity } — server-resolved worker_rep_min/parity_employees. */
    thresholds: { type: Object, required: true },
    /** Server projection: smallest headcount adding a seat. */
    nextStepAt: { type: Number, default: null },
    /** Renders the range-slider EXPLORER. */
    interactive: { type: Boolean, default: false },
    entityLabel: { type: String, default: null },
});

const fmt = (n) => (n === null || n === undefined ? '' : localeFmt.number(Number(n)));
const { t } = useI18n();
const text = (key, fallback) => t('c_references.' + key, fallback);

/* ---------------------------------------------------------- the track --- */
/* Track maximum = parity × 1.2 (the mockup's 2,400 for parity 2,000). */
const trackMax = computed(() => props.thresholds.parity * 1.2);
const pctOf = (n) => Math.min(100, Math.round((n / trackMax.value) * 100));
const minMarkPct = computed(() => (props.thresholds.min / trackMax.value) * 100);
const parityMarkPct = computed(() => (props.thresholds.parity / trackMax.value) * 100);

/* ------------------------------------------------------------ explorer -- */
const sliderId = useId();
const readoutId = useId();
const slider = ref(props.workers);
watch(() => props.workers, (w) => { slider.value = w; });

const exploring = computed(() => props.interactive && Number(slider.value) !== props.workers);

/* Displayed (meter + readout) numbers: the live server numbers, or the
   explorer projection when the slider has moved off the live value. */
const shownWorkers = computed(() => (props.interactive ? Number(slider.value) : props.workers));
const shownSeats = computed(() =>
    exploring.value
        ? workerSeatsFromThresholds(shownWorkers.value, props.ownerSeats, props.thresholds)
        : props.workerSeats,
);
const shownNextStep = computed(() =>
    exploring.value
        ? nextStepFromThresholds(shownSeats.value, props.ownerSeats, props.thresholds)
        : props.nextStepAt,
);

const fillPct = computed(() => pctOf(shownWorkers.value));
const atParity = computed(() => shownWorkers.value >= props.thresholds.parity);

/* Readable live status (threshold values live from props — never literals). THE LIVE BADGE
   IGNORES SLIDER STATE (§A.2 pin): it always reflects the server
   headcount; the explorer's moved state is conveyed by the projection
   flag + recomputed stats, never by this badge. */
const badge = computed(() => {
    const w = props.workers;
    if (w < props.thresholds.min) {
        return { tone: 'neutral', icon: null, text: t('c_references.worker_seats_start', { count: fmt(props.thresholds.min) }, 'Worker representation begins at {count} workers') };
    }
    if (w >= props.thresholds.parity) {
        return { tone: 'success', icon: 'users', text: text('equal_board_seats', 'Workers and owners have equal board representation') };
    }
    return { tone: 'info', icon: 'users', text: text('growing_board_representation', 'Worker representation grows with the workforce') };
});

/* The receipt formula block: substituted live numbers, the names in plain words. */
const formulaGeneric = computed(() => {
    const seats = t('c_plainwords.codet_worker_seats');
    const owners = t('c_plainwords.codet_owner_seats');
    return `${seats} = max(1, round((W − ${fmt(props.thresholds.min)}) ÷ ` +
        `(${fmt(props.thresholds.parity)} − ${fmt(props.thresholds.min)}) × ${owners}))`;
});
const formulaSubstituted = computed(() => {
    const w = shownWorkers.value;
    const span = props.thresholds.parity - props.thresholds.min;
    const result = w < props.thresholds.min ? t('c_plainwords.codet_below_first') : shownSeats.value;
    return `= max(1, round((${fmt(w)} − ${fmt(props.thresholds.min)}) ÷ ${fmt(span)} × ${props.ownerSeats})) = ${result}`;
});

function resetToLive() {
    slider.value = props.workers;
}
</script>

<template>
    <div class="stack cds-root">
        <p v-if="entityLabel" class="cc-small cds-flush">
            <strong class="cds-entity">{{ entityLabel }}</strong>{{ tail(t('c_references.co_det_scale.entity_line', { workers: fmt(workers), count: fmt(workers), owner: ownerSeats })) }}
        </p>

        <!-- explorer slider -->
        <div v-if="interactive" class="field cds-flush">
            <label class="field-label" :for="sliderId">{{ text('co_det_scale.explorer_label', 'Worker headcount (explorer)') }}</label>
            <input
                :id="sliderId"
                v-model.number="slider"
                class="range-input"
                type="range"
                min="0"
                :max="trackMax"
                step="10"
                :aria-describedby="readoutId"
            />
        </div>

        <!-- the scaling meter -->
        <div class="meter-block">
            <div
                class="meter meter--lg"
                role="meter"
                :aria-valuemin="0"
                :aria-valuemax="trackMax"
                :aria-valuenow="shownWorkers"
                :aria-label="entityLabel ? t('c_references.co_det_scale.meter_aria_entity', { name: entityLabel }) : t('c_references.co_det_scale.meter_aria', 'Worker headcount on the co-determination scale')"
            >
                <span
                    class="meter-fill"
                    :class="{ 'meter-fill--met': atParity }"
                    :style="{ 'inline-size': `${fillPct}%` }"
                ></span>
                <span class="meter-threshold" :style="{ 'inset-inline-start': `${minMarkPct}%` }" :title="text('first_worker_seat', 'First worker seat')" :aria-label="text('first_worker_seat', 'First worker seat')"></span>
                <span class="meter-threshold" :style="{ 'inset-inline-start': `${parityMarkPct}%` }" :title="text('equal_representation', 'Equal representation')" :aria-label="text('equal_representation', 'Equal representation')"></span>
            </div>
            <div class="meter-caption">
                <span>0</span>
                <span>{{ fmt(thresholds.min) }} · {{ text('first_worker_seat', 'First worker seat') }}</span>
                <span>{{ fmt(thresholds.parity) }} · {{ text('equal_representation', 'Equal representation') }}</span>
            </div>
        </div>

        <!-- readout -->
        <div :id="readoutId" class="cluster cds-readout" aria-live="polite">
            <Stat :value="fmt(shownWorkers)" :label="text('workers', 'Workers')" />
            <Stat :value="shownSeats" :label="text('worker_seats', 'Worker-elected seats')" accent />
            <Stat :value="ownerSeats" :label="text('owner_seats', 'Owner-elected seats')" />
            <div>
                <StatusBadge :tone="badge.tone" :icon="badge.icon"><ReferenceText>{{ badge.text }}</ReferenceText></StatusBadge>
                <span
                    v-if="shownNextStep !== null && shownWorkers >= thresholds.min"
                    class="citation cds-next"
                >{{ t('c_references.co_det_scale.next_seat_at', { count: fmt(shownNextStep) }) }}</span>
            </div>
        </div>

        <!-- projection flag — everything moved off the live value -->
        <div v-if="exploring" class="cluster" role="status">
            <StatusBadge tone="warning" icon="sliders">
                {{ text('workforce_projection', 'Projection — live seats update when the workforce changes') }}
            </StatusBadge>
            <Btn variant="secondary" size="sm" icon="refresh-cw" @click="resetToLive">
                {{ t('c_references.co_det_scale.reset_to_live', { workers: fmt(workers), count: fmt(workers), seats: workerSeats }) }}
            </Btn>
        </div>

        <!-- The published calculation remains available without dominating the readout. -->
        <details class="seat-calculation">
            <summary>{{ text('how_seats_calculated', 'How seats are calculated') }}</summary>
            <div class="receipt" data-no-i18n>
                <ReferenceText>{{ formulaGeneric }}<br />{{ formulaSubstituted }}</ReferenceText>
            </div>
            <p class="citation cds-flush">{{ t('c_plainwords.codet_w_means', { min: fmt(thresholds.min) }) }}</p>
            <p class="citation cds-flush">
                <ReferenceText>
                    {{ t('c_references.co_det_scale.scales_uniformly', { min: fmt(thresholds.min), parity: fmt(thresholds.parity) }) }}
                </ReferenceText>
            </p>
        </details>
    </div>
</template>

<style scoped>
.cds-root { gap: var(--space-3); }
.cds-flush { margin: 0; }
.cds-entity { color: var(--gov-fg); }
.cds-readout { gap: var(--space-6); }
.cds-next { display: block; margin-block-start: var(--space-1); }
.seat-calculation summary { cursor: pointer; }
.seat-calculation .receipt { margin-block: var(--space-3); overflow-wrap: anywhere; }
</style>

<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * StageBars — ONE progress idiom for every build stage in the app.
 *
 * The operator's end state is that accepting geodata on a fresh box builds the
 * whole world before a player arrives — boundaries, district maps,
 * legislatures, seats, institutions, rooms — and he watches it happen. That is
 * a PIPELINE OF STAGES that will keep growing, not a series of bespoke
 * screens, so the bars live in one component and every stage renders the same.
 *
 * Extracted from the district mapper's Step-3 bars, which were the original,
 * and reconciled with the sim console's `stages[]` contract so the two agree.
 * If you are adding a build stage: emit the contract below and render it here.
 * Do not write a third set of bars.
 *
 * THE CONTRACT (one object per stage):
 *   kind        machine name, shown small and monospaced
 *   label       what a person calls it
 *   phase       optional grouping key
 *   total       denominator — how many there should be
 *   done        numerator — how many there are
 *   running     currently in flight (drives the pulse dot)
 *   review      needs attention; rendered amber, never hidden
 *   is_current  highlights the stage the run is working now
 *
 * Counts tween rather than jump, so a number that climbs reads as motion
 * instead of flicker. Duration is deliberately shorter than the caller's poll
 * interval so a value always settles before the next one arrives.
 */
import { reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    stages: { type: Array, default: () => [] },
    /** Caller's poll interval in ms — the tween stays comfortably inside it. */
    pollMs: { type: Number, default: 2000 },
});

const shown = reactive({});
const anim = {};

function easeOutCubic(t) {
    return 1 - Math.pow(1 - t, 3);
}

function tweenTo(key, target) {
    const start = shown[key] ?? target;

    if (start === target) {
        shown[key] = target;
        return;
    }

    if (anim[key]) cancelAnimationFrame(anim[key]);

    const t0 = performance.now();
    const dur = Math.max(300, props.pollMs - 300);

    const step = () => {
        const p = Math.min((performance.now() - t0) / dur, 1);
        shown[key] = Math.round(start + (target - start) * easeOutCubic(p));
        if (p < 1) anim[key] = requestAnimationFrame(step);
    };

    anim[key] = requestAnimationFrame(step);
}

watch(
    () => props.stages,
    (stages) => {
        for (const s of stages ?? []) tweenTo(s.kind, s.done ?? 0);
    },
    { immediate: true, deep: true },
);

const fmt = (n) => localeFmt.number(Number(n ?? 0));

function pct(done, total) {
    if (!total) return 0;
    return Math.min(100, Math.max(0, (done / total) * 100));
}

/** A stage is complete only when nothing is left needing attention. */
function isSettled(s) {
    return s.total > 0 && s.done >= s.total && !s.review;
}
</script>

<template>
    <div class="space-y-2">
        <div
            v-for="s in stages"
            :key="s.kind"
            class="rounded-lg border p-3"
            :style="s.is_current
                ? 'border-color: var(--status-success); background: var(--gov-surface)'
                : 'border-color: var(--gov-border); background: var(--gov-surface)'"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <div class="flex min-w-0 flex-wrap items-baseline gap-x-2">
                    <span v-if="isSettled(s)" style="color: var(--status-success)" aria-hidden="true">✓</span>
                    <span
                        v-else-if="s.running"
                        class="inline-flex h-1.5 w-1.5 animate-pulse rounded-full"
                        style="background: var(--status-success)"
                        aria-hidden="true"
                    />
                    <span class="min-w-0 text-sm wrap-anywhere" style="color: var(--gov-fg-strong)">{{ s.label }}</span>
                    <span class="min-w-0 font-mono text-xs wrap-anywhere" style="color: var(--gov-fg-subtle)">{{ s.kind }}</span>
                </div>
                <div class="min-w-0 font-mono text-xs tabular-nums wrap-anywhere" style="color: var(--gov-fg-muted)">
                    {{ fmt(shown[s.kind] ?? s.done) }}/{{ fmt(s.total) }}
                    <span v-if="s.review" class="ms-2" style="color: var(--status-warning)">{{ t('c_civic_components.stage_bars.to_review', { count: fmt(s.review) }) }}</span>
                </div>
            </div>

            <div
                class="meter mt-2"
                role="meter"
                :aria-valuenow="Math.round(pct(s.done, s.total))"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-label="s.label"
            >
                <div
                    class="meter-fill transition-[width] duration-700 ease-out"
                    :style="{ width: pct(s.done, s.total) + '%', background: s.review && s.done + s.review >= s.total ? 'var(--status-warning)' : 'var(--status-success)' }"
                />
            </div>

            <p v-if="s.note" class="mt-1.5 text-xs" style="color: var(--gov-fg-subtle)">{{ s.note }}</p>
        </div>

        <p v-if="!stages.length" class="text-sm" style="color: var(--gov-fg-subtle)">
            {{ t('c_civic_components.stage_bars.empty', 'Nothing to build yet — this fills in once the world has boundaries.') }}
        </p>
    </div>
</template>

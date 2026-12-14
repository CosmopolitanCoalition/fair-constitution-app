<script setup>
/**
 * The graph page of the network tools (lane network-voice, W-0738).
 *
 * The assistant read the numbers of one Zabbix measure through the person's connection. This page
 * draws the line from those numbers. No picture comes from Zabbix. The unit and the range are named
 * in plain words, with the low, the high and the latest value. With no graph made in the last few
 * minutes the page says how to ask for one.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ graph: { type: Object, default: null } });
const { t } = useI18n();
const fmt = useLocaleFormat();

// The drawing area, in the units of the picture. The picture scales to the width of the screen.
const W = 1000, H = 400, PAD = 12;

const points = computed(() => (props.graph?.points || []).filter(p => Array.isArray(p) && p.length === 2));
const bounds = computed(() => {
    const list = points.value;
    if (!list.length) return null;
    const xs = list.map(p => Number(p[0])), ys = list.map(p => Number(p[1]));
    let lo = Math.min(...ys), hi = Math.max(...ys);
    // A flat line is drawn in the middle.
    if (hi === lo) { lo -= 1; hi += 1; }
    return { x0: Math.min(...xs), x1: Math.max(...xs), lo, hi };
});
const line = computed(() => {
    const b = bounds.value;
    if (!b) return '';
    const span = b.x1 - b.x0 || 1;
    return points.value.map(([x, y]) => {
        const px = PAD + ((Number(x) - b.x0) / span) * (W - 2 * PAD);
        const py = H - PAD - ((Number(y) - b.lo) / (b.hi - b.lo)) * (H - 2 * PAD);
        return `${px.toFixed(1)},${py.toFixed(1)}`;
    }).join(' ');
});

function number(v) {
    return fmt.number(Number(v), { maximumSignificantDigits: 4 });
}
function when(v) {
    if (!v) return '';
    const d = new Date(v);
    return Number.isNaN(d.getTime()) ? String(v) : fmt.dateTime(d);
}
const summary = computed(() => props.graph ? t('c_personal.nvc_summary', {
    low: number(props.graph.low), high: number(props.graph.high), latest: number(props.graph.latest),
}) : '');
</script>

<template>
    <PageScaffold :title="t('c_personal.nvc_title')">
        <template #intro>{{ t('c_personal.nvc_intro') }}</template>
        <section v-if="!graph || !points.length" class="app-setting-card" aria-labelledby="nvc-none">
            <h2 id="nvc-none">{{ t('c_personal.nvc_none_title') }}</h2>
            <p>{{ t('c_personal.nvc_none_body') }}</p>
        </section>
        <figure v-else class="nvc">
            <figcaption>
                <h2 class="nvc__title">{{ graph.title }}</h2>
                <p>{{ t('c_personal.nvc_range', { range: graph.range_words }) }}</p>
                <p v-if="graph.unit_words">{{ t('c_personal.nvc_unit', { unit: graph.unit_words }) }}</p>
                <p v-else>{{ t('c_personal.nvc_no_unit') }}</p>
                <p class="nvc__summary" role="status">{{ summary }}</p>
            </figcaption>
            <div class="nvc__chart">
                <span class="nvc__axis nvc__axis--top">{{ number(graph.high) }}</span>
                <svg :viewBox="`0 0 ${W} ${H}`" preserveAspectRatio="none" role="img" :aria-label="`${graph.title}. ${summary}`">
                    <line :x1="PAD" :y1="H - PAD" :x2="W - PAD" :y2="H - PAD" class="nvc__base" />
                    <polyline :points="line" class="nvc__line" fill="none" vector-effect="non-scaling-stroke" />
                </svg>
                <span class="nvc__axis nvc__axis--bottom">{{ number(graph.low) }}</span>
            </div>
            <p class="nvc__times"><span>{{ when(graph.from) }}</span><span>{{ when(graph.till) }}</span></p>
            <p class="muted">{{ t('c_personal.nvc_made', { time: when(graph.made_at) }) }}</p>
        </figure>
    </PageScaffold>
</template>

<style scoped>
.nvc { margin: 0; display: grid; gap: var(--space-3, 0.75rem); }
.nvc__title { margin: 0; }
.nvc__summary { font-size: 1.25em; font-weight: 600; }
.nvc__chart { position: relative; padding: 1.5em 0; }
.nvc__chart svg { width: 100%; height: min(50vh, 28rem); display: block; }
.nvc__line { stroke: var(--color-accent, currentColor); stroke-width: 3; }
.nvc__base { stroke: var(--color-border, currentColor); stroke-width: 1; opacity: 0.5; }
.nvc__axis { position: absolute; left: 0; font-size: 0.9em; }
.nvc__axis--top { top: 0; }
.nvc__axis--bottom { bottom: 0; }
.nvc__times { display: flex; justify-content: space-between; margin: 0; }
</style>

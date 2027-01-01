<script setup>
/**
 * The movement of one exercise, drawn as a moving line figure (lib/exerciseMotion.js). It goes slowly from the first
 * position to the second and back. A person who asked their device for less motion sees both positions, still.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { FLOOR, between, frontBody, motionOf, sideBody } from '@/lib/exerciseMotion.js';

const props = defineProps({ slug: { type: String, default: null }, name: { type: String, default: '' }, place: { type: Number, default: null } });
const { t } = useI18n();
const plan = computed(() => motionOf(props.slug));
const calm = ref(false), k = ref(0);
const CYCLE = 3600; // one repetition, in milliseconds
let frame = 0, drawn = 0;
function turn(ms) {
    frame = requestAnimationFrame(turn);
    if (ms - drawn < 40) return; // about 25 pictures a second are enough, also for a small box
    drawn = ms;
    k.value = (1 - Math.cos((ms % CYCLE) / CYCLE * 2 * Math.PI)) / 2;
}
function run() {
    cancelAnimationFrame(frame);
    frame = 0;
    if (props.place !== null || !plan.value || plan.value.still || calm.value) { k.value = props.place ?? 0; return; }
    frame = requestAnimationFrame(turn);
}
onMounted(() => { calm.value = !!globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches; run(); });
watch(() => [props.slug, calm.value], run);
onBeforeUnmount(() => cancelAnimationFrame(frame));

const side = computed(() => plan.value?.view === 'side');
const bodyAt = at => (side.value ? sideBody(between(plan.value, at)) : frontBody(between(plan.value, at), plan.value.view));
const body = computed(() => (plan.value ? bodyAt(k.value) : null));
// With no movement, the second position stands behind the first one.
const ghost = computed(() => (calm.value && plan.value && !plan.value.still ? bodyAt(1) : null));
const figures = computed(() => [ghost.value, body.value].filter(Boolean));
const line = pts => (pts ? pts.map(p => `${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(' ') : '');
const has = tool => !!plan.value?.hold?.includes(tool);
const hands = b => (side.value ? [b.hand, b.hand2].filter(Boolean) : b.arms.map(a => a[2]));
// The far end of a cable: above, in front, or high at the sides.
const cables = b => hands(b).map((h, i) => [h, side.value ? (has('cable-front') ? [196, h[1]] : has('cable-up') ? [98, -4] : [128, 2]) : [i === 0 ? 192 : 8, 6]]);
const roof = computed(() => plan.value?.top ?? 0);
</script>

<template>
    <figure v-if="plan" class="xm">
        <svg :viewBox="`0 ${roof} 200 ${196 - roof}`" role="img" :aria-label="t('c_me_workouts.motion_of', { name })">
            <g class="xm-prop">
                <line v-if="plan.view !== 'lying'" x1="6" :y1="FLOOR + 3" x2="194" :y2="FLOOR + 3" />
                <template v-if="plan.bench"><rect :x="plan.bench[0]" :y="plan.bench[1]" :width="200 - plan.bench[0] - 34" height="7" rx="3" /><path :d="`M${plan.bench[0] + 12} ${plan.bench[1] + 7}V188M${plan.bench[2]} ${plan.bench[1] + 7}V188`" /></template>
                <rect v-if="plan.box" :x="plan.box[0]" :y="plan.box[1] + 5" :width="plan.box[2] - plan.box[0]" :height="184 - plan.box[1]" rx="3" />
                <path v-if="plan.seat" :d="`M${plan.seat[0]} ${plan.seat[2]}H${plan.seat[1]}M${(plan.seat[0] + plan.seat[1]) / 2} ${plan.seat[2]}V188`" class="xm-thick" />
                <path v-if="plan.slope" :d="`M${plan.slope[0]} ${plan.slope[1]}L${plan.slope[2]} ${plan.slope[3]}`" class="xm-thick" />
                <path v-if="plan.wall" :d="`M${plan.wall - 4} 20V188`" class="xm-thick" />
                <path v-if="plan.bars" :d="`M${plan.bars[0] - 26} ${plan.bars[1] + 3}H${plan.bars[0] + 26}M${plan.bars[0] + 22} ${plan.bars[1] + 3}V188`" class="xm-thick" />
                <template v-if="plan.view === 'lying'"><rect x="72" y="146" width="56" height="8" rx="3" /><path d="M84 154V188M116 154V188M6 189H194" /></template>
            </g>
            <g v-for="(b, i) in figures" :key="i" :class="{ 'xm-ghost': figures.length > 1 && i === 0 }">
                <template v-if="side">
                    <g class="xm-far"><polyline :points="line(b.leg2)" /><polyline :points="line(b.foot2)" /><polyline :points="line(b.arm2)" /></g>
                    <g class="xm-body"><polyline :points="line(b.leg)" /><polyline :points="line(b.foot)" /><polyline :points="line(b.torso)" class="xm-torso" /></g>
                </template>
                <g v-else class="xm-body">
                    <polyline v-for="(l, n) in b.legs" :key="n" :points="line(l)" />
                    <path v-if="plan.view === 'lying'" :d="`M${100 - b.wide} ${b.top + 6}H${100 + b.wide}`" class="xm-torso" />
                    <path v-else :d="`M${100 - b.wide} ${b.top}H${100 + b.wide}L110 ${b.hip}H90Z`" class="xm-trunk" />
                </g>
                <circle :cx="b.head[0]" :cy="b.head[1]" r="11" class="xm-head" />
                <g class="xm-prop">
                    <template v-if="has('cable-front') || has('cable-up') || has('cable-high')"><line v-for="(c, n) in cables(b)" :key="n" :x1="c[0][0]" :y1="c[0][1]" :x2="c[1][0]" :y2="c[1][1]" /></template>
                    <line v-if="has('bar-wide')" x1="14" :y1="b.arms[0][2][1]" x2="186" :y2="b.arms[0][2][1]" class="xm-thick" />
                </g>
                <g class="xm-arm"><template v-if="side"><polyline :points="line(b.arm)" /></template><template v-else><polyline v-for="(a, n) in b.arms" :key="n" :points="line(a)" /></template></g>
                <g class="xm-load">
                    <circle v-if="plan.rig" :cx="plan.rig[0]" :cy="plan.rig[1]" r="6" />
                    <template v-for="(h, n) in hands(b)" :key="n">
                        <template v-if="has('dumbbell')"><circle v-if="side" :cx="h[0]" :cy="h[1]" r="8" /><path v-else :d="`M${h[0] - 11} ${h[1]}H${h[0] + 11}M${h[0] - 10} ${h[1] - 6}V${h[1] + 6}M${h[0] + 10} ${h[1] - 6}V${h[1] + 6}`" /></template>
                        <template v-if="has('barbell') && n === 0"><circle :cx="h[0]" :cy="h[1]" r="20" class="xm-plate" /><circle :cx="h[0]" :cy="h[1]" r="4" /></template>
                        <circle v-if="has('bell') && n === 0" :cx="h[0]" :cy="h[1] + 6" r="10" />
                        <circle v-if="has('wheel') && n === 0" :cx="h[0]" :cy="h[1] + 10" r="14" class="xm-plate" />
                    </template>
                    <line v-if="plan.plate && b.foot" :x1="b.foot[0][0] - 14" :y1="b.foot[0][1] - 20" :x2="b.foot[0][0] + 20" :y2="b.foot[0][1] + 18" />
                    <template v-if="has('bar-wide')"><line x1="22" :y1="b.arms[0][2][1] - 16" x2="22" :y2="b.arms[0][2][1] + 16" /><line x1="178" :y1="b.arms[0][2][1] - 16" x2="178" :y2="b.arms[0][2][1] + 16" /></template>
                </g>
            </g>
        </svg>
    </figure>
</template>

<style scoped>
.xm { margin: 0; }
.xm svg { display: block; inline-size: 100%; block-size: auto; max-block-size: var(--wm-pic, 18rem); overflow: hidden; }
.xm g { fill: none; stroke-linecap: round; stroke-linejoin: round; }
.xm-prop { stroke: var(--gov-border-strong); stroke-width: 3; }
.xm-prop rect { fill: var(--gov-border-strong); stroke: none; }
.xm-thick { stroke-width: 6; }
.xm-body { stroke: var(--gov-fg-strong); stroke-width: 10; }
.xm-far { stroke: var(--gov-fg-muted); stroke-width: 9; opacity: 0.6; }
.xm-torso { stroke-width: 17; }
.xm-trunk { fill: var(--gov-fg-strong); stroke-width: 9; }
.xm-head { fill: var(--gov-fg-strong); stroke: var(--gov-bg); stroke-width: 2; }
.xm-arm { stroke: var(--gov-fg-strong); stroke-width: 9; paint-order: stroke; filter: drop-shadow(0 0 1px var(--gov-bg)) drop-shadow(0 0 1px var(--gov-bg)); }
.xm-load { stroke: var(--status-info); stroke-width: 5; }
.xm-load circle { fill: var(--status-info); stroke: none; }
.xm-load .xm-plate { fill: var(--status-info); fill-opacity: 0.25; stroke: var(--status-info); stroke-width: 3; }
.xm-ghost { opacity: 0.35; }
</style>

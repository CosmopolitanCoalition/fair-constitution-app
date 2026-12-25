<script setup>
/**
 * One picture of how the network devices connect (W-0739): the gateway at the top, the switches
 * under it, the access points under those. A device that is offline has a broken line, a broken
 * edge and the word for it, so the state does not depend on a colour.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { BOX, layout, lines } from '@/lib/networkMap.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({ tree: { type: Array, default: () => [] }, kindKeys: { type: Object, required: true }, stateKeys: { type: Object, required: true } });
const { t } = useI18n();
const PAD = 4;
const map = computed(() => layout(props.tree));
const stateWord = s => t(props.stateKeys[s] || props.stateKeys.unknown);
const kindWord = k => t(props.kindKeys[k] || props.kindKeys.other);
const label = computed(() => `${t('c_personal.mon_tree_title')}. ${listText(map.value.boxes.map(b => `${b.name}: ${stateWord(b.state)}`))}.`);
</script>

<template>
    <div v-if="map.boxes.length" class="netmap" tabindex="0" role="group" :aria-label="t('c_personal.mon_tree_title')">
        <svg :viewBox="`${-PAD} ${-PAD} ${map.width + 2 * PAD} ${map.height + 2 * PAD}`" role="img" :aria-label="label"
            :style="{ minWidth: `min(${map.width}px, ${Math.round(map.width / 28)}rem)`, maxWidth: `${Math.round(map.width / 11)}rem` }">
            <path v-for="l in map.links" :key="l.id" :d="l.d" :class="['netmap__link', { 'netmap__link--off': l.state === 'offline' }]" />
            <g v-for="b in map.boxes" :key="b.id" :data-state="b.state">
                <rect :x="b.x" :y="b.y" :width="BOX.w" :height="BOX.h" rx="10" :class="['netmap__box', { 'netmap__box--off': b.state === 'offline' }]" />
                <text :x="b.cx" :y="b.y + (lines(b.name).length > 1 ? 22 : 32)" font-size="17" class="netmap__name">
                    <tspan v-for="(line, i) in lines(b.name)" :key="i" :x="b.cx" :dy="i ? 20 : 0">{{ line }}</tspan>
                </text>
                <text :x="b.cx" :y="b.y + 62" font-size="14" class="netmap__small">{{ kindWord(b.kind) }}</text>
                <text :x="b.cx" :y="b.y + 82" font-size="14" class="netmap__small netmap__state">{{ stateWord(b.state) }}</text>
            </g>
        </svg>
    </div>
</template>

<style scoped>
.netmap { overflow-x: auto; margin-block-end: 1rem; }
.netmap svg { display: block; width: 100%; height: auto; margin-inline: auto; }
.netmap__box { fill: var(--gov-surface); stroke: var(--gov-border); stroke-width: 2; }
.netmap__box--off { stroke: var(--gov-fg-strong); stroke-width: 3; stroke-dasharray: 8 6; }
.netmap__link { fill: none; stroke: var(--gov-accent); stroke-width: 3; }
.netmap__link--off { stroke: var(--gov-fg-strong); stroke-dasharray: 8 6; }
.netmap__name, .netmap__small { fill: var(--gov-fg-strong); text-anchor: middle; }
.netmap__name { font-weight: 700; }
.netmap__state { font-weight: 600; }
</style>

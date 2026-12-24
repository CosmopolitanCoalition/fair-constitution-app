<script setup>import HelpBox from '@/Components/Ui/HelpBox.vue';import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * The acceptance scan's six detector bars.
 *
 * WHERE THIS BELONGS. These bars used to sit inside the ingestion panel,
 * beside the boundary/raster/resolve/attribution lanes. They looked like more
 * ingestion work but they aren't — they are the map health measurement, and
 * their output is the flag queue in Review & Accept. Operator caught the
 * mismatch by trying to expand a detector and having nothing happen: the
 * findings were in a different section entirely. So the bars live with the
 * findings now, and the ingestion panel is purely the work of ingesting.
 *
 * Each detector key IS the flag category, so every bar carries the same
 * explainer the flag queue shows for that check — one source (lib/mapHealth),
 * two surfaces, no drift.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { NATURE_BADGE, describeCheck } from '@/lib/mapHealth'

const { t } = useI18n()

const props = defineProps({
    detectors: { type: Array, default: () => [] },
})

const doneCount = computed(() => props.detectors.filter((d) => d.state === 'done').length)
const donePct   = computed(() => (props.detectors.length === 0
    ? 0
    : Math.round((doneCount.value / props.detectors.length) * 100)))

const NATURE_CHIPS = {
    structural:    'bg-red-950/60 text-red-300 border-red-800',
    reality:       'bg-sky-950/60 text-sky-300 border-sky-800',
    informational: 'bg-gray-800 text-gray-400 border-gray-700',
}

function natureBadge(key) {
    return NATURE_BADGE[describeCheck(key).nature] ?? NATURE_BADGE.informational
}
function natureChip(key) {
    return NATURE_CHIPS[describeCheck(key).nature] ?? NATURE_CHIPS.informational
}
</script>

<template>
    <div v-if="detectors.length > 0">
        <div class="flex items-baseline justify-between mb-2">
            <h3 class="text-gray-200 text-xs font-semibold uppercase tracking-wide">
                {{ t('c_shell_components.scan_detector_bars.title', { done: doneCount, total: detectors.length }) }}
            </h3>
            <span class="text-gray-500 text-[10px]">
                {{ t('c_shell_components.scan_detector_bars.hover_hint', 'hover a check for what it measures') }}
            </span>
        </div>

        <div class="h-2 bg-gray-800 rounded overflow-hidden mb-1.5">
            <div class="h-full rounded bg-sky-500 transition-all duration-500"
                 :style="{ width: donePct + '%' }" />
        </div>

        <ul class="space-y-1 ps-4 border-s border-gray-800">
            <li v-for="d in detectors" :key="d.key"
                class="relative group text-xs bg-gray-800/50 rounded px-2.5 py-1.5">
                <div class="flex items-center justify-between mb-1">
                    <span class="flex items-center gap-2 min-w-0">
                        <span class="w-1.5 h-1.5 rounded-full shrink-0"
                              :class="{
                                  'bg-emerald-400': d.state === 'done',
                                  'bg-sky-400 animate-pulse': d.state === 'running',
                                  'bg-amber-400': d.state === 'stalled',
                                  'bg-red-400': d.state === 'error',
                                  'bg-gray-600': d.state === 'pending',
                              }" aria-hidden="true" />
                        <!-- Shared label, not the backend's ucwords() of the
                             category — otherwise the bar says "Mis Anchored
                             Cluster" and the queue below says "Mis-anchored
                             clusters" for the same check. -->
                        <span class="text-gray-200 font-medium">{{ describeCheck(d.key).label || d.label }}</span>
                        <span class="px-1 py-0 rounded text-[9px] border shrink-0"
                              :class="natureChip(d.key)">
                            {{ natureBadge(d.key).text }}
                        </span>
                        <HelpBox mark-class="text-gray-600 text-[9px]" box-class="pointer-events-none absolute start-4 top-full mt-0.5 z-50 w-72 rounded bg-gray-700 border border-gray-600 p-2 text-[10px] text-gray-300 leading-snug shadow-lg space-y-1">
                            <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.scan_detector_bars.measures_label', 'Measures.') }}</span> {{ describeCheck(d.key).measures }}</div>
                            <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.scan_detector_bars.why_label', 'Why it matters.') }}</span> {{ describeCheck(d.key).why }}</div>
                            <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.scan_detector_bars.reading_label', 'How to read it.') }}</span> {{ describeCheck(d.key).reading }}</div>
                            <div v-if="describeCheck(d.key).remedy">
                                <span class="text-gray-400 font-semibold">{{ t('c_shell_components.scan_detector_bars.remedy_label', 'Default remedy.') }}</span> {{ describeCheck(d.key).remedy }}
                            </div>
                            <div class="pt-1 border-t border-gray-600 text-gray-400">
                                {{ natureBadge(d.key).hint }}
                            </div>
                        </HelpBox>
                    </span>
                    <span class="tabular-nums shrink-0 ms-3"
                          :class="d.state === 'error' ? 'text-red-400'
                                : d.state === 'stalled' ? 'text-amber-400' : 'text-gray-500'">
                        <template v-if="d.state === 'done'">{{ d.flags === 1 ? t('c_shell_components.scan_detector_bars.flag_one', { count: localeFmt.number(d.flags) }) : t('c_shell_components.scan_detector_bars.flag_other', { count: localeFmt.number(d.flags) }) }}</template>
                        <template v-else-if="d.state === 'running'">{{ Math.floor(d.elapsed_s / 60) }}m {{ d.elapsed_s % 60 }}s</template>
                        <template v-else-if="d.state === 'stalled'">{{ t('c_shell_components.scan_detector_bars.stalled', { min: Math.floor(d.elapsed_s / 60) }) }}</template>
                        <template v-else-if="d.state === 'error'">{{ t('c_shell_components.scan_detector_bars.errored', 'errored') }}</template>
                        <template v-else>{{ t('c_shell_components.scan_detector_bars.queued', 'queued') }}</template>
                    </span>
                </div>
                <div class="h-1.5 bg-gray-900 rounded overflow-hidden">
                    <div v-if="d.state === 'done'" class="h-full w-full rounded bg-emerald-600" />
                    <div v-else-if="d.state === 'running'" class="h-full w-1/4 rounded bg-sky-800 animate-pulse" />
                    <div v-else-if="d.state === 'stalled'" class="h-full w-1/4 rounded bg-amber-800" />
                    <div v-else-if="d.state === 'error'" class="h-full w-full rounded bg-red-900" />
                </div>

            </li>
        </ul>
    </div>
</template>

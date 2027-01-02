<script setup>
/** The muscle map of one exercise: front and back, the main muscles in red and the helping ones in yellow, named in words. */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { figure } from '@/lib/muscleMap.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({ muscles: { type: Object, default: () => ({ main: [], help: [] }) } });
const { t } = useI18n();
const words = list => listText((list || []).map(id => t(`c_me_workouts.muscle_${id.replace('-', '_')}`)));
const front = computed(() => figure('front', props.muscles));
const back = computed(() => figure('back', props.muscles));
</script>

<template>
    <figure class="mm">
        <!-- The words under the picture say the same, so the picture itself is not read aloud. -->
        <svg viewBox="0 0 440 424" aria-hidden="true" focusable="false">
            <g transform="translate(110 4)" v-html="front" />
            <g transform="translate(330 4)" v-html="back" />
        </svg>
        <figcaption>
            <span v-if="muscles.main?.length" class="mm-key"><i class="mm-dot mm-dot-main" aria-hidden="true" /><b>{{ t('c_me_workouts.muscles_main') }}</b> {{ words(muscles.main) }}</span>
            <span v-if="muscles.help?.length" class="mm-key"><i class="mm-dot mm-dot-help" aria-hidden="true" /><b>{{ t('c_me_workouts.muscles_help') }}</b> {{ words(muscles.help) }}</span>
        </figcaption>
    </figure>
</template>

<style scoped>
.mm { margin: 0; display: grid; gap: var(--space-2); justify-items: center; }
.mm svg { display: block; inline-size: 100%; block-size: auto; max-block-size: var(--wm-pic, 18rem); }
.mm :deep(.mm-line) { fill: var(--gov-border-strong); stroke: var(--gov-fg-muted); stroke-width: 3; }
.mm :deep(.mm-fill) { fill: var(--gov-border-strong); stroke: none; }
.mm :deep(.mm-det) { fill: none; stroke: var(--gov-fg-muted); stroke-width: 1; opacity: 0.5; }
.mm :deep(.mm-area) { fill: var(--gov-fg-muted); fill-opacity: 0.28; stroke: var(--gov-bg); stroke-width: 1; }
.mm :deep(.mm-main) { fill: var(--status-danger); fill-opacity: 1; }
.mm :deep(.mm-help) { fill: var(--status-warning); fill-opacity: 1; }
figcaption { display: flex; flex-wrap: wrap; justify-content: center; column-gap: var(--space-4); gap: var(--space-1); text-align: start; font-size: var(--text-lg); }
.mm-dot { display: inline-block; inline-size: 0.8em; block-size: 0.8em; border-radius: 50%; margin-inline-end: 0.35em; }
.mm-dot-main { background: var(--status-danger); }
.mm-dot-help { background: var(--status-warning); }
</style>

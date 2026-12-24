<script setup>
/** W-1037: how far the work on one move is: the parts done, a bar and the time left. */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { mwkDuration } from '@/lib/mediaWorker.js';
import { percent, secondsLeft } from '@/lib/siteMoves.js';

const props = defineProps({ label: { type: String, required: true }, done: { type: Number, default: 0 }, total: { type: Number, default: 0 } });
const { t } = useI18n({ useScope: 'global' });
const startedAt = Date.now(), from = props.done;
const now = ref(startedAt);
watch(() => props.done, () => { now.value = Date.now(); });
const left = computed(() => secondsLeft(startedAt, now.value, from, props.done, props.total));
</script>

<template>
    <div class="mv-progress">
        <!-- Only the name of the work is announced. The bar holds the number, so a screen reader is not interrupted every two seconds. -->
        <p><span role="status">{{ label }}</span> {{ total > 0 ? t('c_zo_sites.mv_percent', { n: percent(done, total) }) : '' }}</p>
        <progress :value="done" :max="Math.max(1, total)" :aria-label="label" />
        <p v-if="left !== null" class="frame-row-s">{{ t('c_zo_sites.mv_left', { time: mwkDuration(t, left) }) }}</p>
    </div>
</template>

<style scoped>
.mv-progress { display: grid; gap: var(--space-1); }
.mv-progress p { margin: 0; }
.mv-progress progress { inline-size: 100%; block-size: 0.75rem; accent-color: var(--gov-accent, currentColor); }
</style>

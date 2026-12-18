<script setup>
/**
 * Media/ContentJobList — the jobs of a content project as frame rows (the project page and the cut page).
 *
 * Each row shows the job, its steps, its time so far and its time left, and a state chip with a mark
 * and a word. A person who manages the project stops, starts again or cancels a job at the row end.
 */
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { MWK_OPEN, mwkDuration } from '@/lib/mediaWorker';
import { jobChip } from '@/lib/contentJobs.js';

defineProps({
    jobs: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['action']);
const { t } = useI18n();
const dur = s => mwkDuration(t, s);
const steps = j => t('c_personal.mwk_steps', { done: j.progress.steps_done, total: j.progress.steps_total });
</script>

<template>
    <ul class="frame-list">
        <li v-for="j in jobs" :key="j.id" class="frame-row cjl-row">
            <span class="frame-row-main">
                <span class="frame-row-t">{{ j.label }}</span>
                <span class="frame-row-s">
                    {{ steps(j) }}<template v-if="j.progress.elapsed_seconds !== null"> · {{ t('c_personal.mwk_elapsed', { time: dur(j.progress.elapsed_seconds) }) }}</template><template v-if="MWK_OPEN.includes(j.state)"> · {{ j.progress.left_seconds === null ? t('c_personal.mwk_left_unknown') : t('c_personal.mwk_left', { time: dur(j.progress.left_seconds) }) }}</template>
                </span>
                <progress class="cjl-progress" :value="j.progress.steps_done" :max="j.progress.steps_total" :aria-label="steps(j)" />
                <span v-if="j.error" class="cjl-error"><Icon name="alert-triangle" size="sm" />{{ j.error }}</span>
            </span>
            <span class="frame-row-end">
                <span :class="jobChip(j.state).cls"><Icon :name="jobChip(j.state).icon" size="sm" />{{ t(`c_personal.mwk_state_${j.state}`) }}</span>
                <template v-if="canManage">
                    <Btn v-if="['queued', 'running'].includes(j.state)" variant="secondary" size="sm" :disabled="busy" @click="emit('action', j, 'pause')">{{ t('c_personal.mwk_job_pause') }}</Btn>
                    <Btn v-if="['paused', 'failed'].includes(j.state)" variant="secondary" size="sm" :disabled="busy" @click="emit('action', j, 'resume')">{{ t('c_personal.mwk_job_resume') }}</Btn>
                    <Btn v-if="['queued', 'running', 'paused', 'failed'].includes(j.state)" variant="ghost" size="sm" :disabled="busy" @click="emit('action', j, 'cancel')">{{ t('c_personal.mwk_job_cancel') }}</Btn>
                </template>
            </span>
        </li>
    </ul>
</template>

<style scoped>
.cjl-row { flex-wrap: wrap; }
.cjl-progress { inline-size: 100%; max-inline-size: 24rem; margin-block-start: var(--space-1); }
.cjl-error { display: inline-flex; gap: var(--space-2); align-items: flex-start; margin-block-start: var(--space-1); color: var(--status-danger-fg); overflow-wrap: anywhere; }
</style>

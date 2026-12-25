<script setup>
/**
 * Lane media-worker (W-0633). The media worker of this node.
 *
 * The worker turns recordings into masters, cuts and captions, one bounded step at a time.
 * It is off on a new node. Only the node operator switches it on or off. While it is off no
 * media job starts and no media program runs. A job that was stopped goes on from its last step.
 *
 * The page shows the switch, what the worker does at once on this box, whether the outside
 * programs are present, and the jobs in progress with steps, time so far and time left.
 * It does not show who owns a job or the names of its files.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { mwkDuration } from '@/lib/mediaWorker';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    ready: Boolean, switch: Object, sizing: Object, programs: Array, kinds: Array, counts: Object, jobs: Array, can_switch: Boolean,
});
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
let timer = null;

const isOn = computed(() => Boolean(state.value.switch?.on));
const missing = computed(() => (state.value.programs || []).filter(p => !p.present));
const open = computed(() => (state.value.jobs || []).length > 0);
const dur = s => mwkDuration(t, s);

async function reload() {
    try {
        const r = await fetch('/node/media-worker/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = { ...state.value, ...(await r.json()) };
    } catch { /* the next read tries again */ }
}

async function toggle(on) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/node/media-worker/switch', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ on }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...state.value, ...j };
        notice.value = on ? t('c_personal.mwk_switched_on') : t('c_personal.mwk_switched_off');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// The page reads the jobs again every few seconds while some are in progress.
onMounted(() => { timer = setInterval(() => { if (open.value) reload(); }, 5000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <NodeFrame page="node-media-worker" :title="t('c_personal.mwk_title')">
        <template #intro>{{ t('c_personal.mwk_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.mwk_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="mwk-switch">
            <h3 id="mwk-switch">{{ t('c_personal.mwk_switch_title') }}</h3>
            <p><span class="settings-pill">{{ isOn ? t('c_personal.mwk_is_on') : t('c_personal.mwk_is_off') }}</span></p>
            <p class="muted">{{ isOn ? t('c_personal.mwk_on_note') : t('c_personal.mwk_off_note') }}</p>
            <div v-if="state.can_switch && state.ready" class="cluster">
                <Btn v-if="!isOn" variant="primary" :disabled="busy" @click="toggle(true)">{{ t('c_personal.mwk_turn_on') }}</Btn>
                <Btn v-else variant="secondary" :disabled="busy" @click="toggle(false)">{{ t('c_personal.mwk_turn_off') }}</Btn>
            </div>
            <p v-else class="muted">{{ t('c_personal.mwk_operator_only') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="mwk-programs">
            <h3 id="mwk-programs">{{ t('c_personal.mwk_programs_title') }}</h3>
            <p v-if="!missing.length" class="muted">{{ t('c_personal.mwk_programs_all') }}</p>
            <p v-else role="status" class="settings-notice">{{ t('c_personal.mwk_programs_missing', { names: listText(missing.map(p => p.program)) }) }}</p>
            <!-- Lane project-files: the app image carries ffmpeg and ffprobe once it is built again. -->
            <p v-if="missing.some(p => p.program === 'ffmpeg' || p.program === 'ffprobe')" class="muted">{{ t('c_personal.pjf_rebuild_note') }}</p>
            <ul>
                <li v-for="p in state.programs" :key="p.program">
                    <strong>{{ p.program }}</strong>
                    <span class="settings-pill">{{ p.present ? t('c_personal.mwk_present') : t('c_personal.mwk_absent') }}</span>
                    <span class="muted"> {{ t('c_personal.mwk_needed_by', { names: listText(p.needed_by) }) }}</span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="mwk-size">
            <h3 id="mwk-size">{{ t('c_personal.mwk_size_title') }}</h3>
            <p class="muted">{{ t('c_personal.mwk_size_note') }}</p>
            <ul v-if="state.sizing">
                <li>{{ t('c_personal.mwk_size_box', { cores: state.sizing.cores, count: state.sizing.cores, mb: state.sizing.memory_mb }) }}</li>
                <li>{{ t('c_personal.mwk_size_jobs', { n: state.sizing.jobs }) }}</li>
                <li>{{ t('c_personal.mwk_size_threads', { n: state.sizing.threads }) }}</li>
                <li>{{ t('c_personal.mwk_size_piece', { time: dur(state.sizing.segment_seconds) }) }}</li>
                <li>{{ t('c_personal.mwk_size_limit', { time: dur(state.sizing.step_seconds) }) }}</li>
            </ul>
            <p v-if="state.sizing?.overrides?.length" class="muted">{{ t('c_personal.mwk_size_overrides', { names: listText(state.sizing.overrides) }) }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="mwk-jobs">
            <h3 id="mwk-jobs">{{ t('c_personal.mwk_jobs_title') }}</h3>
            <p class="muted">{{ t('c_personal.mwk_counts', state.counts || {}) }}</p>
            <p v-if="!open" class="muted">{{ t('c_personal.mwk_no_jobs') }}</p>
            <ul v-else>
                <li v-for="j in state.jobs" :key="j.id">
                    <strong>{{ j.label }}</strong>
                    <span class="settings-pill">{{ t(`c_personal.mwk_state_${j.state}`) }}</span>
                    <span> {{ t('c_personal.mwk_steps', { done: j.progress.steps_done, total: j.progress.steps_total }) }}</span>
                    <span v-if="j.progress.elapsed_seconds !== null"> · {{ t('c_personal.mwk_elapsed', { time: dur(j.progress.elapsed_seconds) }) }}</span>
                    <span> · {{ j.progress.left_seconds === null ? t('c_personal.mwk_left_unknown') : t('c_personal.mwk_left', { time: dur(j.progress.left_seconds) }) }}</span>
                    <progress :value="j.progress.steps_done" :max="j.progress.steps_total" :aria-label="t('c_personal.mwk_steps', { done: j.progress.steps_done, total: j.progress.steps_total })" />
                </li>
            </ul>
        </section>
    </NodeFrame>
</template>

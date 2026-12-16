<script setup>
/**
 * Setup flow wave V1 (W-0775, design step R10): 'Run this stage again' for a step that has no page
 * of its own yet (App\Http\Controllers\Setup\StageController).
 *
 * It shows the title and the text of the step, its state, and for a step set once its value and
 * the line that it cannot change here. A long task shows 'Resume' or 'Check for newer data' as a
 * link to the page that owns the task; this page never starts a task. An offered or deeper step
 * can be skipped, put off or opened again here.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    step: { type: Object, required: true },
    mark_url: { type: String, required: true },
    next_url: { type: String, default: '/workspace' },
    back_url: { type: String, default: '/workspace' },
    done_url: { type: String, default: '/workspace' },
});

const { t } = useI18n();

const STATE_KEYS = {
    done: 'c_setupcard.state_done',
    skipped: 'c_setupcard.state_skipped',
    parked: 'c_setupcard.state_parked',
    running: 'c_setupcard.state_running',
    not_started: 'c_setupcard.state_not_started',
};

const slug = computed(() => String(props.step.id).replace('.', '_'));
const title = computed(() => t('c_setupflow.' + slug.value + '_title'));
const sees = computed(() => t('c_setupflow.' + slug.value + '_sees'));
const stage = computed(() => t('c_setupflow.stage_' + props.step.stage));
const stateText = computed(() => t(STATE_KEYS[props.step.state] ?? STATE_KEYS.not_started));
const isLong = computed(() => props.step.repeat === 'long');
const isOnce = computed(() => props.step.repeat === 'once');
const resumes = computed(() => props.step.state === 'parked' || props.step.state === 'running');
const canMark = computed(() => !!props.step.markable && !props.step.locked);

const busy = ref(false);
const message = ref('');

async function mark(state) {
    busy.value = true;
    message.value = '';
    try {
        const res = await csrfFetch(props.mark_url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ state }),
        }, t);
        message.value = res.ok ? t('c_setupcard.stage_saved') : t('c_setupcard.stage_not_saved');
        if (res.ok) router.reload({ only: ['step'] });
    } catch {
        message.value = t('c_setupcard.stage_not_saved');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PageScaffold :title="title">
        <template #intro>{{ stage }}</template>

        <section class="app-setting-card stage-card" :data-step="step.id" :data-state="step.state">
            <p>{{ sees }}</p>
            <p><strong>{{ t('c_setupcard.stage_state', { state: stateText }) }}</strong></p>

            <template v-if="isOnce">
                <p v-if="step.summary">{{ t('c_setupcard.stage_value', { value: step.summary }) }}</p>
                <p v-if="step.locked" data-set-once>{{ t('c_setupcard.stage_set_once') }}</p>
            </template>

            <template v-if="isLong">
                <p v-if="step.task_url">
                    <Link v-if="resumes" :href="step.task_url" class="btn btn--primary">{{ t('c_setupcard.stage_resume') }}</Link>
                    <Link v-else-if="step.state === 'done'" :href="step.task_url" class="btn btn--secondary">{{ t('c_setupcard.stage_check_newer') }}</Link>
                </p>
                <p v-else class="muted">{{ t('c_setupcard.stage_task_no_page') }}</p>
            </template>
            <p v-else class="muted">{{ t('c_setupcard.stage_no_page') }}</p>

            <p v-if="canMark" class="stage-marks">
                <template v-if="step.state === 'not_started'">
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="mark('skipped')">{{ t('c_setupcard.card_skip') }}</button>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="mark('parked')">{{ t('c_setupcard.card_park') }}</button>
                </template>
                <button v-else-if="step.state === 'skipped' || step.state === 'parked'" type="button" class="btn btn--secondary" :disabled="busy" @click="mark('not_started')">{{ t('c_setupcard.card_undo') }}</button>
            </p>
            <p v-if="message" role="status">{{ message }}</p>
        </section>

        <nav class="stage-nav">
            <Link :href="back_url" class="btn btn--ghost">{{ t('c_setupcard.stage_back') }}</Link>
            <Link :href="next_url" class="btn btn--primary">{{ next_url === done_url ? t('c_setupcard.stage_home') : t('c_setupcard.stage_next') }}</Link>
        </nav>
    </PageScaffold>
</template>

<style scoped>
.stage-card { display: grid; gap: 0.5rem; }
.stage-marks, .stage-nav { display: flex; flex-wrap: wrap; gap: 0.5rem; }
</style>

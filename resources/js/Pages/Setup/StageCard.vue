<script setup>
/**
 * Setup flow wave V1 (W-0775, design step R10): 'Run this stage again' for a step that has no page
 * of its own yet (App\Http\Controllers\Setup\StageController).
 *
 * It shows the title and the text of the step, its state, and for a step set once its value and
 * the line that it cannot change here, with a link to the page that owns it (step.owner_url). A
 * step that runs now shows 'Resume' as a link to the page that owns the task (step.task_url,
 * /setup/walk/<step>), whatever its repeat rule. A long task that is done shows 'Check for newer
 * data'. This page never starts a task. An offered or deeper step can be skipped, put off or
 * opened again here.
 *
 * With the prop `overview` (GET /setup/stage/all, design S9.12) the page shows every stage and
 * every step with its state, through the Finish setting up card in its `all` form.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import FinishCard from '@/Components/Setup/FinishCard.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    /** One step. Null on the overview. */
    step: { type: Object, default: null },
    /** The overview: the answer of GET /api/setup/steps. Null on a step page. */
    overview: { type: Object, default: null },
    mark_url: { type: String, default: '' },
    next_url: { type: String, default: '/setup/stage/all' },
    back_url: { type: String, default: '/setup/stage/all' },
    done_url: { type: String, default: '/workspace' },
    overview_url: { type: String, default: '/setup/stage/all' },
});

const { t } = useI18n();

const STATE_KEYS = {
    done: 'c_setupcard.state_done',
    skipped: 'c_setupcard.state_skipped',
    parked: 'c_setupcard.state_parked',
    running: 'c_setupcard.state_running',
    not_started: 'c_setupcard.state_not_started',
};

const one = computed(() => props.step ?? {});
const slug = computed(() => String(one.value.id ?? '').replace('.', '_'));
const title = computed(() => (props.step ? t('c_setupflow.' + slug.value + '_title') : t('c_setupcard.tile_setup')));
const sees = computed(() => t('c_setupflow.' + slug.value + '_sees'));
const stage = computed(() => (props.step ? t('c_setupflow.stage_' + one.value.stage) : ''));
const stateText = computed(() => t(STATE_KEYS[one.value.state] ?? STATE_KEYS.not_started));
const isLong = computed(() => one.value.repeat === 'long');
const isOnce = computed(() => one.value.repeat === 'once');
const resumes = computed(() => one.value.state === 'parked' || one.value.state === 'running');
/* A task that runs now: Resume opens the page that owns it, for any repeat rule. */
const resumeRunning = computed(() => !isLong.value && one.value.state === 'running' && !!one.value.task_url);
/* A step set once that is done: a link to the page that holds its value. */
const ownerLink = computed(() => (one.value.locked && one.value.owner_url ? one.value.owner_url : null));
const canMark = computed(() => !!one.value.markable && !one.value.locked);
/* The line for a step with no page of its own. A locked step says nothing more: the set-once
   line covers it. A step that cannot be skipped never offers to skip. */
const noPageKey = computed(() => {
    if (one.value.locked || resumeRunning.value) return '';
    return canMark.value ? 'c_setupcard.stage_no_page' : 'c_setupcard.stage_no_page_later';
});
const nextLabel = computed(() => {
    if (props.next_url === props.overview_url) return t('c_setupcard.stage_all');
    if (props.next_url === props.done_url) return t('c_setupcard.stage_home');
    return t('c_setupcard.stage_next');
});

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

        <FinishCard v-if="overview" :data="overview" all />

        <section v-else class="app-setting-card stage-card" :data-step="step.id" :data-state="step.state">
            <p>{{ sees }}</p>
            <p><strong>{{ t('c_setupcard.stage_state', { state: stateText }) }}</strong></p>

            <template v-if="isOnce">
                <p v-if="step.summary">{{ t('c_setupcard.stage_value', { value: step.summary }) }}</p>
                <p v-if="step.locked" data-set-once>{{ t('c_setupcard.stage_set_once') }}</p>
                <p v-if="ownerLink"><Link :href="ownerLink" class="btn btn--secondary" data-owner-link>{{ t('c_setupcard.stage_open_owner') }}</Link></p>
            </template>

            <p v-if="resumeRunning"><Link :href="step.task_url" class="btn btn--primary" data-resume>{{ t('c_setupcard.stage_resume') }}</Link></p>

            <template v-if="isLong">
                <p v-if="step.task_url">
                    <Link v-if="resumes" :href="step.task_url" class="btn btn--primary" data-resume>{{ t('c_setupcard.stage_resume') }}</Link>
                    <Link v-else-if="step.state === 'done'" :href="step.task_url" class="btn btn--secondary">{{ t('c_setupcard.stage_check_newer') }}</Link>
                </p>
                <p v-else class="muted">{{ t('c_setupcard.stage_task_no_page') }}</p>
            </template>
            <p v-else-if="noPageKey" class="muted" data-no-page>{{ t(noPageKey) }}</p>

            <p v-if="canMark" class="stage-marks">
                <template v-if="step.state === 'not_started'">
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="mark('skipped')">{{ t('c_setupcard.card_skip') }}</button>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="mark('parked')">{{ t('c_setupcard.card_park') }}</button>
                </template>
                <button v-else-if="step.state === 'skipped' || step.state === 'parked'" type="button" class="btn btn--secondary" :disabled="busy" @click="mark('not_started')">{{ t('c_setupcard.card_undo') }}</button>
            </p>
            <p v-if="message" role="status">{{ message }}</p>
        </section>

        <nav v-if="!overview" class="stage-nav">
            <Link :href="back_url" class="btn btn--ghost">{{ t('c_setupcard.stage_back') }}</Link>
            <Link :href="next_url" class="btn btn--primary">{{ nextLabel }}</Link>
        </nav>
        <nav v-else class="stage-nav">
            <Link :href="done_url" class="btn btn--ghost">{{ t('c_setupcard.stage_home') }}</Link>
        </nav>
    </PageScaffold>
</template>

<style scoped>
.stage-card { display: grid; gap: 0.5rem; }
.stage-marks, .stage-nav { display: flex; flex-wrap: wrap; gap: 0.5rem; }
</style>

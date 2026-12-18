<script setup>
/**
 * Setup flow wave V1 (W-0774, design steps S1.4, R9 and S9.12): the Finish setting up card.
 *
 * It takes the answer of GET /api/setup/steps as the prop `data`. When the prop is absent it
 * fetches that address itself. Each stage shows its state, 'Continue' (the first step not done)
 * and 'Run this stage again'. Skipped and parked steps stay listed. An offered or deeper step that
 * is not started has Skip and Not now. The card hides when every step is done or skipped.
 * With the prop `all` (the overview page /setup/stage/all, design S9.12) the card always shows
 * and lists every step, done steps included, so any step can be opened again.
 * The server decides which rows a person sees: the owner gets the box rows and own rows, any other
 * person own rows only.
 * The Downloads card (design S4.3) shows inside this card for a person whose rows hold the
 * downloads step, and only while a download is listed.
 *
 * Lane F1 (the one frame, design public/design/frame): the stages are cards with a progress bar,
 * a state chip and Continue. The steps of a stage sit in a fold of the card, open on the stage
 * that is next. The card as a whole shows the share of steps that are closed.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import CheckInDaysRow from '@/Components/Setup/CheckInDaysRow.vue'; // lane stage8: S8.4 check-in days
import WalletDaysRow from '@/Components/Setup/WalletDaysRow.vue'; // lane personal: S8.4a wallet days left
import DownloadsCard from '@/Components/Setup/DownloadsCard.vue'; // lane data: S4.3 the long tasks

const props = defineProps({
    /** The answer of GET /api/setup/steps. Null: the card fetches it. */
    data: { type: Object, default: null },
    /** The overview: always show, list every step. */
    all: { type: Boolean, default: false },
});

const { t } = useI18n();

const STATE_KEYS = {
    done: 'c_setupcard.state_done',
    skipped: 'c_setupcard.state_skipped',
    parked: 'c_setupcard.state_parked',
    running: 'c_setupcard.state_running',
    not_started: 'c_setupcard.state_not_started',
};
const stateText = (state) => t(STATE_KEYS[state] ?? STATE_KEYS.not_started);
const stageTitle = (id) => t('c_setupflow.stage_' + id);
const stepTitle = (id) => t('c_setupflow.' + String(id).replace('.', '_') + '_title');

const answer = ref(props.data);
const failed = ref(false);
const busy = ref('');

watch(() => props.data, (value) => { if (value) answer.value = value; });

async function load() {
    try {
        const res = await fetch('/api/setup/steps', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error(String(res.status));
        answer.value = await res.json();
        failed.value = false;
    } catch {
        failed.value = true;
    }
}

onMounted(() => { if (!props.data) load(); });

const closed = (state) => state === 'done' || state === 'skipped';
const stages = computed(() => (answer.value?.built ? answer.value.stages ?? [] : []));
/* The card shows while any step is not done and not skipped. */
const open = computed(() => (props.all
    ? stages.value.length > 0
    : stages.value.some((stage) => (stage.steps ?? []).some((step) => !closed(step.state)))));
/* The steps a stage lists: every step that is not done. Skipped and parked steps stay listed.
   The overview lists every step. */
const listed = (stage) => (stage.steps ?? []).filter((step) => props.all || step.state !== 'done');
/* The downloads step is a box row: the server lists it for the owner of a box with the community part. */
const showsDownloads = computed(() => stages.value.some((stage) => (stage.steps ?? []).some((step) => step.id === 'S4.3')));
const markable = (step) => step.state === 'not_started' && (step.kind === 'offered' || step.kind === 'deeper');
/* Progress: the share of closed steps (done or skipped), for a stage and for the whole card. */
const progressOf = (steps) => {
    const total = (steps ?? []).length;
    const closedCount = (steps ?? []).filter((step) => closed(step.state)).length;
    return { closed: closedCount, total, pct: total ? Math.round((closedCount / total) * 100) : 0 };
};
/* Lane F2: the box half and the person half, each named once, from the server count (answer.progress). */
const halves = computed(() => {
    const p = answer.value?.progress ?? {};
    const out = [];
    if (p.box?.total) out.push({ key: 'box', name: t('c_frame.pg_box_setup'), ...p.box });
    if (p.person?.total) out.push({ key: 'person', name: t('c_frame.setup_you_name'), ...p.person });
    return out;
});
/* The next stage: the first that is not done. Its fold of steps is open. */
const nextStage = computed(() => stages.value.find((stage) => stage.state !== 'done')?.id ?? null);
const STATE_TONE = { done: 'ok', running: 'info', parked: 'warn', skipped: 'muted', not_started: 'muted' };

async function mark(step, state) {
    busy.value = step.id;
    try {
        const res = await csrfFetch('/api/setup/steps/' + encodeURIComponent(step.id) + '/state', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ state }),
        }, t);
        if (res.ok) await load();
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <section v-if="open" class="app-setting-card finish-card" aria-labelledby="finish-card-title" data-finish-card>
        <h2 id="finish-card-title">{{ all ? t('c_setupcard.tile_setup') : t('c_setupcard.card_title') }}</h2>
        <p>{{ all ? t('c_setupcard.overview_intro') : t('c_setupcard.card_intro') }}</p>
        <p v-if="answer.continue"><Link :href="answer.continue" class="btn btn--primary">{{ t('c_setupcard.card_continue') }}</Link></p>
        <CheckInDaysRow />
        <WalletDaysRow />
        <DownloadsCard v-if="showsDownloads" quiet />
        <!-- Lane F2: the one count of setup progress (SetupProgress::tally), the box half and the person half.
             The This box home shows the same box count, so the two never disagree. -->
        <div v-for="half in halves" :key="half.key" class="finish-progress" :data-half="half.key">
            <span class="finish-progress-name">{{ half.name }}</span>
            <div class="frame-bar" :class="{ 'frame-bar--ok': half.done }" role="progressbar" aria-valuemin="0" :aria-valuemax="half.total"
                 :aria-valuenow="half.closed" :aria-label="half.name + ': ' + t('c_frame.setup_count', { done: half.closed, total: half.total })">
                <span :style="{ inlineSize: (half.total ? Math.round((half.closed / half.total) * 100) : 0) + '%' }"></span>
            </div>
            <span class="finish-progress-text">{{ t('c_frame.setup_count', { done: half.closed, total: half.total }) }}</span>
        </div>
        <ol class="finish-stages fc-stages" :aria-label="t('c_setupcard.card_stages')">
            <li v-for="stage in stages" :key="stage.id" class="finish-stage fc-stage-card" :class="{ 'is-now': stage.id === nextStage }" :data-stage="stage.id" :data-state="stage.state">
                <div class="finish-stage-head fc-stage-top">
                    <strong class="fc-stage-name">{{ stageTitle(stage.id) }}</strong>
                    <span class="finish-pill frame-chip" :class="['finish-pill--' + stage.state, 'frame-chip--' + (STATE_TONE[stage.state] ?? 'muted')]">{{ stateText(stage.state) }}</span>
                </div>
                <div class="frame-bar" :class="{ 'frame-bar--ok': progressOf(stage.steps).pct === 100 }" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                     :aria-valuenow="progressOf(stage.steps).pct" :aria-label="t('c_setupcard.card_progress', { done: progressOf(stage.steps).closed, total: progressOf(stage.steps).total })">
                    <span :style="{ inlineSize: progressOf(stage.steps).pct + '%' }"></span>
                </div>
                <div class="frame-card-foot">
                    <Link v-if="stage.continue" :href="stage.continue" class="btn btn--primary btn--sm">{{ t('c_setupcard.card_continue') }}</Link>
                    <Link :href="stage.href" class="btn btn--ghost btn--sm">{{ t('c_setupcard.card_again') }}</Link>
                </div>
                <details v-if="listed(stage).length" :open="stage.id === nextStage || all">
                    <summary>{{ t('c_setupcard.card_steps', { n: listed(stage).length }) }}</summary>
                    <ul class="finish-steps">
                        <li v-for="step in listed(stage)" :key="step.id" :data-step="step.id" :data-state="step.state">
                            <Link :href="step.href">{{ stepTitle(step.id) }}</Link>
                            <span class="finish-pill frame-chip" :class="['finish-pill--' + step.state, 'frame-chip--' + (STATE_TONE[step.state] ?? 'muted')]">{{ stateText(step.state) }}</span>
                            <template v-if="markable(step)">
                                <button type="button" class="btn btn--ghost btn--sm" :disabled="busy === step.id" @click="mark(step, 'skipped')">{{ t('c_setupcard.card_skip') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" :disabled="busy === step.id" @click="mark(step, 'parked')">{{ t('c_setupcard.card_park') }}</button>
                            </template>
                        </li>
                    </ul>
                </details>
            </li>
        </ol>
    </section>
    <p v-else-if="failed" class="muted" role="status">{{ t('c_setupcard.card_error') }}</p>
</template>

<style scoped>
.finish-card { display: grid; gap: 0.75rem; }
.finish-progress { display: flex; align-items: center; gap: 0.75rem; }
.finish-progress .frame-bar { flex: 1; }
.finish-progress-name { font-weight: 600; min-inline-size: 6rem; }
.finish-progress-text { font-size: var(--text-sm); color: var(--gov-fg-muted); white-space: nowrap; }
.finish-steps { display: grid; gap: 0.35rem; margin: 0.35rem 0 0; padding-inline-start: 0; list-style: none; }
.finish-steps li { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
</style>

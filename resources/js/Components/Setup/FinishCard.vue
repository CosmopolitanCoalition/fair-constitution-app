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
        <ol class="finish-stages" :aria-label="t('c_setupcard.card_stages')">
            <li v-for="stage in stages" :key="stage.id" class="finish-stage" :data-stage="stage.id" :data-state="stage.state">
                <div class="finish-stage-head">
                    <strong>{{ stageTitle(stage.id) }}</strong>
                    <span class="finish-pill" :class="'finish-pill--' + stage.state">{{ stateText(stage.state) }}</span>
                    <Link v-if="stage.continue" :href="stage.continue" class="btn btn--secondary btn--sm">{{ t('c_setupcard.card_continue') }}</Link>
                    <Link :href="stage.href" class="btn btn--ghost btn--sm">{{ t('c_setupcard.card_again') }}</Link>
                </div>
                <ul v-if="listed(stage).length" class="finish-steps">
                    <li v-for="step in listed(stage)" :key="step.id" :data-step="step.id" :data-state="step.state">
                        <Link :href="step.href">{{ stepTitle(step.id) }}</Link>
                        <span class="finish-pill" :class="'finish-pill--' + step.state">{{ stateText(step.state) }}</span>
                        <template v-if="markable(step)">
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="busy === step.id" @click="mark(step, 'skipped')">{{ t('c_setupcard.card_skip') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="busy === step.id" @click="mark(step, 'parked')">{{ t('c_setupcard.card_park') }}</button>
                        </template>
                    </li>
                </ul>
            </li>
        </ol>
    </section>
    <p v-else-if="failed" class="muted" role="status">{{ t('c_setupcard.card_error') }}</p>
</template>

<style scoped>
.finish-card { display: grid; gap: 0.75rem; }
.finish-stages { display: grid; gap: 0.75rem; padding: 0; list-style: none; }
.finish-stage-head { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
.finish-steps { display: grid; gap: 0.35rem; margin: 0.35rem 0 0; padding-inline-start: 1.25rem; }
.finish-steps li { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
.finish-pill { border: 1px solid var(--gov-border, currentColor); border-radius: 999px; padding: 0 0.5rem; font-size: 0.85rem; }
.finish-pill--done { border-color: var(--gov-success, currentColor); }
</style>

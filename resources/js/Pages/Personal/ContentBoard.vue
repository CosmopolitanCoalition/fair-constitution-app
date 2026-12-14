<script setup>
/**
 * Lane content-board (W-0639). The content board.
 *
 * One board per owner: you, or an organization you belong to. Each project is a card in the
 * column of its stage: recording, cut, captions, translated, published. A card shows the job in
 * progress and its step count. The board loads again when a project changes on any screen
 * (the change feed). On a phone the columns stack. On a TV the arrow keys move between cards
 * through the shared TV input of the app shell.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Field from '@/Components/Ui/Field.vue';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import { mwkDuration } from '@/lib/mediaWorker';
import { CBD_FEED_KIND, cbdColumns, cbdCount, cbdDataUrl, cbdJobOpen } from '@/lib/contentBoard.js';

const props = defineProps({ board: Object, owners: Array });
const { t } = useI18n();
const board = ref(props.board || {});
const owner = ref(props.board?.owner || 'me');
const error = ref('');
let loading = 0;

const columns = computed(() => cbdColumns(board.value));
const total = computed(() => cbdCount(board.value));
const ownerChoices = computed(() => (props.owners || []).map(o => ({
    value: o.owner,
    label: o.owner === 'me' ? t('c_personal.cbd_owner_me') : o.name,
})));
const isMine = computed(() => board.value.owner === 'me' || !board.value.owner_name);
const boardName = computed(() => (isMine.value ? t('c_personal.cbd_owner_me') : board.value.owner_name));
const dur = s => mwkDuration(t, s);

async function load() {
    const mine = ++loading;
    try {
        const r = await fetch(cbdDataUrl(owner.value), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.cbd_load_failed'));
        // A newer load wins over an older one that answers late.
        if (mine === loading) { board.value = j.board || {}; error.value = ''; }
    } catch (e) {
        if (mine === loading) error.value = e.message || t('c_personal.cbd_load_failed');
    }
}

function chooseOwner() {
    if (typeof window !== 'undefined' && window.history?.replaceState) {
        const q = owner.value && owner.value !== 'me' ? `?owner=${encodeURIComponent(owner.value)}` : '';
        window.history.replaceState(window.history.state, '', `/workspace/content/board${q}`);
    }
    load();
}

// A project that changed on any screen loads the board again.
useChangeFeed([CBD_FEED_KIND], () => load());
</script>

<template>
    <PageScaffold :title="t('c_personal.cbd_title')">
        <template #intro>{{ t('c_personal.cbd_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="board.ready === false" role="status" class="settings-notice">{{ t('c_personal.cbd_not_ready') }}</p>

        <div class="cbd-bar">
            <Field v-if="ownerChoices.length > 1" :label="t('c_personal.cbd_owner')">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="owner" class="field-input" :aria-describedby="describedBy" @change="chooseOwner">
                        <option v-for="o in ownerChoices" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                </template>
            </Field>
            <p class="muted" role="status">{{ isMine ? t('c_personal.cbd_summary_me', { n: total }) : t('c_personal.cbd_summary', { name: boardName, n: total }) }}</p>
            <Link href="/workspace/content" class="cbd-link">{{ t('c_personal.cbd_all_projects') }}</Link>
        </div>
        <p v-if="board.truncated" class="muted">{{ t('c_personal.cbd_truncated') }}</p>
        <p v-if="board.can_manage === false" class="muted">{{ t('c_personal.cbd_read_only') }}</p>

        <div class="cbd-board">
            <section v-for="col in columns" :key="col.stage" class="cbd-col" :aria-labelledby="`cbd-col-${col.stage}`">
                <h3 :id="`cbd-col-${col.stage}`" class="cbd-col-title">
                    {{ t(`c_personal.cbd_stage_${col.stage}`) }}
                    <span class="cbd-count">{{ col.cards.length }}</span>
                </h3>
                <p v-if="!col.cards.length" class="muted cbd-empty">{{ t('c_personal.cbd_column_empty') }}</p>
                <ul v-else class="cbd-cards">
                    <li v-for="card in col.cards" :key="card.id">
                        <Link :href="`/workspace/content/${card.id}`" class="cbd-card">
                            <span class="cbd-card-name">{{ card.name }}</span>
                            <span class="muted">{{ t('c_personal.cbd_items', { n: card.items }) }}</span>
                            <span v-if="card.job" class="cbd-job" :class="`cbd-job--${card.job.state}`">
                                <span>{{ card.job.label }}: {{ t(`c_personal.mwk_state_${card.job.state}`) }}</span>
                                <template v-if="cbdJobOpen(card)">
                                    <span>{{ t('c_personal.mwk_steps', { done: card.job.progress.steps_done, total: card.job.progress.steps_total }) }}</span>
                                    <progress :value="card.job.progress.steps_done" :max="card.job.progress.steps_total" aria-hidden="true" />
                                    <span class="muted">{{ card.job.progress.left_seconds === null ? t('c_personal.mwk_left_unknown') : t('c_personal.mwk_left', { time: dur(card.job.progress.left_seconds) }) }}</span>
                                </template>
                                <span v-else-if="card.job.state === 'failed'" class="muted">{{ card.job.error || t('c_personal.cbd_job_failed') }}</span>
                            </span>
                            <span v-else class="muted">{{ t('c_personal.cbd_no_job') }}</span>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </PageScaffold>
</template>

<style scoped>
.cbd-bar { display: flex; flex-wrap: wrap; gap: 0.75rem 1.5rem; align-items: end; margin-bottom: 1rem; }
.cbd-board { display: grid; grid-template-columns: repeat(5, minmax(13rem, 1fr)); gap: 1rem; overflow-x: auto; align-items: start; }
.cbd-col { background: var(--surface-2, rgba(127, 127, 127, 0.08)); border-radius: 0.5rem; padding: 0.75rem; min-width: 0; }
.cbd-col-title { display: flex; justify-content: space-between; align-items: center; margin: 0 0 0.5rem; font-size: 1rem; }
.cbd-count { font-weight: normal; opacity: 0.75; }
.cbd-cards { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.5rem; }
.cbd-card { display: grid; gap: 0.25rem; padding: 0.6rem 0.75rem; border-radius: 0.4rem; text-decoration: none; color: inherit;
    background: var(--surface-1, rgba(127, 127, 127, 0.12)); border: 2px solid transparent; }
.cbd-card:hover { border-color: var(--accent, currentColor); }
.cbd-card:focus-visible, .cbd-card:focus { outline: 3px solid var(--accent, currentColor); outline-offset: 2px; }
.cbd-card-name { font-weight: 600; overflow-wrap: anywhere; }
.cbd-job { display: grid; gap: 0.2rem; font-size: 0.9em; }
.cbd-job progress { width: 100%; }
.cbd-job--failed { color: var(--danger, inherit); }
.cbd-empty { margin: 0; }
/* A phone stacks the columns, one under the other. */
[data-device='phone'] .cbd-board { grid-template-columns: minmax(0, 1fr); overflow-x: visible; }
@media (max-width: 600px) { .cbd-board { grid-template-columns: minmax(0, 1fr); overflow-x: visible; } }
/* A TV is read from across the room: larger text and a strong mark on the card that has the focus. */
[data-device='tv'] .cbd-board { font-size: 1.3rem; gap: 1.5rem; }
[data-device='tv'] .cbd-card { padding: 1rem 1.2rem; }
[data-device='tv'] .cbd-card:focus { outline-width: 5px; transform: scale(1.03); }
</style>

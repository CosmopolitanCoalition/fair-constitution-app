<script setup>
/**
 * Lane content-board (W-0639). The content board.
 *
 * One board per owner: you, or an organization you belong to. Each project is a card in the
 * column of its stage: recording, cut, captions, translated, published. The stage follows the
 * items of the project, so a card moves by itself when an item is added. There is nothing to drag.
 * A card shows the job in progress with a state chip (a mark and a word) and its step count.
 * The board loads again when a project changes on any screen (the change feed). The columns wrap
 * to the width of the screen and stack into one column on a phone. On a TV the arrow keys move
 * between cards through the shared TV input of the app shell.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import { mwkDuration } from '@/lib/mediaWorker';
import { jobChip } from '@/lib/contentJobs.js';
import { CBD_FEED_KIND, cbdColumns, cbdCount, cbdDataUrl, cbdJobOpen } from '@/lib/contentBoard.js';

const props = defineProps({ board: Object, owners: Array });
const { t } = useI18n();
const board = ref(props.board || {});
const owner = ref(props.board?.owner || 'me');
const error = ref('');
let loading = 0;

const STAGE_ICONS = { recording: 'mic', cut: 'film', captions: 'file-text', translated: 'languages', published: 'globe' };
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
    <MePage page="workspace-content-board" :title="t('c_personal.cbd_title')">
        <template #intro>{{ t('c_personal.cbd_intro') }}</template>
        <template #actions>
            <Link href="/workspace/content" class="btn btn--ghost btn--sm"><Icon name="list-checks" size="sm" />{{ t('c_personal.cbd_all_projects') }}</Link>
        </template>
        <template v-if="ownerChoices.length > 1" #tabs>
            <Field :label="t('c_personal.cbd_owner')">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="owner" class="select" :aria-describedby="describedBy" @change="chooseOwner">
                        <option v-for="o in ownerChoices" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                </template>
            </Field>
        </template>

        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="board.ready === false" role="status" class="frame-notice"><Icon name="info" size="sm" />{{ t('c_personal.cbd_not_ready') }}</p>

        <div class="cbd-facts">
            <p class="cbd-summary" role="status">{{ isMine ? t('c_personal.cbd_summary_me', { n: total }) : t('c_personal.cbd_summary', { name: boardName, n: total }) }}</p>
            <p class="frame-row-s">{{ t('c_me_content.cbd_moves_itself') }}</p>
            <p v-if="board.truncated" class="frame-row-s">{{ t('c_personal.cbd_truncated') }}</p>
            <p v-if="board.can_manage === false" class="cbd-readonly"><span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_me_content.read_only') }}</span> {{ t('c_personal.cbd_read_only') }}</p>
        </div>

        <section v-if="board.ready !== false && !total" class="frame-card" aria-labelledby="cbd-empty">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="cbd-empty">{{ t('c_personal.cbd_title') }}</h2></div>
            <EmptyState icon="film" :title="t('c_me_content.cbd_empty_title')" :body="t('c_me_content.cbd_empty_body')">
                <Link href="/workspace/content#mwk-new" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_me_content.projects_new') }}</Link>
            </EmptyState>
        </section>

        <div v-else-if="total" class="cbd-board">
            <section v-for="col in columns" :key="col.stage" class="frame-card cbd-col" :aria-labelledby="`cbd-col-${col.stage}`">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="STAGE_ICONS[col.stage] || 'file-text'" size="sm" /></span>
                    <h2 :id="`cbd-col-${col.stage}`">{{ t(`c_personal.cbd_stage_${col.stage}`) }}</h2>
                    <span class="frame-chip frame-chip--muted">{{ t('c_me_content.cbd_count', { n: col.cards.length }) }}</span>
                </div>
                <p v-if="!col.cards.length" class="frame-row-s cbd-empty">{{ t('c_personal.cbd_column_empty') }}</p>
                <ul v-else class="cbd-cards">
                    <li v-for="card in col.cards" :key="card.id">
                        <Link :href="`/workspace/content/${card.id}`" class="cbd-card">
                            <span class="frame-row-t">{{ card.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.cbd_items', { n: card.items }) }}</span>
                            <span v-if="card.job" class="cbd-job">
                                <span class="cbd-job-line">
                                    <span :class="jobChip(card.job.state).cls"><Icon :name="jobChip(card.job.state).icon" size="sm" />{{ t(`c_personal.mwk_state_${card.job.state}`) }}</span>
                                    <span class="cbd-job-label">{{ card.job.label }}</span>
                                </span>
                                <template v-if="cbdJobOpen(card)">
                                    <span class="frame-row-s">{{ t('c_personal.mwk_steps', { done: card.job.progress.steps_done, total: card.job.progress.steps_total }) }}</span>
                                    <progress :value="card.job.progress.steps_done" :max="card.job.progress.steps_total" aria-hidden="true" />
                                    <span class="frame-row-s">{{ card.job.progress.left_seconds === null ? t('c_personal.mwk_left_unknown') : t('c_personal.mwk_left', { time: dur(card.job.progress.left_seconds) }) }}</span>
                                </template>
                                <span v-else-if="card.job.state === 'failed'" class="frame-row-s">{{ card.job.error || t('c_personal.cbd_job_failed') }}</span>
                            </span>
                            <span v-else class="frame-row-s">{{ t('c_personal.cbd_no_job') }}</span>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.cbd-facts { display: grid; gap: var(--space-1); }
.cbd-facts p { margin: 0; }
.cbd-summary { font-weight: 600; }
.cbd-readonly { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
/* The columns wrap to the width of the screen; nothing scrolls sideways. A phone gets one column. */
.cbd-board { display: grid; gap: var(--space-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); align-items: start; }
.cbd-col { padding: var(--space-3); background: var(--gov-surface-2, var(--gov-surface)); }
.cbd-col .frame-card-head h2 { font-size: var(--text-base); }
.cbd-empty { margin: 0; }
.cbd-cards { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2); }
.cbd-card { display: grid; gap: var(--space-1); padding: var(--space-3); border-radius: var(--radius-lg); text-decoration: none; color: inherit;
    background: var(--gov-surface); border: 1px solid var(--gov-border); min-block-size: var(--frame-target, 2.75rem); }
.cbd-card:hover { border-color: var(--gov-fg-muted); text-decoration: none; }
.cbd-card:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: var(--focus-ring-offset, 2px); }
.cbd-job { display: grid; gap: var(--space-1); }
.cbd-job-line { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.cbd-job-label { font-size: var(--text-sm); overflow-wrap: anywhere; }
.cbd-job progress { inline-size: 100%; }
@media (max-width: 40rem) { .cbd-board { grid-template-columns: minmax(0, 1fr); } }
/* A TV is read from across the room: wider columns and a strong mark on the card that has the focus. */
[data-screen="tv"] .cbd-board { grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); gap: var(--space-5); }
[data-screen="tv"] .cbd-card { padding: var(--space-4); }
[data-screen="tv"] .cbd-card:focus-visible { outline-width: 5px; outline-color: var(--gov-gold); }
</style>

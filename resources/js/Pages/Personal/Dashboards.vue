<script setup>
/**
 * Work row W-0557: the dashboards of the person. Four cards: the day (the local calendar), the tasks,
 * the routines and the community. Every figure comes from the records this node keeps and opens the
 * page that holds those records. The page asks for its values again while it is open.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { boardView } from '@/lib/dashboards.js';
import { nextPollDelay } from '@/lib/pollBackoff';
import { parseTs } from '@/lib/workspaceApi';
import { pageHref } from '@/registry/surfaces.js';

const props = defineProps({
    /** The dashboards of the person, from App\Services\Home\Dashboards. */
    dashboards: { type: Array, default: () => [] },
});

const { t, locale } = useI18n();
const when = v => parseTs(v).toLocaleString(locale.value, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
const boards = computed(() => props.dashboards.map((board) => boardView(board, pageHref)).filter(Boolean));

/* A row of the community card says what is open in the words of the home page. */
function rowTitle(board, row) {
    if (board.id !== 'community') return row.title;
    if (row.type === 'election') return row.phase === 'ranked_open' ? t('c_personal.ohm_vote_ranked') : t('c_personal.ohm_vote_approval');
    return t('c_personal.ohm_petition', { title: row.title });
}
function rowNote(board, row) {
    if (board.id === 'tasks') return row.note === 'late' ? t('c_personal.dsh_late') : '';
    if (board.id === 'routines') return t('c_personal.dsh_run_' + row.noteKey);
    return row.note;
}

const BASE_MS = 60000;
let timer = null, wait = BASE_MS, seen = '', stopped = false;
function plan(ms) { clearTimeout(timer); if (!stopped) timer = setTimeout(ask, ms); }
function ask() {
    if (document.hidden) { plan(wait); return; }
    const started = Date.now();
    let ok = false;
    router.reload({
        only: ['dashboards'], async: true, showProgress: false, preserveScroll: true,
        onSuccess: () => { ok = true; },
        onFinish: () => {
            const next = JSON.stringify(props.dashboards);
            wait = nextPollDelay(BASE_MS, wait, { ok, changed: next !== seen, tookMs: Date.now() - started });
            seen = next;
            plan(wait);
        },
    });
}
onMounted(() => { seen = JSON.stringify(props.dashboards); plan(BASE_MS); });
onBeforeUnmount(() => { stopped = true; clearTimeout(timer); });
</script>

<template>
    <MePage page="workspace-dashboards" :title="t('c_personal.dsh_title')">
        <template #intro>{{ t('c_personal.dsh_intro') }}</template>

        <div class="frame-grid dsh">
            <FrameCard v-for="board in boards" :key="board.id" :title="t('c_personal.dsh_board_' + board.id)" :mark="board.icon" :space="board.space"
                :more="board.href" :more-label="t('c_frame.open')" :data-dashboard="board.id">
                <p v-if="board.id === 'community' && board.place" class="muted">{{ t('c_personal.ohm_place', { place: board.place }) }}</p>
                <ul class="dsh-figures">
                    <li v-for="f in board.figures" :key="f.key">
                        <Link :href="f.href" class="dsh-figure" :class="{ 'dsh-figure--warn': f.warn }">
                            <span class="dsh-n">{{ f.n }}</span>
                            <span class="dsh-l"><Icon v-if="f.warn" name="alert-triangle" size="sm" />{{ t('c_personal.dsh_fig_' + f.key) }}</span>
                        </Link>
                    </li>
                </ul>
                <ul v-if="board.rows.length" class="frame-list">
                    <li v-for="row in board.rows" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ rowTitle(board, row) }}</span>
                            <span v-if="row.at || rowNote(board, row)" class="frame-row-s">
                                <template v-if="row.at">{{ when(row.at) }}</template><template v-if="row.at && rowNote(board, row)"> · </template>{{ rowNote(board, row) }}
                            </span>
                        </span>
                        <Link v-if="row.href" :href="row.href" class="frame-chip frame-chip--info"><Icon name="arrow-right" size="sm" />{{ t('c_frame.open') }}</Link>
                    </li>
                </ul>
                <EmptyState v-else icon="check" :title="t('c_personal.dsh_empty_' + board.id)" />
            </FrameCard>
        </div>
    </MePage>
</template>

<style scoped>
.dsh-figures { display: grid; grid-template-columns: repeat(auto-fit, minmax(7rem, 1fr)); gap: var(--space-3); margin: 0 0 var(--space-3); padding: 0; list-style: none; }
.dsh-figure { display: grid; gap: var(--space-1); min-block-size: var(--frame-target, 3rem); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-md, 0.5rem); color: inherit; text-decoration: none; }
.dsh-figure:hover, .dsh-figure:focus-visible { border-color: currentColor; }
.dsh-figure--warn { border-width: 2px; }
.dsh-n { font-size: var(--text-2xl, 1.75rem); font-weight: 700; line-height: 1.1; }
.dsh-l { display: inline-flex; align-items: center; gap: var(--space-1); font-size: var(--text-sm); }
</style>

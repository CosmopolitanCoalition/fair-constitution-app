<script setup>
/**
 * One work list (W-1109): its tasks one page at a time, the blocked view, the filters, and each
 * task with its history. The server filters and pages, so a list of thousands of tasks stays fast.
 * The address keeps the open task (?task=W-12), so a link opens it.
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CarSayIt from '@/Components/Ui/CarSayIt.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ListSettings from '@/Components/WorkList/ListSettings.vue';
import TaskDetail from '@/Components/WorkList/TaskDetail.vue';
import { assistantItem } from '@/composables/useAssistant.js';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import { useSpoken } from '@/lib/spokenAct';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { SORTS, VIEWS, isFiltered, noFilters, plain, searchOf, sectionName, statusName } from '@/lib/workList.js';

const props = defineProps({ listId: { type: String, required: true } });
const { t, locale } = useI18n();
const list = ref(null), rows = ref([]), meta = ref({ total: 0, page: 1, pages: 1 });
const f = ref(noFilters()), words = ref('');
const open = ref(null), busy = ref(false), error = ref(''), notice = ref('');
const title = ref('');

const readList = async () => { list.value = (await wapi(`/projects/${props.listId}`)).data; };
let asked = 0;
async function readRows() {
    const n = ++asked;
    const out = await wapi(searchOf(props.listId, f.value));
    if (n !== asked) return; // a newer read is on the way
    rows.value = out.data; meta.value = out.meta;
}
async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const address = number => {
    const u = new URL(window.location.href);
    if (number) u.searchParams.set('task', number); else u.searchParams.delete('task');
    window.history.replaceState(window.history.state, '', u);
};
onMounted(() => run(async () => {
    await Promise.all([readList(), readRows()]);
    const wanted = new URL(usePage().url, 'http://box.invalid').searchParams.get('task');
    if (wanted) await show({ number: wanted });
}));
// A change on another screen: the rows and the counts are read again. An open form is not touched.
useChangeFeed(['task'], () => { if (!busy.value) Promise.all([readList(), readRows()]).catch(() => {}); });

const set = change => { f.value = { ...f.value, page: 1, ...change }; run(readRows); };
const turn = n => { f.value = { ...f.value, page: n }; run(readRows).then(() => nextTick(() => document.getElementById('wl-tasks')?.focus())); };
const clear = () => { words.value = ''; set({ ...noFilters(), view: f.value.view }); };

/** Opens a task by its id or its number, also when it is not on this page of the list. */
async function show(w) {
    const task = w.id ? w : (await wapi(`/tasks/${encodeURIComponent(w.number)}?project_id=${props.listId}`)).data;
    open.value = { id: task.id, number: task.number, title: task.title };
    address(task.number || task.id);
    await nextTick();
    document.querySelector('[data-wl-open]')?.scrollIntoView?.({ block: 'start' });
    document.querySelector('[data-wl-open] button')?.focus?.({ preventScroll: true });
}
function close() {
    const id = open.value?.id;
    open.value = null; address(null);
    nextTick(() => document.querySelector(`[data-wl-row="${id}"]`)?.focus());
}
const toggle = task => (open.value?.id === task.id ? close() : run(() => show(task)));
const onPage = computed(() => rows.value.some(r => r.id === open.value?.id));
const changed = e => run(async () => {
    notice.value = e.removed ? t('c_worklist.removed') : t('c_worklist.saved', { number: e.number });
    if (e.removed) close();
    await Promise.all([readList(), readRows()]);
});
const add = () => run(async () => {
    const made = (await wapi('/tasks', 'POST', { title: title.value, project_id: props.listId, ...(f.value.section ? { section: f.value.section } : {}) })).data;
    title.value = '';
    notice.value = t('c_worklist.added', { number: made.number || made.title });
    await Promise.all([readList(), readRows()]);
});
const settingsSaved = () => run(async () => { notice.value = t('c_worklist.settings_saved'); await Promise.all([readList(), readRows()]); });

const facet = k => Object.keys(list.value?.counts?.[k] || {});
const count = (k, v) => list.value?.counts?.[k]?.[v] || 0;
const day = v => parseTs(v).toLocaleDateString(locale.value, { month: 'short', day: 'numeric' });
const agents = computed(() => (list.value?.counts?.assignees || []).filter(a => a.kind === 'agent'));
const chip = r => (r.status === 'done' ? 'frame-chip--ok' : r.status === 'cancelled' ? 'frame-chip--muted' : r.state === 'doing' ? 'frame-chip--info' : '');
useSpoken('list', cmd => { const [verb, value] = cmd.split(':'); if (verb === 'filter') set({ view: value === 'done' ? 'closed' : VIEWS.includes(value) ? value : 'open' }); });
</script>

<template>
    <MePage :title="list ? list.name : t('c_worklist.title')">
        <template v-if="list" #intro>{{ t('c_worklist.found', { n: list.counts.total }, list.counts.total) }} · {{ t('c_worklist.blocked_n', { n: list.counts.blocked }) }}</template>
        <template #actions>
            <a v-if="list && list.can_change" href="#wl-add" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_worklist.add') }}</a>
            <Link href="/workspace/tasks/lists" class="btn btn--ghost btn--sm">{{ t('c_worklist.back_lists') }}</Link>
            <a :href="`/workspace/api/projects/${listId}/export`" class="btn btn--ghost btn--sm car-hide" download>{{ t('c_worklist.export') }}</a>
            <Link v-if="list && list.can_change" :href="`/workspace/tasks/import?list=${listId}`" class="btn btn--ghost btn--sm car-hide">{{ t('c_worklist.import') }}</Link>
        </template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_worklist.view')">
                <Btn v-for="v in VIEWS" :key="v" :variant="f.view === v ? 'primary' : 'secondary'" :pressed="f.view === v" @click="set({ view: v })">
                    <Icon v-if="f.view === v" name="check" size="sm" />{{ t(`c_worklist.view_${v}`) }}
                </Btn>
            </div>
        </template>

        <CarSayIt :example="t('c_me.car_ex_tasks')" />
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section v-if="list" class="frame-card car-hide" :aria-label="t('c_worklist.search')">
            <form class="wl-search" role="search" @submit.prevent="set({ q: words.trim() })">
                <Field :label="t('c_worklist.search')" :hint="t('c_worklist.search_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="words" class="field-input" type="search" maxlength="120" :aria-describedby="describedBy"></template>
                </Field>
                <Btn type="submit" variant="secondary">{{ t('c_worklist.search_do') }}</Btn>
                <Btn v-if="isFiltered(f)" variant="ghost" @click="clear">{{ t('c_worklist.clear') }}</Btn>
            </form>
            <details class="wl-filters">
                <summary>{{ t('c_worklist.filters') }}</summary>
                <div class="wl-filter-grid">
                    <Field :label="t('c_worklist.section')"><template #control="{ id }"><select :id="id" class="select" :value="f.section" @change="set({ section: $event.target.value })">
                        <option value="">{{ t('c_worklist.any') }}</option>
                        <option v-for="s in facet('section')" :key="s" :value="s">{{ sectionName(s, list.sections) }} ({{ count('section', s) }})</option>
                    </select></template></Field>
                    <Field :label="t('c_worklist.status')"><template #control="{ id }"><select :id="id" class="select" :value="f.state" @change="set({ state: $event.target.value })">
                        <option value="">{{ t('c_worklist.any') }}</option>
                        <option v-for="s in list.statuses" :key="s.key" :value="s.key">{{ statusName(t, s.key, list.statuses) }} ({{ count('state', s.key) }})</option>
                    </select></template></Field>
                    <Field v-if="facet('kind').length" :label="t('c_worklist.kind')"><template #control="{ id }"><select :id="id" class="select" :value="f.kind" @change="set({ kind: $event.target.value })">
                        <option value="">{{ t('c_worklist.any') }}</option>
                        <option v-for="k in facet('kind')" :key="k" :value="k">{{ plain(k) }} ({{ count('kind', k) }})</option>
                    </select></template></Field>
                    <Field :label="t('c_worklist.blocker')"><template #control="{ id }"><select :id="id" class="select" :value="f.blocker" @change="set({ blocker: $event.target.value })">
                        <option value="">{{ t('c_worklist.any') }}</option>
                        <option v-for="b in facet('blocker')" :key="b" :value="b">{{ b === 'none' ? t('c_worklist.bl_none') : plain(b) }} ({{ count('blocker', b) }})</option>
                    </select></template></Field>
                    <Field :label="t('c_worklist.assignee')"><template #control="{ id }"><select :id="id" class="select" :value="f.assignee" @change="set({ assignee: $event.target.value })">
                        <option value="">{{ t('c_worklist.any') }}</option>
                        <option value="none">{{ t('c_worklist.assignee_none') }}</option>
                        <option v-for="p in list.people" :key="p.id" :value="p.id">{{ p.name }}</option>
                        <option v-if="agents.length" value="agent">{{ t('c_worklist.assignee_agent') }}</option>
                        <option v-for="a in agents" :key="a.name" :value="a.name">{{ a.name }}</option>
                    </select></template></Field>
                    <Field :label="t('c_worklist.sort')"><template #control="{ id }"><select :id="id" class="select" :value="f.sort" @change="set({ sort: $event.target.value })">
                        <option v-for="s in SORTS" :key="s" :value="s">{{ t(`c_worklist.sort_${s}`) }}</option>
                    </select></template></Field>
                    <LabelFilter :model-value="f.label_id" @update:model-value="set({ label_id: $event })" />
                </div>
            </details>
        </section>

        <!-- A task that is open and not on this page of the list: a link, or a task another one waits on. -->
        <section v-if="open && list && !onPage" class="frame-card" data-wl-open aria-labelledby="wl-front">
            <div class="frame-card-head"><h2 id="wl-front">{{ open.number ? t('c_worklist.in_front', { number: open.number }) : open.title }}</h2>
                <Btn size="sm" variant="ghost" :aria-label="t('c_worklist.close_task', { title: open.number || open.title })" @click="close"><Icon name="x" size="sm" /></Btn></div>
            <p v-if="open.number && open.title">{{ open.title }}</p>
            <TaskDetail :task-id="open.id" :list="list" @changed="changed" @close="close" @go="run(() => show($event))" />
        </section>

        <section class="frame-card" aria-labelledby="wl-tasks" :aria-busy="busy ? 'true' : 'false'">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="wl-tasks" tabindex="-1">{{ t(`c_worklist.view_${f.view}`) }}</h2>
                <span class="frame-row-s" role="status">{{ t('c_worklist.found', { n: meta.total }, meta.total) }}</span></div>
            <p v-if="!list && !error" class="muted">{{ t('c_worklist.loading') }}</p>
            <EmptyState v-else-if="!rows.length && !busy" icon="list-checks" :title="t('c_worklist.empty')" :body="t('c_worklist.empty_body')" />
            <ul v-else class="frame-list">
                <li v-for="r in rows" :key="r.id" class="frame-row wl-row" :class="{ 'is-done': r.status !== 'open' }" :data-assistant-item="assistantItem('task', r.id)" :data-wl-open="open && open.id === r.id ? '' : null">
                    <button type="button" class="wl-open" :data-wl-row="r.id" :aria-expanded="open && open.id === r.id ? 'true' : 'false'"
                        :aria-label="t(open && open.id === r.id ? 'c_worklist.close_task' : 'c_worklist.open_task', { title: r.number ? `${r.number}, ${r.title}` : r.title })" @click="toggle(r)">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><bdi v-if="r.number" class="wl-n">{{ r.number }}</bdi> {{ r.title }}</span>
                            <span v-if="r.section || r.assignee || r.due_at" class="frame-row-s">
                                {{ [r.section ? sectionName(r.section, list?.sections) : '', r.assignee ? t('c_worklist.given_to', { name: r.assignee.name }) : '', r.due_at ? t('c_worklist.due', { date: day(r.due_at) }) : ''].filter(Boolean).join(' · ') }}
                            </span>
                        </span>
                    </button>
                    <span class="frame-row-end">
                        <span v-if="r.blocked" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ r.blocker ? t('c_worklist.blocked_by', { what: plain(r.blocker) }) : t('c_worklist.is_blocked') }}</span>
                        <span class="frame-chip" :class="chip(r)">{{ statusName(t, r.state, list?.statuses) }}</span>
                    </span>
                    <TaskDetail v-if="open && open.id === r.id && list" :task-id="r.id" :list="list" @changed="changed" @close="close" @go="run(() => show($event))" />
                </li>
            </ul>
            <nav v-if="meta.pages > 1" class="wl-pages" :aria-label="t('c_worklist.pages')">
                <Btn variant="secondary" :disabled="busy || meta.page <= 1" @click="turn(meta.page - 1)">{{ t('c_worklist.prev') }}</Btn>
                <span>{{ t('c_worklist.page_of', { n: meta.page, total: meta.pages }) }}</span>
                <Btn variant="secondary" :disabled="busy || meta.page >= meta.pages" @click="turn(meta.page + 1)">{{ t('c_worklist.next') }}</Btn>
            </nav>
        </section>

        <template v-if="list && list.can_change">
            <section class="frame-card car-hide" aria-labelledby="wl-add">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="wl-add">{{ t('c_worklist.add') }}</h2></div>
                <form class="me-form" @submit.prevent="add">
                    <Field :label="t('c_worklist.change_title')"><template #control="{ id }"><input :id="id" v-model="title" class="field-input" required maxlength="240"></template></Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_worklist.add_do') }}</Btn></div>
                </form>
            </section>
            <details class="frame-card car-hide wl-settings">
                <summary>{{ t('c_worklist.settings') }}</summary>
                <ListSettings :list="list" @saved="settingsSaved" />
            </details>
        </template>
    </MePage>
</template>

<style scoped>
.wl-search { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-2); }
.wl-search > .field { flex: 1 1 16rem; min-inline-size: 0; }
.wl-filters > summary, .wl-settings > summary { cursor: pointer; font-weight: 600; min-block-size: 2.75rem; align-content: center; }
.wl-filter-grid { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 14rem), 1fr)); align-items: end; }
.wl-row { flex-wrap: wrap; }
.wl-open { flex: 1 1 14rem; min-inline-size: 0; min-block-size: 2.75rem; display: flex; align-items: center; text-align: start; background: none; border: 0; padding: 0; color: inherit; font: inherit; cursor: pointer; }
.wl-open:hover .frame-row-t { text-decoration: underline; }
.wl-n { font-variant-numeric: tabular-nums; color: var(--gov-fg-muted); }
.wl-row :deep(.wl-detail) { flex-basis: 100%; }
.wl-pages { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3); margin-block-start: var(--space-3); }
</style>

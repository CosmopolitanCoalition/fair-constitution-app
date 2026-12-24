<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { nextTick, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link, usePage } from '@inertiajs/vue3';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { assistantItem } from '@/composables/useAssistant.js';
import MePage from '@/Components/Me/MePage.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane GF4: the guided flow of this act, below the empty list (resources/flows/add-task.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useOrgOwners } from '@/lib/orgAssetOwners.js'; // lane org-assets (W-0603): names the organization that owns a row
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// Lane F29-W3: change a task and move it to another list with fields and buttons (touch, keys, TV remote); "Say it" in a car.
import CarSayIt from '@/Components/Ui/CarSayIt.vue';
import { taskDraft, taskPatch } from '@/lib/rowEdit.js';
// Work row W-0919: a reminder notice opens this page on its task (/workspace/tasks?task=<id>).
import { itemFromAddress } from '@/lib/noticeItem.js';

const { t, locale } = useI18n();
// The signed-in person. The "Who can see this" control shows on their own items only.
const me = usePage().props.auth?.user?.id;
const orgOwner = useOrgOwners();
const busy = ref(false), error = ref('');
const tasks = ref([]), projects = ref([]);
const filter = ref({ status: 'open', project_id: '' });
const form = ref({ title: '', due: '', priority: 3, project_id: '' });
const newProject = ref('');

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// Two reads can be on the way at once (a filter change and a background read). The newest one wins.
let asked = 0;
async function load() {
    const n = ++asked;
    const q = new URLSearchParams({ status: filter.value.status });
    if (filter.value.project_id) q.set('project_id', filter.value.project_id);
    if (labelId.value) q.set('label_id', labelId.value); // lane labels-projects
    const list = (await wapi(`/tasks?${q}`)).data;
    if (n !== asked) return;
    tasks.value = list;
    projects.value = (await wapi('/projects')).data;
}
// Lane labels-projects (W-0604): the chosen label goes to the server with each read of the list.
const labelId = ref('');
watch(labelId, () => run(load));
// Work row W-0919: the task the notice names is opened in its row, once, after the first read of the list.
const inFront = ref(itemFromAddress(usePage().url, 'task'));
onMounted(() => run(async () => {
    await load();
    const task = inFront.value ? tasks.value.find(x => x.id === inFront.value) : null;
    if (!task) { inFront.value = null; return; }
    await nextTick();
    document.querySelector(`[data-task-in-front]`)?.scrollIntoView?.({ block: 'center' });
    if (!taskOrg(task)) openEdit(task);
}));
watch(filter, () => run(load), { deep: true });
// Another screen of the same person changed a task. Read the list again in the background.
// The form and the buttons are not touched, so what the person is typing stays.
let stale = false;
async function refresh() {
    if (busy.value) { stale = true; return; }
    stale = false;
    try { await load(); } catch { /* the next change reads again */ }
}
watch(busy, on => { if (!on && stale) refresh(); });
useChangeFeed(['task'], refresh);
const add = () => run(async () => {
    const f = form.value;
    await wapi('/tasks', 'POST', { title: f.title, priority: Number(f.priority), due_at: f.due ? new Date(`${f.due}T17:00`).toISOString() : null, project_id: f.project_id || null });
    form.value = { ...f, title: '', due: '' };
    await load();
});
const toggle = task => run(async () => { await wapi(`/tasks/${task.id}`, 'PATCH', { status: task.status === 'done' ? 'open' : 'done' }); await load(); });
const remove = id => run(async () => { await wapi(`/tasks/${id}`, 'DELETE'); await load(); });

/* Lane F29-W3: change one task in its own row: the title, the day it is due, the priority and the list
   it is on (a move to another list). Save sends PATCH /tasks/{id}, the change the API has always had.
   Escape, and Back on a TV remote, close the row without a change. */
const editing = ref(null), draft = ref(null), notice = ref('');
const focusSoon = sel => nextTick(() => document.querySelector(sel)?.focus());
function openEdit(task) {
    editing.value = task.id;
    draft.value = taskDraft(task);
    notice.value = '';
    focusSoon(`[data-edit="${task.id}"] input`);
}
function closeEdit() {
    const id = editing.value;
    editing.value = null;
    draft.value = null;
    if (id) focusSoon(`[data-edit-open="${id}"]`);
}
const saveEdit = () => run(async () => {
    const id = editing.value;
    await wapi(`/tasks/${id}`, 'PATCH', taskPatch(draft.value));
    editing.value = null;
    draft.value = null;
    notice.value = t('c_me.task_changed');
    await load();
    focusSoon(`[data-edit-open="${id}"]`);
});
const addProject = () => run(async () => { await wapi('/projects', 'POST', { name: newProject.value }); newProject.value = ''; await load(); });
const due = task => task.due_at ? parseTs(task.due_at).toLocaleDateString(locale.value, { month: 'short', day: 'numeric' }) : '';
const overdue = task => task.status === 'open' && task.due_at && parseTs(task.due_at) < new Date();
const projectName = id => projects.value.find(p => p.id === id)?.name || '';
// Lane org-assets (W-0603): the organization that owns the list a task is on, when one does. A member reads such a task and does not change it here.
const taskOrg = task => projects.value.find(p => p.id === task.project_id)?.organization_id || null;
// Lane R1: the priority in words (1 is the highest), never a bare number.
const PRIORITY_WORDS = { 1: 'prio_1', 2: 'prio_2', 3: 'prio_3', 4: 'prio_4', 5: 'prio_5' };
const priorityWord = n => t('c_me.' + (PRIORITY_WORDS[n] ?? 'prio_3'));
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'filter') filter.value.status = value;
});
</script>

<template>
    <MePage page="workspace-tasks">
        <template #intro>{{ t('c_personal.tasks_intro') }}</template>
        <template #actions>
            <a href="#add-task" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_personal.tasks_add') }}</a>
            <Link href="/workspace/tasks/lists" class="btn btn--ghost btn--sm car-hide">{{ t('c_worklist.title') }}</Link>
            <Link href="/workspace/routines" class="btn btn--ghost btn--sm car-hide">{{ t('c_personal.vrt_from_tasks') }}</Link>
        </template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_personal.tasks_show')">
                <Btn v-for="st in ['open', 'done']" :key="st" :variant="filter.status === st ? 'primary' : 'secondary'" :pressed="filter.status === st" :disabled="busy" @click="filter.status = st">
                    <Icon v-if="filter.status === st" name="check" size="sm" />{{ t('c_personal.tasks_' + st) }}
                </Btn>
            </div>
            <Field class="car-hide" :label="t('c_personal.tasks_project')">
                <template #control="{ id }"><select :id="id" class="select" v-model="filter.project_id"><option value="">{{ t('c_me.tasks_projects_all') }}</option><option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option></select></template>
            </Field>
            <LabelFilter v-model="labelId" class="car-hide" />
        </template>

        <CarSayIt :example="t('c_me.car_ex_tasks')" />

        <section class="frame-card" aria-labelledby="list-task">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="list-task">{{ t('c_personal.tasks_list') }}</h2></div>
            <EmptyState v-if="!tasks.length" icon="list-checks" :title="t('c_personal.tasks_none')" :body="filter.status === 'open' ? t('c_me.tasks_none_open') : t('c_me.tasks_none_done')">
                <a v-if="filter.status === 'open'" href="#add-task" class="btn btn--ghost btn--sm">{{ t('c_personal.tasks_add') }}</a>
            </EmptyState>
            <FlowLaunchCards v-if="!tasks.length && filter.status === 'open'" surface="me.tasks.empty" />
            <ul v-else class="frame-list">
                <li v-for="task in tasks" :key="task.id" class="frame-row ws-task" :class="{ 'is-done': task.status === 'done', 'is-in-front': inFront === task.id }" :data-assistant-item="assistantItem('task', task.id)"
                    :data-task-in-front="inFront === task.id ? '' : null" :aria-current="inFront === task.id ? 'true' : null">
                    <div class="me-row-check">
                        <CheckboxField :model-value="task.status === 'done'" :disabled="busy || !!taskOrg(task)" @update:model-value="toggle(task)">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ task.title }}</span>
                                <span v-if="task.project_id || task.due_at" class="frame-row-s">
                                    <template v-if="task.project_id">{{ projectName(task.project_id) }}</template><template v-if="task.project_id && task.due_at"> · </template><template v-if="task.due_at">{{ t('c_personal.tasks_due_on', { date: due(task) }) }}</template>
                                </span>
                            </span>
                        </CheckboxField>
                    </div>
                    <span class="frame-row-end">
                        <span v-if="overdue(task)" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_me.tasks_overdue') }}</span>
                        <span v-if="task.status === 'open' && task.priority && task.priority <= 2" class="frame-chip"><Icon name="flag" size="sm" />{{ priorityWord(task.priority) }}</span>
                        <span v-if="taskOrg(task)" class="frame-owner"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span>{{ t('c_personal.oas_owned_by', { name: orgOwner.name(taskOrg(task)) || t('c_personal.oas_an_org') }) }}</span>
                        <ItemLabels class="car-hide" kind="task" :item-key="task.id" @changed="labelId && refresh()" />
                        <Btn v-if="!taskOrg(task)" variant="secondary" size="sm" class="car-hide" :data-edit-open="task.id" :aria-expanded="editing === task.id ? 'true' : 'false'"
                            :aria-label="t('c_me.task_edit_of', { title: task.title })" :disabled="busy" @click="editing === task.id ? closeEdit() : openEdit(task)"><Icon name="pencil" size="sm" />{{ t('c_me.row_edit') }}</Btn>
                        <Btn v-if="!taskOrg(task)" variant="ghost" size="sm" class="car-hide" :aria-label="t('c_me.task_remove_of', { title: task.title })" :disabled="busy" @click="remove(task.id)">{{ t('c_personal.ws_remove') }}</Btn>
                    </span>
                    <!-- The row editor. data-tv-layer keeps the arrows of a remote inside it; Back closes it. -->
                    <form v-if="editing === task.id && draft" class="row-edit me-form car-hide" :data-edit="task.id" data-tv-layer
                        :aria-label="t('c_me.task_edit_of', { title: task.title })" @submit.prevent="saveEdit" @keydown.esc.stop.prevent="closeEdit">
                        <Field :label="t('c_personal.tasks_title')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="draft.title" required maxlength="240"></template>
                        </Field>
                        <div class="me-form-pair">
                            <Field :label="t('c_personal.tasks_due')">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="draft.due" type="date"></template>
                            </Field>
                            <Field :label="t('c_me.tasks_priority')">
                                <template #control="{ id }"><select :id="id" class="select" v-model="draft.priority"><option v-for="n in 5" :key="n" :value="n">{{ priorityWord(n) }}</option></select></template>
                            </Field>
                        </div>
                        <Field :label="t('c_me.task_move_list')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="draft.project_id"><option value="">{{ t('c_personal.tasks_no_project') }}</option><option v-for="p in projects.filter(p => !p.organization_id)" :key="p.id" :value="p.id">{{ p.name }}</option></select></template>
                        </Field>
                        <div class="row-moves">
                            <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_me.row_save') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="closeEdit">{{ t('c_me.row_close') }}</Btn>
                        </div>
                    </form>
                </li>
            </ul>
        </section>

        <div class="frame-grid car-hide">
            <section class="frame-card" aria-labelledby="add-task">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="add-task">{{ t('c_personal.tasks_add') }}</h2></div>
                <form class="me-form" @submit.prevent="add">
                    <Field :label="t('c_personal.tasks_title')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.title" required maxlength="240"></template>
                    </Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.tasks_due')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.due" type="date"></template>
                        </Field>
                        <Field :label="t('c_me.tasks_priority')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="form.priority"><option v-for="n in 5" :key="n" :value="n">{{ priorityWord(n) }}</option></select></template>
                        </Field>
                    </div>
                    <Field :label="t('c_personal.tasks_project')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="form.project_id"><option value="">{{ t('c_personal.tasks_no_project') }}</option><option v-for="p in projects.filter(p => !p.organization_id)" :key="p.id" :value="p.id">{{ p.name }}</option></select></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.tasks_save') }}</Btn></div>
                </form>
            </section>

            <section class="frame-card" aria-labelledby="proj-task">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="briefcase" size="sm" /></span><h2 id="proj-task">{{ t('c_personal.tasks_projects') }}</h2></div>
                <EmptyState v-if="!projects.length" icon="briefcase" :title="t('c_me.tasks_projects_none')" :body="t('c_me.tasks_projects_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="p in projects" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><Link :href="`/workspace/tasks/lists/${p.id}`" class="frame-row-t">{{ p.name }}</Link></span>
                        <span class="frame-row-end">
                            <span v-if="p.household_id" class="frame-owner"><span class="frame-mk sp-household" aria-hidden="true"><Icon name="home" size="sm" /></span>{{ t('c_personal.hh_shared') }}</span>
                            <span v-if="p.organization_id" class="frame-owner"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span>{{ t('c_personal.oas_owned_by', { name: orgOwner.name(p.organization_id) || t('c_personal.oas_an_org') }) }}</span>
                            <WhoCanSee v-if="p.user_id === me || p.household_id" kind="task_list" :id="p.id" />
                        </span>
                    </li>
                </ul>
                <form class="me-form" @submit.prevent="addProject">
                    <Field :label="t('c_personal.tasks_project_name')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="newProject" required maxlength="120"></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.tasks_project_add') }}</Btn></div>
                </form>
            </section>
        </div>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
/* Lane F29-W3: the row editor takes the whole width of the row, under the task. */
.ws-task { flex-wrap: wrap; }
.ws-task .frame-row-end { flex-wrap: wrap; }
.ws-task .row-edit { flex-basis: 100%; }
</style>

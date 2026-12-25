<script setup>
/**
 * One task of a work list (W-1109): what it is, what it waits on, its history, and the form that
 * changes it. Escape closes it. The arrows of a TV remote walk through it and on to the next row.
 */
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
import { wapi } from '@/lib/workspaceApi';
import { changeLine, dayOf, draftOf, patchOf, plain, sectionName, sourceLine, statusName, whoLine } from '@/lib/workList.js';

const props = defineProps({
    taskId: { type: String, required: true },
    /** The list as the server gives it: statuses, sections, people. */
    list: { type: Object, required: true },
});
const emit = defineEmits(['changed', 'close', 'go']);
const { t, locale } = useI18n();
const task = ref(null), draft = ref(null), busy = ref(false), error = ref(''), lines = ref([]), page = ref(1), total = ref(0);
const PER = 20;

async function readHistory(n) {
    const out = await wapi(`/tasks/${props.taskId}/history?page=${n}&per_page=${PER}`);
    lines.value = n === 1 ? out.data : [...lines.value, ...out.data];
    page.value = n; total.value = out.meta.total;
}
async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const load = () => run(async () => {
    task.value = (await wapi(`/tasks/${props.taskId}`)).data;
    draft.value = draftOf(task.value);
    await readHistory(1);
});
onMounted(load);
watch(() => props.taskId, load);

const save = () => run(async () => {
    const body = patchOf(task.value, draft.value);
    if (!Object.keys(body).length) return;
    await wapi(`/tasks/${props.taskId}`, 'PATCH', body);
    task.value = (await wapi(`/tasks/${props.taskId}`)).data;
    draft.value = draftOf(task.value);
    await readHistory(1);
    emit('changed', { number: task.value.number || task.value.title });
});
const remove = () => {
    if (window.confirm(t('c_worklist.remove_ask'))) run(async () => { await wapi(`/tasks/${props.taskId}`, 'DELETE'); emit('changed', { removed: true }); });
};
const more = () => Object.entries(task.value.more || {}).filter(([, v]) => v !== null && v !== '' && typeof v !== 'object');
</script>

<template>
    <div class="wl-detail" @keydown.esc.stop.prevent="emit('close')">
        <p v-if="!task && !error" class="muted" role="status">{{ t('c_worklist.loading') }}</p>
        <template v-if="task">
            <dl class="wl-facts">
                <div><dt>{{ t('c_worklist.details') }}</dt><dd class="wl-text">{{ task.notes || t('c_worklist.details_none') }}</dd></div>
                <div v-if="task.done_when"><dt>{{ t('c_worklist.done_when') }}</dt><dd class="wl-text">{{ task.done_when }}</dd></div>
                <div v-if="task.waits_on.length"><dt>{{ t('c_worklist.waits_on') }}</dt><dd><ul class="wl-links">
                    <li v-for="w in task.waits_on" :key="w.number || w.id"><Btn size="sm" variant="ghost" :disabled="!w.id" @click="emit('go', w)">
                        <Icon :name="w.open ? 'clock' : 'check'" size="sm" />{{ t(w.open ? 'c_worklist.waits_open' : 'c_worklist.waits_done', { number: w.number || w.title }) }}</Btn> <span v-if="w.title && w.number">{{ w.title }}</span></li>
                </ul></dd></div>
                <div v-if="task.needed_by.length"><dt>{{ t('c_worklist.needed_by') }}</dt><dd><ul class="wl-links">
                    <li v-for="w in task.needed_by" :key="w.id"><Btn size="sm" variant="ghost" @click="emit('go', w)">{{ w.number || w.title }}</Btn> <span v-if="w.number">{{ w.title }}</span></li>
                </ul></dd></div>
                <div v-if="task.sources.length"><dt>{{ t('c_worklist.sources') }}</dt><dd><ul><li v-for="(s, i) in task.sources" :key="i">{{ sourceLine(s, locale) }}</li></ul></dd></div>
                <div v-if="task.evidence.length"><dt>{{ t('c_worklist.evidence') }}</dt><dd><ul><li v-for="(s, i) in task.evidence" :key="i">{{ sourceLine(s, locale) }}</li></ul></dd></div>
            </dl>
            <details v-if="more().length" class="wl-more">
                <summary>{{ t('c_worklist.more_fields') }}</summary>
                <dl class="wl-facts"><div v-for="[k, v] in more()" :key="k"><dt>{{ plain(k) }}</dt><dd class="wl-text">{{ v }}</dd></div></dl>
            </details>
            <ItemLabels kind="task" :item-key="task.id" />

            <details v-if="task.can_change && draft" class="wl-change car-hide">
                <summary>{{ t('c_worklist.change') }}</summary>
                <form class="me-form" @submit.prevent="save">
                    <fieldset class="wl-part">
                        <legend>{{ t('c_worklist.part_work') }}</legend>
                        <div class="me-form-pair">
                            <Field :label="t('c_worklist.status')">
                                <template #control="{ id }"><select :id="id" v-model="draft.state" class="select"><option v-for="s in list.statuses" :key="s.key" :value="s.key">{{ statusName(t, s.key, list.statuses) }}</option></select></template>
                            </Field>
                            <Field v-if="list.sections.length" :label="t('c_worklist.section')">
                                <template #control="{ id }"><select :id="id" v-model="draft.section" class="select">
                                    <option value="">{{ t('c_worklist.bl_none') }}</option>
                                    <option v-if="draft.section && !list.sections.some(s => s.id === draft.section)" :value="draft.section">{{ draft.section }}</option>
                                    <option v-for="s in list.sections" :key="s.id" :value="s.id">{{ sectionName(s.id, list.sections) }}</option>
                                </select></template>
                            </Field>
                        </div>
                        <div class="me-form-pair">
                            <Field :label="t('c_worklist.assignee')">
                                <template #control="{ id }"><select :id="id" v-model="draft.who" class="select">
                                    <option value="">{{ t('c_worklist.assignee_none') }}</option>
                                    <option v-for="p in list.people" :key="p.id" :value="p.id">{{ p.name }}</option>
                                    <option v-if="task.assignee && task.assignee.kind === 'person' && !list.people.some(p => p.id === task.assignee.id)" :value="task.assignee.id">{{ task.assignee.name }}</option>
                                    <option value="agent">{{ t('c_worklist.agent') }}</option>
                                </select></template>
                            </Field>
                            <Field v-if="draft.who === 'agent'" :label="t('c_worklist.agent_name')" :hint="t('c_worklist.agent_name_hint')">
                                <template #control="{ id, describedBy }"><input :id="id" v-model="draft.agent" class="field-input" required maxlength="120" :aria-describedby="describedBy"></template>
                            </Field>
                            <Field :label="t('c_worklist.change_due')">
                                <template #control="{ id }"><input :id="id" v-model="draft.due" class="field-input" type="date"></template>
                            </Field>
                        </div>
                        <Field :label="t('c_worklist.blocker')" :hint="t('c_worklist.change_blocker_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="draft.blocker" class="field-input" maxlength="60" :aria-describedby="describedBy"></template>
                        </Field>
                        <Field v-if="list.number_prefix" :label="t('c_worklist.waits_on')" :hint="t('c_worklist.change_waits_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="draft.waits" class="field-input" :aria-describedby="describedBy"></template>
                        </Field>
                    </fieldset>
                    <fieldset class="wl-part">
                        <legend>{{ t('c_worklist.part_text') }}</legend>
                        <Field :label="t('c_worklist.change_title')">
                            <template #control="{ id }"><input :id="id" v-model="draft.title" class="field-input" required maxlength="240"></template>
                        </Field>
                        <Field :label="t('c_worklist.kind')">
                            <template #control="{ id }"><input :id="id" v-model="draft.kind" class="field-input" maxlength="40"></template>
                        </Field>
                        <Field :label="t('c_worklist.details')">
                            <template #control="{ id }"><textarea :id="id" v-model="draft.notes" class="field-input" rows="4"></textarea></template>
                        </Field>
                        <Field :label="t('c_worklist.done_when')">
                            <template #control="{ id }"><textarea :id="id" v-model="draft.done_when" class="field-input" rows="2"></textarea></template>
                        </Field>
                        <Field :label="t('c_worklist.note')" :hint="t('c_worklist.note_hint')">
                            <template #control="{ id, describedBy }"><textarea :id="id" v-model="draft.note" class="field-input" rows="2" maxlength="5000" :aria-describedby="describedBy"></textarea></template>
                        </Field>
                    </fieldset>
                    <div class="row-moves">
                        <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_worklist.save') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="remove">{{ t('c_worklist.remove') }}</Btn>
                    </div>
                </form>
            </details>

            <section :aria-label="t('c_worklist.history')">
                <h3 class="wl-h">{{ t('c_worklist.history') }}</h3>
                <p v-if="!lines.length" class="muted">{{ t('c_worklist.history_none') }}</p>
                <ol v-else class="wl-history">
                    <li v-for="h in lines" :key="h.id">
                        <span class="frame-row-s">{{ dayOf(h.date, locale) }}<template v-if="whoLine(t, h)"> · {{ whoLine(t, h) }}</template></span>
                        <span v-for="(c, i) in h.changes" :key="i">{{ changeLine(t, c, list.statuses) }}</span>
                        <span v-if="h.note" class="wl-text">{{ h.note }}</span>
                    </li>
                </ol>
                <Btn v-if="lines.length < total" size="sm" variant="secondary" :disabled="busy" @click="run(() => readHistory(page + 1))">{{ t('c_worklist.history_more') }}</Btn>
            </section>
        </template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>

<style scoped>
.wl-detail { display: grid; gap: var(--space-3); inline-size: 100%; min-inline-size: 0; padding-block: var(--space-2); }
.wl-facts { display: grid; gap: var(--space-2); margin: 0; }
.wl-facts dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.wl-facts dd { margin: 0; overflow-wrap: anywhere; max-inline-size: 72ch; }
.wl-facts ul { margin: 0; padding-inline-start: 1.1rem; }
.wl-facts .wl-links, .wl-history { list-style: none; padding: 0; margin: 0; display: grid; gap: var(--space-2); }
.wl-text { white-space: pre-line; overflow-wrap: anywhere; }
.wl-history li { display: grid; gap: .15rem; border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-2); max-inline-size: 72ch; }
.wl-h { margin-block: 0 var(--space-2); font-size: var(--text-base); }
.wl-part { border: 0; padding: 0; margin: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.wl-part > legend { font-weight: 600; padding: 0; margin-block-end: var(--space-2); }
.wl-change > summary, .wl-more > summary { cursor: pointer; font-weight: 600; min-block-size: 2.75rem; align-content: center; }
</style>

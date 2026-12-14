<script setup>
/**
 * The routines page. A routine is a named list of steps the person owns. It starts by voice
 * ("run my morning routine", or the words the person picks), at a time of day, or with the button here.
 * The steps come from a fixed list: say a line, read what is next today, read the tasks due,
 * say how much mail is unread, add a task, or start a scene in the person's own Home Assistant.
 * A step may also use a tool of the assistant, with fixed values (W-0601). A tool step that changes
 * something asks the person first, unless they approved that exact step here in advance.
 */
import { ref, computed, onMounted } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ routines: Array, kinds: Array, max_steps: Number, home_assistant: Boolean, timezone: String, tools: { type: Array, default: () => [] }, tool_values_max: { type: Number, default: 8 } });
const { t } = useI18n();
const list = ref(props.routines);
const busy = ref(false), error = ref(''), notice = ref('');
const said = ref({}); // routine id -> what the last run on this page said
const DAYS = [1, 2, 3, 4, 5, 6, 7];
const blankStep = () => ({ kind: 'say', text: '', tool: '', args: {}, free: [], pre_approved: false });
const blank = () => ({ id: null, name: '', phrase: '', steps: [blankStep()], run_at: '', days: [], enabled: true });
// The tools the person may use now, by id.
const toolsById = computed(() => Object.fromEntries(props.tools.flatMap(g => g.tools.map(x => [x.id, x]))));
const toolOf = s => toolsById.value[s.tool] || null;
// Does this step change something? A reading tool never does. Some tools read with one action only.
const stepChanges = s => {
    const tool = toolOf(s);
    if (!tool || tool.changes === 'never') return false;
    if (tool.changes === 'by_action') return (s.args.action || tool.default_action) !== tool.reads_action;
    return true;
};
// A value is asked for when it has no condition, or when its condition holds.
const showsValue = (s, def) => !def.needed_when || Object.entries(def.needed_when).every(([k, v]) => s.args[k] === v);
const pickTool = s => { s.args = {}; s.free = []; s.pre_approved = false; };
const toolStepBody = s => {
    const tool = toolOf(s);
    const args = {};
    if (tool && tool.args) {
        for (const def of tool.args) {
            const v = s.args[def.name];
            if (showsValue(s, def) && v !== undefined && v !== null && v !== '' && v !== false) args[def.name] = v;
        }
    } else {
        for (const row of s.free) if (row.name && row.value !== '') args[row.name] = row.value;
    }
    return { kind: 'tool', tool: s.tool, args, pre_approved: !!(s.pre_approved && tool?.can_pre_approve && stepChanges(s)) };
};
const form = ref(blank());
const reset = () => { form.value = blank(); };
const needsWords = kind => props.kinds.find(k => k.id === kind)?.needs_words;

async function call(path, method, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/routines${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        list.value = j.routines;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function save() {
    const f = form.value;
    const body = { name: f.name, phrase: f.phrase || null, run_at: f.run_at || null, days: f.days, enabled: f.enabled,
        steps: f.steps.map(s => (s.kind === 'tool' ? toolStepBody(s) : needsWords(s.kind) ? { kind: s.kind, text: s.text } : { kind: s.kind })) };
    const done = await (f.id ? call(`/${f.id}`, 'PATCH', body) : call('', 'POST', body));
    if (done) { notice.value = t('c_personal.vrt_saved'); form.value = blank(); }
}
const edit = r => {
    form.value = { id: r.id, name: r.name, phrase: r.phrase || '', steps: r.steps.map(s => ({ kind: s.kind, text: s.text || '', tool: s.tool || '', args: { ...(s.args || {}) }, pre_approved: !!s.pre_approved,
        // A tool with no list of values keeps its values as name and value rows.
        free: s.kind === 'tool' && !toolsById.value[s.tool]?.args ? Object.entries(s.args || {}).map(([name, value]) => ({ name, value: String(value) })) : [] })), run_at: r.run_at || '', days: [...r.days], enabled: r.enabled };
    document.getElementById('vrt-form')?.scrollIntoView({ behavior: 'smooth' });
};
const remove = async r => { if (await call(`/${r.id}`, 'DELETE')) { notice.value = t('c_personal.vrt_removed'); if (form.value.id === r.id) form.value = blank(); } };
const runNow = async r => { const j = await call(`/${r.id}/run`, 'POST'); if (j) said.value = { ...said.value, [r.id]: j.said }; };
const addStep = () => { if (form.value.steps.length < props.max_steps) form.value.steps.push(blankStep()); };
const decide = async (r, approve) => { const j = await call(`/runs/${r.last_run.id}/decide`, 'POST', { approve }); if (j) notice.value = t(approve ? 'c_personal.rtn_approved' : 'c_personal.rtn_refused'); };
const checkAgain = () => call('/check', 'POST');
const valueWords = s => Object.entries(s.args || {}).map(([k, v]) => `${k}: ${v === true ? t('c_personal.rtn_yes') : v}`).join(', ');
const isWaiting = r => r.last_run?.status === 'waiting' && r.last_run.approval;
// A run may have been approved on another screen. The page looks once when it opens.
onMounted(() => { if (list.value.some(r => r.last_run?.status === 'waiting')) checkAgain(); });
const dropStep = i => form.value.steps.splice(i, 1);
const moveStep = (i, by) => {
    const s = form.value.steps, j = i + by;
    if (j < 0 || j >= s.length) return;
    [s[i], s[j]] = [s[j], s[i]];
};
const stepWords = s => {
    if (s.kind === 'tool') {
        const values = valueWords(s);
        return values ? t('c_personal.rtn_step_tool_with', { tool: s.tool_name || s.tool, values }) : t('c_personal.rtn_step_tool', { tool: s.tool_name || s.tool });
    }
    return s.text ? t(`c_personal.vrt_step_${s.kind}_with`, { text: s.text }) : t(`c_personal.vrt_kind_${s.kind}`);
};
const whenWords = r => {
    if (!r.run_at) return t('c_personal.vrt_when_never');
    const days = r.days.length ? r.days.map(d => t(`c_personal.vrt_day_${d}`)).join(', ') : t('c_personal.vrt_every_day');
    return t('c_personal.vrt_when_at', { time: r.run_at, days });
};
</script>

<template>
    <PageScaffold :title="t('c_personal.vrt_title')">
        <template #intro>{{ t('c_personal.vrt_intro') }}</template>
        <p><Link href="/workspace/tasks">{{ t('c_personal.vrt_to_tasks') }}</Link></p>
        <!-- Lane workflow-editor (W-0755): the editor builds routines with branches, waits and questions. -->
        <p><Link href="/workspace/routines/editor">{{ t('c_personal.wfe_open_editor') }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="vrt-mine">
            <h2 id="vrt-mine">{{ t('c_personal.vrt_mine') }}</h2>
            <p v-if="!list.length" class="muted">{{ t('c_personal.vrt_none') }}</p>
            <ul class="vrt-list">
                <li v-for="r in list" :key="r.id">
                    <h3>{{ r.name }} <span v-if="!r.enabled" class="settings-pill">{{ t('c_personal.vrt_off') }}</span></h3>
                    <p>{{ t('c_personal.vrt_say_name', { name: r.name }) }}<template v-if="r.phrase"> {{ t('c_personal.vrt_say_phrase', { phrase: r.phrase }) }}</template></p>
                    <p>{{ whenWords(r) }}</p>
                    <ol>
                        <li v-for="(s, i) in r.steps" :key="i">
                            {{ stepWords(s) }}
                            <span v-if="s.kind === 'tool' && s.pre_approved" class="settings-pill">{{ t('c_personal.rtn_pre_pill') }}</span>
                            <span v-if="s.kind === 'tool' && !toolsById[s.tool]" class="settings-pill">{{ t('c_personal.rtn_lost_pill') }}</span>
                        </li>
                    </ol>
                    <div v-if="isWaiting(r)" class="rtn-card" role="group" :aria-label="t('c_personal.rtn_wait_title')">
                        <h4>{{ t('c_personal.rtn_wait_title') }}</h4>
                        <p>{{ t('c_personal.rtn_wait_intro') }}</p>
                        <p class="rtn-detail">{{ r.last_run.approval.detail }}</p>
                        <p class="muted">{{ t('c_personal.rtn_wait_until', { time: new Date(r.last_run.approval.expires_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) }) }}</p>
                        <div class="cluster">
                            <Btn variant="primary" :disabled="busy" @click="decide(r, true)">{{ t('c_personal.rtn_approve') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="decide(r, false)">{{ t('c_personal.rtn_refuse') }}</Btn>
                        </div>
                    </div>
                    <details v-if="r.last_run && r.last_run.steps.length">
                        <summary>{{ t('c_personal.rtn_record_title', { state: t(`c_personal.rtn_state_${r.last_run.status}`) }) }}</summary>
                        <ol>
                            <li v-for="x in r.last_run.steps" :key="x.position" :value="x.position + 1">
                                <strong>{{ t(`c_personal.rtn_outcome_${x.outcome}`) }}</strong>
                                <template v-if="x.tool_name"> {{ x.tool_name }}.</template>
                                <template v-if="x.said"> {{ x.said }}</template>
                            </li>
                        </ol>
                        <Btn v-if="r.last_run.status === 'waiting' || r.last_run.status === 'resuming'" variant="secondary" :disabled="busy" @click="checkAgain">{{ t('c_personal.rtn_check') }}</Btn>
                    </details>
                    <p v-if="said[r.id] || r.last_said" class="muted" role="status">{{ t('c_personal.vrt_last_said', { text: said[r.id] || r.last_said }) }}</p>
                    <div class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="runNow(r)">{{ t('c_personal.vrt_run') }}</Btn>
                        <Btn v-if="!r.is_flow" variant="secondary" :disabled="busy" @click="edit(r)">{{ t('c_personal.vrt_change') }}</Btn>
                        <Link v-else :href="`/workspace/routines/editor?id=${r.id}`" :aria-label="t('c_personal.wfe_flow_note')">{{ t('c_personal.wfe_flow_note') }}</Link>
                        <Btn variant="secondary" :disabled="busy" @click="remove(r)">{{ t('c_personal.ws_remove') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <section id="vrt-form" class="app-setting-card" aria-labelledby="vrt-edit">
            <h2 id="vrt-edit">{{ form.id ? t('c_personal.vrt_edit_title') : t('c_personal.vrt_new_title') }}</h2>
            <form @submit.prevent="save">
                <Field :label="t('c_personal.vrt_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.name" required maxlength="80" :placeholder="t('c_personal.vrt_name_example')"></template>
                </Field>
                <Field :label="t('c_personal.vrt_phrase')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.phrase" maxlength="80" :placeholder="t('c_personal.vrt_phrase_example')"></template>
                </Field>
                <p class="muted">{{ t('c_personal.vrt_phrase_hint') }}</p>

                <fieldset>
                    <legend>{{ t('c_personal.vrt_steps') }}</legend>
                    <p class="muted">{{ t('c_personal.vrt_steps_hint') }}</p>
                    <ol class="vrt-steps">
                        <li v-for="(s, i) in form.steps" :key="i">
                            <Field :label="t('c_personal.vrt_step_n', { n: i + 1 })">
                                <template #control="{ id }"><select :id="id" class="select" v-model="s.kind"><option v-for="k in kinds" :key="k.id" :value="k.id">{{ t(`c_personal.vrt_kind_${k.id}`) }}</option><option v-if="tools.length || s.kind === 'tool'" value="tool">{{ t('c_personal.rtn_kind_tool') }}</option></select></template>
                            </Field>
                            <template v-if="s.kind === 'tool'">
                                <Field :label="t('c_personal.rtn_tool')">
                                    <template #control="{ id }">
                                        <select :id="id" class="select" v-model="s.tool" required @change="pickTool(s)">
                                            <option value="" disabled>{{ t('c_personal.rtn_tool_pick') }}</option>
                                            <option v-if="s.tool && !toolOf(s)" :value="s.tool" disabled>{{ t('c_personal.rtn_tool_lost', { tool: s.tool }) }}</option>
                                            <optgroup v-for="g in tools" :key="g.id" :label="g.name">
                                                <option v-for="x in g.tools" :key="x.id" :value="x.id">{{ x.name }}</option>
                                            </optgroup>
                                        </select>
                                    </template>
                                </Field>
                                <p v-if="s.tool && !toolOf(s)" class="field-error">{{ t('c_personal.rtn_tool_lost_hint') }}</p>
                                <template v-if="toolOf(s)">
                                    <p class="muted">{{ toolOf(s).does }} {{ t('c_personal.rtn_reads', { what: toolOf(s).reads }) }} {{ t('c_personal.rtn_writes', { what: toolOf(s).writes }) }}</p>
                                    <!-- The advance approval is for exact values. A changed value removes it, and the person ticks the box again. -->
                                    <div @input="s.pre_approved = false" @change="s.pre_approved = false">
                                    <template v-if="toolOf(s).args">
                                        <template v-for="def in toolOf(s).args" :key="def.name">
                                            <CheckboxField v-if="def.type === 'flag'" v-model="s.args[def.name]">{{ def.label }}</CheckboxField>
                                            <Field v-else-if="showsValue(s, def)" :label="def.label">
                                                <template #control="{ id }">
                                                    <select v-if="def.type === 'choice'" :id="id" class="select" v-model="s.args[def.name]" :required="!!def.required">
                                                        <option v-if="!def.required" value="">{{ t('c_personal.rtn_no_choice') }}</option>
                                                        <option v-for="o in def.options" :key="o" :value="o">{{ o }}</option>
                                                    </select>
                                                    <input v-else-if="def.type === 'integer'" :id="id" class="field-input" type="number" v-model.number="s.args[def.name]" :min="def.min" :max="def.max" :required="!!def.required">
                                                    <input v-else :id="id" class="field-input" v-model="s.args[def.name]" maxlength="300" :required="!!def.required || !!def.needed_when">
                                                </template>
                                            </Field>
                                        </template>
                                    </template>
                                    <template v-else>
                                        <p class="muted">{{ t('c_personal.rtn_free_hint') }}</p>
                                        <div v-for="(row, n) in s.free" :key="n" class="cluster">
                                            <Field :label="t('c_personal.rtn_free_name')">
                                                <template #control="{ id }"><input :id="id" class="field-input" v-model="row.name" maxlength="40" pattern="[a-z][a-z0-9_]*"></template>
                                            </Field>
                                            <Field :label="t('c_personal.rtn_free_value')">
                                                <template #control="{ id }"><input :id="id" class="field-input" v-model="row.value" maxlength="300"></template>
                                            </Field>
                                            <Btn variant="secondary" @click="s.free.splice(n, 1); s.pre_approved = false">{{ t('c_personal.rtn_free_remove') }}</Btn>
                                        </div>
                                        <Btn variant="secondary" :disabled="s.free.length >= tool_values_max" @click="s.free.push({ name: '', value: '' })">{{ t('c_personal.rtn_free_add') }}</Btn>
                                    </template>
                                    </div>
                                    <p v-if="!stepChanges(s)" class="muted">{{ t('c_personal.rtn_runs_freely') }}</p>
                                    <template v-else-if="toolOf(s).can_pre_approve">
                                        <CheckboxField v-model="s.pre_approved">{{ t('c_personal.rtn_pre_approve') }}</CheckboxField>
                                        <p class="muted">{{ s.pre_approved ? t('c_personal.rtn_pre_on_hint') : t('c_personal.rtn_asks_hint') }}</p>
                                    </template>
                                    <p v-else class="muted">{{ t('c_personal.rtn_always_asks') }}</p>
                                </template>
                            </template>
                            <Field v-if="needsWords(s.kind)" :label="t(`c_personal.vrt_words_${s.kind}`)">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="s.text" required maxlength="300"></template>
                            </Field>
                            <p v-if="s.kind === 'scene' && !home_assistant" class="muted">{{ t('c_personal.vrt_scene_needs') }} <Link href="/connections/services">{{ t('c_personal.vrt_scene_connect') }}</Link></p>
                            <div class="cluster">
                                <Btn variant="secondary" :disabled="i === 0" @click="moveStep(i, -1)">{{ t('c_personal.vrt_up') }}</Btn>
                                <Btn variant="secondary" :disabled="i === form.steps.length - 1" @click="moveStep(i, 1)">{{ t('c_personal.vrt_down') }}</Btn>
                                <Btn variant="secondary" :disabled="form.steps.length === 1" @click="dropStep(i)">{{ t('c_personal.vrt_step_remove') }}</Btn>
                            </div>
                        </li>
                    </ol>
                    <Btn variant="secondary" :disabled="form.steps.length >= max_steps" @click="addStep">{{ t('c_personal.vrt_step_add') }}</Btn>
                </fieldset>

                <fieldset>
                    <legend>{{ t('c_personal.vrt_time_title') }}</legend>
                    <Field :label="t('c_personal.vrt_time')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.run_at" type="time"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.vrt_time_hint', { zone: timezone }) }}</p>
                    <div v-if="form.run_at" class="cluster">
                        <CheckboxField v-for="d in DAYS" :key="d" :model-value="form.days.includes(d)" @update:model-value="on => { form.days = on ? [...form.days, d] : form.days.filter(x => x !== d); }">{{ t(`c_personal.vrt_day_${d}`) }}</CheckboxField>
                    </div>
                    <p v-if="form.run_at" class="muted">{{ t('c_personal.vrt_days_hint') }}</p>
                </fieldset>

                <CheckboxField v-model="form.enabled">{{ t('c_personal.vrt_enabled') }}</CheckboxField>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.vrt_save') }}</Btn>
                    <Btn v-if="form.id" variant="secondary" :disabled="busy" @click="reset">{{ t('c_personal.vrt_cancel') }}</Btn>
                </div>
            </form>
        </section>
    </PageScaffold>
</template>

<style scoped>
.vrt-list, .vrt-steps { padding: 0; list-style: none; }
.vrt-list > li, .vrt-steps > li { margin-block: 1rem; padding-block-end: 1rem; border-block-end: 1px solid var(--gov-border); overflow-wrap: anywhere; }
.vrt-list > li:last-child, .vrt-steps > li:last-child { border-block-end: 0; }
.rtn-card { margin-block: 0.75rem; padding: 0.75rem 1rem; border: 2px solid var(--gov-border); border-radius: 0.5rem; }
.rtn-detail { white-space: pre-line; overflow-wrap: anywhere; }
</style>

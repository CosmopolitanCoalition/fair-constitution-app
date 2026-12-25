<script setup>
/**
 * The routines page. A routine is a named list of steps the person owns. It starts by voice
 * ("run my morning routine", or the words the person picks), at a time of day, or with the button here.
 * The steps come from a fixed list: say a line, read what is next today, read the tasks due,
 * say how much mail is unread, add a task, or start a scene in the person's own Home Assistant.
 * A step may also use a tool of the assistant, with fixed values (W-0601). A tool step that changes
 * something asks the person first, unless they approved that exact step here in advance.
 *
 * Lane R1 redesign: one head (MePage); the person's routines first as rows with Run at the row end;
 * then the form, the templates and the import, each in its own card.
 */
import { ref, computed, onMounted, nextTick } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF5-C: the make-routine guide while there is no routine
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { listText } from '@/lib/listText.js';
import { apart } from '@/lib/bidi.js';

const props = defineProps({ routines: Array, kinds: Array, max_steps: Number, home_assistant: Boolean, timezone: String, tools: { type: Array, default: () => [] }, tool_values_max: { type: Number, default: 8 } });
const { t, locale } = useI18n();
const lang = () => (locale.value === 'en-XA' ? 'en' : locale.value);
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
        // The answer to a question brings no list. checkAgain() reads the list after it.
        if (j.routines) list.value = j.routines;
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
const toForm = async () => { await nextTick(); const el = document.getElementById('vrt-form'); el?.scrollIntoView({ behavior: 'smooth' }); el?.querySelector('input')?.focus({ preventScroll: true }); };
const edit = r => {
    form.value = { id: r.id, name: r.name, phrase: r.phrase || '', steps: r.steps.map(s => ({ kind: s.kind, text: s.text || '', tool: s.tool || '', args: { ...(s.args || {}) }, pre_approved: !!s.pre_approved,
        // A tool with no list of values keeps its values as name and value rows.
        free: s.kind === 'tool' && !toolsById.value[s.tool]?.args ? Object.entries(s.args || {}).map(([name, value]) => ({ name, value: String(value) })) : [] })), run_at: r.run_at || '', days: [...r.days], enabled: r.enabled };
    toForm();
};
const remove = async r => { if (await call(`/${r.id}`, 'DELETE')) { notice.value = t('c_personal.vrt_removed'); if (form.value.id === r.id) form.value = blank(); } };
const runNow = async r => { const j = await call(`/${r.id}/run`, 'POST'); if (j) said.value = { ...said.value, [r.id]: j.said }; };
const addStep = () => { if (form.value.steps.length < props.max_steps) form.value.steps.push(blankStep()); };
const decide = async (r, approve) => { const j = await call(`/runs/${r.last_run.id}/decide`, 'POST', { approve }); if (j) notice.value = t(approve ? 'c_personal.rtn_approved' : 'c_personal.rtn_refused'); };
// A run that asks a question with choices goes on when the person picks one here (W-0677).
const answerRun = async (r, choice) => { if (await call(`/runs/${r.last_run.id}/answer`, 'POST', { choice })) await checkAgain(); };
const checkAgain = () => call('/check', 'POST');
// A value in words: the label the tool gives it when the tool is known, never the bare value name alone.
const argLabel = (s, k) => toolsById.value[s.tool]?.args?.find(d => d.name === k)?.label || k;
const valueWords = s => listText(Object.entries(s.args || {}).map(([k, v]) => `${argLabel(s, k)}: ${v === true ? t('c_personal.rtn_yes') : v}`));
const asks = r => (r.last_run?.status === 'waiting' && r.last_run.question?.state === 'open' ? r.last_run.question : null);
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
        const tool = s.tool_name || toolsById.value[s.tool]?.name || s.tool;
        return values ? t('c_personal.rtn_step_tool_with', { tool, values }) : t('c_personal.rtn_step_tool', { tool });
    }
    return s.text ? t(`c_personal.vrt_step_${s.kind}_with`, { text: s.text }) : t(`c_personal.vrt_kind_${s.kind}`);
};
// Lane routine-pack (W-0677): the built-in templates, added in two steps, and the import of a feature package.
const templates = ref([]);
const picked = ref(null); // step two: the template whose placeholders the person fills
const pickForm = ref({ name: '', values: {} });
const packReport = ref(null);
const packText = ref('');
const fillForms = ref({}); // routine id -> values of its open placeholders
const fillInput = kind => (kind === 'time' ? 'time' : (kind === 'minutes' || kind === 'level') ? 'number' : 'text');
const bounds = kind => (kind === 'level' ? { min: 0, max: 100 } : kind === 'minutes' ? { min: 1, max: 1440 } : {});
async function packCall(path, method, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/routines/pack${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.routines) list.value = j.routines;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const pickTemplate = tpl => {
    picked.value = tpl;
    pickForm.value = { name: tpl.name, values: Object.fromEntries(tpl.fills.map(f => [f.key, f.default])) };
};
async function addTemplate() {
    const j = await packCall(`/templates/${picked.value.id}`, 'POST', { name: pickForm.value.name, values: pickForm.value.values });
    if (j) { notice.value = j.needs ? t('c_me_routines.rpk_added_off', { name: pickForm.value.name, need: t(`c_me_routines.rpk_need_${j.needs}`) }) : t('c_personal.rpk_added', { name: pickForm.value.name }); picked.value = null; }
}
async function importPackage(e) {
    const file = e?.target?.files?.[0];
    const text = file ? await file.text() : packText.value;
    const j = await packCall('/import', 'POST', { text });
    if (j) {
        packReport.value = j.report;
        fillForms.value = Object.fromEntries(j.report.flows.filter(f => f.routine_id).map(f => [f.routine_id, Object.fromEntries(f.fills.filter(x => x.open).map(x => [x.key, '']))]));
        notice.value = t('c_personal.rpk_import_done', { made: j.report.made, total: j.report.flows.length });
    }
    if (e?.target) e.target.value = '';
}
async function fillRoutine(flow) {
    // Only the places the person filled are sent. A key or a password is always sent empty, so it is taken out.
    const given = fillForms.value[flow.routine_id] || {};
    const values = Object.fromEntries(flow.fills.filter(x => x.open && (x.kind === 'secret' || String(given[x.key] ?? '').trim() !== '')).map(x => [x.key, x.kind === 'secret' ? '' : given[x.key]]));
    const j = await packCall(`/fills/${flow.routine_id}`, 'POST', { values });
    if (j) {
        const still = new Set(j.open.map(o => o.key));
        flow.fills = flow.fills.map(f => ({ ...f, open: still.has(f.key) }));
        notice.value = t('c_personal.rpk_filled');
    }
}
onMounted(async () => { const j = await packCall('/templates', 'GET'); if (j) templates.value = j.templates; });
const whenWords = r => {
    if (!r.run_at) return t('c_personal.vrt_when_never');
    const days = r.days.length ? listText(r.days.map(d => t(`c_personal.vrt_day_${d}`))) : t('c_personal.vrt_every_day');
    return t('c_personal.vrt_when_at', { time: r.run_at, days });
};
const expires = r => new Date(r.last_run.approval.expires_at).toLocaleTimeString(lang(), { hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <MePage page="workspace-routines" :title="t('c_personal.vrt_title')">
        <template #intro>{{ t('c_personal.vrt_intro') }}</template>
        <template #actions>
            <Btn variant="primary" size="sm" @click="reset(); toForm()"><Icon name="plus" size="sm" />{{ t('c_personal.vrt_new_title') }}</Btn>
            <Link href="/workspace/routines/editor" class="btn btn--secondary btn--sm"><Icon name="pencil" size="sm" />{{ t('c_personal.wfe_title') }}</Link>
            <Link href="/workspace/tasks" class="btn btn--ghost btn--sm"><Icon name="list-checks" size="sm" />{{ t('c_personal.vrt_to_tasks') }}</Link>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok rtn-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="vrt-mine">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="vrt-mine">{{ t('c_personal.vrt_mine') }}</h2></div>
            <EmptyState v-if="!list.length" icon="clock" :title="t('c_personal.wfe_none')" :body="t('c_me_routines.rtn_none_body')">
                <Btn variant="primary" size="sm" @click="toForm"><Icon name="plus" size="sm" />{{ t('c_personal.vrt_new_title') }}</Btn>
                <a href="#rpk-templates" class="btn btn--ghost btn--sm">{{ t('c_personal.rpk_templates_title') }}</a>
            </EmptyState>
            <FlowLaunchCards v-if="!list.length" surface="me.routines.empty" />
            <ul v-else class="frame-list">
                <li v-for="r in list" :key="r.id" class="frame-row rtn-row">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ r.name }}</span>
                        <span class="frame-row-s">{{ whenWords(r) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.vrt_say_name', { name: apart(r.name) }) }}<template v-if="r.phrase"> {{ t('c_personal.vrt_say_phrase', { phrase: apart(r.phrase) }) }}</template></span>
                        <span v-if="r.needs" class="frame-row-s">{{ t('c_me_routines.rpk_need_off', { need: t(`c_me_routines.rpk_need_${r.needs}`) }) }} <Link href="/connections/services">{{ t('c_me_routines.rpk_need_link') }}</Link></span>

                        <details class="rtn-more">
                            <summary>{{ t('c_me_routines.rtn_steps_n', { n: r.steps.length }) }}</summary>
                            <ol class="rtn-steps">
                                <li v-for="(s, i) in r.steps" :key="i">
                                    {{ stepWords(s) }}
                                    <span v-if="s.kind === 'tool' && s.pre_approved" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.rtn_pre_pill') }}</span>
                                    <span v-if="s.kind === 'tool' && !toolsById[s.tool]" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.rtn_lost_pill') }}</span>
                                </li>
                            </ol>
                        </details>

                        <div v-if="isWaiting(r)" class="rtn-wait" role="group" :aria-label="t('c_personal.rtn_wait_title')">
                            <h3>{{ t('c_personal.rtn_wait_title') }}</h3>
                            <p>{{ t('c_personal.rtn_wait_intro') }}</p>
                            <p class="me-prose">{{ r.last_run.approval.detail }}</p>
                            <p class="frame-row-s">{{ t('c_personal.rtn_wait_until', { time: expires(r) }) }}</p>
                            <div class="frame-card-foot">
                                <Btn variant="primary" :disabled="busy" @click="decide(r, true)"><Icon name="check" size="sm" />{{ t('c_personal.rtn_approve') }}</Btn>
                                <Btn variant="secondary" :disabled="busy" @click="decide(r, false)"><Icon name="x" size="sm" />{{ t('c_personal.rtn_refuse') }}</Btn>
                            </div>
                        </div>

                        <div v-if="asks(r)" class="rtn-wait" role="group" :aria-label="t('c_personal.rtn_wait_title')">
                            <h3>{{ t('c_personal.rtn_wait_title') }}</h3>
                            <p>{{ asks(r).text }}</p>
                            <div class="frame-card-foot"><Btn v-for="c in asks(r).choices" :key="c" variant="secondary" :disabled="busy" @click="answerRun(r, c)">{{ c }}</Btn></div>
                        </div>

                        <details v-if="r.last_run && r.last_run.steps.length" class="rtn-more">
                            <summary>{{ t('c_personal.rtn_record_title', { state: t(`c_personal.rtn_state_${r.last_run.status}`) }) }}</summary>
                            <ol class="rtn-steps">
                                <li v-for="x in r.last_run.steps" :key="x.position" :value="x.position + 1">
                                    <strong>{{ t(`c_personal.rtn_outcome_${x.outcome}`) }}</strong>
                                    <template v-if="x.tool_name"> {{ x.tool_name }}.</template>
                                    <template v-if="x.said"> {{ x.said }}</template>
                                </li>
                            </ol>
                            <Btn v-if="r.last_run.status === 'waiting' || r.last_run.status === 'resuming'" variant="secondary" size="sm" :disabled="busy" @click="checkAgain"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.rtn_check') }}</Btn>
                        </details>
                        <p v-if="said[r.id] || r.last_said" class="frame-row-s" role="status">{{ t('c_personal.vrt_last_said', { text: said[r.id] || r.last_said }) }}</p>
                    </div>
                    <div class="frame-row-end">
                        <span v-if="!r.enabled" class="frame-chip frame-chip--muted"><Icon name="power" size="sm" />{{ t('c_personal.vrt_off') }}</span>
                        <span v-if="isWaiting(r)" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_personal.rtn_state_waiting') }}</span>
                        <Btn variant="primary" size="sm" :disabled="busy" :aria-label="t('c_me_routines.rtn_run_one', { name: r.name })" @click="runNow(r)"><Icon name="play" size="sm" />{{ t('c_personal.vrt_run') }}</Btn>
                        <Btn v-if="!r.is_flow" variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_me_routines.rtn_change_one', { name: r.name })" @click="edit(r)"><Icon name="pencil" size="sm" />{{ t('c_personal.vrt_change') }}</Btn>
                        <Link v-else :href="`/workspace/routines/editor?id=${r.id}`" class="btn btn--secondary btn--sm" :aria-label="t('c_personal.wfe_flow_note')"><Icon name="pencil" size="sm" />{{ t('c_me_routines.rtn_in_editor') }}</Link>
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_me_routines.rtn_remove_one', { name: r.name })" @click="remove(r)"><Icon name="trash" size="sm" />{{ t('c_personal.ws_remove') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <section id="vrt-form" class="frame-card" aria-labelledby="vrt-edit">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon :name="form.id ? 'pencil' : 'plus'" size="sm" /></span><h2 id="vrt-edit">{{ form.id ? t('c_personal.vrt_edit_title') : t('c_personal.vrt_new_title') }}</h2></div>
            <form class="rtn-form" @submit.prevent="save">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.vrt_name')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.name" required maxlength="80" :placeholder="t('c_personal.vrt_name_example')"></template>
                    </Field>
                    <Field :label="t('c_personal.vrt_phrase')" :hint="t('c_personal.vrt_phrase_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="form.phrase" maxlength="80" :placeholder="t('c_personal.vrt_phrase_example')" :aria-describedby="describedBy"></template>
                    </Field>
                </div>

                <fieldset class="rtn-set">
                    <legend>{{ t('c_personal.vrt_steps') }}</legend>
                    <p class="frame-row-s">{{ t('c_personal.vrt_steps_hint') }}</p>
                    <ol class="rtn-edit-steps">
                        <li v-for="(s, i) in form.steps" :key="i" class="rtn-edit-step">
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
                                    <p class="frame-row-s">{{ toolOf(s).does }} {{ t('c_personal.rtn_reads', { what: toolOf(s).reads }) }} {{ t('c_personal.rtn_writes', { what: toolOf(s).writes }) }}</p>
                                    <!-- The advance approval is for exact values. A changed value removes it, and the person ticks the box again. -->
                                    <div class="rtn-values" @input="s.pre_approved = false" @change="s.pre_approved = false">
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
                                            <p class="frame-row-s">{{ t('c_personal.rtn_free_hint') }}</p>
                                            <div v-for="(row, n) in s.free" :key="n" class="me-form-pair rtn-free">
                                                <Field :label="t('c_personal.rtn_free_name')">
                                                    <template #control="{ id }"><input :id="id" class="field-input" v-model="row.name" maxlength="40" pattern="[a-z][a-z0-9_]*"></template>
                                                </Field>
                                                <Field :label="t('c_personal.rtn_free_value')">
                                                    <template #control="{ id }"><input :id="id" class="field-input" v-model="row.value" maxlength="300"></template>
                                                </Field>
                                                <div><Btn variant="ghost" size="sm" @click="s.free.splice(n, 1); s.pre_approved = false"><Icon name="trash" size="sm" />{{ t('c_personal.rtn_free_remove') }}</Btn></div>
                                            </div>
                                            <div><Btn variant="secondary" size="sm" :disabled="s.free.length >= tool_values_max" @click="s.free.push({ name: '', value: '' })"><Icon name="plus" size="sm" />{{ t('c_personal.rtn_free_add') }}</Btn></div>
                                        </template>
                                    </div>
                                    <p v-if="!stepChanges(s)" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.rtn_runs_freely') }}</p>
                                    <template v-else-if="toolOf(s).can_pre_approve">
                                        <CheckboxField v-model="s.pre_approved">{{ t('c_personal.rtn_pre_approve') }}</CheckboxField>
                                        <p class="frame-row-s">{{ s.pre_approved ? t('c_personal.rtn_pre_on_hint') : t('c_personal.rtn_asks_hint') }}</p>
                                    </template>
                                    <p v-else class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.rtn_always_asks') }}</p>
                                </template>
                            </template>
                            <Field v-if="needsWords(s.kind)" :label="t(`c_personal.vrt_words_${s.kind}`)">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="s.text" required maxlength="300"></template>
                            </Field>
                            <p v-if="s.kind === 'scene' && !home_assistant" class="frame-row-s">{{ t('c_personal.vrt_scene_needs') }} <Link href="/connections/services">{{ t('c_personal.vrt_scene_connect') }}</Link></p>
                            <div class="frame-card-foot">
                                <Btn variant="secondary" size="sm" :disabled="i === 0" @click="moveStep(i, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.vrt_up') }}</Btn>
                                <Btn variant="secondary" size="sm" :disabled="i === form.steps.length - 1" @click="moveStep(i, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.vrt_down') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="form.steps.length === 1" @click="dropStep(i)"><Icon name="trash" size="sm" />{{ t('c_personal.vrt_step_remove') }}</Btn>
                            </div>
                        </li>
                    </ol>
                    <Btn variant="secondary" :disabled="form.steps.length >= max_steps" @click="addStep"><Icon name="plus" size="sm" />{{ t('c_personal.vrt_step_add') }}</Btn>
                </fieldset>

                <fieldset class="rtn-set">
                    <legend>{{ t('c_personal.vrt_time_title') }}</legend>
                    <Field :label="t('c_personal.vrt_time')" :hint="t('c_personal.vrt_time_hint', { zone: timezone })">
                        <template #control="{ id, describedBy }"><input :id="id" class="field-input rtn-time" v-model="form.run_at" type="time" :aria-describedby="describedBy"></template>
                    </Field>
                    <div v-if="form.run_at" class="me-seg" role="group" :aria-label="t('c_personal.wfe_days')">
                        <CheckboxField v-for="d in DAYS" :key="d" :model-value="form.days.includes(d)" @update:model-value="on => { form.days = on ? [...form.days, d] : form.days.filter(x => x !== d); }">{{ t(`c_personal.vrt_day_${d}`) }}</CheckboxField>
                    </div>
                    <p v-if="form.run_at" class="frame-row-s">{{ t('c_personal.vrt_days_hint') }}</p>
                </fieldset>

                <CheckboxField v-model="form.enabled">{{ t('c_personal.vrt_enabled') }}</CheckboxField>
                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="busy"><Icon name="check" size="sm" />{{ t('c_personal.vrt_save') }}</Btn>
                    <Btn v-if="form.id" variant="secondary" :disabled="busy" @click="reset">{{ t('c_personal.vrt_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <!-- Lane routine-pack (W-0677): the built-in templates. Step one picks a template, step two fills its places and adds it. -->
        <section id="rpk-templates" class="frame-card" aria-labelledby="rpk-templates-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 id="rpk-templates-h">{{ t('c_personal.rpk_templates_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.rpk_templates_intro') }}</p>
            <template v-if="!picked">
                <EmptyState v-if="!templates.length" icon="sparkles" :title="t('c_me_routines.rpk_none')" :body="t('c_me_routines.rpk_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="tpl in templates" :key="tpl.id" class="frame-row rtn-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t(`c_personal.rpk_tpl_${tpl.id}`) }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.rpk_tpl_${tpl.id}_about`) }}</span>
                            <span v-if="tpl.needs" class="frame-row-s">{{ t('c_me_routines.rpk_need_first', { need: t(`c_me_routines.rpk_need_${tpl.needs}`) }) }}</span>
                            <span class="frame-row-s">{{ t('c_me_routines.rpk_steps', { steps: tpl.steps.map(s => s.tool_name || s.label || t(`c_personal.vrt_kind_${s.kind}`)).join(' · ') }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <Btn variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_me_routines.rpk_use_one', { name: t(`c_personal.rpk_tpl_${tpl.id}`) })" @click="pickTemplate(tpl)"><Icon name="plus" size="sm" />{{ t('c_personal.rpk_use') }}</Btn>
                        </span>
                    </li>
                </ul>
            </template>
            <form v-else class="rtn-form" @submit.prevent="addTemplate">
                <h3>{{ t('c_personal.rpk_step_two', { name: t(`c_personal.rpk_tpl_${picked.id}`) }) }}</h3>
                <p class="frame-row-s">{{ t('c_personal.rpk_step_two_hint') }}</p>
                <Field :label="t('c_personal.vrt_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="pickForm.name" required maxlength="80"></template>
                </Field>
                <template v-for="f in picked.fills" :key="f.key">
                    <Field :label="t(`c_personal.rpk_fill_${f.kind}`)" :hint="t(`c_personal.rpk_fill_${f.kind}_hint`)">
                        <template #control="{ id, describedBy }">
                            <input :id="id" class="field-input" :type="fillInput(f.kind)" v-model="pickForm.values[f.key]" maxlength="300" autocomplete="off" :aria-describedby="describedBy"
                                :required="f.kind === 'time' || f.kind === 'minutes'" v-bind="bounds(f.kind)">
                        </template>
                    </Field>
                </template>
                <p v-if="picked.run_at" class="frame-row-s">{{ t('c_personal.vrt_time_hint', { zone: timezone }) }}</p>
                <p class="frame-row-s">{{ t('c_personal.rpk_asks_first') }}</p>
                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="busy"><Icon name="check" size="sm" />{{ t('c_personal.rpk_add') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="picked = null">{{ t('c_personal.vrt_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <!-- Lane routine-pack (W-0677): the flows of a feature package come in as routines, switched off, with a report. -->
        <section class="frame-card" aria-labelledby="rpk-import">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="rpk-import">{{ t('c_personal.rpk_import_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.rpk_import_intro') }}</p>
            <div class="rtn-form">
                <Field :label="t('c_personal.rpk_import_file')">
                    <template #control="{ id }"><input :id="id" type="file" accept="application/json,.json" class="field-input" :disabled="busy" @change="importPackage"></template>
                </Field>
                <Field :label="t('c_personal.rpk_import_paste')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="packText" rows="4" maxlength="262144" autocomplete="off"></textarea></template>
                </Field>
                <div><Btn variant="secondary" :disabled="busy || !packText" @click="importPackage()">{{ t('c_personal.rpk_import_go') }}</Btn></div>
            </div>
            <div v-if="packReport" class="rpk-report" role="region" :aria-label="t('c_personal.rpk_report_title')">
                <h3>{{ t('c_personal.rpk_report_title') }}</h3>
                <p class="frame-row-s">{{ t('c_personal.rpk_report_features', { n: packReport.features }) }}</p>
                <ul class="frame-list">
                    <li v-for="f in packReport.flows" :key="f.key + (f.routine_id || '')" class="frame-row rtn-row">
                        <div class="frame-row-main">
                            <span class="frame-row-t">{{ f.name }}</span>
                            <p v-if="f.problem" class="field-error">{{ f.problem }}</p>
                            <p v-if="f.trigger" class="frame-row-s">{{ f.trigger }}</p>
                            <ol v-if="f.lines.length" class="rtn-steps">
                                <li v-for="l in f.lines" :key="l.n">
                                    <span v-if="l.state === 'marked'" class="frame-chip frame-chip--warn"><Icon name="pencil" size="sm" />{{ t('c_personal.rpk_line_marked') }}</span>
                                    <span v-else class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.rpk_line_mapped') }}</span>
                                    {{ l.label }}<template v-if="l.reason">. {{ l.reason }}</template>
                                </li>
                            </ol>
                            <ul v-if="f.left_out.length" class="rtn-steps">
                                <li v-for="(w, i) in f.left_out" :key="i">{{ w }}</li>
                            </ul>
                            <template v-if="f.fills.length">
                                <p class="frame-row-s">{{ t('c_personal.rpk_taken_out') }}</p>
                                <ul class="rtn-steps">
                                    <li v-for="x in f.fills" :key="x.key">{{ t(`c_personal.rpk_fill_${x.kind}`) }}: {{ x.where }}<template v-if="!x.open"> ({{ t('c_personal.rpk_fill_closed') }})</template></li>
                                </ul>
                            </template>
                            <form v-if="f.routine_id && f.fills.some(x => x.open)" class="rtn-form" @submit.prevent="fillRoutine(f)">
                                <p>{{ t('c_personal.rpk_fills_intro') }}</p>
                                <template v-for="x in f.fills.filter(y => y.open)" :key="x.key">
                                    <p v-if="x.kind === 'secret'" class="frame-row-s">{{ t('c_personal.rpk_fill_secret_note', { where: x.where }) }}</p>
                                    <Field v-else :label="t(`c_personal.rpk_fill_${x.kind}`)" :hint="x.where">
                                        <template #control="{ id, describedBy }">
                                            <input :id="id" class="field-input" :type="fillInput(x.kind)" v-model="fillForms[f.routine_id][x.key]" maxlength="300" autocomplete="off" :aria-describedby="describedBy">
                                        </template>
                                    </Field>
                                </template>
                                <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.rpk_fill_save') }}</Btn></div>
                            </form>
                        </div>
                        <div class="frame-row-end">
                            <span v-if="f.group" class="frame-chip frame-chip--info"><Icon name="box" size="sm" />{{ t(`c_personal.rpk_group_${f.group}`) }}</span>
                            <Link v-if="f.routine_id" :href="`/workspace/routines/editor?id=${f.routine_id}`" class="btn btn--secondary btn--sm"><Icon name="pencil" size="sm" />{{ t('c_personal.rpk_open_editor') }}</Link>
                        </div>
                    </li>
                </ul>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
.rtn-row { align-items: flex-start; flex-wrap: wrap; }
.rtn-row > .frame-row-main { flex: 1 1 18rem; gap: var(--space-1); }
.rtn-note { margin: 0; }
.rtn-more summary { cursor: pointer; min-block-size: var(--frame-target); display: flex; align-items: center; font-weight: 600; }
.rtn-steps { margin: 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-1); overflow-wrap: anywhere; }
.rtn-wait { margin-block: var(--space-2); padding: var(--space-3); border: 2px solid var(--status-warning); border-radius: var(--radius-lg); }
.rtn-wait h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.rtn-form { display: grid; gap: var(--space-3); max-inline-size: 48rem; }
.rtn-set { border: 0; padding: 0; margin: 0; display: grid; gap: var(--space-3); min-inline-size: 0; }
.rtn-set legend { font-weight: 600; font-size: var(--text-lg); padding: 0; margin-block-end: var(--space-2); }
.rtn-edit-steps { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.rtn-edit-step { display: grid; gap: var(--space-3); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); overflow-wrap: anywhere; }
.rtn-values { display: grid; gap: var(--space-3); }
.rtn-free { align-items: end; }
.rtn-time { max-inline-size: 12rem; }
.rpk-report { margin-block-start: var(--space-4); }
</style>

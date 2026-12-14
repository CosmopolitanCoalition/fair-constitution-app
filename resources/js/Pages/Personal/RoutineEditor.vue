<script setup>
/**
 * W-0755 - the workflow editor. A routine is a trigger and a chart of steps.
 * The chart draws each step as a box and a test step's two ways as two labelled lines. The same
 * routine is also a list, for a phone and for a screen reader. Every box and every list row is
 * reached with the keyboard and with a touch. A test run shows what each step would do, and the
 * result of each step of the last run is shown on its box. A routine moves in and out as a file.
 * Text from a file, a hook or a step is shown as text only: Vue escapes it.
 */
import { ref, computed, onMounted } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    routines: { type: Array, default: () => [] },
    selected: { type: String, default: null },
    kinds: { type: Array, default: () => [] },
    tools: { type: Array, default: () => [] },
    owners: { type: Array, default: () => [] },
    limits: { type: Object, default: () => ({}) },
    ready: { type: Boolean, default: false },
    timezone: { type: String, default: 'UTC' },
});
const { t } = useI18n();
const list = ref(props.routines);
const busy = ref(false), error = ref(''), notice = ref('');
const view = ref('chart');
const current = ref(null); // the saved routine, with its last run
const test = ref(null); // the result of the last test run
const hookUrl = ref('');
const chosen = ref(0); // the place of the step being changed
const DAYS = [1, 2, 3, 4, 5, 6, 7];
const WORD_KINDS = ['say', 'add_task', 'scene'];
const toolsById = computed(() => Object.fromEntries(props.tools.flatMap(g => g.tools.map(x => [x.id, x]))));

const blankStep = (id, kind = 'say') => ({ id, kind, label: '', next: '', text: '', tool: '', args: {}, map: {}, pre_approved: false,
    test: '', then: 'end', else: 'end', minutes: '', until: '', question: '', choices: '', name: '', value: '', from: '' });
const blank = () => ({ id: null, name: '', phrase: '', run_at: '', days: [], repeat_minutes: '', enabled: true, owner: 'person', steps: [blankStep('s1')] });
const draft = ref(blank());

/** A free step id: "s" and the first number not used. */
const freeId = () => {
    const used = new Set(draft.value.steps.map(s => s.id));
    let n = 1;
    while (used.has(`s${n}`)) n++;
    return `s${n}`;
};

/** A stored step as the page keeps it while it is changed. */
const fromStored = s => Object.assign(blankStep(s.id, s.kind), {
    label: s.label || '', next: s.next || '', text: s.text || '', tool: s.tool || '', args: { ...(s.args || {}) }, map: { ...(s.map || {}) },
    pre_approved: !!s.pre_approved, test: s.test || '', then: s.then || 'end', else: s.else || 'end',
    minutes: s.minutes ?? '', until: s.until || '', question: s.question || '', choices: (s.choices || []).join(', '),
    name: s.name || '', value: s.value ?? '', from: s.from || '',
});

/** A step as it is sent to the node: the shared fields and the fields of its kind, nothing empty. */
const toStored = s => {
    const out = { id: s.id, kind: s.kind };
    if (s.label) out.label = s.label;
    if (s.next && s.kind !== 'condition' && s.kind !== 'stop') out.next = s.next;
    if (WORD_KINDS.includes(s.kind) || s.kind === 'stop') { if (s.text) out.text = s.text; }
    if (s.kind === 'tool') {
        out.tool = s.tool;
        out.args = Object.fromEntries(Object.entries(s.args).filter(([k, v]) => v !== '' && v !== null && v !== undefined && v !== false && !s.map[k]));
        const map = Object.fromEntries(Object.entries(s.map).filter(([, v]) => v));
        if (Object.keys(map).length) out.map = map;
        out.pre_approved = !!s.pre_approved && !Object.keys(map).length;
    }
    if (s.kind === 'condition') Object.assign(out, { test: s.test, then: s.then || 'end', else: s.else || 'end' });
    if (s.kind === 'wait') { if (s.until) out.until = s.until; else out.minutes = Number(s.minutes) || ''; }
    if (s.kind === 'ask') Object.assign(out, { question: s.question, choices: s.choices.split(',').map(c => c.trim()).filter(Boolean) });
    if (s.kind === 'set') { out.name = s.name; if (s.from) out.from = s.from; else out.value = s.value; }
    if (s.kind === 'notice') { out.text = s.text; if (s.from) out.from = s.from; }
    return out;
};

// ---- The chart ----------------------------------------------------------------------------
const W = 190, H = 58, GX = 40, GY = 46, PAD = 16;
/** The ways out of one step: each with the id it goes to and a label for a test step. */
const waysOut = (s, i) => {
    const steps = draft.value.steps;
    if (s.kind === 'condition') return [{ to: s.then || 'end', label: 'yes' }, { to: s.else || 'end', label: 'no' }];
    if (s.kind === 'stop') return [{ to: 'end', label: '' }];
    return [{ to: s.next || steps[i + 1]?.id || 'end', label: '' }];
};
const chart = computed(() => {
    const steps = draft.value.steps;
    const at = Object.fromEntries(steps.map((s, i) => [s.id, i]));
    const depth = Array(steps.length).fill(-1);
    // Each step sits one row below the first step that leads to it.
    if (steps.length) depth[0] = 0;
    const queue = steps.length ? [0] : [];
    while (queue.length) {
        const i = queue.shift();
        for (const w of waysOut(steps[i], i)) {
            const j = at[w.to];
            if (j !== undefined && depth[j] < 0) { depth[j] = depth[i] + 1; queue.push(j); }
        }
    }
    let deepest = Math.max(0, ...depth);
    depth.forEach((d, i) => { if (d < 0) depth[i] = ++deepest; });
    const columns = {};
    const boxes = steps.map((s, i) => {
        const col = columns[depth[i]] = (columns[depth[i]] ?? -1) + 1;
        return { i, s, x: PAD + col * (W + GX), y: PAD + depth[i] * (H + GY) };
    });
    const endBox = { x: PAD, y: PAD + (deepest + 1) * (H + GY), w: W, h: 36 };
    const lines = [];
    boxes.forEach(b => waysOut(b.s, b.i).forEach((w, k) => {
        const target = at[w.to] !== undefined ? boxes[at[w.to]] : null;
        const sx = b.x + (w.label ? (k === 0 ? W * 0.3 : W * 0.7) : W / 2), sy = b.y + H;
        const tx = target ? target.x + W / 2 : endBox.x + W / 2, ty = target ? target.y : endBox.y;
        // A line back up to an earlier row goes around the right side of the boxes.
        const back = target && target.y <= b.y;
        const d = back
            ? `M ${b.x + W} ${b.y + H / 2} C ${b.x + W + 60} ${b.y + H / 2}, ${target.x + W + 60} ${target.y + H / 2}, ${target.x + W} ${target.y + H / 2}`
            : `M ${sx} ${sy} C ${sx} ${sy + GY / 2}, ${tx} ${ty - GY / 2}, ${tx} ${ty}`;
        lines.push({ key: `${b.s.id}-${k}`, d, label: w.label, lx: back ? b.x + W + 20 : (sx + tx) / 2 + 4, ly: back ? b.y + H / 2 - 4 : (sy + ty) / 2 });
    }));
    const width = Math.max(W + 2 * PAD, ...boxes.map(b => b.x + W + 90 + PAD));
    return { boxes, lines, endBox, width, height: endBox.y + endBox.h + PAD };
});

/** The newest result of each step: from the test run when one is shown, else from the last run. */
const results = computed(() => {
    const rows = test.value ? test.value.steps : (current.value?.last_run?.steps || []);
    const out = {};
    for (const r of rows) if (r.step_id) out[r.step_id] = r;
    return out;
});
const outcomeWord = o => t(`c_personal.wfe_out_${o}`);

// ---- Words for a step ---------------------------------------------------------------------
const kindWord = k => t(`c_personal.wfe_kind_${k}`);
const stepTitle = s => s.label || kindWord(s.kind);
const stepLine = s => {
    if (s.kind === 'tool') return toolsById.value[s.tool]?.name || s.tool || t('c_personal.wfe_pick_tool');
    if (s.kind === 'condition') return s.test;
    if (s.kind === 'wait') return s.until ? t('c_personal.wfe_wait_until', { time: s.until }) : t('c_personal.wfe_wait_minutes', { n: s.minutes || 0 });
    if (s.kind === 'ask') return s.question;
    if (s.kind === 'set') return `${s.name} = ${s.from || s.value}`;
    return s.text || '';
};
const goesTo = (s, i) => waysOut(s, i).map(w => (w.label ? `${t(`c_personal.wfe_way_${w.label}`)}: ` : '') + (w.to === 'end' ? t('c_personal.wfe_end') : w.to)).join(', ');

// ---- Changing the steps -------------------------------------------------------------------
const step = computed(() => draft.value.steps[chosen.value] || null);
const otherIds = computed(() => draft.value.steps.map(s => s.id).filter(id => id !== step.value?.id));
const tool = computed(() => (step.value?.kind === 'tool' ? toolsById.value[step.value.tool] || null : null));
const choose = i => { chosen.value = i; };
const addStep = () => {
    const steps = draft.value.steps;
    if (steps.length >= (props.limits.max_steps || 40)) return;
    const at = Math.min(chosen.value + 1, steps.length);
    const s = blankStep(freeId());
    const before = steps[chosen.value];
    // A step that named its next step now goes to the new step, and the new step goes on to that one.
    if (before && before.next && before.kind !== 'condition') { s.next = before.next; before.next = s.id; }
    steps.splice(at, 0, s);
    chosen.value = at;
};
const removeStep = () => {
    const steps = draft.value.steps;
    if (steps.length <= 1 || !step.value) return;
    const gone = step.value;
    const i = chosen.value;
    const after = gone.kind === 'condition' ? 'end' : gone.next || steps[i + 1]?.id || 'end';
    steps.splice(i, 1);
    // Every line that went to the removed step now goes where the removed step went.
    for (const s of steps) {
        if (s.next === gone.id) s.next = after === s.id ? '' : after;
        if (s.then === gone.id) s.then = after;
        if (s.else === gone.id) s.else = after;
    }
    chosen.value = Math.max(0, i - 1);
};
const moveStep = by => {
    const steps = draft.value.steps, i = chosen.value, j = i + by;
    if (j < 0 || j >= steps.length) return;
    [steps[i], steps[j]] = [steps[j], steps[i]];
    chosen.value = j;
};
const pickTool = () => { step.value.args = {}; step.value.map = {}; step.value.pre_approved = false; };
const onKey = (e, i) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(i); document.getElementById('wfe-step-form')?.focus(); } };

// ---- Talking to the node ------------------------------------------------------------------
async function call(path, method = 'GET', data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/routines${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        // Only the editor's own routes send the editor's list. The decide route of the routines page sends another shape.
        if (j.routines && path.startsWith('/flow')) list.value = j.routines;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const load = routine => {
    current.value = routine; test.value = null; hookUrl.value = ''; chosen.value = 0;
    draft.value = { id: routine.id, name: routine.name, phrase: routine.phrase || '', run_at: routine.run_at || '', days: [...routine.days],
        repeat_minutes: routine.repeat_minutes ?? '', enabled: routine.enabled, owner: routine.owner_kind === 'person' ? 'person' : `${routine.owner_kind}:${routine.owner_id}`,
        steps: routine.steps.map(fromStored) };
};
const open = async id => { const j = await call(`/flow/${id}`); if (j) load(j.routine); };
const fresh = () => { current.value = null; test.value = null; hookUrl.value = ''; chosen.value = 0; draft.value = blank(); };
async function save() {
    const f = draft.value;
    const [ownerKind, ownerId] = f.owner === 'person' ? ['person', null] : f.owner.split(':');
    const body = { name: f.name, phrase: f.phrase || null, run_at: f.run_at || null, days: f.days, enabled: f.enabled,
        repeat_minutes: f.repeat_minutes === '' ? null : Number(f.repeat_minutes), steps: f.steps.map(toStored) };
    if (!f.id) Object.assign(body, { owner_kind: ownerKind, owner_id: ownerId });
    const j = await call(f.id ? `/flow/${f.id}` : '/flow', f.id ? 'PUT' : 'POST', body);
    if (j) { load(j.routine); notice.value = t('c_personal.wfe_saved'); }
}
const runNow = async () => { const j = await call(`/flow/${draft.value.id}/run`, 'POST'); if (j) { load(j.routine); notice.value = j.said; } };
const dryRun = async () => { const j = await call(`/flow/${draft.value.id}/dry`, 'POST', {}); if (j) { test.value = j.test; notice.value = t('c_personal.wfe_tested'); } };
const remove = async () => { if (await call(`/flow/${draft.value.id}`, 'DELETE')) { fresh(); notice.value = t('c_personal.wfe_removed'); } };
const makeHook = async () => { const j = await call(`/flow/${draft.value.id}/hook`, 'POST'); if (j) { hookUrl.value = j.hook.url; current.value.hook = { hint: j.hook.hint }; } };
const dropHook = async () => { if (await call(`/flow/${draft.value.id}/hook`, 'DELETE')) { hookUrl.value = ''; current.value.hook = null; } };
const decide = async approve => { const run = current.value.last_run; if (await call(`/runs/${run.id}/decide`, 'POST', { approve })) open(draft.value.id); };
const pick = async choice => { const run = current.value.last_run; if (await call(`/runs/${run.id}/answer`, 'POST', { choice })) open(draft.value.id); };
async function importFile(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    const text = await file.text();
    e.target.value = '';
    const j = await call('/flow/import', 'POST', { text });
    if (j) { load(j.routine); notice.value = t('c_personal.wfe_imported'); }
}
const waiting = computed(() => current.value?.last_run?.status === 'waiting' ? current.value.last_run : null);

onMounted(() => {
    // A narrow screen starts with the list. The chart is one tap away.
    if (window.matchMedia?.('(max-width: 640px)').matches) view.value = 'list';
    if (props.selected) open(props.selected);
});
</script>

<template>
    <PageScaffold :title="t('c_personal.wfe_title')">
        <template #intro>{{ t('c_personal.wfe_intro') }}</template>
        <p><Link href="/workspace/routines">{{ t('c_personal.wfe_to_routines') }}</Link></p>
        <p v-if="!ready" class="muted" role="status">{{ t('c_personal.wfe_not_ready') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="wfe-mine">
            <h2 id="wfe-mine">{{ t('c_personal.wfe_mine') }}</h2>
            <p v-if="!list.length" class="muted">{{ t('c_personal.wfe_none') }}</p>
            <ul class="wfe-routines">
                <li v-for="r in list" :key="r.id">
                    <button type="button" class="wfe-link" :aria-current="draft.id === r.id ? 'true' : undefined" @click="open(r.id)">{{ r.name }}</button>
                    <span class="muted"> {{ t('c_personal.wfe_steps_count', { n: r.steps }) }}</span>
                    <span v-if="r.owner_kind !== 'person'" class="settings-pill">{{ t(`c_personal.wfe_owner_${r.owner_kind}`, { name: r.owner_name || '' }) }}</span>
                    <span v-if="!r.enabled" class="settings-pill">{{ t('c_personal.wfe_off') }}</span>
                </li>
            </ul>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="fresh">{{ t('c_personal.wfe_new') }}</Btn>
                <label class="btn btn--secondary">
                    {{ t('c_personal.wfe_import') }}
                    <input type="file" accept="application/json,.json" class="visually-hidden" @change="importFile">
                </label>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="wfe-edit">
            <h2 id="wfe-edit">{{ draft.id ? t('c_personal.wfe_edit_title', { name: draft.name }) : t('c_personal.wfe_new_title') }}</h2>
            <p v-if="current && !current.can_edit" class="muted">{{ t('c_personal.wfe_read_only') }}</p>

            <fieldset>
                <legend>{{ t('c_personal.wfe_trigger') }}</legend>
                <p class="muted">{{ t('c_personal.wfe_trigger_hint', { zone: timezone }) }}</p>
                <label class="wfe-field">{{ t('c_personal.wfe_name') }}<input v-model="draft.name" class="field-input" maxlength="80" required></label>
                <label v-if="!draft.id && owners.length" class="wfe-field">{{ t('c_personal.wfe_owner') }}
                    <select v-model="draft.owner" class="select">
                        <option value="person">{{ t('c_personal.wfe_owner_me') }}</option>
                        <option v-for="o in owners" :key="o.id" :value="`${o.kind}:${o.id}`">{{ t(`c_personal.wfe_owner_${o.kind}`, { name: o.name }) }}</option>
                    </select>
                </label>
                <label class="wfe-field">{{ t('c_personal.wfe_phrase') }}<input v-model="draft.phrase" class="field-input" maxlength="80"></label>
                <label class="wfe-field">{{ t('c_personal.wfe_run_at') }}<input v-model="draft.run_at" type="time" class="field-input"></label>
                <div role="group" :aria-label="t('c_personal.wfe_days')" class="cluster">
                    <label v-for="d in DAYS" :key="d"><input v-model="draft.days" type="checkbox" :value="d"> {{ t(`c_personal.vrt_day_${d}`) }}</label>
                </div>
                <label class="wfe-field">{{ t('c_personal.wfe_repeat', { min: limits.repeat_min, max: limits.repeat_max }) }}
                    <input v-model="draft.repeat_minutes" type="number" :min="limits.repeat_min" :max="limits.repeat_max" class="field-input" inputmode="numeric">
                </label>
                <label><input v-model="draft.enabled" type="checkbox"> {{ t('c_personal.wfe_enabled') }}</label>
                <div v-if="draft.id && current?.can_edit" class="wfe-hook">
                    <p class="muted">{{ current.hook ? t('c_personal.wfe_hook_on', { hint: current.hook.hint }) : t('c_personal.wfe_hook_off') }}</p>
                    <p v-if="hookUrl" role="status">{{ t('c_personal.wfe_hook_once') }} <code class="wfe-code">{{ hookUrl }}</code></p>
                    <div class="cluster">
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="makeHook">{{ current.hook ? t('c_personal.wfe_hook_new') : t('c_personal.wfe_hook_make') }}</Btn>
                        <Btn v-if="current.hook" variant="secondary" size="sm" :disabled="busy" @click="dropHook">{{ t('c_personal.wfe_hook_remove') }}</Btn>
                    </div>
                </div>
            </fieldset>

            <div class="cluster" role="group" :aria-label="t('c_personal.wfe_view')">
                <Btn variant="secondary" size="sm" :pressed="view === 'chart'" @click="view = 'chart'">{{ t('c_personal.wfe_view_chart') }}</Btn>
                <Btn variant="secondary" size="sm" :pressed="view === 'list'" @click="view = 'list'">{{ t('c_personal.wfe_view_list') }}</Btn>
            </div>
            <p v-if="test" class="muted" role="status">{{ t('c_personal.wfe_showing_test', { state: t(`c_personal.wfe_state_${test.status}`) }) }}</p>
            <p v-else-if="current?.last_run" class="muted">{{ t('c_personal.wfe_showing_run', { state: t(`c_personal.wfe_state_${current.last_run.status}`) }) }}</p>

            <div v-if="view === 'chart'" class="wfe-chart-wrap">
                <svg :viewBox="`0 0 ${chart.width} ${chart.height}`" :width="chart.width" :height="chart.height" class="wfe-chart" role="group" :aria-label="t('c_personal.wfe_chart_label')">
                    <defs>
                        <marker id="wfe-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M 0 0 L 10 5 L 0 10 z" class="wfe-arrow" /></marker>
                    </defs>
                    <g v-for="l in chart.lines" :key="l.key" aria-hidden="true">
                        <path :d="l.d" class="wfe-line" marker-end="url(#wfe-arrow)" />
                        <text v-if="l.label" :x="l.lx" :y="l.ly" class="wfe-line-label">{{ t(`c_personal.wfe_way_${l.label}`) }}</text>
                    </g>
                    <g v-for="b in chart.boxes" :key="b.s.id" role="button" tabindex="0" class="wfe-box" :class="{ 'is-chosen': b.i === chosen, [`is-${results[b.s.id]?.outcome}`]: !!results[b.s.id] }"
                        :aria-label="t('c_personal.wfe_box_label', { n: b.i + 1, title: stepTitle(b.s), line: stepLine(b.s), result: results[b.s.id] ? outcomeWord(results[b.s.id].outcome) : t('c_personal.wfe_no_result') })"
                        :aria-pressed="b.i === chosen ? 'true' : 'false'" @click="choose(b.i)" @keydown="onKey($event, b.i)">
                        <rect :x="b.x" :y="b.y" :width="W" :height="H" rx="8" />
                        <text :x="b.x + 10" :y="b.y + 20" class="wfe-box-title">{{ (stepTitle(b.s) || '').slice(0, 24) }}</text>
                        <text :x="b.x + 10" :y="b.y + 38" class="wfe-box-line">{{ (stepLine(b.s) || '').slice(0, 28) }}</text>
                        <text v-if="results[b.s.id]" :x="b.x + 10" :y="b.y + 52" class="wfe-box-result">{{ outcomeWord(results[b.s.id].outcome) }}</text>
                        <text :x="b.x + W - 10" :y="b.y + 20" text-anchor="end" class="wfe-box-id">{{ b.s.id }}</text>
                    </g>
                    <g aria-hidden="true">
                        <rect :x="chart.endBox.x" :y="chart.endBox.y" :width="chart.endBox.w" :height="chart.endBox.h" rx="18" class="wfe-end" />
                        <text :x="chart.endBox.x + chart.endBox.w / 2" :y="chart.endBox.y + 23" text-anchor="middle">{{ t('c_personal.wfe_end') }}</text>
                    </g>
                </svg>
            </div>

            <ol v-else class="wfe-list">
                <li v-for="(s, i) in draft.steps" :key="s.id" :class="{ 'is-chosen': i === chosen }">
                    <button type="button" class="wfe-link" :aria-pressed="i === chosen ? 'true' : 'false'" @click="choose(i)">{{ t('c_personal.wfe_step_n', { n: i + 1, title: stepTitle(s) }) }}</button>
                    <span class="muted"> ({{ s.id }})</span>
                    <p>{{ stepLine(s) }}</p>
                    <p class="muted">{{ t('c_personal.wfe_goes_to', { to: goesTo(s, i) }) }}</p>
                    <p v-if="results[s.id]"><strong>{{ outcomeWord(results[s.id].outcome) }}</strong><template v-if="results[s.id].said"> {{ results[s.id].said }}</template></p>
                </li>
            </ol>

            <fieldset v-if="step" id="wfe-step-form" tabindex="-1">
                <legend>{{ t('c_personal.wfe_step_n', { n: chosen + 1, title: stepTitle(step) }) }}</legend>
                <label class="wfe-field">{{ t('c_personal.wfe_kind') }}
                    <select v-model="step.kind" class="select"><option v-for="k in kinds" :key="k" :value="k">{{ kindWord(k) }}</option></select>
                </label>
                <label class="wfe-field">{{ t('c_personal.wfe_label') }}<input v-model="step.label" class="field-input" maxlength="60"></label>

                <label v-if="[...WORD_KINDS, 'notice', 'stop'].includes(step.kind)" class="wfe-field">{{ t('c_personal.wfe_text') }}<input v-model="step.text" class="field-input" maxlength="300"></label>
                <template v-if="step.kind === 'tool'">
                    <label class="wfe-field">{{ t('c_personal.wfe_tool') }}
                        <select v-model="step.tool" class="select" @change="pickTool">
                            <option value="">{{ t('c_personal.wfe_pick_tool') }}</option>
                            <optgroup v-for="g in tools" :key="g.id" :label="g.name"><option v-for="x in g.tools" :key="x.id" :value="x.id">{{ x.name }}</option></optgroup>
                        </select>
                    </label>
                    <p v-if="tool" class="muted">{{ tool.does }}</p>
                    <div v-for="def in (tool?.args || [])" :key="def.name" class="wfe-arg">
                        <label class="wfe-field">{{ def.label }}
                            <select v-if="def.type === 'choice'" v-model="step.args[def.name]" class="select" :disabled="!!step.map[def.name]"><option value=""></option><option v-for="o in def.options" :key="o" :value="o">{{ o }}</option></select>
                            <input v-else-if="def.type === 'flag'" v-model="step.args[def.name]" type="checkbox" :disabled="!!step.map[def.name]">
                            <input v-else v-model="step.args[def.name]" class="field-input" :type="def.type === 'integer' ? 'number' : 'text'" :disabled="!!step.map[def.name]">
                        </label>
                        <label class="wfe-field muted">{{ t('c_personal.wfe_map') }}<input v-model="step.map[def.name]" class="field-input" :placeholder="t('c_personal.wfe_path_example')"></label>
                    </div>
                    <label v-if="tool && tool.can_pre_approve && !Object.values(step.map).some(Boolean)"><input v-model="step.pre_approved" type="checkbox"> {{ t('c_personal.wfe_pre_approve') }}</label>
                </template>
                <template v-if="step.kind === 'condition'">
                    <label class="wfe-field">{{ t('c_personal.wfe_test') }}<input v-model="step.test" class="field-input" maxlength="300" :placeholder="t('c_personal.wfe_test_example')"></label>
                    <p class="muted">{{ t('c_personal.wfe_test_hint') }}</p>
                    <label class="wfe-field">{{ t('c_personal.wfe_way_yes') }}
                        <select v-model="step.then" class="select"><option value="end">{{ t('c_personal.wfe_end') }}</option><option v-for="id in otherIds" :key="id" :value="id">{{ id }}</option></select>
                    </label>
                    <label class="wfe-field">{{ t('c_personal.wfe_way_no') }}
                        <select v-model="step.else" class="select"><option value="end">{{ t('c_personal.wfe_end') }}</option><option v-for="id in otherIds" :key="id" :value="id">{{ id }}</option></select>
                    </label>
                </template>
                <template v-if="step.kind === 'wait'">
                    <label class="wfe-field">{{ t('c_personal.wfe_minutes', { max: limits.max_wait_minutes }) }}<input v-model="step.minutes" type="number" min="1" :max="limits.max_wait_minutes" class="field-input" :disabled="!!step.until"></label>
                    <label class="wfe-field">{{ t('c_personal.wfe_until') }}<input v-model="step.until" type="time" class="field-input"></label>
                </template>
                <template v-if="step.kind === 'ask'">
                    <label class="wfe-field">{{ t('c_personal.wfe_question') }}<input v-model="step.question" class="field-input" maxlength="200"></label>
                    <label class="wfe-field">{{ t('c_personal.wfe_choices', { max: limits.max_choices }) }}<input v-model="step.choices" class="field-input"></label>
                </template>
                <template v-if="step.kind === 'set'">
                    <label class="wfe-field">{{ t('c_personal.wfe_value_name') }}<input v-model="step.name" class="field-input" maxlength="40"></label>
                    <label class="wfe-field">{{ t('c_personal.wfe_value') }}<input v-model="step.value" class="field-input" maxlength="300" :disabled="!!step.from"></label>
                    <label class="wfe-field">{{ t('c_personal.wfe_map') }}<input v-model="step.from" class="field-input" :placeholder="t('c_personal.wfe_path_example')"></label>
                </template>
                <label v-if="step.kind === 'notice'" class="wfe-field">{{ t('c_personal.wfe_map') }}<input v-model="step.from" class="field-input" :placeholder="t('c_personal.wfe_path_example')"></label>
                <label v-if="step.kind !== 'condition' && step.kind !== 'stop'" class="wfe-field">{{ t('c_personal.wfe_next') }}
                    <select v-model="step.next" class="select">
                        <option value="">{{ t('c_personal.wfe_next_following') }}</option>
                        <option value="end">{{ t('c_personal.wfe_end') }}</option>
                        <option v-for="id in otherIds" :key="id" :value="id">{{ id }}</option>
                    </select>
                </label>
                <div class="cluster">
                    <Btn variant="secondary" size="sm" :disabled="busy" @click="addStep">{{ t('c_personal.wfe_add_step') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy || draft.steps.length <= 1" @click="removeStep">{{ t('c_personal.wfe_remove_step') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy || chosen === 0" @click="moveStep(-1)">{{ t('c_personal.wfe_up') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy || chosen >= draft.steps.length - 1" @click="moveStep(1)">{{ t('c_personal.wfe_down') }}</Btn>
                </div>
                <p v-if="results[step.id]?.said" class="muted">{{ t('c_personal.wfe_step_said', { text: results[step.id].said }) }}</p>
            </fieldset>

            <div v-if="waiting" class="rtn-card" role="group" :aria-label="t('c_personal.wfe_waiting')">
                <h3>{{ t('c_personal.wfe_waiting') }}</h3>
                <template v-if="waiting.approval">
                    <p class="rtn-detail">{{ waiting.approval.detail }}</p>
                    <div class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="decide(true)">{{ t('c_personal.rtn_approve') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="decide(false)">{{ t('c_personal.rtn_refuse') }}</Btn>
                    </div>
                </template>
                <template v-else-if="waiting.question">
                    <p>{{ waiting.question.text }}</p>
                    <div class="cluster"><Btn v-for="c in waiting.question.choices" :key="c" variant="secondary" :disabled="busy" @click="pick(c)">{{ c }}</Btn></div>
                </template>
                <p v-else-if="waiting.wake_at" class="muted">{{ t('c_personal.wfe_wakes', { time: new Date(waiting.wake_at).toLocaleString() }) }}</p>
            </div>

            <div class="cluster">
                <Btn v-if="!current || current.can_edit" variant="primary" :disabled="busy || !ready" @click="save">{{ t('c_personal.wfe_save') }}</Btn>
                <Btn v-if="draft.id && current?.can_edit" variant="secondary" :disabled="busy" @click="dryRun">{{ t('c_personal.wfe_test_run') }}</Btn>
                <Btn v-if="draft.id && current?.can_edit" variant="secondary" :disabled="busy" @click="runNow">{{ t('c_personal.wfe_run') }}</Btn>
                <Btn v-if="draft.id" as="a" variant="secondary" :href="`/workspace/routines/flow/${draft.id}/export`" download>{{ t('c_personal.wfe_export') }}</Btn>
                <Btn v-if="draft.id && current?.can_edit" variant="danger" :disabled="busy" @click="remove">{{ t('c_personal.wfe_remove') }}</Btn>
            </div>
        </section>
    </PageScaffold>
</template>

<style scoped>
.wfe-routines { list-style: none; padding: 0; display: grid; gap: 0.4rem; }
.wfe-link { background: none; border: 0; padding: 0.25rem 0; color: var(--link, inherit); text-decoration: underline; cursor: pointer; font: inherit; min-height: 2.75rem; }
.wfe-field { display: grid; gap: 0.25rem; margin: 0.5rem 0; }
.wfe-chart-wrap { overflow-x: auto; margin: 0.75rem 0; touch-action: pan-x pan-y; }
.wfe-chart { max-width: none; font-size: 12px; }
.wfe-box { cursor: pointer; outline: none; }
.wfe-box rect { fill: var(--surface, #fff); stroke: var(--border, #888); stroke-width: 1.5; }
.wfe-box:focus-visible rect, .wfe-box.is-chosen rect { stroke: var(--focus, #1a5fb4); stroke-width: 3; }
.wfe-box.is-ran rect, .wfe-box.is-approved rect, .wfe-box.is-ran_preapproved rect { stroke: var(--ok, #2e7d32); }
.wfe-box.is-failed rect, .wfe-box.is-rejected rect, .wfe-box.is-expired rect, .wfe-box.is-timeout rect, .wfe-box.is-limit rect { stroke: var(--danger, #b3261e); }
.wfe-box.is-waiting rect, .wfe-box.is-skipped rect, .wfe-box.is-dry rect { stroke-dasharray: 5 3; }
.wfe-box text { fill: var(--text, #222); }
.wfe-box-title { font-weight: 600; }
.wfe-box-id, .wfe-box-result { font-size: 11px; }
.wfe-line { fill: none; stroke: var(--muted, #777); stroke-width: 1.5; }
.wfe-arrow { fill: var(--muted, #777); }
.wfe-line-label { font-size: 11px; fill: var(--text, #222); }
.wfe-end { fill: var(--surface-2, #eee); stroke: var(--border, #888); }
.wfe-list { display: grid; gap: 0.5rem; }
.wfe-list li.is-chosen { outline: 2px solid var(--focus, #1a5fb4); outline-offset: 2px; }
.wfe-arg { border-left: 2px solid var(--border, #ccc); padding-left: 0.5rem; }
.wfe-code { word-break: break-all; }
.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
</style>

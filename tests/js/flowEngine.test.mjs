// node --test tests/js/flowEngine.test.mjs
//
// Lane GF1 - one guided-flow engine:
//   - the condition language (resources/js/flows/condition.js) gives every answer of the shared
//     table tests/js/fixtures_flow_conditions.json (the PHP twin reads the same table);
//   - the linter: every flow file in resources/flows is sound (shape, screens, catalogue keys,
//     conditions read earlier answers only, acts name a form with a handler or an allow-listed
//     service, no unreachable step), and a broken definition is refused with the reason;
//   - the path functions (engine.js) on the proof flow: the branch, Back across it, resume;
//   - the first start is a flow file like the others: no adapter, no page of its own (lane GF7);
//   - the page's step navigation (navigator.js) against a fake API: Next waits for an answer, the
//     input draft is saved before Next, Back follows the branch, the act is asked once;
//   - the page and its screens compile and every c_flow key they use exists.
//
// Lane GF2 - practice, check questions, citations, and the add-task "Your list" fault:
//   - the linter rules for check steps and citation ids;
//   - the practice path of the proof flow ends on its check step; a check step goes on only when
//     every question has an answer;
//   - "Your list" shows its words: the screen starts its read the moment the step shows (while the
//     move is still busy) and the words land; a failed read ends the wait; sound never gates it.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { evaluate, check } from '../../resources/js/flows/condition.js';
import * as engine from '../../resources/js/flows/engine.js';
import { validate, SCREEN_DIRS, ROLES } from '../../resources/js/flows/definition.js';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { existsSync } from 'node:fs';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOW_FILES = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'));

/** The forms with a handler (FormRegistry::HANDLERS keys) and the service allow-list (FlowActs::SERVICES). */
function registries() {
    const reg = read('app/Domain/Forms/FormRegistry.php');
    const handlers = reg.slice(reg.indexOf('public const HANDLERS'));
    const forms = new Set([...handlers.matchAll(/'(F-[A-Z]{3}-\d{3})' => /g)].map((m) => m[1]));
    const acts = read('app/Services/Flows/FlowActs.php');
    const services = {};
    for (const m of acts.matchAll(/'([a-z]+\.[a-z]+)' => \['writes' => (true|false)/g)) services[m[1]] = { writes: m[2] === 'true' };
    // Lane F29-W1: the spoken contracts (SpokenScreens::MAP keys).
    const spoken = new Set([...read('app/Services/Flows/Spoken/SpokenScreens.php').matchAll(/^\s+'([a-z]+-[a-z-]+)' => /gm)].map((m) => m[1]));
    return { forms, services, spoken };
}

function envFor(def, file) {
    let catalogue = null;
    try { catalogue = json('resources/js/i18n/locales/en/' + def.catalogue + '.json'); } catch { catalogue = {}; }
    const dir = SCREEN_DIRS[def.screens];
    const screens = new Set(dir ? readdirSync(new URL('../../' + dir + '/', import.meta.url)).filter((f) => f.endsWith('.vue')).map((f) => f.replace(/\.vue$/, '')) : []);
    return { catalogue, screens, file, ...registries() };
}

test('the condition language gives every answer of the shared table', () => {
    const t = json('tests/js/fixtures_flow_conditions.json');
    for (const c of t.cases) assert.equal(evaluate(c.cond, t.scope), c.want, JSON.stringify(c.cond));
    assert.throws(() => evaluate({ eq: ['answers.a', 1], ne: ['answers.a', 2] }, t.scope));
    assert.throws(() => evaluate({ nope: 1 }, t.scope));
    assert.deepEqual(check({ set: 'answers.later.x' }, { answers: new Set(['early']), facts: new Set() }), ['condition: answers.later.x names no known answer.']);
    assert.deepEqual(check({ eq: ['answers', 1] }, { answers: new Set(), facts: new Set() }).length, 1);
});

test('the linter: every flow file in resources/flows is sound', () => {
    assert.ok(FLOW_FILES.includes('first-start.json') && FLOW_FILES.includes('add-task.json'), FLOW_FILES.join(', '));
    const ids = new Set();
    for (const file of FLOW_FILES) {
        const def = json('resources/flows/' + file);
        assert.ok(!ids.has(def.id), 'flow id used twice: ' + def.id);
        ids.add(def.id);
        assert.deepEqual(validate(def, envFor(def, file)), [], file);
    }
});

test('the linter refuses a broken definition and says why', () => {
    const base = json('resources/flows/add-task.json');
    const env = envFor(base, 'add-task.json');
    const broken = (mutate) => {
        const d = structuredClone(base);
        mutate(d);
        return validate(d, env).join('\n');
    };
    assert.match(broken((d) => { d.steps[1].id = 'title'; }), /the id is used twice/);
    assert.match(broken((d) => { d.steps[0].kind = 'own'; d.steps[0].screen = 'NoSuchScreen'; }), /screen NoSuchScreen is not in/);
    assert.match(broken((d) => { d.steps[0].say = 'no_such_key'; }), /key c_flow\.no_such_key is not in the English catalogue/);
    assert.match(broken((d) => { d.steps[0].when = { eq: ['answers.day.value', 'yes'] }; }), /reads the answer of a step that is not before it/);
    assert.match(broken((d) => { d.steps[2].when = { eq: ['answers.day.value', 'maybe'] }; }), /which is no option of step day/);
    assert.match(broken((d) => { d.steps[2].when = false; }), /unreachable/);
    assert.match(broken((d) => { d.steps[2].variants = ['box']; }), /unreachable/);
    assert.match(broken((d) => { d.steps[3].act = { service: 'shell.exec' }; }), /not on the allow-list/);
    assert.match(broken((d) => { d.steps[3].act = { service: 'tasks.read' }; }), /only reads/);
    assert.match(broken((d) => { d.steps[3].act = { form: 'F-LEG-020' }; }), /F-LEG-020 has no handler/);
    assert.match(broken((d) => { d.steps[3].act = { form: 'F-IND-010' }; d.steps[3].handsFree = true; }), /never hands-free/);
    assert.match(broken((d) => { d.steps[3].act.payload.title = 'answers.heard.words'; }), /reads the answer of a step that is not before it/);
    assert.match(broken((d) => { d.modes = ['practice']; }), /modes must list real/);
    assert.match(broken((d) => { d.steps[1].options = [d.steps[1].options[0]]; }), /two or more options/);
    assert.equal(broken((d) => { d.steps[3].act = { form: 'F-IND-010', label: 'add_task_file_button' }; }), '', 'a form with a handler is accepted');
    // Lane GF4: an act names its button words; a launch entry names a place and a label.
    assert.match(broken((d) => { delete d.steps[3].act.label; }), /act names its button words/);
    assert.match(broken((d) => { d.launch = [{ surface: 'Me Tasks', label: 'add_task_launch' }]; }), /surface is a dotted name/);
    assert.match(broken((d) => { d.launch[0].show = 'sometimes'; }), /show is always, may-act or first/);
    assert.match(broken((d) => { delete d.learn; }), /learn is required/);
});

test('W-0856: the linter refuses a role that RoleService does not derive', () => {
    const base = json('resources/flows/chamber-vote.json');
    const env = envFor(base, 'chamber-vote.json');
    const broken = (mutate) => {
        const d = structuredClone(base);
        mutate(d);
        return validate(d, env).join('\n');
    };
    assert.equal(broken(() => {}), '', 'the file as it is');
    assert.match(broken((d) => { d.audience = ['R-99']; }), /audience: R-99 is not a role RoleService derives/);
    assert.match(broken((d) => { d.offer = [{ role: 'R-99', reason: d.offer[0].reason }]; }), /offer 1: R-99 is not a role RoleService derives/);
    assert.equal(broken((d) => { d.audience = ['R-31']; }), '', 'R-31 is derived');
    // The list is the one RoleService::derive gives: every `$roles[] = 'R-..'` of RoleService.php.
    const php = readFileSync(new URL('../../app/Services/RoleService.php', import.meta.url), 'utf8');
    const body = php.slice(php.indexOf('public static function derive('));
    const derived = [...new Set([...body.matchAll(/\$roles(?:\[\]\s*=|\s*=\s*\[)\s*'(R-\d{2})'/g)].map((m) => m[1]))].sort();
    assert.deepEqual([...ROLES].sort(), derived);
});

test('W-0863: an act maps a kebab-case option value to the value the form takes', () => {
    const base = json('resources/flows/court-hearing.json');
    const env = envFor(base, 'court-hearing.json');
    const at = base.steps.findIndex((s) => s.id === 'accept');
    const broken = (mutate) => {
        const d = structuredClone(base);
        mutate(d);
        return validate(d, env).join('\n');
    };
    assert.equal(broken(() => {}), '', 'the file as it is');
    const severity = base.steps.find((s) => s.id === 'severity');
    assert.deepEqual(severity.options.map((o) => o.value), ['minor', 'moderate', 'serious', 'constitutional-major']);
    assert.deepEqual(base.steps[at].act.values, { court_severity: { 'constitutional-major': 'constitutional_major' } });
    assert.match(broken((d) => { d.steps[at].act.values = { nothing: { 'a-b': 'a_b' } }; }), /values nothing: names a payload key/);
    assert.match(broken((d) => { d.steps[at].act.values = { court_severity: { constitutional_major: 'x' } }; }), /maps a kebab-case option value/);
    assert.match(broken((d) => { d.steps[at].act.values = ['court_severity']; }), /values is a map of payload keys/);
});

test('the proof flow: the branch, Back across it, resume', () => {
    const { steps } = json('resources/flows/add-task.json');
    const f = { mode: 'real', variant: null, signed_in: true };
    const no = { title: { title: 'Milk' }, day: { value: 'no' } };
    const yes = { title: { title: 'Milk' }, day: { value: 'yes' }, 'which-day': { value: 'today' } };
    assert.deepEqual(engine.pathFor(steps, no, f), ['title', 'day', 'file', 'not-saved']);
    assert.deepEqual(engine.pathFor(steps, { ...yes, file: { status: 'accepted' } }, f), ['title', 'day', 'which-day', 'file', 'heard']);
    assert.equal(engine.prevStep(steps, 'file', yes, f), 'which-day', 'Back follows the yes branch');
    assert.equal(engine.prevStep(steps, 'file', no, f), 'day', 'Back follows the no branch');
    assert.equal(engine.resumeAt(steps, 'which-day', no, f), 'file', 'a step that no longer shows resumes on the next');
    assert.equal(engine.resumeAt(steps, null, {}, f), 'title');
    assert.equal(engine.canGoOn(steps, 'title', {}, f), false);
    assert.equal(engine.canGoOn(steps, 'title', { title: { title: 'x' } }, f), true);
});

test('the first start is a flow file like the others: no adapter, no page of its own', () => {
    const def = json('resources/flows/first-start.json');
    assert.equal(def.id, 'first-start');
    assert.equal(def.runs, undefined, 'its runs are in flow_runs, as every flow');
    assert.equal(def.host, 'first-start');
    assert.equal(def.presentation, 'welcome');
    assert.equal(def.listed, false);
    const here = (rel) => existsSync(new URL('../../' + rel, import.meta.url));
    assert.equal(here('resources/js/firstStart/steps.js'), false, 'the adapter is gone');
    assert.equal(here('resources/js/Pages/FirstStart/Flow.vue'), false, 'the page of its own is gone');
    assert.equal(here('app/Http/Controllers/FirstStart/FirstStartController.php'), false, 'the API of its own is gone');
    // The linter rules the first start brought, for every flow.
    const env = { catalogue: json('resources/js/i18n/locales/en/c_firststart.json'), file: 'first-start.json' };
    const broken = (mutate) => { const d = structuredClone(def); mutate(d); return validate(d, env).join('\n'); };
    assert.equal(broken(() => {}), '');
    assert.match(broken((d) => { d.host = 'no-such-host'; }), /host must be one of/);
    assert.match(broken((d) => { delete d.host; }), /a flow the box may hold needs a host/);
    assert.match(broken((d) => { delete d.host; }), /a server step needs a host/);
    assert.match(broken((d) => { d.presentation = 'party'; }), /presentation must be one of/);
    assert.match(broken((d) => { d.listed = 'no'; }), /listed is true or false/);
    assert.match(broken((d) => { d.launch = [{ surface: 'me.home', label: 'brand' }]; }), /not listed has no launch cards/);
    assert.match(broken((d) => { delete d.listed; }), /learn is required/);
    assert.match(broken((d) => { d.runs = 'first_start_runs'; }), /runs must be one of flow_runs/);
    assert.match(broken((d) => { delete d.steps[1].spoken; }), /an own step names its spoken form/);
    // The opening tap is never a position: it needs no spoken form and no caption.
    assert.equal(def.steps[0].overlay, true);
    assert.equal(def.steps[0].spoken, undefined);
});

/** A fake flow API over the server rules (engine.js), with a count of acts. */
function fakeApi(def) {
    const run = { id: 'r1', flow: def.id, mode: 'real', subject: '', at: 'title', answers: {}, acts: {}, pass: 1, finished: false };
    const f = () => ({ mode: run.mode, variant: null, signed_in: true });
    const calls = { act: 0, answer: [] };
    const out = () => structuredClone(run);
    return {
        run, calls,
        api: {
            answer: async (step, values) => { calls.answer.push([step, values]); run.answers[step] = values; return out(); },
            next: async (from) => {
                const n = engine.nextStep(def.steps, from, run.answers, f());
                if (n) run.at = n; else run.finished = true;
                return out();
            },
            back: async (from) => { run.at = engine.prevStep(def.steps, from, run.answers, f()) || from; return out(); },
            restart: async () => { run.at = 'title'; run.pass++; run.acts = {}; return out(); },
            finish: async () => { run.finished = true; return { next: '/workspace/tasks', ...out() }; },
            act: async (step) => {
                if (run.acts[step]?.status === 'accepted') return { act: run.acts[step], again: true, ...out() };
                calls.act++;
                run.acts[step] = { status: 'accepted', pass: run.pass, words: 'Added the task: Milk.' };
                run.answers[step] = { status: 'accepted' };
                return { act: run.acts[step], again: false, ...out() };
            },
            read: async () => ({ words: 'You have 1 open task. Milk.' }),
        },
    };
}

test('the page navigation: Next waits, the draft saves, Back follows the branch, the act is asked once', async () => {
    const def = json('resources/flows/add-task.json');
    const fake = fakeApi(def);
    const nav = createNavigator({ definition: def, run: structuredClone(fake.run), api: fake.api });
    const s = nav.state;

    assert.equal(nav.canNext(), false, 'no title yet');
    assert.equal(await nav.next(), null);
    assert.equal(s.error, 'need_pick');
    nav.setDraft({ title: '  ' });
    assert.equal(nav.canNext(), false, 'blank is not an answer');
    nav.setDraft({ title: 'Milk' });
    assert.equal(nav.canNext(), true);
    assert.equal(await nav.next(), 'moved');
    assert.deepEqual(fake.calls.answer[0], ['title', { title: 'Milk' }], 'the draft was saved before Next');
    assert.equal(s.at, 'day');
    assert.equal(nav.hasBack(), true);

    await nav.answer({ value: 'yes' });
    await nav.next();
    assert.equal(s.at, 'which-day');
    await nav.answer({ value: 'tomorrow' });
    await nav.next();
    assert.equal(s.at, 'file');
    assert.equal(await nav.back(), 'moved');
    assert.equal(s.at, 'which-day', 'Back across the yes branch');
    await nav.back();
    await nav.answer({ value: 'no' });
    await nav.next();
    assert.equal(s.at, 'file', 'the no branch skips which day');
    assert.equal(nav.progress().chapter, 'save');

    assert.equal(nav.canNext(), false, 'an act step goes on only after its act');
    await nav.act();
    await nav.act();
    assert.equal(fake.calls.act, 1, 'the second press answers the kept record');
    assert.equal(s.lastAct.again, true);
    assert.equal(nav.canNext(), true);
    await nav.next();
    assert.equal(s.at, 'heard');
    assert.equal(nav.isLast(), true);
    await nav.read();
    assert.equal(s.words, 'You have 1 open task. Milk.');
    assert.equal(await nav.next(), 'finished');
    await nav.finish();
    assert.equal(s.nextUrl, '/workspace/tasks');
});

const VUE = [
    'resources/js/Pages/Flows/Run.vue',
    ...readdirSync(new URL('../../resources/js/Pages/Flows/screens/', import.meta.url)).map((f) => 'resources/js/Pages/Flows/screens/' + f),
    'resources/js/flows/CitePanel.vue',
];

test('the flow page and its screens compile, and every c_flow key they use exists', () => {
    const cat = json('resources/js/i18n/locales/en/c_flow.json');
    for (const rel of VUE) {
        const src = read(rel);
        const { descriptor, errors } = parse(src, { filename: rel });
        assert.deepEqual(errors, [], rel + ' parses');
        assert.ok(compileScript(descriptor, { id: rel, inlineTemplate: true }).content.length > 0, rel + ' compiles');
        for (const m of src.matchAll(/\bt\('([a-z0-9_]+)'\s*[,)]/g)) assert.ok(cat[m[1]] !== undefined, rel + ' uses c_flow.' + m[1]);
    }
    for (const k of ['act_accepted', 'act_refused', 'act_who', 'act_citation', 'practice_unavailable', 'practice_banner', 'cite_advisory']) assert.ok(cat[k], k);
    assert.equal(cat.practice_banner, 'Practice: nothing is saved.');
});

test('GF2 linter: check steps and citation ids', () => {
    const base = json('resources/flows/add-task.json');
    const env = envFor(base, 'add-task.json');
    const at = base.steps.findIndex((s) => s.kind === 'check');
    assert.ok(at > 0, 'the proof flow ends on a check step');
    const broken = (mutate) => {
        const d = structuredClone(base);
        mutate(d);
        return validate(d, env).join('\n');
    };
    assert.match(broken((d) => { d.steps[at].questions = []; }), /1 to 10 questions/);
    assert.match(broken((d) => { d.steps[at].questions[0].answer = 'maybe'; }), /answer must be one of its option values/);
    assert.match(broken((d) => { d.steps[at].questions[1].id = d.steps[at].questions[0].id; }), /the id is used twice/);
    assert.match(broken((d) => { d.steps[at].questions[0].options.pop(); }), /two or more options/);
    assert.match(broken((d) => { d.steps[at].pass = 2; }), /pass is the share/);
    assert.match(broken((d) => { d.steps[at].handsFree = true; }), /never hands-free/);
    assert.match(broken((d) => { d.steps[at].questions[0].q = 'no_such_key'; }), /c_flow\.no_such_key is not in the English catalogue/);
    assert.match(broken((d) => { d.steps[3].cite = ['Art. II']; }), /is not law:<id>, law:<kind>, setting:<key> or founding:<article>/);
    assert.equal(broken((d) => { d.steps[3].cite = ['law:rules_of_order', 'setting:election_interval_months', 'founding:II.2', 'law:0b8f4d2e-1c2a-4f6e-9a3b-5d7c8e9f0a1b']; }), '');
    // The page gets the definition without the right answers: still sound.
    assert.equal(broken((d) => { d.steps[at].questions.forEach((q) => delete q.answer); }), '');
});

test('GF2: the practice path ends on the check, and a check goes on only when every question has an answer', async () => {
    const def = json('resources/flows/add-task.json');
    const f = { mode: 'practice', variant: null, signed_in: true };
    const yes = { title: { title: 'Milk' }, day: { value: 'no' }, file: { status: 'accepted' } };
    assert.deepEqual(engine.pathFor(def.steps, yes, f), ['title', 'day', 'file', 'heard', 'check']);
    assert.deepEqual(engine.pathFor(def.steps, yes, { ...f, mode: 'real' }), ['title', 'day', 'file', 'heard'], 'a real run has no check');

    const fake = fakeApi(def);
    fake.run.mode = 'practice';
    fake.run.at = 'check';
    fake.run.answers = { ...yes };
    const nav = createNavigator({ definition: def, run: structuredClone(fake.run), api: fake.api });
    assert.equal(nav.canNext(), false, 'no answers yet');
    await nav.answer({ values: { where: 'own' } });
    assert.equal(nav.canNext(), false, 'one question of two');
    await nav.answer({ values: { where: 'own', practice: 'nothing' } });
    assert.equal(nav.canNext(), true);
});

test('GF2: "Your list" shows its words while the move is still busy, without sound, and a failed read ends the wait', async () => {
    const def = json('resources/flows/add-task.json');
    const fake = fakeApi(def);
    fake.run.at = 'file';
    fake.run.answers = { title: { title: 'Milk' }, day: { value: 'no' }, file: { status: 'accepted' } };
    fake.run.acts = { file: { status: 'accepted', pass: 1 } };
    let mounted = null;
    // The page mounts the new screen as soon as `at` changes, before the move's call returns: the
    // screen's read starts inside the busy window. This state object does what the page does.
    const state = {};
    let at;
    Object.defineProperty(state, 'at', {
        get: () => at,
        set: (v) => {
            const was = at;
            at = v;
            if (was !== undefined && v !== was && v === 'heard') mounted = nav.read();
        },
        enumerable: true,
    });
    const nav = createNavigator({ definition: def, run: structuredClone(fake.run), api: fake.api, state });
    assert.equal(await nav.next(), 'moved');
    assert.equal(state.at, 'heard');
    assert.ok(mounted, 'the screen started its read');
    await mounted;
    assert.equal(state.words, 'You have 1 open task. Milk.', 'the words landed and were not wiped by the move');

    // A read that fails ends the wait: the screen shows the failure, not "Getting the words".
    const nav2 = createNavigator({ definition: def, run: { ...structuredClone(fake.run), at: 'heard' }, api: { ...fake.api, read: async () => { throw new Error('down'); } } });
    assert.equal(await nav2.read(), null);
    assert.equal(nav2.state.words, '');
    assert.equal(nav2.state.readFailed, true);

    // The screen shows the words from the state, never from sound; a sound fault cannot stop it.
    const info = read('resources/js/Pages/Flows/screens/Info.vue');
    assert.match(info, /v-else-if="flow\.words"[^>]*>\{\{ flow\.words \}\}/);
    assert.match(info, /try \{ props\.flow\.say\(r\.words\) \} catch/);
    assert.doesNotMatch(info, /await props\.flow\.say/);
    const run = read('resources/js/Pages/Flows/Run.vue');
    assert.match(run, /function say\(text\) \{[\s\S]*?caption\.value = text[\s\S]*?try \{/, 'the caption shows before any sound is tried');
});

test('W-0859: the panel shows the value in force of a setting with its default, or the default alone', async () => {
    const cat = json('resources/js/i18n/locales/en/c_flow.json');
    const t = (k, a = {}) => cat[k].replace(/\{(\w+)\}/g, (_, n) => String(a[n]));
    const Panel = await createLoader({}).load('resources/js/flows/CitePanel.vue');
    const id = 'setting:election_interval_months';
    const show = async (entry) => {
        const m = mount(Panel, { cite: [id], t, resolve: (x) => (x === id ? [entry] : null) });
        await settle();
        assert.equal(m.errors.length, 0, String(m.errors[0]));
        return m.text();
    };
    const e = { kind: 'setting', key: 'election_interval_months', name: 'Months between general elections', default: '60' };
    assert.match(await show({ ...e, value: '48', place: 'Riverton' }), /Months between general elections: 48 in Riverton\. The default is 60\./);
    const alone = await show({ ...e, value: null, place: null });
    assert.match(alone, /Months between general elections: the default is 60\. Each place may set its own\./);
    assert.doesNotMatch(alone, /null|undefined/);
    // Each step that depends on a setting names it, on a screen that shows the panel.
    for (const [flow, step, key] of [['schedule-election', 'election', 'election_interval_months'], ['emergency-powers', 'limits', 'emergency_powers_max_days'],
        ['department-governors', 'term', 'civil_appointment_years'], ['speaker-session', 'closed', 'max_days_between_meetings'],
        ['sign-petition', 'count', 'initiative_petition_threshold_pct']]) {
        const s = json('resources/flows/' + flow + '.json').steps.find((x) => x.id === step);
        assert.ok((s.cite || []).includes('setting:' + key), flow + '/' + step);
        assert.match(read('resources/js/Pages/Flows/screens/' + (s.screen || 'Info') + '.vue'), /<CitePanel :cite=/);
    }
});

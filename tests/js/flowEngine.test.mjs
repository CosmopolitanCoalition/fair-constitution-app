// node --test tests/js/flowEngine.test.mjs
//
// Lane GF1 - one guided-flow engine:
//   - the condition language (resources/js/flows/condition.js) gives every answer of the shared
//     table tests/js/fixtures_flow_conditions.json (the PHP twin reads the same table);
//   - the linter: every flow file in resources/flows is sound (shape, screens, catalogue keys,
//     conditions read earlier answers only, acts name a form with a handler or an allow-listed
//     service, no unreachable step), and a broken definition is refused with the reason;
//   - the path functions (engine.js) on the proof flow: the branch, Back across it, resume;
//   - the first start reads its steps from resources/flows/first-start.json, in the same order;
//   - the page's step navigation (navigator.js) against a fake API: Next waits for an answer, the
//     input draft is saved before Next, Back follows the branch, the act is asked once;
//   - the page and its screens compile and every c_flow key they use exists.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { evaluate, check } from '../../resources/js/flows/condition.js';
import * as engine from '../../resources/js/flows/engine.js';
import { validate, SCREEN_DIRS } from '../../resources/js/flows/definition.js';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { STEPS, DEFINITION } from '../../resources/js/firstStart/steps.js';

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
    return { forms, services };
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
    assert.equal(broken((d) => { d.steps[3].act = { form: 'F-IND-010' }; }), '', 'a form with a handler is accepted');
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

test('the first start reads its steps from resources/flows/first-start.json, in the same order', () => {
    assert.equal(DEFINITION.id, 'first-start');
    assert.deepEqual(STEPS.map((s) => s.id), DEFINITION.steps.map((s) => s.id));
    assert.deepEqual(STEPS.map((s) => s.component), DEFINITION.steps.map((s) => s.screen));
    const src = read('resources/js/firstStart/steps.js');
    assert.doesNotMatch(src, /\{ id: 'welcome'/, 'no step list left in code');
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
    for (const k of ['act_accepted', 'act_refused', 'act_who', 'act_citation', 'practice_unbuilt']) assert.ok(cat[k], k);
});

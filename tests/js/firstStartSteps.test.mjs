// node --test tests/js/firstStartSteps.test.mjs
//
// Lane S1 - the first start: the branch logic of its flow file, and the pages.
// Lane GF7: the first start is a guided flow. Its list is resources/flows/first-start.json, read by
// the engine (resources/js/flows/engine.js); the adapter resources/js/firstStart/steps.js is gone.
// The helpers below name the engine's functions as these pins have always called them.
//   - each mode shows its own list; the voice step shows only after "talk with me"; lane S5: the start point
//     branches, the answers of What you want add the later steps, the own-button screens;
//   - resume goes to the kept step, or on past a step that no longer shows;
//   - Next waits for the required answers;
//   - every built step has a Vue file, every Vue file compiles, every t() key is in c_firststart.json;
//   - every server step id has a class in FirstStart::HANDLERS.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import * as engine from '../../resources/js/flows/engine.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const DEFINITION = JSON.parse(read('resources/flows/first-start.json'));
const STEPS = DEFINITION.steps;
const facts = (variant) => ({ variant, mode: 'real', signed_in: variant !== 'box' });
const stepById = (id) => STEPS.find((s) => s.id === id) || null;
const isShown = (step, answers = {}, variant = 'box') => engine.isShown(step, answers, facts(variant));
const pathFor = (answers = {}, variant = 'box') => engine.pathFor(STEPS, answers, facts(variant));
const firstStep = (answers = {}, variant = 'box') => engine.firstStep(STEPS, answers, facts(variant));
const nextStep = (id, answers = {}, variant = 'box') => engine.nextStep(STEPS, id, answers, facts(variant));
const prevStep = (id, answers = {}, variant = 'box') => engine.prevStep(STEPS, id, answers, facts(variant));
const resumeAt = (at, answers = {}, variant = 'box') => engine.resumeAt(STEPS, at, answers, facts(variant));
const canGoOn = (id, answers = {}) => engine.canGoOn(STEPS, id, answers, {});
const progress = (id, answers = {}, variant = 'box') => engine.progress(STEPS, id, answers, facts(variant));
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_firststart.json'));

const EARLY = ['welcome', 'language', 'look', 'colours', 'size', 'hearing', 'assistant'];
const NEW_BOX = ['start', 'who', 'home', 'uses', 'where', 'places', 'ready', 'accounts'];

test('the full box run: the early steps, the voice only after talk with me, then the start point and the rest', () => {
    assert.deepEqual(pathFor({}, 'box'), [...EARLY, ...NEW_BOX, 'done']);
    assert.deepEqual(pathFor({ assistant: { mode: 'voice' } }, 'box'), [...EARLY, 'voice', ...NEW_BOX, 'done']);
    assert.equal(nextStep('assistant', { assistant: { mode: 'quiet' } }, 'box'), 'start');
    assert.equal(nextStep('assistant', { assistant: { mode: 'own' } }, 'box'), 'start', 'own assistant: no voice step');
    assert.equal(nextStep('assistant', { assistant: { mode: 'voice' } }, 'box'), 'voice');
    assert.equal(firstStep({}, 'box'), 'welcome');
});

test('the tap overlay and planned steps never show; no step is planned now', () => {
    assert.equal(isShown(stepById('tap'), {}, 'box'), false);
    assert.deepEqual(STEPS.filter((x) => x.planned).map((x) => x.id), []);
    assert.equal(isShown({ ...stepById('people'), planned: true }, { uses: { steps: ['people'] } }, 'box'), false);
});

test('each mode shows its own list', () => {
    assert.deepEqual(pathFor({}, 'person'), [...EARLY, 'home', 'done'], 'a new person: the early steps, home, done');
    assert.deepEqual(pathFor({}, 'owner'), [...EARLY, 'uses', 'where', 'places', 'accounts', 'done'], 'the owner again');
    const modes = (id) => stepById(id).variants;
    assert.deepEqual(modes('start'), ['box']);
    assert.deepEqual(modes('who'), ['box']);
    assert.ok(!modes('uses').includes('person'), 'a person does not answer what the box is for');
});

test('the start point decides the branch: join finds a box, restore skips the rest', () => {
    const join = pathFor({ start: { choice: 'join' } }, 'box');
    assert.deepEqual(join.slice(EARLY.length, EARLY.length + 3), ['start', 'find', 'who']);
    assert.deepEqual(pathFor({ start: { choice: 'restore' } }, 'box'), [...EARLY, 'start', 'restore', 'done']);
    assert.equal(nextStep('start', { start: { choice: 'new' } }, 'box'), 'who');
    assert.equal(prevStep('who', { start: { choice: 'join' } }, 'box'), 'find', 'back follows the join branch');
    assert.equal(prevStep('who', { start: { choice: 'new' } }, 'box'), 'start');
});

test('the answers of What you want add the later steps the server names', () => {
    const steps = (list) => pathFor({ uses: { uses: [], steps: list } }, 'box').filter((id) => ['people', 'reach', 'orgstart', 'community'].includes(id));
    assert.deepEqual(steps([]), []);
    assert.deepEqual(steps(['people']), ['people']);
    assert.deepEqual(steps(['people', 'reach', 'organization', 'community']), ['people', 'reach', 'orgstart', 'community']);
    assert.equal(isShown(stepById('places'), { where: { mode: 'move' } }, 'box'), false, 'on the move: no places step');
    assert.equal(isShown(stepById('places'), { where: { mode: 'address' } }, 'box'), true);
});

test('resume: the kept step, else the next step that shows, else the first', () => {
    assert.equal(resumeAt('size', {}, 'box'), 'size');
    assert.equal(resumeAt('voice', { assistant: { mode: 'quiet' } }, 'box'), 'start', 'the voice step no longer shows: the next one');
    assert.equal(resumeAt('places', { where: { mode: 'move' } }, 'box'), 'ready');
    assert.equal(resumeAt('accounts', {}, 'owner'), 'accounts');
    assert.equal(resumeAt(null, {}, 'person'), 'welcome');
    assert.equal(resumeAt('no-such', {}, 'box'), 'welcome');
});

test('back follows the branch that was taken', () => {
    assert.equal(prevStep('voice', { assistant: { mode: 'voice' } }, 'box'), 'assistant');
    assert.equal(prevStep('start', { assistant: { mode: 'voice' } }, 'box'), 'voice');
    assert.equal(prevStep('start', { assistant: { mode: 'quiet' } }, 'box'), 'assistant');
    assert.equal(prevStep('language', {}, 'box'), 'welcome');
    assert.equal(prevStep('welcome', {}, 'box'), null);
});

test('the screens with their own buttons are marked; the nav Next presses their marked button', () => {
    for (const id of ['start', 'find', 'restore', 'who', 'home', 'uses', 'where', 'places', 'ready', 'reach']) {
        assert.equal(stepById(id).ownButtons, true, id);
    }
    for (const id of ['accounts', 'people', 'orgstart', 'community', 'done']) {
        assert.ok(!stepById(id).ownButtons, id);
    }
    const flow = read('resources/js/Pages/Flows/Run.vue');
    // Lane S6: Next is always in the nav; on an own screen it presses the button marked data-fs-next.
    assert.match(flow, /<button id="fs-next" type="button"/);
    assert.match(flow, /if \(!pressOwnNext\(\)\) say/);
});

test('Next waits for the required answers', () => {
    assert.equal(canGoOn('language', {}), false);
    assert.equal(canGoOn('language', { language: { locale: 'fr' } }), true);
    assert.equal(canGoOn('assistant', {}), false);
    assert.equal(canGoOn('assistant', { assistant: { mode: 'quiet' } }), true);
    assert.equal(canGoOn('look', {}), true, 'an optional step needs no answer');
});

test('progress counts the screens this run shows', () => {
    const p = progress('welcome', {}, 'box');
    assert.equal(p.index, 0);
    assert.equal(p.pct, 0);
    assert.equal(progress('done', { assistant: { mode: 'quiet' } }, 'box').pct, 100);
    assert.equal(progress('look', {}, 'box').chapter, 'seeing');
});

test('every built step has a component, a caption key and a chapter key in the catalogue', () => {
    const files = new Set(readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url)));
    for (const s of STEPS) {
        assert.ok(catalogue['ch_' + s.chapter], 'chapter key of ' + s.id);
        if (s.planned) continue;
        assert.ok(files.has(s.screen + '.vue'), 'component of ' + s.id);
        if (!s.overlay) assert.ok(catalogue[s.say], 'caption key of ' + s.id);
        if (s.next) assert.ok(catalogue[s.next], 'next label of ' + s.id);
    }
});

test('every server step has a class in FirstStart::HANDLERS', () => {
    const php = read('app/Services/FirstStart/FirstStart.php');
    for (const s of STEPS.filter((x) => x.server)) {
        assert.match(php, new RegExp("'" + s.id + "' => Steps\\\\"), 'handler of ' + s.id);
    }
    assert.match(php, /'sound' => Steps\\SoundStep::class/, 'the corner sound buttons');
});

const VUE = [
    'resources/js/Pages/Flows/Run.vue',
    'resources/js/Pages/Flows/Held.vue',
    ...readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url)).map((f) => 'resources/js/Pages/FirstStart/steps/' + f),
    ...readdirSync(new URL('../../resources/js/Components/FirstStart/', import.meta.url)).filter((f) => f.endsWith('.vue')).map((f) => 'resources/js/Components/FirstStart/' + f),
    'resources/js/Components/Brand/StatecraftLogo.vue',
];

test('the pages compile and every c_firststart key they use exists', () => {
    for (const rel of VUE) {
        const src = read(rel);
        const { descriptor, errors } = parse(src, { filename: rel });
        assert.deepEqual(errors, [], rel + ' parses');
        const out = compileScript(descriptor, { id: rel, inlineTemplate: true });
        assert.ok(out.content.length > 0, rel + ' compiles');
        for (const m of src.matchAll(/c_firststart\.([a-z0-9_]+)(['`])/g)) {
            if (m[2] === '`') continue;
            // Keys built with + are checked by the next test.
            if (src.slice(m.index + m[0].length, m.index + m[0].length + 2).startsWith(' +')) continue;
            assert.ok(catalogue[m[1]] !== undefined, rel + ' uses c_firststart.' + m[1]);
        }
    }
});

test('the keys built from values exist', () => {
    for (const id of ['standard', 'blue_orange', 'magenta_teal', 'shades']) {
        assert.ok(catalogue['scheme_' + id] && catalogue['scheme_' + id + '_d'], id);
    }
    for (const id of ['dark', 'light', 'device']) assert.ok(catalogue['react_theme_' + id], id);
    for (const id of ['normal', 'large', 'largest']) assert.ok(catalogue['size_' + id], id);
    for (const id of ['quieter', 'normal', 'louder']) assert.ok(catalogue['volume_' + id], id);
    // Work row W-1108: the groups of the connections are the groups of the one list (c_connlist), read by tests/js/connectionOffers.test.mjs.
    for (const id of ['trad', 'coop', 'esop', 'civic']) assert.ok(catalogue['org_shape_' + id] && catalogue['org_shape_' + id + '_d'], id);
    for (const id of ['adult', 'child', 'guest']) assert.ok(catalogue['people_role_' + id], id);
    for (const id of ['active', 'invited', 'left']) assert.ok(catalogue['people_status_' + id], id);
    for (const id of ['market', 'work', 'economy', 'learn']) assert.ok(catalogue['community_open_' + id], id);
    for (const id of ['voice', 'quiet', 'own']) assert.ok(catalogue['done_assistant_' + id], id);
    for (const id of ['reachable', 'open_ports', 'tunnel', 'home']) assert.ok(catalogue['done_reach_' + id], id);
    for (const id of ['language', 'kind', 'account']) assert.ok(catalogue['ready_missing_' + id], id);
    for (const id of ['slower', 'normal', 'quicker', 'quick']) assert.ok(catalogue['speed_' + id], id);
    for (const s of STEPS) assert.ok(catalogue['ch_' + s.chapter], s.chapter);
});

test('the layout is fluid: no fixed device size, the page never scrolls, dvh and safe areas', () => {
    const css = read('resources/css/cga/first-start.css');
    assert.match(css, /100dvh/);
    assert.match(css, /safe-area-inset-bottom/);
    assert.match(css, /html\.fs-on, html\.fs-on body \{[^}]*overflow: hidden/);
    assert.match(css, /max-aspect-ratio: 1\/1/, 'portrait breakpoint');
    assert.match(css, /max-height: 33rem\) and \(min-aspect-ratio: 1\/1\)/, 'short landscape breakpoint');
    assert.doesNotMatch(css, /\b(1024|1920)px\b/, 'no fixed device size');
    assert.doesNotMatch(read('resources/js/Pages/Flows/Run.vue'), /rvDev|Reviewer/, 'no reviewer bar in the product');
});

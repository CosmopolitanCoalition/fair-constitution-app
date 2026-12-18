// node --test tests/js/firstStartSteps.test.mjs
//
// Lane S1 - the first start: the branch logic of resources/js/firstStart/steps.js, and the pages.
//   - each mode shows its own list; planned steps are skipped; the voice step shows only after "talk with me";
//   - resume goes to the kept step, or on past a step that no longer shows;
//   - Next waits for the required answers;
//   - every built step has a Vue file, every Vue file compiles, every t() key is in c_firststart.json;
//   - every server step id has a class in FirstStart::HANDLERS.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import {
    STEPS, canGoOn, captionKey, firstStep, isShown, nextStep, pathFor, prevStep, progress, resumeAt, stepById,
} from '../../resources/js/firstStart/steps.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_firststart.json'));

test('the full box run shows the built steps in order, with the voice step only after talk with me', () => {
    assert.deepEqual(pathFor({}, 'box'), ['welcome', 'language', 'look', 'colours', 'size', 'hearing', 'assistant']);
    assert.deepEqual(pathFor({ assistant: { mode: 'voice' } }, 'box'),
        ['welcome', 'language', 'look', 'colours', 'size', 'hearing', 'assistant', 'voice']);
    assert.equal(nextStep('assistant', { assistant: { mode: 'quiet' } }, 'box'), null, 'words only: the built flow ends');
    assert.equal(nextStep('assistant', { assistant: { mode: 'voice' } }, 'box'), 'voice');
    assert.equal(firstStep({}, 'box'), 'welcome');
});

test('the tap overlay and planned steps never show', () => {
    assert.equal(isShown(stepById('tap'), {}, 'box'), false);
    for (const s of STEPS.filter((x) => x.planned)) {
        assert.equal(isShown(s, { start: { choice: 'join' }, uses: { picked: ['org', 'host', 'community'] } }, 'box'), false, s.id);
    }
});

test('the person and owner runs show the same built steps; planned who steps stay in the person list only', () => {
    const answers = { assistant: { mode: 'voice' } };
    assert.deepEqual(pathFor(answers, 'person'), pathFor(answers, 'box'));
    assert.deepEqual(pathFor(answers, 'owner'), pathFor(answers, 'box'));
    const modes = (id) => stepById(id).modes;
    assert.deepEqual(modes('who-name'), ['box', 'person']);
    assert.deepEqual(modes('start'), ['box']);
    assert.ok(!modes('uses').includes('person'), 'a person does not answer what the box is for');
});

test('a planned branch is decided by its answer once the step is built', () => {
    const built = (id) => ({ ...stepById(id), planned: false });
    assert.equal(isShown(built('find'), { start: { choice: 'join' } }, 'box'), true);
    assert.equal(isShown(built('find'), { start: { choice: 'new' } }, 'box'), false);
    assert.equal(isShown(built('restore'), { start: { choice: 'restore' } }, 'box'), true);
    assert.equal(isShown(built('who-name'), { start: { choice: 'restore' } }, 'box'), false);
    assert.equal(isShown(built('places'), { where: { mode: 'move' } }, 'box'), false);
    assert.equal(isShown(built('people'), { uses: { picked: ['household'] } }, 'box'), true);
    assert.equal(isShown(built('people'), { uses: { picked: ['assistant'] } }, 'box'), false);
    assert.equal(isShown(built('reach'), { uses: { picked: ['business'] } }, 'owner'), true);
    assert.equal(isShown(built('orgstart'), { uses: { picked: ['trade'] } }, 'box'), false);
    assert.equal(isShown(built('community'), { uses: { picked: ['trade'] } }, 'box'), true);
});

test('resume: the kept step, else the next step that shows, else the first', () => {
    assert.equal(resumeAt('size', {}, 'box'), 'size');
    assert.equal(resumeAt('voice', { assistant: { mode: 'quiet' } }, 'box'), 'welcome', 'nothing built after it: the first screen');
    assert.equal(resumeAt('colours', {}, 'box'), 'colours');
    assert.equal(resumeAt('start', {}, 'box'), 'welcome', 'a planned step with nothing built after it: the first screen');
    assert.equal(resumeAt(null, {}, 'person'), 'welcome');
    assert.equal(resumeAt('no-such', {}, 'box'), 'welcome');
});

test('back follows the branch that was taken', () => {
    assert.equal(prevStep('voice', { assistant: { mode: 'voice' } }, 'box'), 'assistant');
    assert.equal(prevStep('language', {}, 'box'), 'welcome');
    assert.equal(prevStep('welcome', {}, 'box'), null);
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
    assert.equal(progress('assistant', { assistant: { mode: 'quiet' } }, 'box').pct, 100);
    assert.equal(progress('look', {}, 'box').chapter, 'seeing');
});

test('every built step has a component, a caption key and a chapter key in the catalogue', () => {
    const files = new Set(readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url)));
    for (const s of STEPS) {
        assert.ok(catalogue['ch_' + s.chapter], 'chapter key of ' + s.id);
        if (s.planned) continue;
        assert.ok(files.has(s.component + '.vue'), 'component of ' + s.id);
        const key = captionKey(s.id, {}, 'box');
        if (!s.overlay) assert.ok(catalogue[key], 'caption key of ' + s.id);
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
    'resources/js/Pages/FirstStart/Flow.vue',
    ...readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url)).map((f) => 'resources/js/Pages/FirstStart/steps/' + f),
    ...readdirSync(new URL('../../resources/js/Components/FirstStart/', import.meta.url)).map((f) => 'resources/js/Components/FirstStart/' + f),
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
    assert.doesNotMatch(read('resources/js/Pages/FirstStart/Flow.vue'), /rvDev|Reviewer/, 'no reviewer bar in the product');
});

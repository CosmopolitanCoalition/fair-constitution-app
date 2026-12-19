// node --test tests/js/firstStartRunProof.test.mjs
//
// Lane S7 - the faults of the desk walk, in the front end:
//   - Skip on a screen with its own buttons goes on, also when its go-on button is off
//     (lane GF7: the flow page and navigator.next({ decided }));
//     Skip on "Where is this box?" skips "Your places" too; Back across that branch lands on "where";
//   - the language short list: the device's languages first, then the widely spoken ones;
//   - the welcome word: one word at a time (Transition out-in), never the old overlapping keyframes;
//   - "All set" names every answer: each key it reads is in c_firststart.json.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import * as engine from '../../resources/js/flows/engine.js';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { WIDELY_SPOKEN, matchCode, shortList } from '../../resources/js/firstStart/languages.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_firststart.json'));
// Lane GF7: the first start is a guided flow; its list is the flow file, read by the engine.
const DEFINITION = JSON.parse(read('resources/flows/first-start.json'));
const STEPS = DEFINITION.steps;
const facts = (variant) => ({ variant, mode: 'real' });
const nextStep = (id, answers = {}, variant = 'box') => engine.nextStep(STEPS, id, answers, facts(variant));
const prevStep = (id, answers = {}, variant = 'box') => engine.prevStep(STEPS, id, answers, facts(variant));
const pathFor = (answers = {}, variant = 'box') => engine.pathFor(STEPS, answers, facts(variant));
const resumeAt = (at, answers = {}, variant = 'box') => engine.resumeAt(STEPS, at, answers, facts(variant));

test('a screen with its own buttons that says it is done goes on, whatever its go-on button shows', async () => {
    const page = read('resources/js/Pages/Flows/Run.vue');
    // The Next of the page presses the marked button; flow.next() of the screen is the decision.
    assert.match(page, /if \(s\?\.ownButtons && fromStep !== true\) \{\s*if \(!pressOwnNext\(\)\) say/);
    assert.match(page, /const decided = Boolean\(s\?\.ownButtons && fromStep === true\)/);
    assert.match(page, /next: \(\) => goNext\(true\)/);
    // The navigator: a decided move goes to the server whatever the page's own check says; a plain one waits.
    const run = (at) => ({ id: 'r', mode: 'real', subject: '', variant: 'box', signed_in: false, at, answers: {}, acts: {}, pass: 1, finished: false });
    const asked = [];
    const api = { next: async (from, skip) => { asked.push([from, Boolean(skip)]); return { ...run(engine.nextStep(STEPS, from, {}, facts('box'))) }; } };
    const start = createNavigator({ definition: DEFINITION, run: run('start'), api });
    assert.equal(start.canNext(), false, 'the start point has no choice yet');
    assert.equal(await start.next(), null, 'the plain Next waits');
    assert.deepEqual(asked, []);
    assert.equal(await start.next({ decided: true }), 'moved', 'its own answer or its own Skip goes on');
    assert.deepEqual(asked, [['start', false]]);
    const plain = createNavigator({ definition: DEFINITION, run: run('language'), api });
    assert.equal(await plain.next(), null, 'a plain screen still waits for its answer');
    assert.equal(plain.state.error, 'need_pick');
});

test('every optional screen has a Skip, and every own screen with a Skip button emits a skip answer', () => {
    const optional = STEPS.filter((s) => s.optional).map((s) => s.id);
    assert.deepEqual(optional, ['look', 'colours', 'size', 'hearing', 'voice', 'accounts', 'people', 'reach', 'orgstart', 'community']);
    // The own screens that carry their own Skip button (not the nav one): where, places, uses.
    for (const file of ['WhereStep', 'PlacesStep', 'UsesStep']) {
        const src = read('resources/js/Components/FirstStart/' + file + '.vue');
        assert.match(src, /skipped: true/, file + ' answers skipped');
    }
});

test('Skip on "Where is this box?" files no place, skips "Your places", and Back returns to "where"', () => {
    const a = { where: { skipped: true } };
    assert.equal(nextStep('where', a, 'box'), 'ready');
    assert.ok(!pathFor(a, 'box').includes('places'));
    assert.equal(prevStep('ready', a, 'box'), 'where', 'Back across the skipped branch lands on where');
    assert.equal(nextStep('where', { where: { label: 'Home', mode: 'place' } }, 'box'), 'places');
    assert.equal(nextStep('where', { where: { label: 'Van', mode: 'move' } }, 'box'), 'ready');
    // A reload on "places" after the person went back and skipped "where" resumes on the next screen that shows.
    assert.equal(resumeAt('places', a, 'box'), 'ready');
    assert.equal(nextStep('where', a, 'owner'), 'accounts', 'the owner run has no ready screen');
});

const LOCALES = ['af', 'am', 'ar', 'az', 'de', 'en', 'es', 'fil', 'fr', 'hi', 'ja', 'no', 'pl', 'pt', 'sw', 'tr', 'zh-Hans', 'zu']
    .map((code) => ({ code, name: code.toUpperCase() }));

test('the language short list: the device first, then the widely spoken ones, never alphabetical', () => {
    const codes = (list) => list.map((l) => l.code);
    assert.deepEqual(codes(shortList(LOCALES, [], null)), WIDELY_SPOKEN.slice());
    assert.deepEqual(codes(shortList(LOCALES, ['sw-KE', 'zu', 'en-US'], 'sw')).slice(0, 4), ['sw', 'zu', 'en', 'es']);
    assert.deepEqual(codes(shortList(LOCALES, ['af'], 'af')).slice(0, 3), ['af', 'en', 'es']);
    assert.equal(codes(shortList(LOCALES, [], 'zu'))[0], 'zu', 'the chosen language stays in the short list');
    assert.equal(new Set(codes(shortList(LOCALES, ['en', 'en-GB', 'EN'], 'en'))).size, WIDELY_SPOKEN.length, 'each language once');
    assert.ok(!codes(shortList(LOCALES, [], null)).includes('am'), 'Amharic is under All languages, not first');
});

test('a device tag finds the language of the box', () => {
    const codes = LOCALES.map((l) => l.code);
    assert.equal(matchCode('zh-CN', codes), 'zh-Hans');
    assert.equal(matchCode('zh-TW', codes), 'zh-Hans', 'no traditional script on this box: the simplified one');
    assert.equal(matchCode('nb-NO', codes), 'no');
    assert.equal(matchCode('tl', codes), 'fil');
    assert.equal(matchCode('pt_BR', codes), 'pt');
    assert.equal(matchCode('xx', codes), null);
    assert.equal(matchCode('', codes), null);
});

test('the language screen uses the short list and offers every language', () => {
    const src = read('resources/js/Pages/FirstStart/steps/Language.vue');
    assert.match(src, /shortList\(locales\.value, device, first\.value\)/);
    // Lane F29-W5: every language keeps the short list first and adds the rest after it.
    assert.match(src, /restList\(locales\.value, short\.value\)/);
    assert.match(src, /language_more/);
    assert.doesNotMatch(src, /slice\(0, tv\.value \? 5 : 11\)/, 'the old alphabetical cut is gone');
});

test('the welcome word shows one word at a time and never overlaps', () => {
    const vue = read('resources/js/Pages/FirstStart/steps/Welcome.vue');
    assert.match(vue, /<Transition name="fs-hello" mode="out-in">/);
    const css = read('resources/css/cga/first-start.css');
    assert.doesNotMatch(css, /@keyframes fs-hello/, 'the overlapping keyframes are gone');
    assert.match(css, /\.fs-hello span \{ display: block; opacity: 1; \}/, 'a shown word is at full strength');
});

test('"All set" reads every answer, and each of its keys is in the catalogue', () => {
    const src = read('resources/js/Pages/FirstStart/steps/Done.vue');
    for (const step of ['start', 'look', 'colours', 'size', 'sound', 'hearing', 'assistant', 'voice', 'home', 'where', 'places', 'uses', 'people', 'orgstart', 'reach', 'community', 'language', 'who']) {
        assert.match(src, new RegExp('a\\.value\\.' + step + '\\b'), 'All set reads ' + step);
    }
    for (const [, key] of src.matchAll(/t\('c_firststart\.([a-z_]+)'[,)]/g)) {
        assert.ok(key in catalogue, 'missing c_firststart.' + key);
    }
    for (const prefix of ['theme_', 'scheme_', 'size_', 'volume_', 'speed_', 'home_', 'start_']) {
        assert.ok(Object.keys(catalogue).some((k) => k.startsWith(prefix)), prefix + ' labels exist');
    }
    for (const k of ['start_new_title', 'start_join_title', 'start_restore_title', 'theme_dark', 'theme_light', 'theme_device', 'scheme_blue_orange',
        'size_largest', 'volume_quieter', 'volume_louder', 'home_live', 'home_guest', 'home_nohome', 'speed_slower', 'speed_quick', 'voice_box']) {
        assert.ok(k in catalogue, k);
    }
});

test('every recap of an own screen marks its go-on button, so the nav Next works after a reload', () => {
    for (const file of ['Who', 'FindBox', 'Restore']) {
        const src = read('resources/js/Pages/FirstStart/steps/' + file + '.vue');
        assert.match(src, /fs-recap[\s\S]*data-fs-next[\s\S]*flow\.next\(\)/, file + ' recap has a marked Next');
    }
    assert.match(read('resources/js/Pages/FirstStart/steps/Restore.vue'), /flow\.mine\?\.restored/, 'a finished restore shows as done, never a second restore');
});

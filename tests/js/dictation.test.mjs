// node --experimental-vm-modules --test tests/js/dictation.test.mjs
//
// Work row W-0905: the microphone beside the bill text field.
//
//   1. the library: heard words are added after the text of the field; a long dictation goes on
//      after a pause; a refused microphone ends it; a browser with no speech recognition gives none;
//   2. the button, drawn with no browser: it has a name, a press starts and stops, the words reach
//      the model of the field, and a browser with no speech recognition draws no dead control;
//   3. the Bills page puts the button on the law text field.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ref } from 'vue';
import { appendDictated, createDictation, dictationCtor } from '../../resources/js/lib/dictation.js';
import { mountCivic } from './lib/civicMount.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

/* A stand-in for the speech recognition of a browser. `made` holds every recognizer. */
function fakeSpeech() {
    const made = [];
    class Recognition {
        constructor() { made.push(this); this.started = false; }
        start() { this.started = true; }
        stop() { this.started = false; this.onend?.(); }
        hear(...parts) { this.onresult?.({ results: parts.map((p) => [{ transcript: p }]) }); }
    }
    return { Recognition, made };
}

test('heard words are added after the text of the field', () => {
    assert.equal(appendDictated('', '  the park   stays open '), 'the park stays open');
    assert.equal(appendDictated('Section 1.', 'the park stays open'), 'Section 1. the park stays open');
    assert.equal(appendDictated('Section 1.\n', 'the park stays open'), 'Section 1.\nthe park stays open');
    assert.equal(appendDictated('Section 1.', '   '), 'Section 1.');
    assert.equal(appendDictated(null, undefined), '');
});

test('a browser with no speech recognition offers no microphone', () => {
    assert.equal(dictationCtor({}), null);
    assert.equal(dictationCtor(null), null);
    const C = class {};
    assert.equal(dictationCtor({ webkitSpeechRecognition: C }), C);
    assert.equal(createDictation({ ctor: null }).start('x'), false);
});

test('a dictation writes the whole text, goes on after a pause and stops on the second press', () => {
    const { Recognition, made } = fakeSpeech();
    const texts = [];
    const states = [];
    const d = createDictation({ ctor: Recognition, lang: 'fr', onText: (t) => texts.push(t), onState: (s) => states.push(s) });
    assert.equal(d.start('Section 1.'), true);
    assert.equal(d.start('again'), false, 'one dictation at a time');
    assert.equal(made[0].lang, 'fr');
    made[0].hear('the park');
    made[0].hear('the park', 'stays open');
    assert.equal(texts.at(-1), 'Section 1. the park stays open');
    // The browser ends the session after a pause. The dictation goes on and keeps the words so far.
    made[0].onend();
    assert.equal(made.length, 2);
    made[1].hear('every day');
    assert.equal(texts.at(-1), 'Section 1. the park stays open every day');
    d.stop();
    assert.equal(made.length, 2, 'a stopped dictation is not started again');
    assert.deepEqual(states, [true, false]);
    assert.equal(d.listening, false);
});

test('a refused microphone ends the dictation', () => {
    const { Recognition, made } = fakeSpeech();
    const states = [];
    const d = createDictation({ ctor: Recognition, onState: (s) => states.push(s) });
    d.start('');
    made[0].onerror({ error: 'not-allowed' });
    made[0].onend();
    assert.equal(made.length, 1);
    assert.deepEqual(states, [true, false]);
});

test('the button: a name, a press starts and stops, the words reach the field', async () => {
    const { Recognition, made } = fakeSpeech();
    const text = ref('Section 1.');
    const page = await mountCivic('resources/js/Components/Speech/DictateButton.vue',
        () => ({ modelValue: text.value, field: 'Law text', 'onUpdate:modelValue': (v) => { text.value = v; } }),
        { globals: { window: { SpeechRecognition: Recognition }, document: { documentElement: { lang: 'en' } } } });
    assert.deepEqual(page.m.errors, []);
    assert.equal(page.unnamed().length, 0);
    assert.equal(page.pointerOnly().length, 0);
    const [button] = page.controls();
    assert.equal(button.tag, 'button');
    assert.equal(button.name, 'Speak the text: Law text');
    assert.equal(button.node.props['aria-pressed'], 'false');
    await page.press(button.node);
    assert.equal(made.length, 1);
    made[0].hear('the park stays open');
    await page.settle();
    assert.equal(text.value, 'Section 1. the park stays open');
    assert.equal(page.controls()[0].name, 'Stop the microphone: Law text');
    assert.equal(page.controls()[0].node.props['aria-pressed'], 'true');
    assert.match(page.m.text(), /The microphone is on\./);
    await page.press(page.controls()[0].node);
    assert.equal(page.controls()[0].node.props['aria-pressed'], 'false');
    assert.doesNotMatch(page.m.text(), /The microphone is on\./);
    page.m.unmount();
});

test('a browser with no speech recognition draws no dead control', async () => {
    const page = await mountCivic('resources/js/Components/Speech/DictateButton.vue', { modelValue: '' }, { globals: { window: {} } });
    assert.deepEqual(page.m.errors, []);
    assert.equal(page.controls().length, 0);
});

test('the Bills page puts the microphone on the law text field', () => {
    const src = read('resources/js/Pages/Legislature/Bills.vue');
    assert.match(src, /import DictateButton from '@\/Components\/Speech\/DictateButton\.vue';/);
    assert.match(src, /<textarea :id="id" v-model="form\.law_text"[^\n]*\n\s*<DictateButton v-model="form\.law_text"/);
});

test('the input step of a guide (the propose-bill draft) puts the microphone on each long text field', () => {
    const src = read('resources/js/Pages/Flows/screens/Input.vue');
    assert.match(src, /import DictateButton from '@\/Components\/Speech\/DictateButton\.vue'/);
    assert.match(src, /<DictateButton v-if="f\.type === 'textarea'" v-model="values\[f\.name\]" :field="flow\.t\(f\.label\)" \/>/);
    // The field of the bill text in the propose-bill guide is such a long text field.
    const flow = JSON.parse(read('resources/flows/propose-bill.json'));
    const fields = flow.steps.flatMap((st) => st.fields || []);
    assert.equal(fields.find((f) => f.name === 'law_text')?.type, 'textarea');
});

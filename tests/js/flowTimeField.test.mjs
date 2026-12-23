// node --experimental-vm-modules --test tests/js/flowTimeField.test.mjs
//
// Lane F29-W1: the `time` field of an input step of a guided flow.
//   - the field type is known to both linters (definition.js FIELD_TYPES, FlowValidator::FIELD_TYPES);
//   - the input screen draws a native time picker (type="time"), with no on-screen keyboard;
//   - on a TV the remote's Enter on the field opens the picker (lib/tvInput.js);
//   - make-routine and calendar-event ask for their time with it, not with typed text;
//   - the spoken form says how to say a time (c_flow.spoken_time_how, spoken_again_time).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { FIELD_TYPES, validate } from '../../resources/js/flows/definition.js';
import { keyboardWanted } from '../../resources/js/lib/displayShell.js';
import { tvKeydown } from '../../resources/js/lib/tvInput.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));

test('the time field type is known to both linters', () => {
    assert.ok(FIELD_TYPES.includes('time'));
    const php = /public const FIELD_TYPES = \[([^\]]+)\];/.exec(read('app/Services/Flows/FlowValidator.php'))[1];
    assert.deepEqual(php.split(',').map((s) => s.trim().replace(/'/g, '')), [...FIELD_TYPES], 'the same list on the server');
    assert.match(read('app/Services/Flows/FlowRuns.php'), /'time' => \(is_string\(\$v\) \? FlowClock::parse\(\$v\) : null\) \?\? throw new FlowRefusal\(__\('A time is needed\.'\), 422\)/);
});

test('make-routine and calendar-event ask for the time with a time field and pass the linter', () => {
    for (const id of ['make-routine', 'calendar-event']) {
        const def = json('resources/flows/' + id + '.json');
        const step = def.steps.find((s) => s.id === 'time');
        assert.deepEqual(step.fields.map((f) => [f.name, f.type]), [['time', 'time']], id);
        assert.equal(step.fields[0].max, undefined, id + ': a time has no length');
        assert.deepEqual(validate(def, { catalogue: null, screens: null, file: id + '.json', forms: null, services: null, spoken: null }), [], id);
    }
    const home = json('resources/js/i18n/locales/en/c_flow_home.json');
    assert.doesNotMatch(home.rt_time_lede, /Type/, 'the words do not ask to type a time');
    assert.doesNotMatch(home.ce_time_lede, /Type/);
    const flow = json('resources/js/i18n/locales/en/c_flow.json');
    assert.match(flow.spoken_time_how, /seven thirty/);
    assert.match(flow.spoken_again_time, /seven thirty/);
});

test('the input screen draws a native time picker that keeps HH:MM', async () => {
    const loader = createLoader({ globals: {} });
    const Input = await loader.load('resources/js/Pages/Flows/screens/Input.vue');
    let draft = null;
    const flow = {
        step: { id: 'time', kind: 'input', title: 't', fields: [{ name: 'time', type: 'time', label: 'l', required: true }, { name: 'note', type: 'text', label: 'n' }] },
        mine: { time: '07:30' }, chapterText: '', t: (k) => k, setDraft: (v) => { draft = v; }, next: () => {},
    };
    const page = mount(Input, { flow });
    await settle();
    assert.deepEqual(page.errors, []);
    const [time] = page.find((n) => n.tag === 'input' && n.props.type === 'time');
    assert.ok(time, 'a native time input');
    assert.equal(time.props.step, '60', 'minutes, no seconds');
    assert.equal(time.props.maxlength, undefined);
    assert.equal(page.find((n) => n.tag === 'input' && n.props.type === 'text').length, 1, 'the other field stays text');
    // The value the run keeps: HH:MM, as the native field gives it.
    time.props['onUpdate:modelValue']('19:45');
    await settle();
    assert.equal(draft.time, '19:45');
    // No on-screen keyboard for it: the picker is its input.
    assert.equal(keyboardWanted(true, { tagName: 'INPUT', type: 'time', dataset: {}, getAttribute: () => null }), false);
});

test('on a TV the remote opens the time picker with Enter', () => {
    let opened = 0, taken = 0;
    const field = { tagName: 'INPUT', type: 'time', disabled: false, readOnly: false, dataset: {}, getAttribute: () => null, closest: () => null,
        getBoundingClientRect: () => ({ left: 0, top: 0, right: 100, bottom: 40 }), showPicker() { opened++; }, click() {} };
    const doc = { body: {}, documentElement: {}, activeElement: field, querySelector: () => null, querySelectorAll: () => [] };
    const win = { innerWidth: 1920, innerHeight: 1080, getComputedStyle: () => ({ visibility: 'visible', display: 'block' }), sessionStorage: null };
    assert.equal(tvKeydown({ key: 'Enter', preventDefault() { taken++; } }, { mode: 'tv', doc, win }), 'activate');
    assert.equal(opened, 1);
    assert.equal(taken, 1);
});

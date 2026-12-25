// node --experimental-vm-modules --test tests/js/personalPagesA11y.test.mjs
//
// W-1110: the faults of the sweep on the personal pages stay repaired.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = (file) => fs.readFileSync(new URL('../../resources/' + file, import.meta.url), 'utf8');

test('a text field that the Tab key reaches moves clear of the bars, and stays still under a pointer', async () => {
    const loader = createLoader({});
    const view = mount(await loader.load('resources/js/Components/Ui/Field.vue'), { label: 'Text' });
    await settle();
    const root = view.find((el) => el.props?.onFocusin)[0];
    const moved = [];
    const field = { matches: (s) => s.includes('textarea'), scrollIntoView: (o) => moved.push(o.block) };
    root.props.onFocusin({ target: field });
    assert.deepEqual(moved, ['nearest']);
    root.props.onPointerdown();
    root.props.onFocusin({ target: field });
    assert.equal(moved.length, 1, 'nothing moves under a pointer');
    root.props.onPointerup();
    root.props.onFocusin({ target: { matches: () => false, scrollIntoView: () => moved.push('button') } });
    assert.equal(moved.length, 1, 'only text fields move');
});

test('the headings after the h1 are h2', () => {
    for (const [page, surface] of [['Services', 'connections.services'], ['Voice', 'workspace.voice']]) {
        assert.match(read(`js/Pages/Personal/${page}.vue`), new RegExp(`<FlowLaunchCards [^>]*surface="${surface}" :level="2"`));
    }
    assert.match(read('js/Pages/Personal/NodeCare.vue'), /<h2 id="nwc-watched">/);
    for (const part of ['PhoneNumbers', 'PhoneAssistant']) assert.doesNotMatch(read(`js/Components/Outside/${part}.vue`), /<h4/, 'the parts stand directly under the h2 of the card');
});

test('the words of a row keep a column of their own, and the car questions fit a small screen', () => {
    assert.match(read('css/cga/household.css'), /\.hh-choice \.frame-row-main \{ flex: 1 1 7rem/);
    assert.match(read('js/Pages/Personal/Workouts.vue'), /\.wkm-wrap > \.frame-row-main \{ flex: 1 1 14rem/);
    assert.match(read('js/Pages/Device/Car.vue'), /\.carhome-asks \{[^}]*minmax\(min\(100%, 14rem\), 1fr\)/);
});

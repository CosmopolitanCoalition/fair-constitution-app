// node --experimental-vm-modules --test tests/js/a11yRun1Join.test.mjs
//
// Accessibility run 1 (row W-1110), after the join. Each test holds a repair that needed two lanes, or that no lane owned.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { cssRules } from './lib/civicDevices.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const css = (name) => cssRules(read('resources/css/cga/' + name + '.css'));

test('the current step button of a setup guide shows the shared focus mark beside its gold ring', () => {
    assert.match(read('resources/js/Components/Wizard/WizardSteps.vue'), /class="wz-step"[^>]*:aria-current=/);
    const mark = css('components').find((r) => r.selector.includes('[aria-current]') && r.selector.endsWith(':focus-visible'));
    assert.match(mark.body, /outline:[^;]*solid var\(--gov-focus\)/);
    // The gold ring is a box shadow, so it hides a focus mark that is one. No rule of the step may take the outline away.
    for (const r of css('box-space').filter((x) => /\.wz-step(?![-\w])/.test(x.selector))) assert.doesNotMatch(r.body, /outline/, r.selector);
});

test('the header holds the title row of a phone and the narrow row of a television and a car', () => {
    const rules = css('frame');
    const has = (selector, body, media) => rules.some((r) => r.selector.includes(selector) && body.test(r.body) && media.test(r.media || ''));
    assert.ok(has('.frame-head .frame-crumb', /flex: 1 1 100%/, /max-width: 40rem/), 'phone: the title has its own row');
    for (const on of ['[data-screen="tv"]', '[data-device="car"]']) {
        assert.ok(has(on + ' .frame-messages', /display: none/, /max-width: 90rem/), on);
        assert.ok(has(on + ' .frame-pname', /position: absolute/, /max-width: 90rem/), on);
    }
});

test('an alert puts its button under the words when both do not fit in one row', () => {
    const alerts = read('resources/js/Components/Display/DisplayAlerts.vue');
    assert.match(alerts, /\.dal-banner \{ display: flex; flex-wrap: wrap;/);
    assert.match(alerts, /\.dal-text \{ flex: 1 1 11rem;/);
});

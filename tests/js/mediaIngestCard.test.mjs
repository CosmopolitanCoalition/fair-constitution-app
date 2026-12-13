// node --test tests/js/mediaIngestCard.test.mjs
//
// W-0448 the Step 2 film download card. DB-free: reads the .vue source and the
// English catalog.
//   - Halt is offered on every running run and no busy flag can disable it
//     (escape-hatch law, the frontend layer).
//   - The time left comes from the server's measure, never from a guess made
//     in the page.
//   - Every vin_ key the page uses exists in the English catalog.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { parse, compileTemplate } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const file = path.join(root, 'resources/js/Pages/Setup/Step2_MapData.vue');
const source = readFileSync(file, 'utf8');
const catalog = JSON.parse(readFileSync(path.join(root, 'resources/js/i18n/locales/en/c_personal.json'), 'utf8'));

test('Halt shows on a running run and is never disabled', () => {
    const button = source.match(/<button v-if="([^"]+)"([^>]*)@click="mediaControl\('halt'\)"/);
    assert.ok(button, 'the Halt button is present');
    assert.equal(button[1], "mediaPull && mediaPull.status === 'running'");
    assert.doesNotMatch(button[2], /:disabled/, 'no state of the page can disable Halt');
});

test('the time left is the server measure', () => {
    assert.match(source, /p\.eta_seconds == null/);
    assert.match(source, /mediaHumanDuration\(p\.eta_seconds\)/);
    assert.match(source, /mediaPull\.elapsed_seconds/);
    assert.match(source, /mediaPull\.bytes_total_estimate/);
    assert.doesNotMatch(source, /mediaRate/, 'the page keeps no rate of its own');
});

test('every vin_ key the page uses is in the English catalog', () => {
    const used = new Set([...source.matchAll(/c_personal\.(vin_[a-z_]+)/g)].map(m => m[1]));
    assert.ok(used.size >= 20, 'the card is wired through t()');
    for (const key of used) {
        assert.equal(typeof catalog[key], 'string', `c_personal.${key} is missing`);
        assert.doesNotMatch(catalog[key], /—/, `c_personal.${key} holds an em-dash`);
    }
});

test('the page still compiles', () => {
    const { descriptor, errors } = parse(source, { filename: file });
    assert.deepEqual(errors, []);
    const out = compileTemplate({ source: descriptor.template.content, filename: file, id: 'step2' });
    assert.deepEqual(out.errors, []);
});

// node --experimental-vm-modules --test tests/js/demoCatalogueLanguages.test.mjs
//
// W-0828 - the demo pages (the display demo and the three institution pages) read the c_demo
// catalogue. This pin proves that every shipped language has that catalogue: the same keys as
// English, the same {placeholders}, no empty text, no character vue-i18n reads as syntax, and a
// record that says where each text came from. A language that only copied English would fail.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const i18n = path.join(root, 'resources/js/i18n');
const json = (...p) => JSON.parse(readFileSync(path.join(i18n, ...p), 'utf8'));
const en = json('locales', 'en', 'c_demo.json');
const keys = Object.keys(en);
const codes = readdirSync(path.join(i18n, 'locales')).filter((c) => c !== 'en').sort();
const holders = (s) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',');

test('every shipped language has the demo catalogue with the keys and placeholders of English', () => {
    assert.equal(codes.length, 75);
    for (const code of codes) {
        const cat = json('locales', code, 'c_demo.json');
        assert.deepEqual(Object.keys(cat), keys, `${code}: keys or their order differ from English`);
        let same = 0;
        for (const k of keys) {
            const v = cat[k];
            assert.equal(typeof v, 'string', `${code}.${k}`);
            assert.ok(v.trim().length > 0, `${code}.${k} is empty`);
            assert.equal(holders(v), holders(en[k]), `${code}.${k} placeholders`);
            assert.doesNotMatch(v, /[@|]/, `${code}.${k} has a character vue-i18n reads as syntax`);
            assert.doesNotMatch(v.replace(/\{\w+\}/g, ''), /[{}]/, `${code}.${k} has a loose brace`);
            if (v === en[k]) same += 1;
        }
        assert.ok(same <= 6, `${code}: ${same} texts equal English`);
    }
});

test('every demo text of every language has a record of its source, and none waits for a pass', () => {
    for (const code of codes) {
        const meta = json('meta', code, 'c_demo.json');
        assert.deepEqual(Object.keys(meta), keys, `${code}: meta keys`);
        for (const k of keys) assert.equal(meta[k].status, 'machine', `${code}.${k}`);
    }
    const awaiting = json('awaiting_translation.json');
    assert.doesNotMatch(JSON.stringify(awaiting), /c_demo/);
});

test('the made-up label and the page lede say made-up data in each language, not English', () => {
    for (const code of codes) {
        const cat = json('locales', code, 'c_demo.json');
        assert.notEqual(cat.demo_label_made_up, en.demo_label_made_up, code);
        assert.notEqual(cat.demo_detail_lede, en.demo_detail_lede, code);
        assert.match(cat.demo_detail_lede, /\{place\}/, code);
    }
});

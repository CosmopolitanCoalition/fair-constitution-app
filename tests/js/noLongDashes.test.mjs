// node --experimental-vm-modules --test tests/js/noLongDashes.test.mjs
//
// PIN (house style, polish lane two): no em-dash and no en-dash in an English catalogue value.
// A dash that joins two thoughts is two sentences; a label and its detail take a colon; an aside
// takes commas; a range reads "5 to 9". Catalogues read: resources/js/i18n/en.json, every file in
// resources/js/i18n/locales/en/, and lang/en.json (values only; the keys of lang/en.json are the
// source strings the server code names).
//
// DB-free.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';

const ROOT = new URL('../../', import.meta.url);
const read = (rel) => JSON.parse(readFileSync(new URL(rel, ROOT), 'utf8'));
const FILES = [
    'resources/js/i18n/en.json',
    'lang/en.json',
    ...readdirSync(new URL('resources/js/i18n/locales/en/', ROOT)).filter((f) => f.endsWith('.json')).map((f) => 'resources/js/i18n/locales/en/' + f),
];

function* values(node, path) {
    if (typeof node === 'string') yield [path, node];
    else if (node && typeof node === 'object') for (const [k, v] of Object.entries(node)) yield* values(v, path ? path + '.' + k : k);
}

test('no English catalogue value holds an em-dash or an en-dash', () => {
    const bad = [];
    let seen = 0;
    for (const rel of FILES) {
        for (const [key, value] of values(read(rel), '')) {
            seen++;
            if (/[\u2014\u2013]/.test(value)) bad.push(`${rel}: ${key} = ${value.slice(0, 80)}`);
        }
    }
    assert.ok(seen > 5000, 'the scan reads the catalogues (' + seen + ')');
    assert.deepEqual(bad, [], 'a long dash in English text:\n' + bad.join('\n'));
});

/* Polish lane three: an empty value reads as a plain word through lib/emptyValue.js (noneWord,
   orNone), never as a lone long dash. Scans the Vue pages and components and the JS modules.
   Left out: the district pages and the map pages (another lane owns them) and the guided flows. */
test('no page shows a lone long dash for an empty value', () => {
    const SKIP = /(Legislature\/Districts\.vue|TypeBDistricts\.vue|Step3_Districts\.vue|System\/Atlas\.vue|GeodataFlagQueue\.vue|^flows\/|\/flows\/|^Pages\/Flows\/|^i18n\/)/;
    const LONE = /(\?\?|\|\||[:?=(,]|return)\s*(['"`])\u2014\2|>\s*\u2014\s*</;
    const bad = [];
    const walk = (rel) => {
        for (const entry of readdirSync(new URL('resources/js/' + rel, ROOT), { withFileTypes: true })) {
            const path = rel + entry.name;
            if (entry.isDirectory()) walk(path + '/');
            else if (/\.(vue|js)$/.test(entry.name) && !SKIP.test(path)) {
                readFileSync(new URL('resources/js/' + path, ROOT), 'utf8').split('\n').forEach((line, i) => {
                    if (LONE.test(line) && !/^\s*(\/\/|\*|\/\*)/.test(line)) bad.push(`${path}:${i + 1}`);
                });
            }
        }
    };
    walk('');
    assert.deepEqual(bad, [], 'a lone long dash for an empty value; use noneWord() from lib/emptyValue.js:\n' + bad.join('\n'));
});

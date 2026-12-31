// node --experimental-vm-modules --test tests/js/readingDirection.test.mjs
//
// A page in Arabic, Hebrew, Persian or Urdu runs from right to left. Pins:
//   1. a class or style of a page says start and end (ms-2, text-end), so the browser turns it with
//      the language. A class that names a side of the glass (left, right) is in ALLOWED with its reason,
//      and the count of each file is exact;
//   2. each server page names the language and the direction of the reader.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const walk = (dir, end) => readdirSync(path.join(root, dir), { withFileTypes: true })
    .flatMap((e) => (e.isDirectory() ? walk(`${dir}/${e.name}`, end) : e.name.endsWith(end) ? [`${dir}/${e.name}`] : []));

const SIZE = String.raw`(?:\[[^\]\s]+\]|auto|px|full|\d+(?:\.\d+)?(?:\/\d+)?)`;
const CLASS = new RegExp(String.raw`(?<![\w-])(?:-?(?:(?:scroll-)?[mp][lr]|left|right)-${SIZE}|(?:text|float|clear)-(?:left|right)|(?:border|rounded)-(?:l|r|tl|tr|bl|br)(?:-(?:\[[^\]\s]+\]|[a-z0-9-]+))?|space-x-${SIZE})(?![\w-])`, 'g');
const STYLE = /(?:margin|padding|border)-(?:left|right)\s*:|text-align:\s*(?:left|right)/g;
/** The style rules of a page: its style blocks and its style attributes. The script is left out, where left is also a word of data. */
const rules = (text) => [...text.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>|\sstyle="([^"]*)"/g)].map((m) => m[1] ?? m[2]).join('\n');
/** A place named by a side: left: and right:, and an inset of four values whose two sides differ. */
function sides(css) {
    const out = [...css.matchAll(/(?<![\w-])(?:left|right)\s*:/g)].map((m) => m[0]);
    for (const [all, value] of css.matchAll(/(?<![\w-])inset\s*:\s*([^;}]*)/g)) {
        const parts = []; let depth = 0; let part = '';
        for (const c of value.trim()) {
            if (c === '(') depth++; else if (c === ')') depth--;
            if (/\s/.test(c) && depth === 0) { if (part) parts.push(part); part = ''; } else part += c;
        }
        if (part) parts.push(part);
        if (parts.length === 4 && parts[1] !== parts[3]) out.push(all.trim());
    }
    return out;
}
export const physical = (text) => [...[...text.replace(/<!--[\s\S]*?-->/g, '').matchAll(CLASS), ...text.matchAll(STYLE)].map((m) => m[0]), ...sides(rules(text))];

const MAP = 'A control or a label that lies on the map. A map is not turned with the language, so its controls keep their corner. left-1/2 with -translate-x-1/2 is the middle.';
const ALLOWED = {
    // The small player goes behind the edge of the glass it was dragged to.
    'resources/js/Components/Jarvis/Player.vue': [2, 'a side of the glass, chosen by the drag'],
    'resources/js/Components/Setup/MiniMap.vue': [3, MAP],
    'resources/js/Pages/Jurisdictions/Show.vue': [2, MAP],
    'resources/js/Pages/Legislature/Districts.vue': [7, MAP],
    'resources/js/Pages/Legislature/TypeBDistricts.vue': [7, MAP],
};

test('the scan finds a class that names a side and passes start and end', () => {
    assert.deepEqual(physical('<p class="ml-2 text-right hover:pr-1.5 -left-1 border-l-2 md:rounded-tl-lg">'), ['ml-2', 'text-right', 'pr-1.5', '-left-1', 'border-l-2', 'rounded-tl-lg']);
    assert.deepEqual(physical('<p class="ms-2 text-end pe-1.5 start-1 border-s-2 text-lg border-red-700 inset-x-3 place-left">'), []);
    assert.deepEqual(physical('<style>.a { padding-left: 1rem; text-align: right }</style>'), ['padding-left:', 'text-align: right']);
    assert.deepEqual(physical('<style>.a { right: 1rem; inset: 1rem auto auto calc(2rem + 1px) }</style><p style="left:0">'), ['right:', 'left:', 'inset: 1rem auto auto calc(2rem + 1px)']);
    assert.deepEqual(physical('<script>const a = { left: 1 };</script><style>.a { inset: 0 1rem; inset: 0 2px 0 2px; inset-inline-end: 1rem; border-left-color: red }</style>'), []);
});

test('classes and styles of the pages follow the reading direction', () => {
    const found = {};
    for (const f of walk('resources/js', '.vue')) {
        const n = physical(readFileSync(path.join(root, f), 'utf8')).length;
        if (n > 0) found[f] = n;
    }
    assert.deepEqual(found, Object.fromEntries(Object.entries(ALLOWED).map(([f, [n]]) => [f, n])),
        'Use ms- me- ps- pe- start- end- text-start text-end border-s border-e. A real side of the glass goes into ALLOWED with its reason.');
    for (const [, why] of Object.values(ALLOWED)) assert.ok(why.length > 20);
});

test('each server page has the language and the direction of the reader', () => {
    const pages = walk('resources/views', '.blade.php').filter((f) => !f.endsWith('/welcome.blade.php')); // the sample page of the framework
    const bad = [];
    for (const f of pages) {
        const text = readFileSync(path.join(root, f), 'utf8');
        const tag = text.match(/<html\b.*/)?.[0];
        if (tag && !(/lang="\{\{/.test(tag) && /dir="\{\{/.test(tag))) bad.push(f);
        if (text.match(STYLE)) bad.push(`${f}: a style names a side`);
    }
    assert.deepEqual(bad, []);
    // The page of a refused request stands in for the one of the framework, which has no direction.
    assert.ok(pages.includes('resources/views/errors/minimal.blade.php'));
    const server = JSON.parse(readFileSync(path.join(root, 'lang/en.json'), 'utf8'));
    for (const [, text] of readFileSync(path.join(root, 'resources/views/errors/minimal.blade.php'), 'utf8').matchAll(/__\('([^']+)'\)/g)) assert.equal(server[text], text);
});

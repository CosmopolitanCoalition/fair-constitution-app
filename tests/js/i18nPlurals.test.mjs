// node --experimental-vm-modules --test tests/js/i18nPlurals.test.mjs
//
// No English text is built from the pieces of a plural. A language with other rules than English
// cannot translate "{count} department{s}", and it gets the wrong word from two keys that the code
// chooses by n === 1. The right forms: 'one | many' with t(key, { n }, n) on a page, and
// '{1} one|[2,*] many' with trans_choice() or StoredText::choice() on the server.
// The choice by n === 1 between two page keys is pinned in tests/js/i18nScriptText.test.mjs. DB-free.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const json = (p) => JSON.parse(readFileSync(path.join(root, p), 'utf8'));
const leaves = (o, p = '') => Object.entries(o).flatMap(([k, v]) => (v && typeof v === 'object' ? leaves(v, `${p}${k}.`) : [[p + k, String(v)]]));
const pages = [
    ...readdirSync(path.join(root, 'resources/js/i18n/locales/en')).filter((f) => f.endsWith('.json'))
        .flatMap((f) => leaves(json(`resources/js/i18n/locales/en/${f}`)).map(([k, v]) => [`${f.slice(0, -5)}.${k}`, v])),
    ...leaves(json('resources/js/i18n/en.json')),
];
const server = Object.keys(json('lang/en.json'));

/* -- 1. A value that continues a word: department{s}, entr{entries}, proposal:value. ------------ */

const GLUED = /[A-Za-z]\{\w+\}/;
/* A value after a letter that is not the end of a word. */
const GLUED_OK = [
    [/^c_institutions\.org_detail\.version_prefix$/, 'v{version}: the number of a version'],
    [/^c_shell_components\.geodata_pull_panel\.earth_rollup$/, 'L{level}: the number of a level'],
    [/^c_installer\./, 'the value starts with a space: programs{PACKAGES}, up -d{PARTS}'],
    [/^c_spoken\./, 'patterns of spoken words, no text for a reader'],
];
const gluedPages = (list) => list.filter(([k, v]) => GLUED.test(v) && !GLUED_OK.some(([re]) => re.test(k))).map(([k, v]) => `${k}: ${v.slice(0, 120)}`);

/* :value after a letter on the server. A code such as consent:resend or acct:name is no value of the
   sentence, so only the names that a plural was built with count, and short endings. */
const GLUED_SERVER = /[a-z]:(value(_\d)?|s|es|ies|y|plural|suffix|ending|entries)\b/;
const GLUED_SERVER_OK = [
    [/:lines:value|:content:value|:ask:value|:when:value|:reason:value|:words:value_2|:status:value|:max:value|:value:count|:what:value/, 'the value after another value is a part of the sentence with its own space'],
    [/^Step :steps_done of :steps_total\./, ':value s is a number of seconds'],
    [/^(Component|TikTok could not publish the video|Twilio could not deliver this text|Voicemail|You translate paragraphs|The coding agent of the lab)/, 'the value is a reason or a name that starts with its own space'],
];

test('no page text ends a word with a value', () => {
    assert.deepEqual(gluedPages(pages), [], "write 'one | many' and call t(key, { n }, n)");
    assert.equal(gluedPages([['c_x.a', '{count} department{s}'], ['c_x.b', '{total} entr{entries}'], ['c_x.c', '{n} seats']]).length, 2);
    for (const [re, why] of GLUED_OK) assert.ok(why && pages.some(([k, v]) => re.test(k) && (GLUED.test(v) || k.startsWith('c_spoken'))), `${re} is not needed`);
});

test('no server text ends a word with a value', () => {
    const bad = server.filter((k) => GLUED_SERVER.test(k) && !GLUED_SERVER_OK.some(([re]) => re.test(k)));
    assert.deepEqual(bad, [], "write '{1} one|[2,*] many' and call trans_choice()");
    assert.match(':open proposal:value of the household', GLUED_SERVER);
});

/* -- 2. Two texts that differ in the number only. ------------------------------------------------ */

const WORDS = { were: 'was', are: 'is', have: 'has', do: 'does', their: 'its', they: 'it', them: 'it', these: 'this', need: 'needs', people: 'person', children: 'child' };
const COUNT = /[:{](count|n|total|num|number|rows|seats|days|waiting|left)\b\}?/;
/** The words of a text without their number: ':count seats wait' and '1 seat waits' give the same. */
const flat = (text) => text.toLowerCase().replace(new RegExp(COUNT, 'g'), '#').replace(/\b(1|one)\b/g, '#')
    .replace(/[a-z]+/g, (w) => (WORDS[w] ?? w).replace(/ies$/, 'y').replace(/s$/, ''));
/** Pairs of texts of one file where one text says a number and the other is its other form. */
export function numberPairs(list) {
    const seen = new Map();
    for (const [key, text] of list) {
        if (text.includes(' | ') || /^\{1\}/.test(text)) continue;
        const f = flat(text);
        if (f.includes('#')) seen.set(f, [...(seen.get(f) ?? []), [key, text]]);
    }
    const words = (t) => (t.toLowerCase().replace(new RegExp(COUNT, 'g'), ' ').match(/[a-z]+/g) ?? []).filter((w) => w !== 'one').join(' ');
    return [...seen.values()].filter((l) => l.some(([, t]) => COUNT.test(t)) && new Set(l.map(([, t]) => words(t))).size > 1).map((l) => l.map(([k]) => k));
}

const PAIR_OK = [
    // tests/js/demoCatalogueLanguages.test.mjs refuses a bar in c_demo; the page has a key for one day.
    'c_demo.demo_days_ago',
    // The fixed choices of a list ("One day", "1 hour", "One time"), beside a text that never gets 1.
    'c_personal.lsh_days', 'c_personal.shn_times',
];

test('no two texts of one place are the forms of one plural', () => {
    const byNs = Map.groupBy(pages, ([k]) => k.split('.')[0]);
    const found = [...byNs.values()].flatMap(numberPairs).filter((l) => !l.some((k) => PAIR_OK.includes(k)));
    assert.deepEqual(found, [], "write one text 'one | many' and call t(key, { n }, n)");
    assert.deepEqual(numberPairs([['a', '{n} seat waits.'], ['b', '{n} seats wait.'], ['c', '{n} people'], ['d', 'Seats']]), [['a', 'b']]);
    assert.deepEqual(numberPairs([['a', 'One request waits.'], ['b', ':count requests wait.']]), [['a', 'b']]);
});

test('no two server texts are the forms of one plural', () => {
    assert.deepEqual(numberPairs(server.map((k) => [k, k])), [], "write '{1} one|[2,*] many' and call trans_choice()");
});

/* -- 3. Words that code builds. ------------------------------------------------------------------ */

const files = (dir, ext) => readdirSync(path.join(root, dir), { withFileTypes: true })
    .flatMap((e) => (e.isDirectory() ? files(`${dir}/${e.name}`, ext) : ext.test(e.name) ? [`${dir}/${e.name}`] : []));
/* === 1 ? 'seat' : 'seats', and === 1 ? __('One …') : __('…'). */
const CHOICE = /===?\s*1\s*\?\s*(?:__\(\s*)?(['"])((?:(?!\1).)*)\1[^:?]*?:\s*(?:__\(\s*)?(['"])((?:(?!\3).)*)\3/g;
const SAID_ONCE = {
    'app/Console/Commands/DirectoryPublishCommand.php': 'a line of a console command, in English in every language',
    'app/Console/Commands/VoiceMeasureAccuracyCommand.php': 'a line of a console command, in English in every language',
};
const sameWord = (a, b) => a !== b && (flat(a) === flat(b) || /^(|y|e?s|ies)$/.test(a) && /^(|y|e?s|ies)$/.test(b));

test('no PHP code picks a word by === 1', () => {
    const hits = files('app', /\.php$/).concat(files('resources/views', /\.php$/)).flatMap((f) => [...readFileSync(path.join(root, f), 'utf8').matchAll(CHOICE)]
        .filter((m) => sameWord(m[2], m[4])).map((m) => [f, `${f}: ${m[2].slice(0, 60)} / ${m[4].slice(0, 60)}`]));
    assert.deepEqual(hits.filter(([f]) => !SAID_ONCE[f]).map(([, t]) => t), [], 'use trans_choice() or StoredText::choice()');
    assert.deepEqual([...new Set(hits.map(([f]) => f))].sort(), Object.keys(SAID_ONCE).sort(), 'an exception that is not needed leaves the list');
    const probe = [..."$n === 1 ? __(':count seat') : __(':count seats')".matchAll(CHOICE)][0];
    assert.ok(sameWord(probe[2], probe[4]));
});

test('no page code picks an English word by === 1', () => {
    const hits = files('resources/js', /\.(vue|js)$/).filter((f) => !f.includes('/i18n/') && !f.includes('/Pages/Dev/')).flatMap((f) => [...readFileSync(path.join(root, f), 'utf8').matchAll(CHOICE)]
        .filter((m) => sameWord(m[2], m[4])).map((m) => `${f}: ${m[2]} / ${m[4]}`));
    assert.deepEqual(hits, []);
});

/* -- 4. The forms are whole and the count is there. ---------------------------------------------- */

test('each server plural has its two forms, and each page plural has its count', () => {
    for (const k of server.filter((t) => /^\{1\}/.test(t))) assert.match(k, /^\{1\} [^|]+\|\[[02],\*\] [^|]+$/, k);
    const app = files('app', /\.php$/).concat(files('resources/views', /\.php$/)).map((f) => readFileSync(path.join(root, f), 'utf8')).join('\n');
    for (const k of server.filter((t) => /^\{1\}/.test(t))) assert.ok(app.includes(`'${k.replaceAll("'", "\\'")}'`) || app.includes(`"${k}"`), `no code reads: ${k}`);
});

/* A counted text with two values or more does not say which number its word follows. The call says it:
   a value `count`, or a number after the values (resources/js/i18n/countOf.js reads n and the whole itself). */
const SAYS_COUNT = /\b(count|n|plural|total|threshold|window|serving|size|max|limit)\b\s*[:,}]|\}\s*,\s*[^,{}]+$/;
/** The code of the arguments after position `i`, without its strings. */
function argsAfter(source, i) {
    let depth = 0, quote = '', out = '';
    for (; i < source.length; i++) {
        const c = source[i];
        if (quote) { if (c === '\\') i++; else if (c === quote) quote = ''; continue; }
        if ('\'"`'.includes(c)) { quote = c; continue; }
        if ('([{'.includes(c)) depth++;
        if (')]}'.includes(c) && depth-- === 0) break;
        out += c;
    }
    return out;
}
/** The counted keys that `source` calls with several values and no count. */
const uncounted = (source, texts) => [...source.matchAll(/['"]([a-z]\w*\.[\w.-]+)['"]/g)]
    .filter((m) => texts.has(m[1]) && !SAYS_COUNT.test(argsAfter(source, m.index + m[0].length))).map((m) => m[1]);

test('a page call of a counted text with several values names its count', () => {
    const texts = new Map(pages.filter(([, v]) => v.includes(' | ') && new Set(v.match(/\{\w+\}/g)).size > 1));
    const bad = files('resources/js', /\.(vue|js)$/).filter((f) => !f.includes('/i18n/')).flatMap((f) => {
        const source = readFileSync(path.join(root, f), 'utf8');
        assert.doesNotMatch(source, /\{\w+, count: \w+\} /, `${f}: the count belongs to the values, not into the text`);
        return uncounted(source, texts).map((k) => `${f}: ${k}`);
    });
    assert.deepEqual(bad, [], 'add count: <the number> to the values of the call');
    const sample = new Map([['c_x.a', '{a} seat, {b} left | {a} seats, {b} left']]);
    assert.deepEqual(uncounted("t('c_x.a', '{a, count: a} seat', { named: { a, b } })", sample), ['c_x.a']);
    assert.deepEqual(uncounted("t('c_x.a', { a, b, count: a }) + t('c_x.a', { a, b }, a)", sample), []);
});

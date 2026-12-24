#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/awaiting.mjs
   The list of English text that waits for the next translation pass.

   A new English namespace or key renders as the English fallback in every other
   language until a translation pass (scripts/i18n/plan_run.py) writes the
   translations. This script records that text in
   resources/js/i18n/awaiting_translation.json, so the coverage pin
   (tests/js/i18nCoverage.test.mjs) can tell "new, waiting for the pass" from
   "dropped by mistake". No translation is written and no English copy is put
   into a catalogue.

   Languages are finished one after another, so the list has two parts.

   finished: one entry for each language that a pass has finished. The entry names
   what the language lacks since then: new English text, by its key. An entry with
   0 texts lacks nothing. A follow-up run takes exactly the named texts:
     python scripts/i18n/plan_run.py export --locale es --out <folder>

   waiting: all other languages. Each group names the languages that lack the same
   text ("all" when it is every waiting language).

   Both parts cover the four kinds of text: whole namespaces, single keys, the root
   dictionary (resources/js/i18n/en.json) and the server sentences of lang/en.json.

   A language enters "finished" by itself, when the script runs and the language
   lacks no text. It stays there when new English text arrives.

   Usage:
     node scripts/i18n/awaiting.mjs           # write the list after adding English text
     node scripts/i18n/awaiting.mjs --check   # exit 1 when the list is not current

   After a translation pass, run it again: the translated text leaves the list.
   ============================================================================ */
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = process.env.CGA_I18N_ROOT || fileURLToPath(new URL('../../', import.meta.url));
const LOCALES = join(ROOT, 'resources', 'js', 'i18n', 'locales');
export const AWAITING_PATH = join(ROOT, 'resources', 'js', 'i18n', 'awaiting_translation.json');

function leafKeys(obj, prefix = '') {
    return Object.entries(obj).flatMap(([k, v]) => {
        const key = prefix ? `${prefix}.${k}` : k;
        return v && typeof v === 'object' && !Array.isArray(v) ? leafKeys(v, key) : [key];
    });
}
const LANG = join(ROOT, 'lang');
const load = (code, file) => {
    const path = join(LOCALES, code, file);
    return existsSync(path) ? JSON.parse(readFileSync(path, 'utf8')) : null;
};

/** Every language the pass writes: the registry rows with target: true, without English. */
export function targetLanguages() {
    const src = readFileSync(join(ROOT, 'resources', 'js', 'i18n', 'locales.generated.js'), 'utf8');
    return [...src.matchAll(/\{ code: "([\w-]+)".*?target: (true|false)/g)].filter((m) => m[2] === 'true' && m[1] !== 'en').map((m) => m[1]).sort();
}

/** The keys of the root dictionary of the browser, resources/js/i18n/<code>.json. */
const rootKeys = (code) => {
    const path = join(ROOT, 'resources', 'js', 'i18n', `${code}.json`);
    return existsSync(path) ? leafKeys(JSON.parse(readFileSync(path, 'utf8'))) : [];
};

const serverKeys = (code) => {
    const path = join(LANG, `${code}.json`);
    return existsSync(path) ? Object.keys(JSON.parse(readFileSync(path, 'utf8'))) : [];
};

/** The four kinds of text, each as { kind, file, english, haves(code) }. */
function catalogues() {
    const files = readdirSync(join(LOCALES, 'en')).filter((f) => f.endsWith('.json')).sort();
    return [
        ...files.map((file) => ({ kind: 'page', file, english: leafKeys(load('en', file)), haves: (code) => leafKeys(load(code, file) ?? {}) })),
        { kind: 'root', english: rootKeys('en'), haves: rootKeys },
        { kind: 'server', english: serverKeys('en'), haves: serverKeys },
    ];
}

const emptyEntry = () => ({ namespaces: [], keys: {}, root: [], server: [] });
const sizeOf = (all) => ({
    page_texts: all.filter((x) => x.kind === 'page').reduce((n, x) => n + x.rows.length, 0),
    root_texts: all.filter((x) => x.kind === 'root').reduce((n, x) => n + x.rows.length, 0),
    server_texts: all.filter((x) => x.kind === 'server').reduce((n, x) => n + x.rows.length, 0),
});

/** What some languages lack: the counts, and the texts in groups of languages that lack the same. */
function grouped(languages, all, haves) {
    const groups = new Map();
    const group = (lacking) => {
        const id = lacking.join(',');
        if (!groups.has(id)) groups.set(id, { languages: lacking.length === languages.length ? 'all' : lacking, ...emptyEntry() });
        return groups.get(id);
    };
    const found = all.map((c, at) => ({
        ...c,
        rows: c.english.map((key) => [key, languages.filter((code) => !haves.get(code)[at].has(key))]).filter(([, l]) => l.length > 0),
    }));
    for (const { kind, file, english, rows } of found) {
        // A whole file that every language of the group lacks is named once.
        if (kind === 'page' && rows.length && rows.length === english.length && new Set(rows.map(([, l]) => l.join(','))).size === 1) {
            group(rows[0][1]).namespaces.push(file);
            continue;
        }
        for (const [key, lacking] of rows) {
            const g = group(lacking);
            (kind === 'page' ? (g.keys[file] ??= []) : g[kind]).push(key);
        }
    }
    const count = (g) => (g.languages === 'all' ? languages.length : g.languages.length);
    const order = [...groups.entries()].sort(([a, x], [b, y]) => count(y) - count(x) || (a < b ? -1 : 1)).map(([, g]) => g);
    for (const g of order) for (const list of [...Object.values(g.keys), g.root, g.server]) list.sort();
    return { ...sizeOf(found), groups: order };
}

/** The list. `before` is the list on disk: a language that it calls finished stays finished. */
export function computeAwaiting(before = readAwaiting()) {
    const all = catalogues();
    const languages = targetLanguages();
    const haves = new Map(languages.map((code) => [code, all.map((c) => new Set(c.haves(code)))]));
    const lacksNothing = (code) => all.every((c, at) => c.english.every((key) => haves.get(code)[at].has(key)));
    const done = languages.filter((code) => code in (before?.finished ?? {}) || lacksNothing(code));
    const finished = Object.fromEntries(done.map((code) => {
        const { groups, ...counts } = grouped([code], all, haves);
        const { languages: _, ...entry } = groups[0] ?? { ...emptyEntry() };
        return [code, { texts: Object.values(counts).reduce((a, b) => a + b, 0), ...entry }];
    }));
    const others = languages.filter((code) => !done.includes(code));
    return {
        note: 'Made by scripts/i18n/awaiting.mjs. English text that waits for a translation; it renders as the English fallback until then. "finished" names each finished language and what it lacks since then. "waiting" names what the other languages lack. Do not edit by hand.',
        finished,
        waiting: { languages: others, ...grouped(others, all, haves) },
    };
}

export const readAwaiting = () => (existsSync(AWAITING_PATH) ? JSON.parse(readFileSync(AWAITING_PATH, 'utf8')) : null);

/** The texts one language lacks by the list: { namespaces, keys, root, server }. */
export function lacks(list, code) {
    const entries = code in list.finished ? [list.finished[code]]
        : list.waiting.groups.filter((g) => g.languages === 'all' || g.languages.includes(code));
    const out = emptyEntry();
    for (const e of entries) {
        out.namespaces.push(...e.namespaces);
        out.root.push(...e.root);
        out.server.push(...e.server);
        for (const [file, keys] of Object.entries(e.keys)) (out.keys[file] ??= []).push(...keys);
    }
    return out;
}

export const awaitingText = (before) => JSON.stringify(computeAwaiting(before), null, 2) + '\n';

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const text = awaitingText();
    const current = existsSync(AWAITING_PATH) ? readFileSync(AWAITING_PATH, 'utf8') : '';
    if (process.argv.includes('--check')) {
        if (text !== current) { console.error('awaiting_translation.json is not current. Run: node scripts/i18n/awaiting.mjs'); process.exit(1); }
        console.log('awaiting_translation.json is current.');
    } else {
        writeFileSync(AWAITING_PATH, text);
        const { finished, waiting } = JSON.parse(text);
        for (const [code, entry] of Object.entries(finished)) console.log(`${code} is finished${entry.texts ? ` and lacks ${entry.texts} newer texts` : ' and lacks nothing'}.`);
        console.log(`${waiting.languages.length} other languages wait: ${waiting.page_texts} page texts, ${waiting.root_texts} texts of the root dictionary and ${waiting.server_texts} server texts.`);
    }
}

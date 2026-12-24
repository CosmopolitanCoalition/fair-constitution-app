#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/awaiting.mjs
   The list of English text that waits for the next translation pass.

   A new English namespace or key renders as the English fallback in every other
   language until a translation pass (translate_run.py, or export_master.py and
   import_translated.py) writes the translations. This script records that text
   in resources/js/i18n/awaiting_translation.json, so the coverage pin
   (tests/js/i18nCoverage.test.mjs) can tell "new, waiting for the pass" from
   "dropped by mistake". No translation is written and no English copy is put
   into a locale catalogue.

   The first part (locales, namespaces, keys) covers the conference locales, the set
   the coverage pin holds to full parity. A namespace absent from every one of them is
   listed whole; a key absent from at least one of them is listed under its namespace.

   The second part (all) covers every other language of the registry and the server
   text too (W-0983). It is the full order for the later pass. Each group names the
   languages that lack the same text: whole namespaces, single keys, and the server
   sentences of lang/en.json that lang/<code>.json does not hold, and the keys of the
   root dictionary (resources/js/i18n/en.json: app, header, nav, footer, demo, common)
   that resources/js/i18n/<code>.json does not hold.

   Usage:
     node scripts/i18n/awaiting.mjs           # write the list after adding English text
     node scripts/i18n/awaiting.mjs --check   # exit 1 when the list is not current

   After a translation pass, run it again: the translated text leaves the list.
   ============================================================================ */
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const LOCALES = join(ROOT, 'resources', 'js', 'i18n', 'locales');
export const AWAITING_PATH = join(ROOT, 'resources', 'js', 'i18n', 'awaiting_translation.json');
export const CONFERENCE = ['ar', 'es', 'fr', 'hi', 'pt', 'zh-Hans'];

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

/** What waits in every language, pages and server, in groups of languages that lack the same text. */
export function computeAll() {
    const languages = targetLanguages();
    const groups = new Map();
    const group = (lacking) => {
        const id = lacking.join(',');
        if (!groups.has(id)) groups.set(id, { languages: lacking.length === languages.length ? 'all' : lacking, namespaces: [], keys: {}, root: [], server: [] });
        return groups.get(id);
    };
    let texts = 0;
    const missing = (keys, haves) => keys.map((key) => [key, languages.filter((_, i) => !haves[i].has(key))]).filter(([, l]) => l.length > 0);
    for (const file of readdirSync(join(LOCALES, 'en')).filter((f) => f.endsWith('.json')).sort()) {
        const en = leafKeys(load('en', file));
        const catalogues = languages.map((code) => load(code, file));
        const rows = missing(en, catalogues.map((c) => new Set(c === null ? [] : leafKeys(c))));
        texts += rows.length;
        // A whole file that every language of the group lacks is named once.
        if (en.length > 0 && rows.length === en.length && new Set(rows.map(([, l]) => l.join(','))).size === 1) {
            group(rows[0][1]).namespaces.push(file);
            continue;
        }
        for (const [key, lacking] of rows) (group(lacking).keys[file] ??= []).push(key);
    }
    const rows = missing(serverKeys('en'), languages.map((code) => new Set(serverKeys(code))));
    for (const [key, lacking] of rows) group(lacking).server.push(key);
    const rootRows = missing(rootKeys('en'), languages.map((code) => new Set(rootKeys(code))));
    for (const [key, lacking] of rootRows) group(lacking).root.push(key);
    const order = [...groups.entries()].sort(([a, x], [b, y]) => (y.languages === 'all' ? 999 : y.languages.length) - (x.languages === 'all' ? 999 : x.languages.length) || (a < b ? -1 : 1));
    for (const [, g] of order) {
        for (const list of Object.values(g.keys)) list.sort();
        g.root.sort();
        g.server.sort();
    }
    return { languages, page_texts: texts, root_texts: rootRows.length, server_texts: rows.length, groups: order.map(([, g]) => g) };
}

/** The English text that no translation pass has reached yet, by namespace file. */
export function computeAwaiting() {
    const files = readdirSync(join(LOCALES, 'en')).filter((f) => f.endsWith('.json')).sort();
    const namespaces = [];
    const keys = {};
    for (const file of files) {
        const catalogues = CONFERENCE.map((code) => load(code, file));
        if (catalogues.every((c) => c === null)) { namespaces.push(file); continue; }
        const en = leafKeys(load('en', file));
        const haves = catalogues.map((c) => new Set(c === null ? [] : leafKeys(c)));
        const missing = en.filter((k) => haves.some((have) => !have.has(k)));
        if (missing.length) keys[file] = missing.sort();
    }
    return {
        note: 'Made by scripts/i18n/awaiting.mjs. English text that waits for the next translation pass in the conference locales; it renders as the English fallback until then. The part "all" names what waits in every language, with the server text. Do not edit by hand.',
        locales: CONFERENCE,
        namespaces,
        keys,
        all: computeAll(),
    };
}

export const awaitingText = () => JSON.stringify(computeAwaiting(), null, 2) + '\n';

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const text = awaitingText();
    const current = existsSync(AWAITING_PATH) ? readFileSync(AWAITING_PATH, 'utf8') : '';
    if (process.argv.includes('--check')) {
        if (text !== current) { console.error('awaiting_translation.json is not current. Run: node scripts/i18n/awaiting.mjs'); process.exit(1); }
        console.log('awaiting_translation.json is current.');
    } else {
        writeFileSync(AWAITING_PATH, text);
        const list = JSON.parse(text);
        const n = Object.values(list.keys).reduce((a, k) => a + k.length, 0);
        console.log(`Wrote ${list.namespaces.length} namespaces and ${n} keys to resources/js/i18n/awaiting_translation.json`);
        console.log(`In all ${list.all.languages.length} languages: ${list.all.page_texts} page texts, ${list.all.root_texts} texts of the root dictionary and ${list.all.server_texts} server texts wait.`);
    }
}

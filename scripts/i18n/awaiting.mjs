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

   The list covers the conference locales, the set the coverage pin holds to full
   parity. A namespace absent from every one of them is listed whole; a key absent
   from at least one of them is listed under its namespace.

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
const load = (code, file) => {
    const path = join(LOCALES, code, file);
    return existsSync(path) ? JSON.parse(readFileSync(path, 'utf8')) : null;
};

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
        note: 'Made by scripts/i18n/awaiting.mjs. English text that waits for the next translation pass in the conference locales; it renders as the English fallback until then. Do not edit by hand.',
        locales: CONFERENCE,
        namespaces,
        keys,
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
    }
}

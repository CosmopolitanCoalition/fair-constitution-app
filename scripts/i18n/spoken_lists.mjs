#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/spoken_lists.mjs
   The word lists of the guides, written into the English catalogue of spoken
   words (resources/js/i18n/locales/en/c_spoken.json).

   A guide file (resources/flows/<id>.json) lists the names a person says for it
   (`spoken_names`) and the words the finder reads (`keywords`). The translation
   run reads catalogues only. This script copies both lists into the catalogue,
   in the list form of the spoken words (entries split by a semicolon):

     spoken_words_names_<id>      the names
     spoken_words_keywords_<id>   the keywords

   `<id>` is the id of the guide with "_" for "-". The guide file stays the
   English source. The node reads the list of the person's language from the
   catalogue (App\Services\Flows\Find\FlowMatch::listed).

   Usage:
     node scripts/i18n/spoken_lists.mjs           # write the lists after a change of a guide file
     node scripts/i18n/spoken_lists.mjs --check   # exit 1 when the catalogue is not current

   No translation is written. Every other key of the catalogue is kept as it is.
   ============================================================================ */
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
export const FLOWS = join(ROOT, 'resources', 'flows');
export const CATALOGUE = join(ROOT, 'resources', 'js', 'i18n', 'locales', 'en', 'c_spoken.json');
export const KINDS = { names: 'spoken_names', keywords: 'keywords' };

/** The key of a list of a guide. */
export const listKey = (kind, id) => `spoken_words_${kind}_${id.replace(/-/g, '_')}`;

/** The lists the guide files give: key => list text. */
export function guideLists() {
    const out = {};
    for (const file of readdirSync(FLOWS).filter((f) => f.endsWith('.json')).sort()) {
        const def = JSON.parse(readFileSync(join(FLOWS, file), 'utf8'));
        for (const [kind, field] of Object.entries(KINDS)) {
            const list = Array.isArray(def[field]) ? def[field].filter((w) => typeof w === 'string' && w.trim() !== '') : [];
            if (list.length) out[listKey(kind, def.id)] = list.join('; ');
        }
    }
    return out;
}

/** The catalogue with the lists of the guides made current. Other keys keep their place and text. */
export function withGuideLists(catalogue) {
    const want = guideLists();
    const mine = (k) => /^spoken_words_(names|keywords)_/.test(k);
    const out = {};
    for (const [k, v] of Object.entries(catalogue)) if (!mine(k)) out[k] = v;
    for (const k of Object.keys(want).sort()) out[k] = want[k];
    return out;
}

const isMain = process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1];
if (isMain) {
    const have = existsSync(CATALOGUE) ? JSON.parse(readFileSync(CATALOGUE, 'utf8')) : {};
    const next = JSON.stringify(withGuideLists(have), null, 2) + '\n';
    const now = existsSync(CATALOGUE) ? readFileSync(CATALOGUE, 'utf8') : '';
    if (process.argv.includes('--check')) {
        if (next !== now) {
            console.error('The word lists of the guides in c_spoken.json are not current. Run: node scripts/i18n/spoken_lists.mjs');
            process.exit(1);
        }
        console.log('The word lists of the guides are current.');
    } else {
        writeFileSync(CATALOGUE, next);
        console.log(`Wrote ${Object.keys(guideLists()).length} lists of the guides to ${CATALOGUE}`);
    }
}

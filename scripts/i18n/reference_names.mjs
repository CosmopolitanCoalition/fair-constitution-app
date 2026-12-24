#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/reference_names.mjs
   Writes the names of forms, clocks, processes, roles and settings into the
   English catalogue (resources/js/i18n/locales/en/c_references.json).

   The names come from the registries, through the same functions that show them
   (resources/js/lib/referenceLabels.js). The catalogue text is therefore always
   the text a person reads, and the translation run can reach every name.

   Order after a change of FormRegistry, ClockRegistrySeeder or REGISTER_KEYS:
     php scripts/export_ui_reference_labels.php     # registry/referenceLabels.generated.js
     node scripts/i18n/reference_names.mjs          # c_references.json
     node scripts/i18n/awaiting.mjs                 # the list of text that waits

   Usage:
     node scripts/i18n/reference_names.mjs           # write
     node scripts/i18n/reference_names.mjs --check   # exit 1 when a name is absent or differs
   ============================================================================ */
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { referenceCatalog, referenceLabel, settingLabel } from '../../resources/js/lib/referenceLabels.js';

export const CATALOGUE = fileURLToPath(new URL('../../resources/js/i18n/locales/en/c_references.json', import.meta.url));

/** Every registry name: catalogue key (without the namespace) -> English name. */
export function referenceNames() {
    const { forms, clocks, workflows, roles, settings } = referenceCatalog();
    const names = {};
    const translate = (key, label) => { names[key.replace(/^c_references\./, '')] = label; return label; };
    for (const ids of [forms, clocks, workflows, roles]) for (const id of Object.keys(ids)) referenceLabel(id, { translate });
    for (const key of settings) settingLabel(key, { translate });
    return names;
}

/** The names that the catalogue does not hold, or holds with another text. */
export function drift(catalogue) {
    return Object.entries(referenceNames()).filter(([k, v]) => catalogue[k] !== v).map(([k, v]) => [k, catalogue[k] ?? null, v]);
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const catalogue = JSON.parse(readFileSync(CATALOGUE, 'utf8'));
    const rows = drift(catalogue);
    for (const [key, has, name] of rows) console.log(`${key}: ${has === null ? 'absent' : JSON.stringify(has)} -> ${JSON.stringify(name)}`);
    if (process.argv.includes('--check')) {
        if (rows.length) { console.error('c_references.json is not current. Run: node scripts/i18n/reference_names.mjs'); process.exit(1); }
        console.log('c_references.json holds every registry name.');
    } else {
        for (const [key, , name] of rows) catalogue[key] = name;
        const sorted = Object.fromEntries(Object.entries(catalogue).sort(([a], [b]) => (a < b ? -1 : 1)));
        writeFileSync(CATALOGUE, JSON.stringify(sorted, null, 2) + '\n');
        console.log(`${rows.length} names written.`);
    }
}

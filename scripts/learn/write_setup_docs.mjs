#!/usr/bin/env node
// Lane learn-text (W-0520): writes the set-up guides of the assistant as documents.
//
//   node scripts/learn/write_setup_docs.mjs           writes docs/guides/assistant/<id>.md (or the guide's `doc`)
//   node scripts/learn/write_setup_docs.mjs --check   exits 1 when a file differs from the text in the app
//
// The text of each guide lives in the English catalogue (c_personal.json, keys lrn_g_*), and the
// shape of each guide in resources/js/lib/assistantSetup.js. The app shows the same guides on the
// Learn page at /learn?guide=<slug>. Edit the catalogue, then run this script.
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { SETUP_GUIDES, SETUP_PARTS, partKeys, setupGuideHref, setupGuidePages } from '../../resources/js/lib/assistantSetup.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const catalogue = JSON.parse(readFileSync(path.join(ROOT, 'resources/js/i18n/locales/en/c_personal.json'), 'utf8'));

/** The folder the documents go in, from the root of the repository. */
export const DOCS_DIR = 'docs/guides/assistant';

/** The English text of one key of c_personal. A missing key stops the script. */
function text(key) {
    const value = catalogue[key];
    if (typeof value !== 'string' || !value.trim()) throw new Error('missing text c_personal.' + key);
    return value;
}

/** The Markdown document of one guide. */
export function setupDoc(guide) {
    const out = [];
    out.push('# ' + text(`lrn_g_${guide.id}_title`), '');
    out.push('Written by `scripts/learn/write_setup_docs.mjs` from the text of the app. Do not edit by hand.');
    out.push('The app shows the same guide on the Learn page at `' + setupGuideHref(guide) + '`.', '');
    out.push(text(`lrn_g_${guide.id}_intro`), '');
    for (const part of SETUP_PARTS) {
        out.push('## ' + text('lrn_g_' + part), '');
        partKeys(guide, part).forEach((key, i) => out.push(`${i + 1}. ${text(key)}`));
        out.push('');
        if (part === 'steps' && guide.commands.length) {
            out.push(text('lrn_g_commands'), '', '```sh', ...guide.commands, '```', '');
        }
    }
    out.push('## ' + text('lrn_g_uses').replace(/:$/, ''), '');
    for (const page of setupGuidePages(guide)) out.push(`- ${page.label}: \`${page.href}\``);
    out.push('');
    return out.join('\n');
}

/** The path of the document of one guide, from the root of the repository. A guide may name its own (`doc`). */
export function setupDocPath(guide) {
    return guide.doc ?? `${DOCS_DIR}/${guide.id}.md`;
}

const invoked = process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url;
if (invoked) {
    const check = process.argv.includes('--check');
    let stale = 0;
    for (const guide of SETUP_GUIDES) {
        const file = path.join(ROOT, setupDocPath(guide));
        const doc = setupDoc(guide);
        if (check) {
            if (!existsSync(file) || readFileSync(file, 'utf8') !== doc) {
                console.error('stale: ' + setupDocPath(guide));
                stale++;
            }
            continue;
        }
        mkdirSync(path.dirname(file), { recursive: true });
        writeFileSync(file, doc);
        console.log('wrote ' + setupDocPath(guide));
    }
    if (stale) process.exit(1);
}

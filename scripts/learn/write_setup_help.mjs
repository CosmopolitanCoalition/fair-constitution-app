#!/usr/bin/env node
// W-0527: writes the help documents of the outside services as files.
//
//   node scripts/learn/write_setup_help.mjs           writes docs/guides/setup/<service>.md
//   node scripts/learn/write_setup_help.mjs --check   exits 1 when a file differs from the text in the app
//
// The text lives in the English catalogue (c_setuphelp.json), the shape in resources/js/lib/setupHelp.json.
// The app shows the same document at /help/setup/<service>. A picture of step n is the file
// public/setup-help/<service>/<n>.png: put it there, run this script, and it stands under its step.
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (f) => JSON.parse(readFileSync(path.join(ROOT, f), 'utf8'));
export const SERVICES = read('resources/js/lib/setupHelp.json').services;
const words = read('resources/js/i18n/locales/en/c_setuphelp.json');

/** The English text of one key. A missing key stops the script. */
function text(key, args = {}) {
    if (typeof words[key] !== 'string' || !words[key].trim()) throw new Error('missing text c_setuphelp.' + key);
    return words[key].replace(/\{(\w+)\}/g, (m, k) => args[k] ?? m);
}

export function helpDoc(id, s = SERVICES[id]) {
    const many = (part, n) => Array.from({ length: n }, (_, i) => text(`${id}_${part}${i + 1}`));
    const out = ['# ' + text(id + '_title'), '',
        'Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.',
        'The app shows this document at `/help/setup/' + id + '`.', '', text(id + '_intro'), ''];
    if (s.console) out.push(`${text('ui_open', { name: s.name })}: ${s.console}`, '');
    if (s.video) out.push(`${text('ui_video')}: ${s.video}`, '');
    out.push('## ' + text('ui_need'), '', ...many('need', s.need).map((l) => '- ' + l), '', '## ' + text('ui_steps'), '');
    many('step', s.steps).forEach((l, i) => {
        out.push(`${i + 1}. ${l}`);
        const file = `public/setup-help/${id}/${i + 1}.png`;
        if (existsSync(path.join(ROOT, file))) out.push('', `   ![${text('ui_picture', { n: i + 1 })}](../../../${file})`, '');
    });
    out.push('', text('ui_changes'), '', '## ' + text('ui_after'), '', text(id + '_after'), '', '## ' + text('ui_wrong'), '',
        ...many('wrong', s.wrong).map((l) => '- ' + l), '', `${text('ui_setup')}: \`${s.setup}\``, '');
    return out.join('\n');
}

export const helpPath = (id) => `docs/guides/setup/${id}.md`;

if (process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url) {
    const check = process.argv.includes('--check');
    let stale = 0;
    for (const id of Object.keys(SERVICES)) {
        const file = path.join(ROOT, helpPath(id));
        const doc = helpDoc(id);
        const same = existsSync(file) && readFileSync(file, 'utf8').replace(/\r\n/g, '\n') === doc;
        if (same) continue;
        if (check) { stale++; console.log('differs: ' + helpPath(id)); continue; }
        mkdirSync(path.dirname(file), { recursive: true });
        writeFileSync(file, doc);
        console.log('written: ' + helpPath(id));
    }
    process.exit(stale ? 1 : 0);
}

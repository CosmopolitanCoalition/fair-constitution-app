#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/list_patterns.mjs
   The words between the parts of a list, for the server.

   The browser writes "a, b, and c" with Intl.ListFormat. PHP has no list formatter
   before 8.5, so this script reads the same rules (CLDR) out of the Intl of Node for
   every language of the registry and writes config/list_patterns.php. The reader is
   App\Support\ReaderLanguage::list(), ::listAnd() and ::listOr().

   Each kind keeps four joints: two (a list of two), start, middle and end. A rule
   that looks at the next word (Spanish y/e and o/u, Hebrew) is in ReaderLanguage.

   Usage:
     node scripts/i18n/list_patterns.mjs           # write the file
     node scripts/i18n/list_patterns.mjs --check   # exit 1 when the file is not current
   Run it again after a new language or a new Node version.
   ============================================================================ */
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const OUT = join(ROOT, 'config', 'list_patterns.php');
const KINDS = { list: ['conjunction', 'narrow'], and: ['conjunction', 'long'], or: ['disjunction', 'long'] };

export function languages() {
    const src = readFileSync(join(ROOT, 'resources/js/i18n/locales.generated.js'), 'utf8');
    return [...src.matchAll(/\{ code: "([\w-]+)"/g)].map((m) => m[1]);
}

/** The joints of one language and kind, or null. A pattern with text after the last part (Mongolian) does not fit
    into a sentence, so it counts as no rule. resources/js/lib/textFormats.js leaves it out in the same way. */
export function joints(code, kind) {
    const [type, style] = KINDS[kind];
    const f = new Intl.ListFormat(code, { type, style });
    if (f.resolvedOptions().locale.split('-')[0] !== code.split('-')[0]) return null; // Intl has no rules for it
    // A Hebrew word keeps the Hebrew joint; no other language looks at the script of the word.
    const word = code === 'he' ? 'א' : 'M';
    if (f.formatToParts([word, word, word]).at(-1).type !== 'element') return null;
    const between = (n) => {
        const parts = f.formatToParts(Array(n).fill(word));
        const out = [];
        for (let i = 1; i < parts.length; i++) if (parts[i].type === 'element') out.push(parts[i - 1].type === 'literal' ? parts[i - 1].value : '');
        return out;
    };
    const [start, middle, end] = between(4);
    return [between(2)[0], start, middle, end];
}

const php = (s) => (/[^\x20-\x7e]/.test(s)
    ? '"' + [...s].map((c) => (/[\x20-\x7e]/.test(c) ? c.replace(/["\\$]/, '\\$&') : `\\u{${c.codePointAt(0).toString(16)}}`)).join('') + '"'
    : `'${s.replace(/['\\]/g, '\\$&')}'`);

export function build() {
    const rows = languages().map((code) => {
        const kinds = Object.keys(KINDS).map((k) => [k, joints(code, k)]);
        if (kinds.some(([, j]) => !j)) return null;
        return `    '${code}' => [${kinds.map(([k, j]) => `'${k}' => [${j.map(php).join(', ')}]`).join(', ')}],`;
    }).filter(Boolean);
    return `<?php

/*
| GENERATED FILE. DO NOT EDIT. Written by scripts/i18n/list_patterns.mjs:
|     node scripts/i18n/list_patterns.mjs
| The words between the parts of a list: [two, start, middle, end]. A language
| that is not here has no rules in Intl and takes the comma of English.
*/

return [
${rows.join('\n')}
];
`;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const text = build();
    if (process.argv.includes('--check')) {
        const same = readFileSync(OUT, 'utf8').replace(/\r\n/g, '\n') === text;
        console.log(same ? 'config/list_patterns.php is current.' : 'config/list_patterns.php is not current. Run node scripts/i18n/list_patterns.mjs');
        process.exit(same ? 0 : 1);
    }
    writeFileSync(OUT, text);
    console.log(`Wrote config/list_patterns.php: ${text.split('\n').filter((l) => l.startsWith("    '")).length} languages of ${languages().length}.`);
}

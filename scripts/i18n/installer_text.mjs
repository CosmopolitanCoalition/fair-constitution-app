#!/usr/bin/env node
/* ============================================================================
   CGA - scripts/i18n/installer_text.mjs
   The words of the installers, in every language that has them.

   An installer runs before the app, the web server and Node exist, so it cannot read a JSON
   catalogue. This step writes the text files the scripts read from the catalogue the translation
   run reads and writes:

     source   resources/js/i18n/locales/<code>/c_installer.json   (flat, KEY: text)
     result   scripts/install/setup_text.env         English; its comments and its order are kept
              scripts/install/setup_text.<code>.env  one file for each language with a catalogue

   The results are tracked in git: a new computer gets them with the code, and the USB stick and
   the Raspberry Pi card carry them. The first lines of a language file say its name, its writing
   direction and whether a plain text screen (the Linux console, with no desktop) can draw it. A
   line with no translation is left out, and the script prints the English line then.

   Usage:
     node scripts/i18n/installer_text.mjs           write the files (after a translation run too)
     node scripts/i18n/installer_text.mjs --check   exit 1 when a file is not current
   ============================================================================ */
import { existsSync, readFileSync, readdirSync, unlinkSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export const ROOT = fileURLToPath(new URL('../../', import.meta.url));
export const NAMESPACE = 'c_installer.json';
const LOCALES = join(ROOT, 'resources', 'js', 'i18n', 'locales');
const OUT = join(ROOT, 'scripts', 'install');
const REGISTRY = join(ROOT, 'resources', 'js', 'i18n', 'locales.generated.js');
const FIELD = /\{([A-Z][A-Z0-9_]*)\}/g;

/* The letters the built-in font of the Linux console draws (code page 437) beside ASCII. */
const CONSOLE = new Set('ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»ßµ±°·²');

/** A catalogue text as a script prints it: the vue-i18n form {'|'} is the character itself. */
export const plain = (text) => String(text).replace(/\{'([|{}@])'\}/g, '$1').replace(/\s*\r?\n\s*/g, ' ').trim();
const fields = (text) => [...String(text).matchAll(FIELD)].map((m) => m[1]).sort().join(',');
export const consoleCanDraw = (texts) => texts.every((t) => [...t].every((c) => c.charCodeAt(0) < 127 || CONSOLE.has(c)));

export function languages(registry = readFileSync(REGISTRY, 'utf8')) {
    return new Map([...registry.matchAll(/\{ code: "([\w-]+)", name: "[^"]*", endonym: ("(?:[^"\\]|\\.)*"), dir: "(ltr|rtl)"/g)]
        .map((m) => [m[1], { name: JSON.parse(m[2]), dir: m[3] }]));
}

/** The English file: every comment and the order stay; a new key goes after the key before it in the catalogue. */
export function englishFile(current, catalogue) {
    const keys = Object.keys(catalogue);
    const lines = [];
    const at = new Map();
    for (const line of current.replace(/\r\n/g, '\n').replace(/\n+$/, '').split('\n')) {
        const m = line.match(/^([A-Z][A-Za-z0-9_]*)=/);
        if (m && !(m[1] in catalogue)) continue;
        if (m) at.set(m[1], lines.length);
        lines.push(m ? `${m[1]}=${plain(catalogue[m[1]])}` : line);
    }
    let previous = null;
    for (const key of keys) {
        if (!at.has(key)) {
            const place = previous === null ? lines.length : at.get(previous) + 1;
            lines.splice(place, 0, `${key}=${plain(catalogue[key])}`);
            for (const [k, n] of at) if (n >= place) at.set(k, n + 1);
            at.set(key, place);
        }
        previous = key;
    }
    return lines.join('\n') + '\n';
}

/** The file of one language. A line whose words in braces differ from the English line is left out. */
export function languageFile(code, about, english, translated) {
    const rows = Object.keys(english)
        .filter((key) => typeof translated[key] === 'string' && plain(translated[key]) !== '' && fields(translated[key]) === fields(english[key]))
        .map((key) => [key, plain(translated[key])]);
    if (rows.length === 0) return null;
    return [
        `# lang=${code}`, `# name=${about?.name ?? code}`, `# dir=${about?.dir ?? 'ltr'}`,
        `# console=${consoleCanDraw(rows.map((r) => r[1])) ? 'yes' : 'no'}`,
        '# Made by scripts/i18n/installer_text.mjs from the translation catalogue. Do not edit by hand.',
        ...rows.map(([key, text]) => `${key}=${text}`), '',
    ].join('\n');
}

/** Every file as it must be: name => text. */
export function build({ locales = LOCALES, out = OUT, about = languages() } = {}) {
    const read = (code) => JSON.parse(readFileSync(join(locales, code, NAMESPACE), 'utf8'));
    const english = read('en');
    const template = join(out, 'setup_text.env');
    const files = new Map([['setup_text.env', englishFile(existsSync(template) ? readFileSync(template, 'utf8') : '', english)]]);
    for (const code of readdirSync(locales).filter((c) => c !== 'en' && existsSync(join(locales, c, NAMESPACE))).sort()) {
        const text = languageFile(code, about.get(code), english, read(code));
        if (text !== null) files.set(`setup_text.${code}.env`, text);
    }
    return files;
}

/** The names that differ on the disk, with the language files that have no catalogue any more. */
export function stale(files, out = OUT) {
    const norm = (p) => readFileSync(p, 'utf8').replace(/\r\n/g, '\n');
    const differ = [...files].filter(([name, text]) => !existsSync(join(out, name)) || norm(join(out, name)) !== text).map(([name]) => name);
    const extra = readdirSync(out).filter((f) => /^setup_text\.[\w-]+\.env$/.test(f) && !files.has(f));
    return { differ, extra };
}

export function write(files, out = OUT) {
    const { differ, extra } = stale(files, out);
    for (const name of differ) writeFileSync(join(out, name), files.get(name));
    for (const name of extra) unlinkSync(join(out, name));
    return { differ, extra };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const files = build();
    if (process.argv.includes('--check')) {
        const { differ, extra } = stale(files);
        if (differ.length + extra.length > 0) {
            console.error(`Not current: ${[...differ, ...extra].join(', ')}. Run: node scripts/i18n/installer_text.mjs`);
            process.exit(1);
        }
        console.log(`The installer texts are current (${files.size} languages).`);
    } else {
        const { differ, extra } = write(files);
        console.log(`Installer texts: ${files.size} languages, ${differ.length} files written, ${extra.length} removed.`);
    }
}

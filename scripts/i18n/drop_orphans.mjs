#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/drop_orphans.mjs
   Deletes translations whose English text no longer exists.

   When an English key goes away, its copies stay in the other languages. No page
   shows them and every pass of a translator can meet them. This script removes such
   a key from the catalogue of each language, from its record (meta) and from its
   source mark, for the three kinds of catalogue: the namespaces of the browser, the
   root dictionary and the server text (lang/<code>.json).

   A key that code can still read is not removed. It is named, because then the
   English text is what is missing (scripts/i18n/page_keys.mjs, readTest).

   Usage:
     node scripts/i18n/drop_orphans.mjs           # delete them
     node scripts/i18n/drop_orphans.mjs --check   # change nothing; exit 1 when one is there
   A second run finds nothing. The pin is tests/js/i18nOrphans.test.mjs.
   ============================================================================ */
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readTest } from './page_keys.mjs';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const I18N = join(ROOT, 'resources', 'js', 'i18n');
const load = (path) => (existsSync(path) ? JSON.parse(readFileSync(path, 'utf8')) : {});
const leaves = (o, p = '') => Object.entries(o).flatMap(([k, v]) => (v && typeof v === 'object' && !Array.isArray(v) ? leaves(v, `${p}${k}.`) : [p + k]));

/** The catalogues of one language: { ns, english, file, meta, marks }. */
export function catalogues(code) {
    const dir = join(I18N, 'locales', code);
    const row = (ns, english, file) => ({ ns, english, file, meta: join(I18N, 'meta', code, `${ns}.json`), marks: join(I18N, 'source', code, `${ns}.txt`) });
    return [
        ...readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => row(f.slice(0, -5), join(I18N, 'locales', 'en', f), join(dir, f))),
        row('_root', join(I18N, 'en.json'), join(I18N, `${code}.json`)),
        row('lang', join(ROOT, 'lang', 'en.json'), join(ROOT, 'lang', `${code}.json`)),
    ].filter((r) => existsSync(r.file));
}
export const languages = () => readdirSync(join(I18N, 'locales')).filter((c) => c !== 'en').sort();

/** The first characters of a source mark: the hash of the key (translate_catalog.py, KEY_CHARS). */
export const markOf = (key) => createHash('sha1').update(key, 'utf8').digest('base64url').slice(0, 6);

const remove = (node, key, nested) => {
    if (!nested) { delete node[key]; return; }
    const [first, ...rest] = key.split('.');
    if (!rest.length) { delete node[first]; return; }
    remove(node[first], rest.join('.'), true);
    if (!Object.keys(node[first]).length) delete node[first];
};
const write = (path, obj) => {
    const indent = /^\{\n( +)/.exec(readFileSync(path, 'utf8'))?.[1].length ?? 2;
    writeFileSync(path, JSON.stringify(obj, null, indent) + '\n');
};

/** Takes keys out of one catalogue of one language, with their record and their mark. */
export function takeOut(row, keys) {
    const body = load(row.file);
    for (const key of keys) remove(body, key, !(key in body));
    write(row.file, body);
    const meta = load(row.meta);
    if (keys.some((k) => k in meta)) {
        for (const key of keys) delete meta[key];
        write(row.meta, meta);
    }
    if (existsSync(row.marks)) {
        const gone = new Set(keys.map(markOf));
        const lines = readFileSync(row.marks, 'utf8').split('\n');
        const kept = lines.filter((l) => !gone.has(l.slice(0, 6)));
        if (kept.length < lines.length) writeFileSync(row.marks, kept.join('\n'));
    }
}

const memo = () => {
    const english = new Map();
    return (path) => english.get(path) ?? english.set(path, new Set(leaves(load(path)))).get(path);
};

/** Records and source marks that belong to no English text and to no translation: [{ code, row, records, marks }]. */
export function strayRecords() {
    const has = memo();
    return languages().flatMap((code) => catalogues(code).map((row) => {
        const held = new Set([...has(row.english), ...leaves(load(row.file))]);
        const hashes = existsSync(row.marks) ? new Set([...held].map(markOf)) : null;
        return {
            code, row,
            records: Object.keys(load(row.meta)).filter((k) => !held.has(k)),
            marks: hashes ? readFileSync(row.marks, 'utf8').split('\n').filter((l) => l && !hashes.has(l.slice(0, 6))) : [],
        };
    })).filter((o) => o.records.length + o.marks.length > 0);
}

/** Every translation without an English text: [{ code, row, keys }]. */
export function orphans() {
    const has = memo();
    return languages().flatMap((code) => catalogues(code).map((row) => ({ code, row, keys: leaves(load(row.file)).filter((k) => !has(row.english).has(k)) })))
        .filter((o) => o.keys.length > 0);
}

/** The name code uses for a key. The server text is its own key. */
const named = (ns, key) => (ns === '_root' || ns === 'lang' ? key : `${ns}.${key}`);

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const check = process.argv.includes('--check');
    const found = orphans();
    const isRead = found.length ? readTest() : () => false;
    const php = found.some((o) => o.row.ns === 'lang') ? serverSource() : '';
    const read = new Set();
    let gone = 0;
    for (const { code, row, keys } of found) {
        const free = keys.filter((k) => !(row.ns === 'lang' ? php.includes(`'${k.replaceAll("'", "\\'")}'`) || php.includes(`"${k.replaceAll('"', '\\"')}"`) : isRead(named(row.ns, k))));
        for (const k of keys) if (!free.includes(k)) read.add(named(row.ns, k));
        if (!free.length) continue;
        gone += free.length;
        console.log(`${code} ${row.ns}: ${free.length}`);
        if (!check) takeOut(row, free);
    }
    const stray = strayRecords();
    const records = stray.reduce((n, s) => n + s.records.length + s.marks.length, 0);
    if (!check) {
        for (const { row, records: old, marks } of stray) {
            if (old.length) {
                const meta = load(row.meta);
                for (const k of old) delete meta[k];
                write(row.meta, meta);
            }
            if (marks.length) writeFileSync(row.marks, readFileSync(row.marks, 'utf8').split('\n').filter((l) => !marks.includes(l)).join('\n'));
        }
    }
    for (const k of read) console.log(`left, code still names it and the English text is missing: ${k}`);
    console.log(`${gone} translations without an English text ${check ? 'found' : 'deleted'}.`);
    console.log(`${records} records and source marks of texts that are gone ${check ? 'found' : 'deleted'}.`);
    process.exit((check && (gone || records)) || read.size ? 1 : 0);
}

function serverSource() {
    const files = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? files(join(dir, e.name)) : /\.(php|md|json)$/.test(e.name) ? [join(dir, e.name)] : []));
    return ['app', 'config', 'database/seeders', 'routes', 'resources/views', 'resources/guides'].filter((d) => existsSync(join(ROOT, d)))
        .flatMap((d) => files(join(ROOT, d))).map((f) => readFileSync(f, 'utf8')).join('\n');
}

#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/check.mjs
   The i18n gate. Runs STANDALONE and exits non-zero on failure, so it gates
   from day one with no CI. It drops into whatever CI lane 2 stands up later
   without a rewrite.

   WHAT IT ASSERTS
     C1  key parity      — every locale carries every en key (the live 8-key
                           nav drift is the day-one case)
     C2  orphan keys     — no locale carries a key en does not
     C3  placeholders    — {named} tokens match between en and each target
     C4  ID tokens       — R-/WF-/F-/I-/CLK- and Art. …/§ citations are
                           byte-identical in every locale
     C5  compiles        — every message compiles with @intlify/message-compiler,
                           the ACTUAL vue-i18n runtime parser. Not an ICU parser:
                           vue-i18n uses `|` for plurals and `@:` for links.
     C6  empty/untranslated — no blank values; flags targets identical to en
     C7  registry drift  — the PHP and JS locale lists agree
     C9  plural forms    — a plural holds every form its language can show, and
                           a text that is no plural has no bar of its own
     C10 HTML tags       — the tags of the English are all there, with their
                           attributes, and nothing else opens markup
     C11 control         — no control character the English does not have

   The server text (lang/<code>.json) passes the same checks, with the :token
   of Laravel in place of {named} and without the vue-i18n compile. Its keys
   read as "lang:<English text>". coverage.json counts the page text only, as
   before; the report counts the server text in its own column.

   text_checks.py refuses the same faults before a translation is written.
   This gate reads what is in the files, whoever wrote it.

   It also writes resources/js/i18n/coverage.json — the machine-readable status
   the coverage dashboard reads.

   Usage:
     node scripts/i18n/check.mjs                 # human report, exit 0/1
     node scripts/i18n/check.mjs --json          # machine output
     node scripts/i18n/check.mjs --no-write      # skip coverage.json
     node scripts/i18n/check.mjs --locale es     # one language (no coverage.json)
     node scripts/i18n/check.mjs --warn-only     # always exit 0 (triage runs)
   ============================================================================ */

import { readFileSync, writeFileSync, writeSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { baseCompile } from '@intlify/message-compiler';

/* CGA_I18N_ROOT: another tree, as for the Python tools (tests, a copy). */
const ROOT     = process.env.CGA_I18N_ROOT ?? fileURLToPath(new URL('../../', import.meta.url));
const I18N     = join(ROOT, 'resources', 'js', 'i18n');
const LOCALES  = join(I18N, 'locales');
const COVERAGE = join(I18N, 'coverage.json');

const argv      = process.argv.slice(2);
const AS_JSON   = argv.includes('--json');
const ONLY      = argv.includes('--locale') ? argv[argv.indexOf('--locale') + 1] : null;
const NO_WRITE  = argv.includes('--no-write') || ONLY !== null;
const WARN_ONLY = argv.includes('--warn-only');

/* The same token as translate_catalog.py: a hyphen that a language puts after a
   code ("CLK-17-Uhr") is not part of the code. */
const ID_TOKEN   = /(?<![A-Za-z0-9])(?:R|WF|F|I|CLK)-(?![A-Z][a-z])[\dA-Z]+(?:-[\dA-Z]+)*(?![0-9A-Z])/g;
/* Zulu puts "I-" before a noun: "I-PIN" is "the PIN". It is no code when the English holds PIN and no I-PIN.
   The same rule as id_tokens_of of translate_catalog.py. */
const withoutNounPrefix = (src, tgt) => tgt.replace(ID_TOKEN, (t) => (t.startsWith('I-') && !src.includes(t) && src.includes(t.slice(2)) ? t.slice(2) : t));
const CITATION   = /Art\.\s*[IVXLC]+(?:\s*§\s*\d+)?/g;
const PLACEHOLDER = /(?<!\{')\{([A-Za-z_$][\w$]*)\}/g;
const SERVER_TOKEN = /(?<![A-Za-z0-9_:]):[A-Za-z_][A-Za-z0-9_]*|(?<=[A-Za-z0-9_]):value(?:_\d+)?(?![A-Za-z0-9_])/g;
const CONDITION   = /^\s*(?:\{[-\d,*.]+\}|\[[-\d,*.]+\])/;
const TAG         = /<(\/?)([A-Za-z][\w-]*)((?:\s[^<>]*)?\/?)>/g;
const isServer    = (k) => k.startsWith('lang:');
/* A word list of spoken commands: its bars are alternatives, and its entries
   repeat a token as often as the language needs. */
const isWordList  = (k) => /(?:^|[:.])spoken_words_[^.]*$/.test(k);

/* Same script audit as translate_catalog.py: every comparison below runs on a
   NORMALISED copy. Providers return mixed normalisation forms, and an NFD
   Devanagari or Hangul string is not === to the identical NFC one — so an
   untouched equality test silently reports drift that does not exist, and a
   glossary `includes` silently reports a term as missing when it is present. */
const norm = (s) => String(s).normalize('NFC').replace(/[​-‏‪-‮⁦-⁩﻿­]/g, '');

const failures = [];
const warnings = [];
const fail = (code, locale, ns, key, detail) =>
    failures.push({ code, locale, ns: ns ?? null, key: key ?? null, detail });
const warn = (code, locale, ns, key, detail) =>
    warnings.push({ code, locale, ns: ns ?? null, key: key ?? null, detail });

/* ─── Load the monolithic chrome dicts + the per-namespace catalogs ───────── */
function readJson(p) {
    try { return JSON.parse(readFileSync(p, 'utf8')); } catch (e) {
        fail('C0-parse', null, null, null, `${p}: ${e.message}`);
        return {};
    }
}

function flatten(obj, prefix = '', out = {}) {
    for (const [k, v] of Object.entries(obj)) {
        const key = prefix ? `${prefix}.${k}` : k;
        if (v && typeof v === 'object' && !Array.isArray(v)) flatten(v, key, out);
        else out[key] = v;
    }
    return out;
}

/* THE registry decides what counts as a locale. Pattern-matching filenames in
   the i18n root swept up this script's own coverage.json and reported it as a
   language stuck at 0%. */
function registryCodes() {
    const p = join(I18N, 'locales.generated.js');
    if (!existsSync(p)) return null;
    return new Set([...readFileSync(p, 'utf8').matchAll(/code:\s*"([\w-]+)"/g)].map((m) => m[1]));
}
const REGISTRY_CODES = registryCodes();

/* chrome: resources/js/i18n/<code>.json — only for codes the registry knows. */
const chromeLocales = readdirSync(I18N)
    .filter((f) => /^[a-zA-Z-]+\.json$/.test(f))
    .map((f) => f.replace(/\.json$/, ''))
    .filter((code) => (REGISTRY_CODES ? REGISTRY_CODES.has(code) : code !== 'coverage'));

/* namespaces: resources/js/i18n/locales/<code>/<ns>.json */
const nsLocales = existsSync(LOCALES)
    ? readdirSync(LOCALES).filter((d) => statSync(join(LOCALES, d)).isDirectory())
    : [];

const allLocales = [...new Set([...chromeLocales, ...nsLocales])]
    .filter((code) => ONLY === null || code === 'en' || code === ONLY).sort();
if (ONLY !== null && (ONLY === 'en' || !allLocales.includes(ONLY))) {
    console.error(`FATAL: no catalogue of [${ONLY}] to check.`);
    process.exit(2);
}

/* Build locale -> { "<ns>.<key>": message } */
const catalogs = new Map();
for (const code of allLocales) {
    const bag = {};
    const chromePath = join(I18N, `${code}.json`);
    if (existsSync(chromePath)) {
        for (const [k, v] of Object.entries(flatten(readJson(chromePath)))) bag[`chrome:${k}`] = v;
    }
    const nsDir = join(LOCALES, code);
    if (existsSync(nsDir)) {
        for (const f of readdirSync(nsDir).filter((x) => x.endsWith('.json'))) {
            const ns = f.replace(/\.json$/, '');
            for (const [k, v] of Object.entries(flatten(readJson(join(nsDir, f))))) {
                bag[`${ns}:${k}`] = v;
            }
        }
    }
    /* lang/<code>.json is flat; the keys are English sentences, dots included. */
    const serverPath = join(ROOT, 'lang', `${code}.json`);
    if (existsSync(serverPath)) {
        for (const [k, v] of Object.entries(readJson(serverPath))) bag[`lang:${k}`] = v;
    }
    catalogs.set(code, bag);
}

if (!catalogs.has('en')) {
    console.error('FATAL: no `en` catalog found — nothing to check against.');
    process.exit(2);
}
const en = catalogs.get('en');
const enKeys = Object.keys(en).filter((k) => !isServer(k));
const enServerKeys = Object.keys(en).filter(isServer);

/* ─── C5: every en message must compile with the real runtime parser ─────── */
function compiles(msg) {
    try {
        baseCompile(String(msg), { onError: (e) => { throw e; } });
        return true;
    } catch (e) {
        return e?.message ?? 'compile error';
    }
}

function tokensOf(s, re) {
    const m = String(s).match(re);
    return m ? [...m].sort() : [];
}

/* ─── Plural forms ───────────────────────────────────────────────────────── */
const forms = (s) => String(s).replace(/\{'[^']*'\}/g, '_').split('|');
const words = (s) => /\p{L}/u.test(s.replace(PLACEHOLDER, '').replace(SERVER_TOKEN, '').replace(CITATION, ''));

/* The forms a language can show, from the rule vue-i18n runs. */
const RULES = existsSync(join(I18N, 'locales.generated.js'))
    ? (await import(pathToFileURL(join(I18N, 'locales.generated.js')).href)).pluralRules : {};
function reached(code) {
    const rule = RULES[code];
    return rule ? 1 + Math.max(...Array.from({ length: 201 }, (_, n) => rule(n, 99))) : 1;
}

/* On the server a bar is also a plain character ("yes|no"), so a plural there
   has {1} in front of a form, or the same :token in both. */
function isPlural(src, server) {
    const f = forms(src);
    if (f.length < 2 || !f.every(words)) return false;
    if (!server || f.some((x) => CONDITION.test(x))) return true;
    const t = f.map((x) => tokensOf(x, SERVER_TOKEN).join());
    return f.length === 2 && t[0] !== '' && t[0] === t[1] && f.every((x) => x.trim().includes(' '));
}

function pluralFault(src, tgt, server, need) {
    const a = forms(src), b = forms(tgt);
    if (!isPlural(src, server)) return a.length === b.length ? null : `${b.length - 1} bars, the English has ${a.length - 1}`;
    if (b.some((f) => !f.trim())) return 'a plural form is empty';
    if (!server) return b.length < need ? `${b.length} plural forms, the language shows ${need}` : null;
    const cond = (f) => f.map((x) => (x.match(CONDITION)?.[0] ?? '').replace(/\s/g, '')).join(' ');
    return /[{[]/.test(cond(b)) && cond(b) !== cond(a) ? `the forms start with ${cond(b)}, the English with ${cond(a)}` : null;
}

/* A tag with its attributes; and each "<" a browser reads as markup that is no
   whole tag ("<svg/onload=..>", "<img src=x" with no end). */
const tagsOf = (s) => {
    const text = String(s);
    const tags = [...text.matchAll(TAG)].map((m) => m[1] + m[2].toLowerCase()
        + m[3].replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/\s+/g, ' ').trimEnd());
    const broken = text.replace(TAG, ' ').match(/<(?=[A-Za-z/!?])/g) ?? [];
    return [...tags, ...broken].sort().join(' ');
};

/* What vue-i18n resolves in a text: each {..} but the written-out signs, and
   each @:link. One the English does not have shows as nothing, writes a sign,
   or never ends (added_reason of text_checks.py). */
function grammarItems(s) {
    const bare = String(s).replace(/\\[{}@|\\]/g, ' ').replace(/\{'[|{}@]'\}/g, ' ');
    const brace = /\{\s*('(?:[^'\\\n]|\\.)*'|[^{}'\n]*?)\s*\}/g;
    return new Set([...[...bare.matchAll(brace)].map((m) => `{${m[1]}}`),
        ...(bare.replace(brace, ' ').match(/@(?:\.[A-Za-z_][\w$]*)?:[^\s@|():.]/g) ?? [])]);
}
const CONTROL = /[\u0000-\u0008\u000b-\u001f\u007f-\u009f\u2028\u2029\u202d\u202e]/g;

for (const [k, v] of Object.entries(en)) {
    const c = isServer(k) ? true : compiles(v);
    if (c !== true) fail('C5-compile', 'en', k.split(':')[0], k, c);
    if (String(v).trim() === '') fail('C6-empty', 'en', k.split(':')[0], k, 'empty source message');
}

/* ─── C1/C2/C3/C4/C6 per target locale ───────────────────────────────────── */
const perLocale = [];
for (const code of allLocales) {
    if (code === 'en' || code === 'en-XA') continue;
    const bag = catalogs.get(code);
    const keys = new Set(Object.keys(bag));

    const need = reached(code);

    const missing = enKeys.filter((k) => !keys.has(k));
    const serverMissing = enServerKeys.filter((k) => !keys.has(k));
    const orphan  = [...keys].filter((k) => !(k in en));

    for (const k of [...missing, ...serverMissing]) fail('C1-missing', code, k.split(':')[0], k, 'key absent in this locale');
    for (const k of orphan)  fail('C2-orphan',  code, k.split(':')[0], k, 'key not present in en');

    let identical = 0;
    for (const [k, v] of Object.entries(bag)) {
        if (!(k in en)) continue;
        const src = String(en[k]);
        const tgt = String(v);

        if (tgt.trim() === '') { fail('C6-empty', code, k.split(':')[0], k, 'empty translation'); continue; }
        const server = isServer(k);
        if (!server && norm(tgt) === norm(src) && src.length > 3) identical += 1;

        const c = server ? true : compiles(tgt);
        if (c !== true) fail('C5-compile', code, k.split(':')[0], k, c);

        const list = isWordList(k);
        /* Languages differ in the number of plural forms, so a plural (and a
           word list) is held to the same tokens, not to the same count. */
        const plural = isPlural(src, server);
        const parity = (s, re) => (list || plural ? [...new Set(tokensOf(s, re))] : tokensOf(s, re));
        const token = server ? SERVER_TOKEN : PLACEHOLDER;
        const ps = parity(src, token);
        const pt = parity(tgt, token);
        if (!list) {
            const fault = pluralFault(src, tgt, server, need);
            if (fault) fail('C9-plural', code, k.split(':')[0], k, fault);
            /* A language has another number of plural forms: tags are held per form. */
            const wanted = plural ? forms(src).map(tagsOf) : [tagsOf(src)];
            if ((plural ? forms(tgt).map(tagsOf) : [tagsOf(tgt)]).some((t) => !wanted.includes(t))) fail('C10-tags', code, k.split(':')[0], k, `en[${tagsOf(src)}] vs ${code}[${tagsOf(tgt)}]`);
        }
        if (ps.join('|') !== pt.join('|')) {
            fail('C3-placeholder', code, k.split(':')[0], k, `en[${ps.join(',')}] vs ${code}[${pt.join(',')}]`);
        }

        if (!server) {
            const known = grammarItems(src);
            const extra = [...grammarItems(tgt)].filter((x) => !known.has(x) && !ps.includes(x));
            if (extra.length && ps.join('|') === pt.join('|')) {
                fail('C3-placeholder', code, k.split(':')[0], k, `the English does not have ${extra.join(' ')}`);
            }
        }
        const control = (tgt.match(CONTROL) ?? []).find((c) => !src.includes(c));
        if (control) fail('C11-control', code, k.split(':')[0], k, `U+${control.codePointAt(0).toString(16).padStart(4, '0')}`);

        for (const re of [ID_TOKEN, CITATION]) {
            const a = parity(src, re);
            const b = parity(re === ID_TOKEN ? withoutNounPrefix(src, tgt) : tgt, re);
            if (a.join('|') !== b.join('|')) {
                fail('C4-idtoken', code, k.split(':')[0], k, `en[${a.join(',')}] vs ${code}[${b.join(',')}]`);
            }
        }
    }

    const present = enKeys.length - missing.length;
    if (identical) warn('C6-untranslated', code, null, null, `${identical} values identical to en`);

    perLocale.push({
        locale: code,
        total: enKeys.length,
        present,
        missing: missing.length,
        orphan: orphan.length,
        identical,
        server: enServerKeys.length - serverMissing.length,
        pct: +((present / Math.max(enKeys.length, 1)) * 100).toFixed(1),
    });
}

/* ─── C8: glossary adherence ─────────────────────────────────────────────── */
/* A settled constitutional term must render the same way everywhere. If the
   English source uses a glossary term and the locale has a settled rendering
   for it, the translation has to contain that rendering — otherwise "quorum"
   means one thing on the legislature page and another in a court filing, which
   is precisely the failure a term base exists to prevent. */
function glossary() {
    const p = join(I18N, 'glossary', 'term-base.json');
    if (!existsSync(p)) return null;
    const raw = readJson(p);
    const terms = {};
    for (const [term, v] of Object.entries(raw)) {
        if (term.startsWith('_') || typeof v !== 'object') continue;
        terms[term] = v.translations ?? {};
    }
    return terms;
}
const GLOSSARY = glossary() ?? {};
const termUses = new Map();
function usesTerm(term) {
    if (!termUses.has(term)) {
        const needle = new RegExp(`\\b${term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\b`, 'i');
        termUses.set(term, Object.keys(en).filter((k) => needle.test(String(en[k]))));
    }
    return termUses.get(term);
}

for (const code of allLocales) {
    if (code === 'en' || code === 'en-XA') continue;
    const bag = catalogs.get(code);
    for (const [term, renderings] of Object.entries(GLOSSARY)) {
        const settled = renderings[code];
        if (!settled) continue;                        // nothing settled yet: not a failure
        for (const k of usesTerm(term)) {
            const tgt = bag[k];
            if (tgt === undefined) continue;           // C1 already reports absence
            if (!norm(tgt).includes(norm(settled))) {
                warn('C8-glossary', code, k.split(':')[0], k,
                     `source uses "${term}"; expected the settled "${settled}"`);
            }
        }
    }
}

/* ─── C7: the locale lists must agree (PHP vs JS) ────────────────────────── */
function jsRegistryCodes() {
    const src = readFileSync(join(I18N, 'index.js'), 'utf8');
    const block = src.match(/export const LOCALES\s*=\s*\[([\s\S]*?)\];/);
    if (!block) return null;
    return [...block[1].matchAll(/code:\s*'([^']+)'/g)].map((m) => m[1]).sort();
}
/* The PHP side is now generated too, so C7 compares the two GENERATED artifacts
   rather than two hand-copies. A mismatch means one was edited by hand or one
   generator run is stale — both of which are exactly what C7 exists to catch. */
function phpEnabledCodes() {
    const p = join(ROOT, 'config', 'locales.php');
    if (!existsSync(p)) return null;
    const src = readFileSync(p, 'utf8');
    return [...src.matchAll(/'([\w-]+)'\s*=>\s*\[[^\]]*'enabled'\s*=>\s*true/g)]
        .map((m) => m[1])
        .sort();
}
const jsCodes  = jsRegistryCodes();
const phpCodes = phpEnabledCodes();
if (jsCodes && phpCodes && jsCodes.join(',') !== phpCodes.join(',')) {
    fail('C7-registry', null, null, null, `JS[${jsCodes.join(',')}] vs PHP[${phpCodes.join(',')}]`);
}
if (jsCodes && !phpCodes) {
    fail('C7-registry', null, null, null, 'config/locales.php missing — run scripts/i18n/languages.py --write');
}

/* ─── Coverage artifact (the dashboard reads this) ───────────────────────── */
const nsSet = [...new Set(enKeys.map((k) => k.split(':')[0]))].sort();
const nsKeys = Object.fromEntries(nsSet.map((ns) => [ns, []]));
for (const k of enKeys) nsKeys[k.split(':')[0]].push(k);
const byNamespace = nsSet.map((ns) => ({
    namespace: ns,
    total: nsKeys[ns].length,
    locales: Object.fromEntries(perLocale.map((row) => [
        row.locale, nsKeys[ns].filter((k) => k in catalogs.get(row.locale)).length,
    ])),
}));

const coverage = {
    generated_at: new Date().toISOString(),
    source_keys: enKeys.length,
    namespaces: nsSet.length,
    locales: perLocale.map(({ server, ...row }) => row),
    by_namespace: byNamespace,
    failures: failures.length,
    warnings: warnings.length,
    failure_codes: failures.reduce((a, f) => { a[f.code] = (a[f.code] || 0) + 1; return a; }, {}),
};

if (!NO_WRITE) writeFileSync(COVERAGE, JSON.stringify(coverage, null, 2) + '\n');

/* ─── Report ─────────────────────────────────────────────────────────────── */
if (AS_JSON) {
    /* One row at a time: with many open languages the whole is longer than a
       string can be. */
    const out = (text) => {
        for (let b = Buffer.from(text); b.length;) {
            try { b = b.subarray(writeSync(1, b)); } catch (e) { if (e.code !== 'EAGAIN') throw e; }
        }
    };
    const rows = (list) => {
        for (let i = 0; i < list.length; i += 2000) {
            out((i ? ',\n' : '') + list.slice(i, i + 2000).map((x) => JSON.stringify(x)).join(',\n'));
        }
    };
    out(`{"coverage": ${JSON.stringify(coverage)},\n"failures": [\n`);
    rows(failures);
    out('],\n"warnings": [\n');
    rows(warnings);
    out(']}\n');
} else {
    console.log('\nCGA i18n check');
    console.log('==============');
    console.log(`source keys (en)  ${enKeys.length}   namespaces ${nsSet.length}   server texts ${enServerKeys.length}`);
    console.log('');
    console.log('locale      present/total    %      missing  orphan  identical  server');
    for (const r of perLocale) {
        console.log(
            `  ${r.locale.padEnd(9)} ${String(r.present).padStart(5)}/${String(r.total).padEnd(6)} ` +
            `${String(r.pct).padStart(5)}%  ${String(r.missing).padStart(7)} ${String(r.orphan).padStart(7)} ${String(r.identical).padStart(10)} ${String(r.server).padStart(7)}`,
        );
    }
    if (failures.length) {
        console.log(`\nFAILURES: ${failures.length}`);
        const byCode = {};
        for (const f of failures) (byCode[f.code] ??= []).push(f);
        for (const [code, list] of Object.entries(byCode)) {
            console.log(`\n  ${code}  (${list.length})`);
            for (const f of list.slice(0, 8)) {
                console.log(`    ${(f.locale ?? '-').padEnd(8)} ${(f.key ?? '').padEnd(46)} ${f.detail}`);
            }
            if (list.length > 8) console.log(`    … and ${list.length - 8} more`);
        }
    } else {
        console.log('\nno failures');
    }
    if (warnings.length) {
        console.log(`\nwarnings: ${warnings.length}`);
        for (const w of warnings.slice(0, 10)) {
            console.log(`  ${(w.locale ?? '-').padEnd(8)} ${w.code}  ${w.detail}`);
        }
    }
    if (!NO_WRITE) console.log(`\ncoverage -> resources/js/i18n/coverage.json`);
}

process.exit(WARN_ONLY ? 0 : failures.length ? 1 : 0);

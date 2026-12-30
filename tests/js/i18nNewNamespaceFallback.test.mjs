// node --experimental-vm-modules --test tests/js/i18nNewNamespaceFallback.test.mjs
//
// PIN (polish lane three): the English text that waits for a translation pass
// (resources/js/i18n/awaiting_translation.json) renders as English in a language
// that has no translation yet, never as a raw key on screen.
//
// The test loads the app's own i18n instance (resources/js/i18n/index.js), installs
// the English bundle and one other locale's bundle the way loadLocale() does at
// runtime (scripts/i18n/bundle_locales.mjs builds them), switches to the other
// locale, and resolves every waiting namespace and every waiting key. No value may
// equal its key.
//
// DB-free.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { i18n, loadLocale } = await import('../../resources/js/i18n/index.js');
const { lacks } = await import('../../scripts/i18n/awaiting.mjs');
const { bundleFor } = await import('../../scripts/i18n/bundle_locales.mjs');

const ROOT = new URL('../../', import.meta.url);
const awaiting = JSON.parse(readFileSync(new URL('resources/js/i18n/awaiting_translation.json', ROOT), 'utf8'));
// The first of these languages that still waits: a finished language proves nothing here.
const WAITS = ['de', 'ru', 'ja', 'sw', 'cy', 'mt', 'zu'].find((code) => !(code in awaiting.finished));
const OTHER = WAITS ?? 'de';
const enCatalogue = (file) => JSON.parse(readFileSync(new URL('resources/js/i18n/locales/en/' + file, ROOT), 'utf8'));

function* leafKeys(node, prefix = '') {
    for (const [k, v] of Object.entries(node)) {
        const key = prefix ? `${prefix}.${k}` : k;
        if (v && typeof v === 'object' && !Array.isArray(v)) yield* leafKeys(v, key);
        else yield key;
    }
}

const fetcher = async (url) => {
    const code = decodeURIComponent(String(url).split('/').pop().replace(/\.json$/, ''));
    return { ok: true, status: 200, json: async () => bundleFor(code).messages };
};

test('the waiting English text falls back to English in another locale, never to a raw key', { skip: WAITS ? false : 'every language is finished: no text waits' }, async () => {
    assert.ok(OTHER && OTHER !== 'en' && !(OTHER in awaiting.finished), 'the other locale is a language that waits');
    assert.equal(await loadLocale('en', { fetcher }), true, 'the English bundle loads');
    assert.equal(await loadLocale(OTHER, { fetcher }), true, `the ${OTHER} bundle loads`);
    i18n.global.locale.value = OTHER;
    try {
        const raw = [];
        let seen = 0;
        const check = (ns, key) => {
            const full = `${ns}.${key}`;
            seen++;
            let out;
            try {
                out = i18n.global.t(full);
            } catch (error) {
                raw.push(`${full} (${error.message})`);
                return;
            }
            if (out === full || out === key) raw.push(full);
        };
        const waiting = lacks(awaiting, OTHER);
        for (const file of waiting.namespaces) {
            const ns = file.replace(/\.json$/, '');
            for (const key of leafKeys(enCatalogue(file))) check(ns, key);
        }
        for (const [file, keys] of Object.entries(waiting.keys)) {
            const ns = file.replace(/\.json$/, '');
            for (const key of keys) check(ns, key);
        }
        assert.ok(seen > 100, `the scan resolves the waiting text (${seen})`);
        assert.deepEqual(raw.slice(0, 40), [], `${raw.length} waiting keys show as raw keys in ${OTHER}`);
    } finally {
        i18n.global.locale.value = 'en';
    }
});

test('the empty-value word resolves in another locale', async () => {
    await loadLocale('en', { fetcher });
    await loadLocale(OTHER, { fetcher });
    const { noneWord, orNone } = await import('../../resources/js/lib/emptyValue.js');
    i18n.global.locale.value = OTHER;
    try {
        const word = noneWord();
        assert.ok(word && word !== 'c_plainwords.none', 'a word, never the key');
        assert.equal(orNone(null), word);
        assert.equal(orNone(''), word);
        assert.equal(orNone('x'), 'x');
        assert.equal(orNone(0), 0);
    } finally {
        i18n.global.locale.value = 'en';
    }
});

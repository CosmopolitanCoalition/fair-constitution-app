// node --experimental-vm-modules --test tests/js/installedAppText.test.mjs
//
// The installed app speaks the language of the person: the app list of the phone (manifest), the
// offline page and the fallback words of a notification. Pins: every English text in the three
// public files is a text of c_installedapp.json; a language file changes every one of them; the
// worker keeps one language, answers with it, and falls back to English.
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import vm from 'node:vm';
import { appFilesFor, offlineFor, writeAppFiles } from '../../scripts/i18n/installed_app.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => readFileSync(path.join(root, p), 'utf8');
const english = JSON.parse(read('resources/js/i18n/locales/en/c_installedapp.json'));
const publicDir = path.join(root, 'public');

/** A locales folder with English and one made-up language: every text turned into one with marks HTML must escape. */
const made = (text) => `«${text.toUpperCase()}» <&'"`;
function locales(own = {}) {
    const dir = mkdtempSync(path.join(tmpdir(), 'app-words-'));
    const all = { en: english, ar: Object.fromEntries(Object.entries(english).map(([k, t]) => [k, made(t)])), ...own };
    for (const [code, words] of Object.entries(all)) {
        mkdirSync(path.join(dir, code));
        writeFileSync(path.join(dir, code, 'c_installedapp.json'), JSON.stringify(words));
    }
    return dir;
}
const shown = (html) => [...html.replace(/<style>[\s\S]*?<\/style>/, '').matchAll(/>([^<>{}]*[A-Za-z][^<>{}]*)</g)].map((m) => m[1].trim());

test('every English text of the manifest, the offline page and the worker is in the catalogue', () => {
    const texts = new Set(Object.values(english));
    const manifest = JSON.parse(read('public/manifest.webmanifest'));
    const page = read('public/app-offline.html');
    const worker = read('public/sw.js');
    const used = [manifest.name, manifest.short_name, manifest.description, ...manifest.shortcuts.flatMap((s) => [s.name, s.short_name]).filter(Boolean),
        ...shown(page).flatMap((t) => t.split(' · ')), ...[...page.matchAll(/textContent = '([^']*)'/g)].map((m) => m[1]),
        ...[...worker.match(/const ENGLISH = \{(.*)\};/)[1].matchAll(/'([^']*)'/g)].map((m) => m[1])];
    for (const text of used) assert.ok(texts.has(text), text);
    for (const [key, text] of Object.entries(english)) assert.ok(used.includes(text), `${key} is shown nowhere`);
    // The worker prints no other English than ENGLISH and the answer of last resort.
    const rest = worker.replace(/\/\*[\s\S]*?\*\//g, '').replace(/const ENGLISH = .*/, '').replace("'Connection needed'", '');
    assert.deepEqual([...rest.matchAll(/'([A-Z][a-z]+ [^']*)'/g)].map((m) => m[1]), []);
});

test('the files of a language hold its words, its name and its direction', () => {
    const files = appFilesFor('ar', { localesDir: locales(), publicDir });
    const template = JSON.parse(read('public/manifest.webmanifest'));
    const manifest = JSON.parse(files['manifest.ar.json']);
    assert.equal(manifest.lang, 'ar');
    assert.equal(manifest.dir, 'rtl');
    assert.equal(manifest.name, made('World of Statecraft'));
    assert.deepEqual(manifest.shortcuts.map((s) => s.name), template.shortcuts.map((s) => made(s.name)));
    // The app stays the same app: its id, addresses and icons do not follow the language.
    for (const key of ['id', 'start_url', 'scope', 'icons', 'share_target']) assert.deepEqual(manifest[key], template[key]);
    const words = JSON.parse(files['ar.json']);
    assert.match(words.offline, /<html lang="ar" dir="rtl">/);
    for (const text of shown(words.offline).flatMap((t) => t.split(' · '))) assert.match(text, /^«.*» &lt;&amp;'&quot;$/);
    assert.ok(words.offline.includes(`textContent = ${JSON.stringify(made('Trying again.')).replace('<', '\\u003c')}`));
    assert.deepEqual(words.push, { update: made(english.push_update), open_call: made(english.push_open_call), not_now: made(english.push_not_now), app: made(english.app_name) });
});

test('English comes out as it is, and a language with no words gets the English ones', () => {
    const words = new Map(Object.values(english).map((t) => [t, t]));
    const page = read('public/app-offline.html');
    assert.equal(offlineFor(page, 'en', 'ltr', words).replaceAll('textContent = "', "textContent = '").replace(/(textContent = '[^"]*)"/g, "$1'"), page);
    const files = appFilesFor('fr', { localesDir: locales(), publicDir });
    assert.deepEqual(Object.keys(files), ['fr.json'], 'the phone uses the English app list');
    assert.equal(JSON.parse(files['fr.json']).lang, 'en');
    const half = appFilesFor('es', { localesDir: locales({ es: { offline_retry: 'Otra vez' } }), publicDir });
    assert.match(JSON.parse(half['es.json']).offline, />Otra vez<[\s\S]*>Home</);
});

test('the build writes the files and takes a retired one away', () => {
    const outDir = mkdtempSync(path.join(tmpdir(), 'app-out-'));
    mkdirSync(path.join(outDir, 'app'));
    writeFileSync(path.join(outDir, 'app', 'zz.json'), '{}');
    writeAppFiles(['en', 'ar'], { localesDir: locales(), publicDir, outDir });
    assert.deepEqual(readdirSync(path.join(outDir, 'app')).sort(), ['ar.json', 'en.json', 'manifest.ar.json', 'manifest.en.json']);
    assert.match(read('scripts/i18n/bundle_locales.mjs'), /writeAppFiles\(codes/);
    assert.match(read('resources/views/app.blade.php'), /is_file\(public_path\("i18n\/app\/manifest\.\{\$locale\}\.json"\)\)/);
});

/** The worker with the files of the languages, a small cache store and a network that can be off. */
function worker(files, languages = ['ar-EG', 'en']) {
    const ORIGIN = 'https://box.example.test';
    const net = { on: true };
    const stores = new Map();
    const store = (name) => {
        if (!stores.has(name)) stores.set(name, new Map());
        const map = stores.get(name);
        const url = (r) => new URL(typeof r === 'string' ? r : r.url, ORIGIN).href;
        return {
            async add(p) {
                const file = p.replace('/i18n/app/', '');
                if (!net.on || !(file in files)) throw new TypeError('no answer');
                map.set(url(p), files[file]);
            },
            async addAll(list) { for (const p of list) map.set(url(p), p === '/app-offline.html' ? read('public/app-offline.html') : ''); },
            async keys() { return [...map.keys()].map((u) => ({ url: u })); },
            async match(r) { return map.has(url(r)) ? new Response(map.get(url(r))) : undefined; },
            async delete(r) { return map.delete(url(r)); },
        };
    };
    const on = {}; const notes = [];
    const context = { URL, Response, console,
        location: { origin: ORIGIN }, navigator: { languages },
        caches: { open: async (n) => store(n), keys: async () => [...stores.keys()], delete: async (n) => stores.delete(n), match: async (r) => { for (const n of stores.keys()) { const hit = await store(n).match(r); if (hit) return hit; } } },
        clients: { claim: async () => {} }, skipWaiting: async () => {},
        registration: { showNotification: async (title, options) => notes.push({ title, ...options }) },
        fetch: async () => { if (!net.on) throw new TypeError('offline'); return new Response('live'); },
        addEventListener: (name, f) => { on[name] = f; } };
    context.self = context;
    vm.createContext(context);
    context.importScripts = () => vm.runInContext(read('public/sw-rules.js'), context);
    vm.runInContext(read('public/sw.js'), context);
    const fire = async (name, event) => { let work; on[name]({ waitUntil: (p) => { work = p; }, respondWith: (p) => { work = p; }, ...event }); return work; };
    return { net, notes, stores, fire, open: () => fire('fetch', { request: { method: 'GET', url: `${ORIGIN}/workspace`, mode: 'navigate', headers: {} } }) };
}
const all = () => { const dir = locales(); return { ...appFilesFor('ar', { localesDir: dir, publicDir }), ...appFilesFor('en', { localesDir: dir, publicDir }), ...appFilesFor('fr', { localesDir: dir, publicDir }) }; };

test('the worker takes the language of the browser first, then the one the person reads', async () => {
    const w = worker(all());
    await w.fire('install', {});
    await w.fire('activate', {});
    w.net.on = false;
    const page = await w.open();
    assert.equal(page.headers.get('content-type'), 'text/html; charset=utf-8');
    assert.match(await page.text(), /<html lang="ar" dir="rtl">/);
    await w.fire('push', { data: { json: () => ({ kind: 'call' }) } });
    assert.equal(w.notes[0].title, made('World of Statecraft'));
    assert.equal(w.notes[0].body, made(english.push_update));
    assert.equal(w.notes[0].actions[0].title, made('Open the call'));
    assert.equal(w.notes[0].dir, 'rtl');
    // A text the box sent is shown as it is.
    await w.fire('push', { data: { json: () => ({ title: 'Ana', body: 'Hola' }) } });
    assert.deepEqual([w.notes[1].title, w.notes[1].body, w.notes[1].lang], ['Ana', 'Hola', undefined]);
    // The person changes the language: with no connection the kept words stay, then the new ones replace them.
    await w.fire('message', { data: { type: 'language', code: 'en' } });
    assert.match(await (await w.open()).text(), /lang="ar"/);
    w.net.on = true;
    await w.fire('message', { data: { type: 'language', code: 'fr' } });
    w.net.on = false;
    assert.match(await (await w.open()).text(), /<html lang="en" dir="ltr">/);
    assert.equal(w.stores.get('wos-words-v1').size, 1, 'one language is kept');
});

test('with no words kept the worker is English, and a strange language code asks for nothing', async () => {
    const w = worker({}, ['xx']);
    await w.fire('install', {});
    await w.fire('message', { data: { type: 'language', code: '../../workspace/api/notes' } });
    w.net.on = false;
    assert.match(await (await w.open()).text(), /<h1>Connection needed<\/h1>/);
    await w.fire('push', { data: null });
    assert.deepEqual([w.notes[0].title, w.notes[0].body], ['World of Statecraft', english.push_update]);
    assert.match(read('resources/js/lib/installedApp.js'), /type: 'language', code: document\.documentElement\.lang/);
});

// node --test tests/js/phoneAppServiceWorker.test.mjs
//
// THE INSTALLED APP (W-0548). Pins for the service worker's cache rule, the worker itself and the
// web app manifest. The rule: only a built file of the app is kept on a device. A page, a JSON
// answer or anything asked for by one signed-in person is never kept, so one person's data cannot
// reach the next person on the same device. Needs no installed package and no database.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const file = (path) => new URL('../../' + path, import.meta.url);
const read = (path) => readFileSync(file(path), 'utf8');

const ORIGIN = 'https://box.example.test';
const context = { URL };
context.self = context;
vm.createContext(context);
vm.runInContext(read('public/sw-rules.js'), context);
const { cacheRule, mayStore, safePath, SHELL_FILES } = context.swRules;

const request = (path, extra = {}) => ({ method: 'GET', url: ORIGIN + path, mode: 'no-cors', headers: {}, ...extra });
const answer = (extra = {}) => ({ status: 200, type: 'basic', headers: { 'content-type': 'text/javascript' }, ...extra });

test('a built file of the app is the only thing that may be kept', () => {
    assert.equal(cacheRule(request('/build/assets/app-4f1c2a.js'), ORIGIN), 'static');
    assert.equal(cacheRule(request('/build/assets/app-9be0.css'), ORIGIN), 'static');
    assert.equal(cacheRule(request('/app-icons/icon-192.png'), ORIGIN), 'static');
    // Not a built file: a query string, a path that climbs out, the build list, another site.
    assert.equal(cacheRule(request('/build/assets/app.js?user=1'), ORIGIN), 'network');
    assert.equal(cacheRule(request('/build/assets/../../workspace/api/notes'), ORIGIN), 'network');
    assert.equal(cacheRule(request('/build/manifest.json'), ORIGIN), 'network');
    assert.equal(cacheRule({ method: 'GET', url: 'https://other.example.test/build/assets/app.js', mode: 'no-cors', headers: {} }, ORIGIN), 'network');
    assert.equal(cacheRule(request('/build/assets/app.js', { method: 'POST' }), ORIGIN), 'network');
});

test('a personal page is never kept: it comes from the network or the offline page shows', () => {
    for (const path of ['/workspace', '/workspace/calendar', '/workspace/notes', '/civic/rooms', '/settings/notifications', '/share-in?text=private']) {
        const rule = cacheRule(request(path, { mode: 'navigate' }), ORIGIN);
        assert.equal(rule, 'shell', path);
        assert.equal(mayStore(rule, answer({ headers: { 'content-type': 'text/html' } })), false, path);
    }
});

test('an answer made for one signed-in person is never kept', () => {
    const personal = [
        request('/messenger/state', { mode: 'cors', headers: { Accept: 'application/json' } }),
        request('/workspace/api/notes', { mode: 'cors', headers: { accept: 'application/json, text/plain' } }),
        request('/workspace', { mode: 'cors', headers: { 'X-Inertia': 'true' } }),
        request('/settings/notifications/data', { mode: 'cors', headers: { 'X-XSRF-TOKEN': 'abc' } }),
        request('/workspace/api/tasks', { mode: 'cors', headers: { Authorization: 'Bearer abc' } }),
        request('/build/assets/app-4f1c2a.js', { headers: { Authorization: 'Bearer abc' } }),
        request('/app-notifications/seen', { method: 'POST', mode: 'cors' }),
        request('/workspace/media/stream', { mode: 'cors' }),
    ];
    for (const r of personal) {
        const rule = cacheRule(r, ORIGIN);
        assert.equal(rule, 'network', r.url);
        assert.equal(mayStore(rule, answer({ headers: { 'content-type': 'application/json' } })), false, r.url);
    }
    // A Headers object is read the same way as a plain object.
    const headers = new Map([['accept', 'application/json']]);
    assert.equal(cacheRule(request('/build/assets/app-4f1c2a.js', { headers: { get: (name) => headers.get(name) || null } }), ORIGIN), 'network');
});

test('only a complete public answer of a static kind is stored', () => {
    assert.equal(mayStore('static', answer()), true);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'font/woff2' } })), true);
    assert.equal(mayStore('static', answer({ status: 404 })), false);
    assert.equal(mayStore('static', answer({ status: 206 })), false);
    assert.equal(mayStore('static', answer({ type: 'opaque' })), false);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'application/json' } })), false);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'text/html; charset=utf-8' } })), false);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'text/javascript', 'cache-control': 'private, max-age=60' } })), false);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'text/javascript', 'cache-control': 'no-store' } })), false);
    assert.equal(mayStore('static', answer({ headers: { 'content-type': 'text/javascript', 'set-cookie': 'a=b' } })), false);
    assert.equal(mayStore('shell', answer()), false);
    assert.equal(mayStore('network', answer()), false);
    assert.equal(mayStore('static', null), false);
});

test('a notification opens a page of this app and never another site', () => {
    assert.equal(safePath('/civic/rooms/abc?call=1', ORIGIN), ORIGIN + '/civic/rooms/abc?call=1');
    assert.equal(safePath('https://other.example.test/x', ORIGIN), ORIGIN + '/system/app');
    assert.equal(safePath('//other.example.test/x', ORIGIN), ORIGIN + '/system/app');
    assert.equal(safePath(undefined, ORIGIN), ORIGIN + '/system/app');
});

test('the worker stores nothing outside the rule', () => {
    const worker = read('public/sw.js');
    assert.match(worker, /importScripts\('\/sw-rules\.js'\)/);
    assert.match(worker, /cacheRule\(event\.request, self\.location\.origin\)/, 'every request is judged by the rule');
    // One place writes to the cache after install, and it asks mayStore first.
    assert.equal((worker.match(/cache\.put\(/g) || []).length, 1);
    assert.match(worker, /if \(mayStore\('static', response\)\) \{\s*await cache\.put\(/);
    assert.equal((worker.match(/\.addAll\(/g) || []).length, 1, 'install keeps the shell files only');
    assert.match(worker, /cache\.addAll\(SHELL_FILES\)/);
    // A page answer goes straight back to the page. It is never cloned into a cache.
    const page = worker.slice(worker.indexOf('async function pageAnswer'), worker.indexOf("self.addEventListener('fetch'"));
    assert.doesNotMatch(page, /\.put\(|\.clone\(|caches\.open/);
    // A call notification stays until the person acts, and a tap opens its page.
    assert.match(worker, /payload\.kind === 'call'/);
    assert.match(worker, /requireInteraction: true/);
    assert.match(worker, /setAppBadge\(count\)/);
    assert.match(worker, /notificationclick/);
    // The shell files exist and hold nothing personal.
    for (const path of SHELL_FILES) assert.ok(existsSync(file('public' + path)), path);
    assert.deepEqual([...SHELL_FILES].sort(), ['/app-icons/icon-192.png', '/app-icons/icon-512.png', '/app-offline.html']);
});

test('the manifest is complete: icons that exist, shortcuts, and a share target the app serves', () => {
    const manifest = JSON.parse(read('public/manifest.webmanifest'));
    assert.equal(manifest.display, 'standalone');
    assert.equal(manifest.scope, '/');
    for (const icon of manifest.icons) assert.ok(existsSync(file('public' + icon.src)), icon.src);
    assert.ok(manifest.icons.some(i => i.sizes === '192x192'));
    assert.ok(manifest.icons.some(i => i.sizes === '512x512' && /maskable/.test(i.purpose)));
    const routes = read('routes/web.php');
    assert.ok(manifest.shortcuts.length >= 4);
    for (const shortcut of manifest.shortcuts) {
        assert.ok(shortcut.name && shortcut.url.startsWith('/'), shortcut.name);
        for (const icon of shortcut.icons || []) assert.ok(existsSync(file('public' + icon.src)), icon.src);
    }
    assert.ok(manifest.shortcuts.some(s => s.url === '/settings/notifications'));
    assert.match(routes, /Route::get\('\/settings\/notifications'/);
    assert.deepEqual(manifest.share_target, { action: '/share-in', method: 'GET', params: { title: 'title', text: 'text', url: 'url' } });
    assert.match(routes, /Route::get\('\/share-in'/);
});

test('the page side: sign-out is told to the worker, and a private call rings the room', () => {
    const lib = read('resources/js/lib/phoneApp.js');
    assert.match(lib, /url\.pathname === '\/logout'\) tellSignedOut\(\)/);
    assert.match(lib, /'\/app-notifications\/ring'/);
    assert.match(lib, /'\/app-notifications\/seen'/);
    assert.match(read('resources/js/app.js'), /startPhoneApp\(\{/);
    assert.match(read('resources/js/Components/Civic/Room/LiveRoom.vue'), /if \(mode === 'private'\) ringRoom\(props\.chatKey\)/);
    // Every text key of the phone app pages is in the English catalogue.
    const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    for (const page of ['resources/js/Pages/Personal/Notifications.vue', 'resources/js/Pages/Personal/ShareIn.vue', 'resources/js/Pages/Personal/Interfaces.vue', 'resources/js/Components/Settings/SettingsNav.vue']) {
        for (const [, key] of read(page).matchAll(/c_personal\.(phn_[a-z0-9_]+)/g)) assert.ok(key in catalogue, `${page}: ${key}`);
    }
});

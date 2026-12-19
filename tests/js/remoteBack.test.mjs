// node --test tests/js/remoteBack.test.mjs
//
// THE BACK KEY AND THE PAGE THAT DID NOT OPEN (lane E1, the operator's report from a TV with a
// remote). Pins: one owner for "go back" (goBack in lib/tvInput.js): the page before, or the page
// above when there is none; Escape on a television calls it; the start-failure notice and the error
// page hold a focused Go back control and a Home control; leaflet-draw is loaded after Leaflet.
import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import test from 'node:test';
import { goBack, parentPath, tvKeydown } from '../../resources/js/lib/tvInput.js';
import { showStartFailure } from '../../resources/js/lib/startFailure.js';

const read = p => readFile(new URL('../../' + p, import.meta.url), 'utf8');
const winOf = (length, pathname) => {
    const win = { went: [], history: { length, back() { win.went.push('back'); } }, location: { pathname, href: 'http://box' + pathname, assign(to) { win.went.push(to); } } };
    return win;
};

test('the page above is the address with its last part removed', () => {
    assert.equal(parentPath('/legislatures/earth/districts'), '/legislatures/earth');
    assert.equal(parentPath('/jurisdictions'), '/');
    assert.equal(parentPath('/'), null);
    assert.equal(parentPath(''), null);
});

test('go back: the page before, or the page above when the browser holds none', () => {
    const a = winOf(3, '/legislatures/earth/districts');
    assert.equal(goBack(a), 'back');
    assert.deepEqual(a.went, ['back']);
    const b = winOf(1, '/legislatures/earth/districts');
    assert.equal(goBack(b), 'up');
    assert.deepEqual(b.went, ['/legislatures/earth']);
    const c = winOf(1, '/');
    assert.equal(goBack(c), null);
    assert.deepEqual(c.went, []);
});

test('Escape on a television goes back from a page with no open layer, also with no page before', () => {
    const doc = { body: {}, documentElement: {}, activeElement: null, querySelector: () => null, querySelectorAll: () => [] };
    doc.activeElement = doc.body;
    for (const [length, want, went] of [[4, 'back', 'back'], [1, 'up', '/jurisdictions']]) {
        const win = winOf(length, '/jurisdictions/earth');
        let taken = 0;
        assert.equal(tvKeydown({ key: 'Escape', preventDefault() { taken++; } }, { mode: 'tv', doc, win }), want);
        assert.deepEqual(win.went, [went]);
        assert.equal(taken, 1);
    }
    const win = winOf(4, '/jurisdictions/earth');
    assert.equal(tvKeydown({ key: 'Escape', preventDefault() {} }, { mode: 'desktop', doc, win }), null, 'not on a desk');
    assert.deepEqual(win.went, []);
});

test('the notice of a failed start holds Go back (focused), Home and Refresh, and hears the Back key', () => {
    const el = tag => ({ tag, style: {}, dataset: {}, kids: [], heard: {}, attrs: {},
        addEventListener(n, f) { this.heard[n] = f; }, append(...k) { this.kids.push(...k); },
        setAttribute(k, v) { this.attrs[k] = v; }, focus() { doc.activeElement = this; } });
    const doc = { activeElement: null, createElement: el };
    const win = winOf(1, '/legislatures/earth/districts');
    win.addEventListener = (n, f) => { win.onKey = f; };
    const notice = el('div');
    const made = showStartFailure(notice, { failed: 'F', back: 'B', home: 'H', refresh: 'R' }, doc, win);
    assert.equal(notice.textContent, 'F');
    assert.deepEqual(notice.kids.map(k => k.textContent), ['B', 'H', 'R']);
    assert.equal(made.home.href, '/');
    assert.equal(notice.attrs.role, 'alert');
    assert.equal(doc.activeElement, made.back, 'Go back has the focus');
    let taken = 0;
    const key = (k, more = {}) => win.onKey({ key: k, preventDefault() { taken++; }, ...more });
    key('ArrowRight');
    assert.equal(doc.activeElement, made.home);
    key('ArrowRight'); key('ArrowRight');
    assert.equal(doc.activeElement, made.retry, 'the last control holds the focus');
    key('ArrowLeft');
    assert.equal(doc.activeElement, made.home);
    key('Escape');
    assert.deepEqual(win.went, ['/legislatures/earth'], 'no page before: the page above');
    key('', { keyCode: 461 });
    assert.equal(win.went.length, 2);
    made.back.heard.click();
    assert.equal(win.went.length, 3);
    assert.equal(taken, 6);
    assert.equal(showStartFailure(null, {}, doc, win), null);
});

test('the app draws that notice when it cannot start', async () => {
    const app = await read('resources/js/app.js');
    assert.match(app, /\.catch\(\(error\) => \{[\s\S]*showStartFailure\(document\.getElementById\('initial-page-loading'\)/);
    const words = JSON.parse(await read('resources/js/i18n/locales/en/c_loading.json'));
    for (const k of ['start_failed', 'go_back', 'home', 'refresh']) assert.ok(words[k], k);
});

test('the error page holds a focused Go back control and a Home control in both forms', async () => {
    const page = await read('resources/js/Pages/Error.vue');
    assert.equal(page.match(/ref="backBtn"[^>]*data-error-back @click="back"/g)?.length, 2);
    assert.equal(page.match(/data-error-home/g)?.length, 2);
    assert.match(page, /const back = \(\) => goBack\(window\);/);
    assert.match(page, /onMounted\(\(\) => nextTick\(\(\) => backBtn\.value\?\.focus\(\)\)\);/);
    assert.ok(JSON.parse(await read('resources/js/i18n/locales/en/c_errorpage.json')).go_back);
});

test('leaflet-draw is imported in one file only, after Leaflet', async () => {
    // A map editor opened by a full load stopped with "L is not defined": leaflet-draw loaded before Leaflet.
    const own = await read('resources/js/lib/leafletDraw.js');
    assert.ok(own.indexOf("import L from 'leaflet';") >= 0);
    assert.ok(own.indexOf("import L from 'leaflet';") < own.indexOf("import 'leaflet-draw';"));
    // The import must be used, or the builder drops it and the built file does not ask for Leaflet.
    assert.match(own, /if \(!globalThis\.L\) globalThis\.L = L;/);
    const root = new URL('../../resources/js/', import.meta.url);
    const bad = [];
    for (const f of await readdir(root, { recursive: true })) {
        if (!/\.(vue|js)$/.test(f) || /lib[\\/]leafletDraw\.js$/.test(f)) continue;
        if (/import\s+['"]leaflet-draw['"]|from\s+['"]leaflet-draw['"]/.test(await readFile(new URL(f.replace(/\\/g, '/'), root), 'utf8'))) bad.push(f);
    }
    assert.deepEqual(bad, []);
});

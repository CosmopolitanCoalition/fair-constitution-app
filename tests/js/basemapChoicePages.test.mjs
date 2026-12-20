// node --experimental-vm-modules --test tests/js/basemapChoicePages.test.mjs
//
// W-0718. The map background follows the choice of the node operator on every map page:
// the local file, a web map service, or both (the web service until the local file is present).
// The library runs here with a stand-in for the network, for Leaflet and for the local layer.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { parse } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const TILES = 'https://tiles.example.org/{z}/{x}/{y}.png';

/** The library with its three outside modules replaced by stand-ins of this test. */
async function loadLibrary() {
    let src = read('resources/js/lib/protomapsBasemap.js');
    assert.equal(src.split("import { i18n } from '@/i18n';").length, 2);
    src = src
        .replace("import { i18n } from '@/i18n';", 'const i18n = { global: { te: () => false, t: (k) => k } };')
        .replaceAll("await import('leaflet')", 'await globalThis.__bm.leaflet()')
        .replaceAll("await import('protomaps-leaflet')", 'await globalThis.__bm.protomaps()')
        .replaceAll("await import('@protomaps/basemaps')", 'await globalThis.__bm.basemaps()')
        .replaceAll('import.meta.env?.VITE_PROTOMAPS_URL', 'undefined');
    assert.doesNotMatch(src, /\bimport\(/, 'every outside module of the library has a stand-in');
    return import('data:text/javascript;base64,' + Buffer.from(src + '\n// ' + Math.random()).toString('base64'));
}

/** One scene: the saved choice and whether the local file is present. Records what the map got. */
function scene({ mode, localFile }) {
    const added = [];
    const panes = {};
    const map = {
        getPane: (n) => panes[n],
        createPane: (n) => { panes[n] = { style: {} }; return panes[n]; },
    };
    const layer = (kind, detail) => ({ addTo: () => { added.push({ kind, ...detail }); } });
    globalThis.__bm = {
        leaflet: async () => ({ default: {
            tileLayer: (url, opts) => layer('web', { url, attribution: opts.attribution, pane: opts.pane }),
            control: () => { const c = { addTo: () => { added.push({ kind: 'note', text: c.onAdd().textContent }); } }; return c; },
            DomUtil: { create: () => ({ style: {}, textContent: '' }) },
        } }),
        protomaps: async () => ({
            leafletLayer: (opts) => layer('local', { url: opts.url, pane: opts.pane }),
            paintRules: () => [], labelRules: () => [],
        }),
        basemaps: async () => ({ namedFlavor: () => ({}) }),
    };
    globalThis.fetch = async (url, opts = {}) => {
        if (url === '/api/maps/background') {
            return { ok: true, json: async () => ({ mode, web_url: mode === 'local' ? null : TILES, attribution: mode === 'local' ? null : 'Example <maps>' }) };
        }
        if (url === '/api/maps/latest-pmtiles') {
            return { ok: true, json: async () => (localFile ? { url: '/maps/files/20270101.pmtiles' } : {}) };
        }
        if (url === '/maps/world.pmtiles' && opts.method === 'HEAD') return { ok: false };
        throw new Error('unexpected request ' + url);
    };
    globalThis.navigator ??= { language: 'en' };
    return { map, added };
}

test('the web service gives a background with no local file present', async () => {
    const lib = await loadLibrary();
    const s = scene({ mode: 'web', localFile: false });
    assert.equal(await lib.addProtomapsBasemap(s.map), true);
    assert.deepEqual(s.added.map((a) => a.kind), ['web']);
    assert.equal(s.added[0].url, TILES);
    assert.equal(s.added[0].pane, 'basemapPane');
    // The credit text of the service is shown as plain text.
    assert.equal(s.added[0].attribution, 'Example &lt;maps&gt;');

    // The web choice never reads the local file, also when one is present.
    const withFile = scene({ mode: 'web', localFile: true });
    assert.equal(await lib.addProtomapsBasemap(withFile.map), true);
    assert.deepEqual(withFile.added.map((a) => a.kind), ['web']);
});

test('both: the web service shows while the local file is absent, then the local file is used', async () => {
    const lib = await loadLibrary();
    const downloading = scene({ mode: 'both', localFile: false });
    assert.equal(await lib.addProtomapsBasemap(downloading.map), true);
    assert.deepEqual(downloading.added.map((a) => a.kind), ['web']);

    const arrived = scene({ mode: 'both', localFile: true });
    assert.equal(await lib.addProtomapsBasemap(arrived.map), true);
    assert.deepEqual(arrived.added.map((a) => a.kind), ['local']);
    assert.equal(arrived.added[0].url, '/maps/files/20270101.pmtiles');
});

test('the local choice with no file keeps a plain ground and says why', async () => {
    const lib = await loadLibrary();
    const s = scene({ mode: 'local', localFile: false });
    assert.equal(await lib.addProtomapsBasemap(s.map), false);
    assert.deepEqual(s.added.map((a) => a.kind), ['note']);
    assert.match(s.added[0].text, /No map background on this box yet/);
});

test('the two steps for a page with its own local layer follow the same choice', async () => {
    const lib = await loadLibrary();

    const web = scene({ mode: 'web', localFile: true });
    assert.equal(await lib.webBackgroundInsteadOfLocal(web.map), true);
    assert.deepEqual(web.added.map((a) => a.kind), ['web']);

    for (const mode of ['local', 'both']) {
        const s = scene({ mode, localFile: true });
        assert.equal(await lib.webBackgroundInsteadOfLocal(s.map), false, mode + ' builds the local layer of the page');
        assert.deepEqual(s.added, []);
    }

    const both = scene({ mode: 'both', localFile: false });
    assert.equal(await lib.webBackgroundForMissingLocal(both.map), true);
    assert.deepEqual(both.added.map((a) => a.kind), ['web']);

    const local = scene({ mode: 'local', localFile: false });
    assert.equal(await lib.webBackgroundForMissingLocal(local.map), false);
    assert.deepEqual(local.added.map((a) => a.kind), ['note']);
});

test('the place page and the two district pages follow the choice; the other map pages use the one library call', () => {
    const own = [
        ['resources/js/Pages/Jurisdictions/Show.vue', 'map'],
        ['resources/js/Pages/Legislature/Districts.vue', '_map'],
        ['resources/js/Pages/Legislature/TypeBDistricts.vue', '_map'],
    ];
    for (const [file, map] of own) {
        const src = read(file);
        assert.equal(parse(src, { filename: file }).errors.length, 0, file);
        assert.match(src, /import \{ webBackgroundInsteadOfLocal, webBackgroundForMissingLocal \} from '@\/lib\/protomapsBasemap\.js'/, file);
        const first = src.indexOf(`const webOnly = await webBackgroundInsteadOfLocal(${map})`);
        const probe = src.indexOf("'/api/maps/latest-pmtiles'");
        const missing = src.indexOf(`webBackgroundForMissingLocal(${map})`);
        const layer = src.indexOf('protomaps.leafletLayer({');
        assert.ok(first > 0 && probe > first, file + ': the choice is read before the local file is looked for');
        assert.ok(missing > probe && layer > first, file + ': the missing-file step comes after the look for the local file');
        assert.equal(src.split('webBackgroundInsteadOfLocal(').length, 2, file);
        assert.equal(src.split('webBackgroundForMissingLocal(').length, 2, file);
    }
    for (const file of ['resources/js/Pages/Civic/Residency.vue', 'resources/js/Pages/Elections/ElectionDetail.vue']) {
        assert.match(read(file), /addProtomapsBasemap\(/, file);
    }
});

test('setup and the settings page hold the same three choices and the choice needs no rebuild', () => {
    const form = read('resources/js/Components/Map/BasemapChoiceForm.vue');
    for (const mode of ['local', 'web', 'both']) {
        assert.match(form, new RegExp(`['"]${mode}['"]`), mode);
    }
    assert.match(read('resources/js/Pages/Personal/MapSettings.vue'), /<BasemapChoiceForm /);
    assert.match(read('resources/js/Pages/Setup/Step2_MapData.vue'), /<BasemapChoiceForm /);
    // The choice is read from the box at the time a map opens, not from a build-time value.
    const lib = read('resources/js/lib/protomapsBasemap.js');
    assert.match(lib, /fetch\('\/api\/maps\/background'/);
});

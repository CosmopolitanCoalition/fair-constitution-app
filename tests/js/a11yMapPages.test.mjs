// node --experimental-vm-modules --test tests/js/a11yMapPages.test.mjs
//
// Accessibility run 1 (W-1110), the map pages, the coverage page and the page word list. Pins:
// the zoom buttons of every map take their words from the word list, the credit line does too,
// links on the dark panel have a color of their own, the Map Quality button has a focus mark,
// and the texts of the coverage page come from the word list.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { nameZoomButtons } from '../../resources/js/lib/mapWords.js';
import { PLAYER_NAV, SITEMAP, TOUR } from '../../resources/js/registry/surfaces.js';
import { flattenRegistryNav } from '../../resources/js/registry/coverage.js';

const read = (p) => readFileSync(new URL('../../' + p, import.meta.url), 'utf8');
const words = (p) => JSON.parse(read(`resources/js/i18n/locales/en/${p}.json`));
const PAGES = 'resources/js/Pages/';
const MAPS = { 'Civic/Residency.vue': 2, 'Elections/ElectionDetail.vue': 1, 'Jurisdictions/Show.vue': 1, 'Legislature/Districts.vue': 1, 'Legislature/TypeBDistricts.vue': 1 };

test('the zoom buttons of a map get their words from the word list', () => {
    const button = () => ({ said: {}, setAttribute(k, v) { this.said[k] = v; } });
    const parts = { '.leaflet-control-zoom-in': button(), '.leaflet-control-zoom-out': button() };
    nameZoomButtons({ getContainer: () => ({ querySelector: (p) => parts[p] }) }, (key) => `[${key}]`);
    assert.deepEqual(parts['.leaflet-control-zoom-in'].said, { title: '[places.map_zoom_in]', 'aria-label': '[places.map_zoom_in]' });
    assert.deepEqual(parts['.leaflet-control-zoom-out'].said, { title: '[places.map_zoom_out]', 'aria-label': '[places.map_zoom_out]' });
    nameZoomButtons(null, (k) => k);
    nameZoomButtons({ getContainer: () => ({ querySelector: () => null }) }, (k) => k);
    assert.equal(words('places').map_zoom_in, 'Zoom in');
    assert.equal(words('places').map_zoom_out, 'Zoom out');
});

test('every map with zoom buttons names them, and no credit line holds its own English', () => {
    for (const [page, maps] of Object.entries(MAPS)) {
        const src = read(PAGES + page);
        assert.equal((src.match(/zoomControl:\s*true/g) || []).length, maps, `${page}: maps`);
        assert.equal((src.match(/nameZoomButtons\(\w+, t\)/g) || []).length, maps, `${page}: named maps`);
        assert.doesNotMatch(src, /'(Boundaries|Population) &copy;/, `${page}: credit line`);
    }
});

test('a link on the dark map panel has its own color in every theme', () => {
    for (const page of ['Jurisdictions/Show.vue', 'Legislature/Districts.vue', 'Legislature/TypeBDistricts.vue']) {
        for (const [tag] of read(PAGES + page).matchAll(/<a\s(?:"[^"]*"|[^>"])*>/g)) {
            if (/hover:text-white/.test(tag)) assert.match(tag, /(?<!hover:)text-(blue|gray)-\d00/, `${page}: ${tag}`);
        }
    }
});

test('the Map Quality button shows the focus, and names in the list are not cut', () => {
    for (const page of ['Legislature/Districts.vue', 'Legislature/TypeBDistricts.vue']) {
        const src = read(PAGES + page);
        const button = src.slice(src.indexOf('statsPanelCollapsed = !statsPanelCollapsed'), src.indexOf('statsPanelCollapsed = !statsPanelCollapsed') + 700);
        assert.match(button, /focus-visible:outline-\[3px\][^"]*focus-visible:outline-amber-400/, page);
        const list = src.slice(src.indexOf('ref="sidebarListEl"'), src.indexOf('<aside v-else class="lm-readonly"'));
        assert.doesNotMatch(list, /<span[^>]*\btruncate\b/, page);
    }
});

test('the coverage page: every section, status, act and stop has its text in the word list', () => {
    const src = read(PAGES + 'System/CoverageOps.vue');
    assert.doesNotMatch(src, /\{\{ (r\.status|s\.navStatus|r\.section) \}\}/);
    const system = words('c_system');
    const listed = [...src.matchAll(/'c_system\.(coverage_ops\.[\w]+)'/g)].map((m) => m[1]);
    assert.ok(listed.length > 20);
    for (const key of listed) assert.equal(typeof system[key], 'string', key);
    const files = {};
    const has = (key) => {
        const [file, ...rest] = key.split('.');
        files[file] ??= words(file);
        return typeof files[file][rest.join('.')] === 'string';
    };
    const titles = Object.fromEntries(SITEMAP.map((s) => [s.key, s.titleKey]));
    for (const row of flattenRegistryNav(PLAYER_NAV, SITEMAP)) {
        if (row.section !== 'player') assert.ok(has(titles[row.section]), row.section);
    }
    TOUR.forEach((stop, i) => {
        assert.ok(has('c_tour.act.' + stop.act.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')), stop.act);
        assert.ok(has(`c_tour.stop.${i}.title`), `stop ${i}`);
    });
});

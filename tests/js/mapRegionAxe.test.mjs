// node --test tests/js/mapRegionAxe.test.mjs
//
// THE MAP REGIONS OF THE TWO DISTRICT PAGES (work row W-0932): Pages/Legislature/Districts.vue and
// Pages/Legislature/TypeBDistricts.vue. Each map container carries a role and a label that names
// the place and the map, and an axe check passes for the map region.
//
// The axe check: the map container is taken from the source of each page as it is written, its
// label is filled from the English catalogue with a place name, and a real Leaflet map (the
// library the pages use) is made in it in a headless browser. axe-core then checks that region.
// The check runs in the Playwright browser of this repository, or in Edge or Chrome when that
// browser is not installed. With no browser at all the check is skipped and says so.
// The source pins in the first test need no browser.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import test from 'node:test';

const require = createRequire(import.meta.url);
const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const PLACE = 'Riverton';
const PAGES = [
    { rel: 'resources/js/Pages/Legislature/Districts.vue', key: 'dmap_districts', label: 'District map of Riverton' },
    { rel: 'resources/js/Pages/Legislature/TypeBDistricts.vue', key: 'dmap_panels', label: 'Legislative panel map of Riverton' },
];

/** The map container of a page as its source writes it, and the same element as plain HTML with its label. */
async function mapRegion(page) {
    const src = await read(page.rel);
    const found = src.match(/<div id="legislature-map"[^>]*><\/div>/g) || [];
    assert.equal(found.length, 1, page.rel + ': one map container');
    const tag = found[0];
    const bound = tag.match(/:aria-label="t\('c_personal\.([a-z_]+)', \{ place: scope\.name \}\)"/);
    assert.ok(bound, page.rel + ': the label is read from the catalogue with the name of the place');
    const en = JSON.parse(await read('resources/js/i18n/locales/en/c_personal.json'));
    const label = String(en[bound[1]] ?? '').replace('{place}', PLACE);
    const html = tag.replace(/\s:aria-label="[^"]*"/, ` aria-label="${label}"`);
    return { tag, key: bound[1], label, html };
}

test('both map containers carry a role and a label that names the place and the map', async () => {
    for (const page of PAGES) {
        const region = await mapRegion(page);
        assert.match(region.tag, /\srole="region"/, page.rel);
        assert.equal(region.key, page.key, page.rel);
        assert.equal(region.label, page.label, page.rel);
        assert.ok(region.label.includes(PLACE) && /map/i.test(region.label), 'the label names the place and the map');
        assert.match(region.html, new RegExp(`^<div id="legislature-map" class="w-full flex-1" role="region" aria-label="${page.label}"></div>$`));
    }
    // The two pages name two kinds of map.
    assert.notEqual(PAGES[0].label, PAGES[1].label);
});

test('an axe check of both pages passes for the map region', async (t) => {
    let chromium;
    try { ({ chromium } = await import('playwright')); } catch { t.skip('Playwright is not installed: run npm install'); return; }
    // The browser of Playwright, or a browser this computer already has. Nothing is downloaded.
    let browser = null, why = '';
    for (const how of [{}, { channel: 'msedge' }, { channel: 'chrome' }]) {
        try { browser = await chromium.launch(how); break; } catch (e) { why = String(e.message).split('\n')[0]; }
    }
    if (!browser) { t.skip('No browser to run axe in: run npx playwright install chromium. ' + why); return; }
    try {
        for (const page of PAGES) {
            const region = await mapRegion(page);
            const tab = await browser.newPage({ viewport: { width: 1280, height: 800 } });
            await tab.setContent(`<!DOCTYPE html><html lang="en"><head><title>${page.label}</title>
                <style>html,body{margin:0;block-size:100%;background:#030712}main{display:flex;flex-direction:column;block-size:100vh}.w-full{inline-size:100%}.flex-1{flex:1 1 0%}</style>
                </head><body><main><h1 style="color:#fff">${page.label}</h1>${region.html}</main></body></html>`);
            await tab.addStyleTag({ path: require.resolve('leaflet/dist/leaflet.css') });
            await tab.addScriptTag({ path: require.resolve('leaflet/dist/leaflet.js') });
            await tab.addScriptTag({ path: require.resolve('axe-core/axe.min.js') });
            // The map as the pages make it: the container by its id, districts as shapes a person can select.
            const made = await tab.evaluate(() => {
                const map = window.L.map('legislature-map', { center: [0, 0], zoom: 3, zoomControl: true, attributionControl: true });
                map.attributionControl.addAttribution('geoBoundaries, WorldPop');
                const shape = (lng, color) => ({ type: 'Feature', properties: { color }, geometry: { type: 'Polygon', coordinates: [[[lng, -5], [lng + 8, -5], [lng + 8, 5], [lng, 5], [lng, -5]]] } });
                window.L.geoJSON([shape(-10, '#60a5fa'), shape(2, '#f59e0b')], { style: f => ({ color: '#111827', weight: 1, fillColor: f.properties.color, fillOpacity: 0.6 }) })
                    .eachLayer(layer => layer.bindTooltip('District').on('click', () => {})).addTo(map);
                const el = document.getElementById('legislature-map');
                return { role: el.getAttribute('role'), label: el.getAttribute('aria-label'), leaflet: el.classList.contains('leaflet-container'), shapes: el.querySelectorAll('path.leaflet-interactive').length, tabindex: el.getAttribute('tabindex') };
            });
            assert.deepEqual(made, { role: 'region', label: page.label, leaflet: true, shapes: 2, tabindex: '0' }, 'Leaflet keeps the role and the label of the container');
            const result = await tab.evaluate(() => window.axe.run('#legislature-map', { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'] } }));
            const faults = result.violations.map(v => `${v.id}: ${v.help} (${v.nodes.map(n => n.target.join(' ')).join('; ')})`);
            assert.deepEqual(faults, [], page.rel + ': axe finds no fault in the map region');
            assert.ok(result.passes.some(p => p.id === 'aria-allowed-role' || p.id === 'aria-valid-attr'), 'axe ran its ARIA rules on the region');
            // The region rule of the whole page: the map is a landmark with a name.
            const whole = await tab.evaluate(() => window.axe.run(document, { runOnly: ['landmark-unique', 'region', 'aria-allowed-role', 'scrollable-region-focusable'] }));
            assert.deepEqual(whole.violations.map(v => v.id), [], page.rel);
            // The name a screen reader gives the region.
            const named = await tab.evaluate(() => window.axe.run('#legislature-map', { runOnly: ['aria-allowed-role', 'aria-valid-attr', 'aria-valid-attr-value'] }));
            assert.deepEqual(named.violations.map(v => v.id), []);
            assert.equal(await tab.getByRole('region', { name: page.label, exact: true }).count(), 1, 'a screen reader finds one region with this name');
            await tab.close();
        }
    } finally {
        await browser.close();
    }
});

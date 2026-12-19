// node --test tests/js/remoteReachSweep.test.mjs
//
// THE REMOTE REACHES EVERY CONTROL: the sweep of the rest of the Community space (lane E1).
// tests/js/civicDevices.test.mjs holds the pages of Civic, Legislature, Judiciary, Elections,
// Executive and Organizations at zero. This file runs the same analyzer over the other pages the
// route map (lib/spaces.js) puts in the Community space, and the two district map pages that lane
// left out, and adds one rule of its own for maps. It runs no browser: every check is a rule over
// the template and the script text.
//
// THE CEILINGS ONLY GO DOWN. A page that adds a control the arrows cannot reach fails here.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { analyze } from './lib/civicDevices.mjs';

const ROOT = new URL('../../', import.meta.url);
const read = rel => readFileSync(new URL(rel, ROOT), 'utf8');
const walk = (rel, out = []) => {
    for (const e of readdirSync(new URL(rel + '/', ROOT), { withFileTypes: true })) {
        if (e.isDirectory()) walk(rel + '/' + e.name, out);
        else if (/\.(vue|js)$/.test(e.name)) out.push(rel + '/' + e.name);
    }
    return out;
};

/* The Community pages outside the six directories of the device lane. */
const DIRS = ['Jurisdictions', 'Proceedings', 'PublicFinance', 'Rooms', 'Social', 'Support', 'System', 'Tour'];
const MORE = ['Pages/Legislature/Districts.vue', 'Pages/Legislature/TypeBDistricts.vue', 'Pages/Error.vue', 'Pages/Launchpad.vue',
    'Pages/Economy/Units.vue', 'Pages/Economy/Stipend.vue', 'Pages/Economy/Help.vue', 'Pages/Economy/Treasury.vue',
    'Components/Legislature/ReadOnlyMapList.vue'];
const PAGES = [...DIRS.flatMap(d => walk('resources/js/Pages/' + d).filter(p => p.endsWith('.vue'))), ...MORE.map(p => 'resources/js/' + p)].sort();

/* What the arrows cannot reach: a control out of the focus order or hidden from it, a scrolling box
   with no stop, a click on an element that is not a control, a drag with no button, a dialog with no Back. */
const REACH = f => f.cls === 'remote_reach' || f.cls === 'drag_only' || (f.cls === 'pointer_only' && f.kind === 'click_not_a_control') || (f.cls === 'modal' && f.kind === 'no_escape');

/* WHAT IS LEFT. The rows of the two district editors: the list of maps, the district rows, the
   nested rows, the giant rows and the unassigned rows are clicked boxes, not buttons. They are in the
   editor panel, which shows in the desktop mode only (Components/Legislature/mapTools.js). A
   television gets the read-only list (ReadOnlyMapList), which is at zero. */
const LEFT = {
    'resources/js/Pages/Legislature/Districts.vue': 5,
    'resources/js/Pages/Legislature/TypeBDistricts.vue': 5,
};

test('the rest of the Community space: no control the arrows cannot reach, but the desktop editors', () => {
    assert.ok(PAGES.length > 40, 'the page list is read');
    const over = [];
    for (const rel of PAGES) {
        const faults = analyze(new Map([[rel, read(rel)]])).faults.filter(REACH);
        const ceiling = LEFT[rel] || 0;
        if (faults.length !== ceiling) over.push(`${rel}: ${faults.length} (ceiling ${ceiling})\n` + faults.map(f => `    ${f.line} ${f.kind} ${f.what}`).join('\n'));
    }
    assert.deepEqual(over, [], 'fix the page, or lower the ceiling when a count falls');
});

test('the editor rows that are left show in the desktop mode only', () => {
    for (const rel of Object.keys(LEFT)) {
        const src = read(rel);
        assert.match(src, /const hasEditors = computed\(\(\) => mapTools\.value\.editors\)/, rel);
        assert.match(src, /<ReadOnlyMapList class="lm-readonly-list"/, rel);
    }
    assert.match(read('resources/js/Components/Legislature/mapTools.js'), /export const EDITOR_MODES = \['desktop'\];/);
});

/* A MAP TAKES THE ARROWS. Leaflet's own keys hold the focus in the map. Every map either has the
   remote mode (lib/mapRemote.js) or has Leaflet's keys off, so its box is not a stop and its zoom
   buttons are reached. */
const MAPS_KEYS_OFF = {
    // The two residency maps: zoom by the buttons; the remote does not move them. Place is picked by search or by "use my location".
    'resources/js/Pages/Civic/Residency.vue': 2,
    // The small map of the setup steps: a picture with no controls.
    'resources/js/Components/Setup/MiniMap.vue': 1,
};

test('every map has the remote mode, or has no keys of its own', () => {
    const bad = [], off = {};
    for (const rel of walk('resources/js')) {
        const src = read(rel);
        const maps = [...src.matchAll(/\bL\.map\(/g)];
        if (!maps.length) continue;
        if (/attachMapRemote\(/.test(src)) continue;
        const keysOff = [...src.matchAll(/\bL\.map\([^)]*?\{[\s\S]*?\}\)/g)].filter(m => /keyboard:\s*false/.test(m[0])).length;
        if (keysOff === maps.length) off[rel] = keysOff; else bad.push(rel);
    }
    assert.deepEqual(bad, [], 'give the map attachMapRemote(map, mapRemoteWords(t))');
    assert.deepEqual(off, MAPS_KEYS_OFF, 'the maps the remote zooms and does not move');
});

// node --test tests/js/districtMoves.test.mjs
//
// THE LIST WAY TO CHANGE A DISTRICT MAP (work row W-0931): lib/districtMoves.js,
// Components/Legislature/DistrictListEditor.vue, Components/Legislature/mapTools.js,
// Pages/Legislature/Districts.vue. The server gate is pinned in tests/Feature/DistrictListMoveTest.php.
// Pins: a child place moves from one district to another with buttons and keys; the seat effect
// shows before the move; the move is the same act the desktop editor files; the list shows on a
// desktop, a tablet and a television.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { DEFAULT_LIMITS, editableDistricts, moveEffect, moveRequest, moveTargets, nextMoveIndex, seatsForShare } from '../../resources/js/lib/districtMoves.js';
import { EDITOR_MODES, LIST_EDITOR_MODES, mapToolsFor } from '../../resources/js/Components/Legislature/mapTools.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const place = (id, share) => ({ id, name: id.toUpperCase(), population: share * 1000, fractional_seats: share });
const districts = () => [
    { id: 'd1', name: 'North', seats: 7, members: [place('a', 3.2), place('b', 2.1), place('c', 1.9)] },   // 7.2
    { id: 'd2', name: 'South', seats: 6, members: [place('d', 3.4), place('e', 2.3)] },                     // 5.7
    { id: 'd3', name: 'East', seats: 5, members: [place('f', 5.1)] },                                       // one place
    { id: 'd4', name: 'Drawn', seats: 5, members: [] },                                                     // a drawn district: no place
];

test('the list holds the districts made of places, and a place can move to every other one', () => {
    assert.deepEqual(editableDistricts(districts()).map(d => d.id), ['d1', 'd2', 'd3']);
    assert.deepEqual(moveTargets(districts(), 'd1').map(d => d.id), ['d2', 'd3']);
    assert.deepEqual(editableDistricts(null), []);
});

test('the seat effect shows the seats of both districts now and after the move', () => {
    // B (2.1) moves from North (7.2) to South (5.7): North 5.1 gives 5 seats, South 7.8 gives 8 seats.
    const effect = moveEffect(districts(), 'b', 'd1', 'd2');
    assert.equal(effect.ok, true);
    assert.equal(effect.reason, null);
    assert.deepEqual(effect.from, { id: 'd1', name: 'North', seatsNow: 7, seatsAfter: 5, shareAfter: 5.1 });
    assert.deepEqual(effect.to, { id: 'd2', name: 'South', seatsNow: 6, seatsAfter: 8, shareAfter: 7.8 });
    // The rounding is to the nearest whole number, held between the floor and the ceiling of a district.
    assert.deepEqual([4.4, 5.49, 5.5, 8.6, 9.4, 2].map(v => seatsForShare(v)), [5, 5, 6, 9, 9, 5]);
    assert.equal(seatsForShare(2.6, { floor: 3, ceiling: 7 }), 3);
    assert.equal(seatsForShare(7.4, { floor: 3, ceiling: 7 }), 7);
    assert.deepEqual(DEFAULT_LIMITS, { floor: 5, ceiling: 9, giant_threshold: 9.5 });
});

test('a move the node would refuse is not offered, and the page says why', () => {
    // A (3.2) to South (5.7 + 3.2 = 8.9): allowed. D (3.4) to North (7.2 + 3.4 = 10.6): too large for one district.
    assert.equal(moveEffect(districts(), 'a', 'd1', 'd2').ok, true);
    const large = moveEffect(districts(), 'd', 'd2', 'd1');
    assert.deepEqual([large.ok, large.reason, large.to.shareAfter], [false, 'too-large', 10.6]);
    // The limit is the one of the legislature, given by the page.
    assert.equal(moveEffect(districts(), 'b', 'd1', 'd2', { floor: 3, ceiling: 7, giant_threshold: 7.5 }).reason, 'too-large');
    // The only place of a district stays: the move would leave a district with no place.
    const last = moveEffect(districts(), 'f', 'd3', 'd1', { floor: 5, ceiling: 20, giant_threshold: 20.5 });
    assert.deepEqual([last.ok, last.reason], [false, 'last-place']);
    // The same district, a place that is not in the district, and a district that is not there.
    assert.equal(moveEffect(districts(), 'a', 'd1', 'd1').reason, 'same');
    assert.equal(moveEffect(districts(), 'd', 'd1', 'd2').reason, 'unknown');
    assert.equal(moveEffect(districts(), 'a', 'd1', 'nope').reason, 'unknown');
});

test('a move is the same act the desktop editor files', async () => {
    const req = moveRequest('leg-1', 'd2', 'b', { labelScopeId: 'scope-1', mapId: 'map-1' });
    assert.deepEqual(req, { url: '/api/legislatures/leg-1/districts/d2/members', method: 'PATCH', body: { add: ['b'], remove: [], label_scope_id: 'scope-1', map_id: 'map-1' } });
    const page = await read('resources/js/Pages/Legislature/Districts.vue');
    // The desktop editor: the same address, the same method and the same fields.
    assert.match(page, /`\/api\/legislatures\/\$\{props\.legislature\.id\}\/districts\/\$\{districtId\}\/members`,\s*\{\s*method:\s*'PATCH'/);
    assert.match(page, /body:\s*JSON\.stringify\(\{ add, remove, label_scope_id: effectiveScopeId\.value, map_id: props\.active_map\?\.id \?\? null \}\)/);
    // The list editor of the page files moveRequest and then reads the districts again from the node.
    const move = page.slice(page.indexOf('async function moveByList('), page.indexOf('async function saveDistrictEdit('));
    assert.match(move, /moveRequest\(props\.legislature\.id, toId, placeId, \{ labelScopeId: effectiveScopeId\.value, mapId: props\.active_map\?\.id \?\? null \}\)/);
    assert.match(move, /fetch\(req\.url, \{\s*method:\s*req\.method,/);
    assert.match(move, /\.\.\.csrfHeaders\(\)/);
    assert.match(move, /if \(!resp\.ok\) \{ showStatus\('error', data\.error \?\? data\.message \?\? t\('c_personal\.dle_refused'\), 8000\); return \}/, 'a refusal of the node is shown and nothing changes');
    assert.match(move, /await reloadThenRepaint\(\)/);
    assert.match(move, /toSeats: data\.district\?\.seats/, 'the seats the node worked out are shown after the move');
    // The route of the act is behind the map editor gate.
    const routes = await read('routes/web.php');
    assert.match(routes, /Route::patch\('\/api\/legislatures\/\{legislature_id\}\/districts\/\{district_id\}\/members', \[LegislatureController::class, 'updateDistrictMembers'\]\)->name\('legislatures\.districts\.members'\)->middleware\('map\.editor'\);/);
});

test('the list editor shows on a desktop, a tablet and a television', async () => {
    assert.deepEqual(LIST_EDITOR_MODES, ['desktop', 'tablet', 'tv']);
    assert.deepEqual(['phone', 'tablet', 'desktop', 'tv', 'car'].filter(m => mapToolsFor(m).listEditor), ['tablet', 'desktop', 'tv']);
    assert.equal(mapToolsFor('watch').listEditor, false);
    assert.deepEqual(EDITOR_MODES, ['desktop'], 'the pointer editors stay on the desktop');
    const page = await read('resources/js/Pages/Legislature/Districts.vue');
    assert.match(page, /const hasListEditor = computed\(\(\) => mapTools\.value\.listEditor && props\.can_draw !== false\)/);
    // One mount in the editor panel of the desktop, one in the panel of every other mode.
    const mounts = page.match(/<details v-if="hasListEditor" class="lm-listedit[^"]*">\s*<summary class="lm-listedit-open">\{\{ t\('c_personal\.dle_title'\) \}\}<\/summary>\s*<DistrictListEditor [^>]*@move="moveByList" @show="showListDistrict" \/>/g);
    assert.equal(mounts?.length, 2);
    const desktop = page.indexOf('<aside v-if="hasEditors"'), other = page.indexOf('<aside v-else class="lm-readonly"'), map = page.indexOf('<div class="lm-mapwrap');
    const first = page.indexOf('<details v-if="hasListEditor"'), second = page.indexOf('<details v-if="hasListEditor"', first + 1);
    assert.ok(desktop < first && first < other, 'the first mount is in the desktop panel');
    assert.ok(other < second && second < map, 'the second mount is in the panel of a tablet and a television');
});

test('every step is a button, and the keys move between the buttons', async () => {
    const src = await read('resources/js/Components/Legislature/DistrictListEditor.vue');
    const template = src.slice(src.indexOf('<template>'), src.lastIndexOf('</template>'));
    // Four kinds of button: a place, a district that gets it, Save and Cancel. No clicked box and no drag.
    for (const cls of ['dle-place', 'dle-target', 'dle-confirm', 'dle-cancel']) {
        assert.match(template, new RegExp(`<button [^>]*class="dle-btn[^"]*${cls}"`), cls);
    }
    assert.equal((template.match(/@click=/g) || []).length, (template.match(/<button /g) || []).length, 'every click is on a button');
    assert.doesNotMatch(template, /draggable|@mousedown|@pointerdown|@dragstart|tabindex="-1"/);
    assert.match(template, /<button type="button" class="dle-btn dle-target" :aria-pressed="d\.id === targetId"/);
    // The seat effect is said to a screen reader when a district is chosen.
    assert.match(template, /<div v-if="effect && effect\.from" class="dle-effect" role="status" aria-live="polite">/);
    assert.match(template, /t\('c_personal\.dle_effect_line', \{ district: name\(effect\.from\), now: effect\.from\.seatsNow, count: effect\.from\.seatsNow, after: effect\.from\.seatsAfter \}\)/);
    assert.match(template, /t\('c_personal\.dle_effect_line', \{ district: name\(effect\.to\), now: effect\.to\.seatsNow, count: effect\.to\.seatsNow, after: effect\.to\.seatsAfter \}\)/);
    // Save shows only for a move that can be filed.
    assert.match(template, /<button v-if="effect && effect\.ok" type="button" class="dle-btn dle-btn--go dle-confirm"/);
    assert.match(src, /if \(!effect\.value\?\.ok \|\| props\.busy\) return;\s*emit\('move', \{ placeId: picked\.value\.placeId, fromId: picked\.value\.fromId, toId: targetId\.value \}\);/);
    // Keys: up, down, Home and End move between the buttons; Escape leaves a move that is not filed.
    assert.match(template, /<section ref="root" class="dle" [^>]*@keydown="onKeydown">/);
    assert.match(src, /if \(event\.key === 'Escape' && picked\.value\)/);
    assert.match(src, /nextMoveIndex\(at, event\.key, buttons\.length\)/);
    assert.deepEqual([nextMoveIndex(0, 'ArrowDown', 3), nextMoveIndex(2, 'ArrowDown', 3), nextMoveIndex(1, 'ArrowUp', 3), nextMoveIndex(0, 'ArrowUp', 3)], [1, 2, 0, 0]);
    assert.deepEqual([nextMoveIndex(1, 'Home', 3), nextMoveIndex(1, 'End', 3), nextMoveIndex(1, 'Enter', 3), nextMoveIndex(0, 'ArrowDown', 0)], [0, 2, 1, -1]);
    // Enter and Space press a button in every browser, and OK on a remote presses the focused button (lib/tvInput.js).
    const tv = await read('resources/js/lib/tvInput.js');
    assert.match(tv, /const HELD_BY_ENTER = 'a\[href\], button, summary';/);
    // Every word of the list is in the English catalogue.
    const en = JSON.parse(await read('resources/js/i18n/locales/en/c_personal.json'));
    for (const key of new Set([...src.matchAll(/c_personal\.(dle_[a-z_]+)/g)].map(m => m[1]))) assert.equal(typeof en[key], 'string', key);
});

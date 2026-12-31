import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { WORLD_VIEW, floorZoom, labelOn, labelsWithRoom, nameSpot, openingBounds } from '../../resources/js/lib/mapView.js';

const read = (f) => readFileSync(new URL('../../resources/js/' + f, import.meta.url), 'utf8');
const bounds = (w, e) => ({ isValid: () => true, getWest: () => w, getEast: () => e });

test('a map of the planet opens on the part where people live, any other place on its own shapes', () => {
    assert.equal(openingBounds(bounds(-180, 180)), WORLD_VIEW);
    const china = bounds(73, 135);
    assert.equal(openingBounds(china), china);
    assert.equal(openingBounds(null), null);
});

test('the farthest zoom fills the height, in half steps', () => {
    assert.equal(floorZoom(256), 0);
    assert.equal(floorZoom(512), 1);
    assert.equal(floorZoom(600), 1.5);
});

test('names are on where the map is only read, until the person chooses', () => {
    assert.equal(labelOn(null, true), true);
    assert.equal(labelOn(null, false), false);
    assert.equal(labelOn('0', true), false);
    assert.equal(labelOn('1', false), true);
});

test('of two names in one spot the larger place keeps its name', () => {
    const box = (left, top) => ({ left, top, right: left + 50, bottom: top + 10 });
    assert.deepEqual(labelsWithRoom([{ size: 1, box: box(0, 0) }, { size: 9, box: box(20, 5) }, { size: 1, box: box(200, 0) }]), [false, true, true]);
});

test('the arrow keys mark a row and only a press moves the zoom', () => {
    const list = read('Components/Legislature/ReadOnlyMapList.vue');
    assert.match(list, /@click="emit\('focus', row, true\)"/);
    assert.match(list, /emit\('focus', row, false\)/);
    // The hidden words of a row stay inside the list. Outside it they made the page 8000 pixels long, and the TV scrolled away from its header.
    assert.match(list, /\.mro-rows \{ position: relative;/);
});

test('a TV has the whole width for the boundary map; the places have their own page', () => {
    assert.match(read('Pages/Jurisdictions/Show.vue'), /v-if="mapTools\.readOnlyList && !mapTools\.arrowKeyList && hasChildren" class="jurisdiction-places"/);
});

test('the name of a place on both sides of the date line stands on its largest part', () => {
    const box = (w, s, e, n) => [[[w, s], [e, s], [e, n], [w, n], [w, s]]];
    assert.deepEqual(nameSpot({ type: 'MultiPolygon', coordinates: [box(-180, 51, -170, 53), box(-125, 25, -67, 49), box(172, 51, 180, 53)] }), [37, -96]);
    assert.deepEqual(nameSpot({ type: 'Polygon', coordinates: box(0, 0, 10, 10) }), [5, 5]);
    assert.equal(nameSpot(null), null);
});

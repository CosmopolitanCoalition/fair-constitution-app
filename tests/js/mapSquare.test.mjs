// node --experimental-vm-modules --test tests/js/mapSquare.test.mjs
//
// W-1116: the square of a tap is made in the browser (lib/mapSquare.js) with the sum of the server
// (App\Services\Atlas\MapSquare), and the guided map choice sends three whole numbers and no position.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { MIN_KM, squareAt, squareBeside, squareBounds } from '../../resources/js/lib/mapSquare.js';
import { bodyOf, draftOf, stepReady, stepsOf } from '../../resources/js/lib/mapChoice.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

test('the page and the server hold the same grid', () => {
    const php = read('app/Services/Atlas/MapSquare.php');
    assert.match(php, new RegExp(`MIN_KM = ${MIN_KM};`));
    assert.equal(php.match(/KM_PER_DEGREE = ([\d.]+)/)[1], read('resources/js/lib/mapSquare.js').match(/KM_PER_DEGREE = ([\d.]+)/)[1]);
    // MapSquareSharedTest reads the same file with the PHP class.
    for (const [lat, lng, km, row, col] of JSON.parse(read('tests/fixtures/map_squares.json'))) assert.deepEqual(squareAt(lat, lng, km), { km, row, col }, `${lat} ${lng} ${km}`);
});

test('a square holds its point, is wide enough, and its neighbours touch it', () => {
    for (const [lat, lng] of [[48.21, 16.37], [-33.9, 151.2], [0, 0], [69.6, 18.9], [-54.8, -68.3], [35.6, 179.999]]) {
        const s = squareAt(lat, lng);
        const b = squareBounds(s);
        assert.ok(b.south <= lat && lat <= b.north && b.west <= lng && lng <= b.east);
        assert.ok((b.north - b.south) * 110.574 >= MIN_KM);
        assert.ok((b.east - b.west) * 111.32 * Math.cos((Math.max(Math.abs(b.north), Math.abs(b.south)) * Math.PI) / 180) >= MIN_KM - 0.001);
        assert.equal(squareBeside(s, 'north').row, s.row + 1);
        assert.equal(squareBeside(s, 'south').row, s.row - 1);
        if (lng < 179) { assert.equal(squareBeside(s, 'east').col, s.col + 1); assert.equal(squareBeside(s, 'west').col, s.col - 1); }
        assert.deepEqual(squareBeside(s, 'up'), s);
    }
});

test('a flow asks only what its level needs, and nothing goes on without an answer', () => {
    assert.deepEqual(stepsOf('hidden'), ['level']);
    assert.deepEqual(stepsOf('counted'), ['level']);
    assert.deepEqual(stepsOf('square'), ['level', 'shape', 'audience', 'fields', 'preview']);
    const d = draftOf(null);
    assert.equal(d.level, 'hidden');
    assert.deepEqual(d.fields, []);
    d.level = 'area';
    assert.equal(stepReady('person', 'shape', d), false);
    d.place = { id: 'p1', name: 'Riverton' };
    assert.equal(stepReady('person', 'shape', d), true);
    d.audience = 'public';
    assert.equal(stepReady('person', 'audience', d), false, 'everybody needs the plain yes');
    assert.equal(stepReady('node', 'audience', d), true);
    d.confirm_public = true;
    assert.equal(stepReady('person', 'audience', d), true);
    d.audience = 'household';
    assert.equal(stepReady('person', 'audience', d), false, 'a group needs its name');
});

test('what is sent holds the square as three numbers and nothing that was not asked for', () => {
    const d = { ...draftOf(null), level: 'square', square: { km: 4, row: 1, col: 2, bounds: { south: 1 }, place: { id: 'x' } }, audience: 'signed_in', note: 'kept back' };
    assert.deepEqual(bodyOf('person', 'u1', d).square, { km: 4, row: 1, col: 2 });
    assert.equal(bodyOf('person', 'u1', d).note, null, 'an unticked note is not sent');
    assert.deepEqual(bodyOf('person', 'u1', { ...d, level: 'counted' }), { type: 'person', id: 'u1', level: 'counted' });
    assert.doesNotMatch(read('resources/js/Components/Map/MapChoiceFlow.vue'), /latlng|\.lat\b|geolocation/);
    // The clicked point ends in the one line that makes the square.
    assert.equal(read('resources/js/Components/Map/MapShape.vue').split('latlng').length - 1, 2);
});

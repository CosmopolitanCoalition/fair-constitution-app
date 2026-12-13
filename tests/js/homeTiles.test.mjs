// node --test tests/js/homeTiles.test.mjs
// Pin (W-0593): the one home page shows the registry tiles, and a television and a car show a short list.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DEVICE_MODES } from '../../resources/js/lib/deviceMode.js';
import { HOME_SHORT_LISTS, homeLargeTiles, homeShowsCommunity, homeTilesFor } from '../../resources/js/lib/homeTiles.js';
import { WORKSPACE_TILES, pageById } from '../../resources/js/registry/surfaces.js';

test('a phone, a tablet and a desktop show every registry tile', () => {
    for (const mode of ['phone', 'tablet', 'desktop']) {
        assert.deepEqual(homeTilesFor(mode, WORKSPACE_TILES).map((t) => t.id), WORKSPACE_TILES.map((t) => t.id));
        assert.equal(homeLargeTiles(mode), false);
        assert.equal(homeShowsCommunity(mode), true);
    }
});

test('a television and a car show a short list of large tiles, all from the registry', () => {
    for (const mode of ['tv', 'car']) {
        const tiles = homeTilesFor(mode, WORKSPACE_TILES);
        assert.deepEqual(tiles.map((t) => t.id), HOME_SHORT_LISTS[mode]);
        assert.ok(tiles.length <= 6);
        for (const tile of tiles) assert.equal(tile.href, pageById(tile.id).href);
        assert.equal(homeLargeTiles(mode), true);
    }
    assert.equal(homeShowsCommunity('tv'), true);
    assert.equal(homeShowsCommunity('car'), false);
    // Every short list is for a mode that exists.
    for (const mode of Object.keys(HOME_SHORT_LISTS)) assert.ok(DEVICE_MODES.includes(mode));
});

test('a tile of a kit that is off is left out', () => {
    const tiles = [{ id: 'a', href: '/household/files' }, { id: 'b', href: '/workspace/tasks' }];
    assert.deepEqual(homeTilesFor('desktop', tiles, ['/household']).map((t) => t.id), ['b']);
});

test('the short lists hold ids only, and the home page reads the registry', () => {
    assert.doesNotMatch(readFileSync(new URL('../../resources/js/lib/homeTiles.js', import.meta.url), 'utf8'), /['"`]\/[a-z]/);
    const page = readFileSync(new URL('../../resources/js/Pages/Personal/Home.vue', import.meta.url), 'utf8');
    assert.match(page, /WORKSPACE_TILES/);
    assert.match(page, /data-home-slot="continue"/);
    assert.match(page, /nextPollDelay/);
});

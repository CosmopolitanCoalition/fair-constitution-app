// node --experimental-vm-modules --test tests/js/roomBroadcastControls.test.mjs
//
// W-0542: a person in a live room starts and stops a broadcast of the room and the shared screen,
// in a wide or a tall picture, with scene and sound-off controls. These pins hold the picture math
// for the shared screen in both shapes and the controls of the panel. The server side (start, stop,
// the wide and tall sizes) is pinned in tests/Feature/RoomBroadcastTest.php.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { broadcast, refusalIsNews, tiles } from '../../resources/js/lib/roomBroadcast.js';

const root = new URL('../../resources/js/', import.meta.url);
const inside = (b, W, H) => b.x >= 0 && b.y >= 0 && b.x + b.w <= W && b.y + b.h <= H && b.w > 0 && b.h > 0;

test('a shared screen is the large tile, with the people in a strip, in a wide and in a tall picture', () => {
    for (const [W, H] of [[1280, 720], [720, 1280]]) {
        const boxes = tiles(4, W, H, 'grid', true);
        assert.equal(boxes.length, 4);
        for (const b of boxes) assert.ok(inside(b, W, H), `${W}x${H}`);
        const [big, ...strip] = boxes;
        for (const s of strip) assert.ok(big.w * big.h > s.w * s.h * 4, `${W}x${H}: the screen is large`);
        // Wide: the strip runs along the bottom. Tall: along the top.
        if (W > H) assert.ok(strip.every((s) => s.y > big.y + big.h - 1));
        else assert.ok(strip.every((s) => s.y + s.h <= big.y));
    }
    // With no shared screen, the grid gives everyone the same size.
    const grid = tiles(4, 1280, 720, 'grid', false);
    assert.equal(new Set(grid.map((b) => `${b.w}x${b.h}`)).size, 1);
});

test('the broadcast state starts idle with the sound on', () => {
    assert.equal(broadcast.phase, 'idle');
    assert.equal(broadcast.muted, false);
});

test('the shared screen and its sound go into the broadcast, and sound off silences the mix only', async () => {
    const engine = await readFile(new URL('lib/roomBroadcast.js', root), 'utf8');
    assert.match(engine, /p\.screenAudioTrack/);
    assert.match(engine, /people\.find\(\(p\) => p\.screenTrack\)/);
    assert.match(engine, /mix\.gain\.value = broadcast\.muted \? 0 : 1/);
    assert.match(engine, /export async function stopBroadcast\(/);
});

test('the panel has start, stop, the two shapes, the scene and picture choice and sound off', async () => {
    const panel = await readFile(new URL('Components/Civic/Room/BroadcastPanel.vue', root), 'utf8');
    assert.match(panel, /startBroadcast\(\{[\s\S]*framing: framing\.value/);
    assert.match(panel, /@click="stop"/);
    assert.match(panel, /type="radio" value="landscape"/);
    assert.match(panel, /type="radio" value="portrait"/);
    assert.match(panel, /v-model="broadcast\.layout"/);
    assert.match(panel, /<option value="screen">/);
    assert.match(panel, /v-model="broadcast\.muted" type="checkbox"/);
    assert.match(panel, /<BroadcastScenes\b/);
    assert.doesNotMatch(panel, /type="password"/);
});

// W-0545 (box display, 2026-12-20): after the person's own Stop a piece that was on its way is refused by the box.
// The page showed "The broadcast was ended." as a fault. It is news only while the page still sends that broadcast.
test('a refused late piece after the own Stop is no notice', async () => {
    assert.equal(refusalIsNews(null, 'b1'), false, 'the page stopped: no notice');
    assert.equal(refusalIsNews({ id: 'b2' }, 'b1'), false, 'the page sends another broadcast now');
    assert.equal(refusalIsNews({ id: 'b1' }, 'b1'), true, 'another person or the box ended it');
    const lib = await readFile(new URL('lib/roomBroadcast.js', root), 'utf8');
    assert.match(lib, /if \(refusalIsNews\(run, info\.id\)\) \{ broadcast\.error = 'The broadcast was ended\.'/);
});

// W-0545: a refusal by the host holds. The panel says so to the person, and gives the host the way back.
test('the panel shows a refusal, closes the start and lets the host allow the person again', async () => {
    const panel = await readFile(new URL('Components/Civic/Room/BroadcastPanel.vue', root), 'utf8');
    assert.match(panel, /const canStart = computed\(\(\) => [^\n]*!refused\.value/);
    assert.match(panel, /<p v-if="refused"[^>]*role="status">\{\{ t\('c_personal\.coh_refused'\) \}\}/);
    assert.match(panel, /v-if="open && ready && !refused"/);
    assert.match(panel, /<Btn v-if="b\.can_end"[^>]*@click="endOther\(b\)"/);
    assert.match(panel, /<li v-for="r in refusals"[\s\S]*@click="allow\(r\)"/);
    const lib = await readFile(new URL('lib/roomBroadcast.js', root), 'utf8');
    assert.match(lib, /allowBroadcast = \(refusalId\) => post\(`\/broadcasts\/refusals\/\$\{refusalId\}`, null, true, 'DELETE'\)/);
});

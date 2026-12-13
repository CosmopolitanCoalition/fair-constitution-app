// node --experimental-vm-modules --test tests/js/broadcastScenes.test.mjs
//
// Scenes for a room broadcast (lib/broadcastScenes.js). Pins for the layout math and the scene
// rules: every box stays inside the picture, the strips and the overlay picture do not cover each
// other, and a scene from storage is cleaned to the limits the server also keeps.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    arrangement, CORNERS, defaultScenes, LAYOUTS, SIZES, fitText, insetBoxes, MAX_SCENES, newSceneId, normalizeScene, normalizeScenes, pictureBox, stripBoxes,
} from '../../resources/js/lib/broadcastScenes.js';

const FRAMES = [[1280, 720], [1920, 1080], [720, 1280], [1080, 1920]];
const inside = (b, W, H) => b.x >= 0 && b.y >= 0 && b.x + b.w <= W && b.y + b.h <= H && b.w > 0 && b.h > 0;
const overlap = (a, b) => a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;

test('a scene from storage is cleaned to the known fields and limits', () => {
    const s = normalizeScene({ id: 'Bad Id!', name: '  ', layout: 'spiral', title: 'x'.repeat(200), lower_name: ' Ann \n Lee ', picture: 'yes', picture_corner: 'middle', picture_size: 'huge', extra: 1 }, 'scene-4');
    assert.deepEqual(s, { id: 'scene-4', name: 'scene-4', layout: 'grid', title: 'x'.repeat(80), lower_name: 'Ann Lee', lower_note: '', picture: false, picture_corner: 'top_right', picture_size: 'small' });
    assert.equal(normalizeScene({ id: 'a-1', name: 'Talk', layout: 'screen', picture: true, picture_corner: 'bottom_left', picture_size: 'large' }).layout, 'screen');
});

test('a list of scenes holds at most the cap and no id twice', () => {
    const many = Array.from({ length: 12 }, () => ({ id: 'same', name: 'S' }));
    const out = normalizeScenes(many);
    assert.equal(out.length, MAX_SCENES);
    assert.equal(new Set(out.map((s) => s.id)).size, MAX_SCENES);
    assert.deepEqual(normalizeScenes(null), []);
    assert.equal(newSceneId(['scene-1', 'scene-2', 'scene-4']), 'scene-3');
});

test('the starting scenes are speaker, grid and screen share, with the given names', () => {
    const d = defaultScenes({ speaker: 'A', grid: 'B', screen: 'C' });
    assert.deepEqual(d.map((s) => [s.id, s.name, s.layout]), [['scene-1', 'A', 'speaker'], ['scene-2', 'B', 'grid'], ['scene-3', 'C', 'screen']]);
});

test('the screen layout needs a shared screen, else the speaker is large', () => {
    assert.equal(arrangement('screen', true), 'inset');
    assert.equal(arrangement('screen', false), 'speaker');
    assert.equal(arrangement('speaker', true), 'speaker');
    assert.equal(arrangement('grid', false), 'grid');
    assert.equal(arrangement('unknown', false), 'grid');
});

test('the inset arrangement is the whole area and a corner box at the bottom right', () => {
    for (const [W, H] of FRAMES) {
        const [full, box] = insetBoxes(W, H);
        assert.deepEqual(full, { x: 0, y: 0, w: W, h: H });
        assert.ok(inside(box, W, H), `${W}x${H}`);
        assert.ok(box.x > W / 2 && box.y > H / 2);
        assert.ok(box.w * box.h < W * H * 0.2);
    }
    const [, wide] = insetBoxes(1280, 720);
    assert.ok(Math.abs(wide.w / wide.h - 16 / 9) < 0.02);
});

test('the strips appear only with text, stay in the picture and do not meet the corner box', () => {
    for (const [W, H] of FRAMES) {
        assert.deepEqual(stripBoxes(normalizeScene({}), W, H), { title: null, lower: null });
        const one = stripBoxes(normalizeScene({ lower_name: 'Ann' }), W, H);
        const two = stripBoxes(normalizeScene({ title: 'Town hall', lower_name: 'Ann', lower_note: 'Chair' }), W, H);
        assert.equal(one.title, null);
        assert.ok(two.lower.h > one.lower.h, 'a second line makes the name strip taller');
        assert.deepEqual([two.title.x, two.title.y, two.title.w], [0, 0, W]);
        for (const b of [one.lower, two.lower, two.title]) assert.ok(inside(b, W, H), `${W}x${H}`);
        assert.ok(!overlap(two.title, two.lower));
        // The people are drawn under the title strip, so the corner box is placed in the rest of the picture.
        const corner = insetBoxes(W, H - two.title.h)[1];
        assert.ok(!overlap(two.lower, { ...corner, y: corner.y + two.title.h }), `${W}x${H}`);
    }
});

test('the overlay picture keeps its shape, stays in the picture and clear of the strips', () => {
    const base = { title: 'Town hall', lower_name: 'Ann', lower_note: 'Chair', picture: true };
    for (const [W, H] of FRAMES) {
        for (const picture_corner of ['top_left', 'top_right', 'bottom_left', 'bottom_right']) {
            for (const picture_size of ['small', 'medium', 'large']) {
                for (const [iw, ih] of [[400, 100], [100, 400], [300, 300]]) {
                    const scene = normalizeScene({ ...base, picture_corner, picture_size });
                    const b = pictureBox(scene, W, H, iw, ih, true);
                    const tag = `${W}x${H} ${picture_corner} ${picture_size} ${iw}x${ih}`;
                    assert.ok(inside(b, W, H), tag);
                    assert.ok(Math.abs(b.w / b.h / (iw / ih) - 1) < 0.05, tag);
                    const { title, lower } = stripBoxes(scene, W, H);
                    assert.ok(!overlap(b, title), tag);
                    assert.ok(!overlap(b, lower), tag);
                    const corner = insetBoxes(W, H - title.h)[1];
                    assert.ok(!overlap(b, { ...corner, y: corner.y + title.h }), tag);
                }
            }
        }
    }
    const big = pictureBox(normalizeScene({ picture: true, picture_size: 'large' }), 1280, 720, 400, 100);
    const small = pictureBox(normalizeScene({ picture: true, picture_size: 'small' }), 1280, 720, 400, 100);
    assert.ok(big.w > small.w);
    assert.equal(pictureBox(normalizeScene({ picture: false }), 1280, 720, 400, 100), null);
    assert.equal(pictureBox(normalizeScene({ picture: true }), 1280, 720, 0, 0), null);
});

test('text that is too wide is cut and ends in three dots', () => {
    const measure = (s) => s.length * 10;
    assert.equal(fitText('Short', 100, measure), 'Short');
    const cut = fitText('A very long name for a strip', 100, measure);
    assert.ok(cut.endsWith('…') && measure(cut) <= 100, cut);
    assert.equal(fitText('Anything', 5, measure), '');
});

test('the broadcast draws with the scene module and the panel carries the scene controls', async () => {
    const root = new URL('../../resources/js/', import.meta.url);
    const engine = await readFile(new URL('lib/roomBroadcast.js', root), 'utf8');
    for (const name of ['arrangement', 'insetBoxes', 'stripBoxes', 'pictureBox', 'fitText']) assert.match(engine, new RegExp(`\\b${name}\\(`), name);
    assert.match(engine, /export function applyScene\(/);
    const panel = await readFile(new URL('Components/Civic/Room/BroadcastPanel.vue', root), 'utf8');
    assert.match(panel, /<BroadcastScenes\b/);
    const scenes = await readFile(new URL('Components/Civic/Room/BroadcastScenes.vue', root), 'utf8');
    assert.doesNotMatch(scenes, /type="password"/);
    const keys = JSON.parse(await readFile(new URL('i18n/locales/en/c_personal.json', root), 'utf8'));
    const used = [...scenes.matchAll(/tx\('([a-z_]+)'[,)]/g)].map((m) => m[1]);
    assert.ok(used.length > 20);
    // The layout, corner and size names are built from the lists in the scene module.
    for (const key of [...used, ...LAYOUTS.map((l) => `layout_${l}`), ...CORNERS.map((c) => `corner_${c}`), ...SIZES.map((z) => `size_${z}`)]) assert.ok(keys[`bsc_${key}`], `c_personal.bsc_${key}`);
});

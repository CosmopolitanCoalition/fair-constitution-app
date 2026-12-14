// node --test tests/js/districtShapes.test.mjs
//
// DISTRICT SHAPES (lib/districtShapes.js, W-0670). The districts map page reads a parent's child
// shapes page by page and stops when the server names no next page. A bad answer never loops.
import assert from 'node:assert/strict';
import test from 'node:test';
import { fetchShapePages, shapePageUrl, shapeCanvasRenderer } from '../../resources/js/lib/districtShapes.js';

const PARENT = '11111111-2222-3333-4444-555555555555';

test('the page address names the parent, the zoom and the page', () => {
    assert.equal(shapePageUrl(PARENT, 6, 2), `/api/district-shapes?parent=${PARENT}&zoom=6&page=2`);
});

test('every page is read in order and joined into one collection', async () => {
    const asked = [];
    const pages = {
        0: { features: [{ id: 'a' }, { id: 'b' }], next_page: 1 },
        1: { features: [{ id: 'c' }], next_page: 2 },
        2: { features: [], next_page: null },
    };
    const progress = [];
    const fc = await fetchShapePages(PARENT, 5, {
        fetchPage: async (url) => {
            asked.push(url);
            return pages[Number(new URL(url, 'http://x').searchParams.get('page'))];
        },
        onPage: (n) => progress.push(n),
    });
    assert.equal(fc.type, 'FeatureCollection');
    assert.deepEqual(fc.features.map((f) => f.id), ['a', 'b', 'c']);
    assert.equal(asked.length, 3);
    assert.deepEqual(progress, [2, 3, 3]);
});

test('a next page that does not move forward ends the read', async () => {
    let calls = 0;
    const fc = await fetchShapePages(PARENT, 5, {
        fetchPage: async () => {
            calls++;
            return { features: [{ id: 'x' }], next_page: 0 };
        },
    });
    assert.equal(calls, 1);
    assert.equal(fc.features.length, 1);
});

test('the page cap bounds the number of requests', async () => {
    let calls = 0;
    await fetchShapePages(PARENT, 5, {
        maxPages: 3,
        fetchPage: async (url) => {
            calls++;
            const page = Number(new URL(url, 'http://x').searchParams.get('page'));
            return { features: [], next_page: page + 1 };
        },
    });
    assert.equal(calls, 3);
});

test('a failed page rejects, so the caller can fall back', async () => {
    await assert.rejects(fetchShapePages(PARENT, 5, { fetchPage: async () => { throw new Error('HTTP 500'); } }));
});

test('the shapes draw on one canvas renderer', () => {
    const made = [];
    const L = { canvas: (opts) => { made.push(opts); return { kind: 'canvas' }; } };
    assert.deepEqual(shapeCanvasRenderer(L), { kind: 'canvas' });
    assert.equal(made.length, 1);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { BOX, layout, lines } from '../../resources/js/lib/networkMap.js';

const node = (id, state, children = []) => ({ id, name: id, kind: 'other', state, children });

test('the picture puts a device over the devices under it, and no two boxes touch (W-0739)', () => {
    const map = layout([node('gw', 'online', [node('sw', 'online', [node('a', 'online'), node('b', 'offline'), node('c', 'online')])]), node('alone', 'unknown')]);
    assert.equal(map.boxes.length, 6);
    assert.equal(map.links.length, 4);
    const at = Object.fromEntries(map.boxes.map(b => [b.id, b]));
    assert.equal(at.sw.cx, at.b.cx);
    assert.equal(at.gw.cx, at.sw.cx);
    assert.ok(at.gw.y < at.sw.y && at.sw.y < at.a.y);
    for (const p of map.boxes) {
        assert.ok(p.x >= 0 && p.x + BOX.w <= map.width && p.y + BOX.h <= map.height);
        for (const q of map.boxes) {
            if (p !== q) assert.ok(p.y !== q.y || Math.abs(p.cx - q.cx) >= BOX.w + BOX.gapX, `${p.id} and ${q.id}`);
        }
    }
    assert.equal(map.links.find(l => l.id === 'sw-b').state, 'offline');
});

test('an empty tree draws nothing', () => {
    assert.deepEqual(layout([]), { width: 0, height: 0, boxes: [], links: [] });
    assert.deepEqual(layout(undefined).boxes, []);
});

test('a name takes at most two lines and no line is too long', () => {
    assert.deepEqual(lines('Hall access point'), ['Hall access point']);
    assert.deepEqual(lines('Kitchen and garden access point'), ['Kitchen and garden', 'access point']);
    for (const name of ['x'.repeat(90), 'one two three four five six seven eight nine ten eleven', '']) {
        const got = lines(name);
        assert.ok(got.length <= 2 && got.every(l => l.length <= 20), JSON.stringify(got));
    }
    assert.match(lines('one two three four five six seven eight nine ten')[1], /…$/);
});

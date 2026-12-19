// node --test tests/js/remoteFocus.test.mjs
//
// LEFT AND RIGHT NEVER MOVE DOWN A ROW (lane E1, the operator's report from a TV with a remote).
// The one owner of the arrow keys is pickInDirection in lib/tvInput.js. Pins: a sideways press
// takes only a control in line or a control of a part of the page that stands beside the focused
// one, the focus stays when there is none, every control of each layout is still reached by the
// arrows, and the paired display (lib/remoteKeys.js) uses the same owner.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { pickInDirection, unreachedByArrows } from '../../resources/js/lib/tvInput.js';
import { remoteKeys } from '../../resources/js/lib/remoteKeys.js';

const box = (left, top, width = 100, height = 40) => ({ left, top, right: left + width, bottom: top + height });
const pick = (set, from, dir, regions = null) => {
    const keys = Object.keys(set).filter(k => k !== from);
    const at = pickInDirection(set[from], keys.map(k => set[k]), dir, regions ? keys.map(k => regions[k] ?? null) : null);
    return at < 0 ? null : keys[at];
};

test('a row above a list: right from the row does not go down to a button of the list', () => {
    // Two tabs at the left of a row. Under them a list, each line with an Open button at the right end.
    const page = {
        tabA: box(40, 100), tabB: box(160, 100),
        row1: box(40, 200, 600), open1: box(1500, 200),
        row2: box(40, 260, 600), open2: box(1500, 260),
    };
    assert.equal(pick(page, 'tabA', 'right'), 'tabB');
    assert.equal(pick(page, 'tabB', 'right'), null, 'the focus stays: no control is in line to the right');
    assert.equal(pick(page, 'tabB', 'left'), 'tabA');
    assert.equal(pick(page, 'tabA', 'left'), null);
    assert.equal(pick(page, 'row1', 'right'), 'open1');
    assert.equal(pick(page, 'open2', 'left'), 'row2');
    assert.equal(pick(page, 'tabB', 'down'), 'row1', 'down still goes to the list');
    assert.deepEqual(unreachedByArrows(Object.values(page)), []);
});

test('a grid with a short last row: right from the last card stays, left from the first card of a row stays', () => {
    const grid = {
        c1: box(40, 100, 300, 200), c2: box(380, 100, 300, 200), c3: box(720, 100, 300, 200),
        c4: box(40, 340, 300, 200),
        more: box(900, 600),
    };
    assert.equal(pick(grid, 'c4', 'right'), null, 'not up to c2, not down to the button under the grid');
    assert.equal(pick(grid, 'c3', 'right'), null);
    assert.equal(pick(grid, 'c4', 'left'), null);
    assert.equal(pick(grid, 'c1', 'right'), 'c2');
    assert.equal(pick(grid, 'c3', 'down'), 'more');
    assert.equal(pick(grid, 'c1', 'down'), 'c4');
    assert.deepEqual(unreachedByArrows(Object.values(grid)), []);
});

test('a sidebar beside the content: left reaches the sidebar from a control that is not in line with any link of it', () => {
    const side = box(0, 80, 240, 900);
    const page = {
        nav1: box(20, 100, 200), nav2: box(20, 150, 200), nav3: box(20, 200, 200),
        head: box(300, 100), item: box(300, 700, 400), foot: box(300, 900),
    };
    const parts = { nav1: side, nav2: side, nav3: side };
    // Without the part the low control has nothing to its left: it never falls up or down a row.
    assert.equal(pick(page, 'item', 'left'), null);
    // The sidebar stands beside the control, so left goes to the nearest link of it.
    assert.equal(pick(page, 'item', 'left', parts), 'nav3');
    assert.equal(pick(page, 'head', 'left', parts), 'nav1', 'a link in line wins over a nearer link of the part');
    // A part that is under the focused control is not beside it.
    const under = box(0, 760, 1900, 300);
    assert.equal(pick({ a: box(40, 100), b: box(900, 800) }, 'a', 'right', { b: under }), null);
    // A part that holds the middle of the focused control is not beside it.
    assert.equal(pick({ a: box(40, 100), b: box(900, 800) }, 'a', 'right', { b: box(0, 0, 1900, 1000) }), null);
    assert.deepEqual(unreachedByArrows(Object.values(page)), []);
});

test('a press sideways never picks a control with no overlap on the up and down axis', () => {
    // Many made-up layouts: whatever the pick, it is in line with the focused control.
    let seed = 7;
    const rnd = n => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed % n; };
    for (let round = 0; round < 200; round++) {
        const boxes = Array.from({ length: 12 }, () => box(rnd(1800), rnd(1000), 40 + rnd(300), 30 + rnd(120)));
        const from = boxes[0], rest = boxes.slice(1);
        for (const dir of ['left', 'right']) {
            const at = pickInDirection(from, rest, dir);
            if (at < 0) continue;
            const c = rest[at];
            assert.ok(Math.min(c.bottom, from.bottom) - Math.max(c.top, from.top) > 0, `round ${round} ${dir}`);
            assert.ok(dir === 'right' ? (c.left + c.right) / 2 > (from.left + from.right) / 2 : (c.left + c.right) / 2 < (from.left + from.right) / 2);
        }
    }
});

test('the paired display uses the same owner', async () => {
    const src = await readFile(new URL('../../resources/js/lib/remoteKeys.js', import.meta.url), 'utf8');
    assert.match(src, /import \{ tvKeydown \} from '\.\/tvInput\.js'/);
    assert.doesNotMatch(src, /getBoundingClientRect/, 'no second spatial pick');
    const made = (name, rect) => ({
        name, tagName: 'BUTTON', type: 'button', disabled: false, focused: false,
        getAttribute: () => null, closest: () => null, getBoundingClientRect: () => rect,
        focus() { this.focused = true; }, scrollIntoView() {},
    });
    const a = made('a', box(40, 100)), low = made('low', box(1500, 400));
    const doc = { body: {}, documentElement: {}, activeElement: a, querySelector: () => null, querySelectorAll: sel => (sel.startsWith('a[href]') ? [a, low] : []) };
    const win = { innerWidth: 1920, innerHeight: 1080, getComputedStyle: () => ({ visibility: 'visible', display: 'block' }), location: { pathname: '/x' } };
    let taken = 0;
    assert.equal(remoteKeys({ key: 'ArrowRight', preventDefault() { taken++; } }, doc, win), null);
    assert.equal(low.focused, false, 'right does not move down');
    assert.equal(remoteKeys({ key: 'ArrowDown', preventDefault() { taken++; } }, doc, win), 'move');
    assert.equal(low.focused, true);
    assert.equal(taken, 1);
});

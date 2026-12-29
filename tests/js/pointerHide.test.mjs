// node --test tests/js/pointerHide.test.mjs
//
// THE POINTER AND THE REMOTE (lib/pointerHide.js). Pins: a remote key hides the pointer, a press or
// a real move shows it again, a move event of a scrolled page does not, and TV mode is not asked for.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { hidesPointer, pointerMoved, startPointerHide } from '../../resources/js/lib/pointerHide.js';

const read = (p) => readFile(new URL(`../../${p}`, import.meta.url), 'utf8');

function page() {
    const attrs = {}, on = {};
    const win = {
        document: { documentElement: {
            setAttribute(k, v) { attrs[k] = v; },
            removeAttribute(k) { delete attrs[k]; },
        } },
        addEventListener(name, fn) { (on[name] ??= []).push(fn); },
        removeEventListener(name, fn) { on[name] = (on[name] || []).filter((f) => f !== fn); },
    };
    const send = (name, e) => (on[name] || []).forEach((fn) => fn(e));
    return { attrs, on, win, send };
}

test('the arrows, OK and every Back key hide the pointer, a letter does not', () => {
    for (const key of ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Enter', 'Escape', 'BrowserBack', 'GoBack']) {
        assert.equal(hidesPointer({ key }), true, key);
    }
    assert.equal(hidesPointer({ key: 'Unidentified', keyCode: 461 }), true);
    assert.equal(hidesPointer({ key: 'Unidentified', keyCode: 10009 }), true);
    for (const key of ['a', ' ', 'Tab', 'Shift']) assert.equal(hidesPointer({ key }), false, key);
    assert.equal(hidesPointer(null), false);
});

test('a move counts only when the place on the screen changed', () => {
    assert.equal(pointerMoved({ x: 10, y: 10 }, { screenX: 10, screenY: 10, movementX: 5 }), false);
    assert.equal(pointerMoved({ x: 10, y: 10 }, { screenX: 11, screenY: 10 }), true);
    assert.equal(pointerMoved({ x: 10, y: 10 }, { screenX: 10, screenY: 9 }), true);
    assert.equal(pointerMoved(null, { screenX: 10, screenY: 10, movementX: 0, movementY: 0 }), false);
    assert.equal(pointerMoved(null, { screenX: 10, screenY: 10, movementX: 1, movementY: 0 }), true);
});

test('a key hides it, a scroll under it keeps it hidden, a move or a press shows it', () => {
    const { attrs, on, win, send } = page();
    const stop = startPointerHide(win);
    assert.equal(startPointerHide(win), stop, 'a second start adds nothing');
    assert.equal(on.keydown.length, 1);

    send('keydown', { key: 'ArrowDown' });
    assert.equal(attrs['data-pointer'], 'hidden');
    send('pointermove', { screenX: 400, screenY: 300, movementX: 0, movementY: 0 });
    assert.equal(attrs['data-pointer'], 'hidden', 'the page scrolled under the pointer');
    send('pointermove', { screenX: 402, screenY: 300 });
    assert.equal(attrs['data-pointer'], undefined);

    send('keydown', { key: 'Enter' });
    send('pointermove', { screenX: 402, screenY: 300 });
    assert.equal(attrs['data-pointer'], 'hidden');
    send('pointerdown', { screenX: 402, screenY: 300 });
    assert.equal(attrs['data-pointer'], undefined);

    send('keydown', { key: 'GoBack' });
    stop();
    assert.equal(attrs['data-pointer'], undefined, 'stopping shows the pointer');
    assert.equal(on.keydown.length + on.pointermove.length + on.pointerdown.length, 0);
});

test('with no page nothing is started', () => {
    assert.doesNotThrow(() => startPointerHide(undefined)());
});

test('it starts with the appearance, asks for no device mode, and the style sheet hides the pointer', async () => {
    const boot = await read('resources/js/composables/useAppearance.js');
    assert.match(boot, /startTvFocus\(\);\s+startPointerHide\(\);/);
    assert.doesNotMatch(await read('resources/js/lib/pointerHide.js'), /import |dataset|matchMedia/);
    assert.match(await read('resources/css/cga/appearance.css'),
        /:root\[data-pointer='hidden'\], :root\[data-pointer='hidden'\] \* \{ cursor: none !important; \}/);
});

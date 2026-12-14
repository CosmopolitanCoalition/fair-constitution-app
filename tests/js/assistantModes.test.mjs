// node --test tests/js/assistantModes.test.mjs
//
// ASSISTANT MODES, THE SCREEN SIDE (lib/assistantModes.js, lane assistant-modes, W-0733). A display
// applies each mode change once and never on its first load, opens only a page of this node,
// types dictated words into the focused field, and reads Alt and a digit as a mode pick.
import assert from 'node:assert/strict';
import test from 'node:test';
import { modeForKey, pageFor, takeChange, typeIntoFocus } from '../../resources/js/lib/assistantModes.js';

function memory() {
    const kept = new Map();
    return { getItem: k => (kept.has(k) ? kept.get(k) : null), setItem: (k, v) => kept.set(k, String(v)) };
}

test('a change is applied once, and the first answer after a load is only remembered', () => {
    const store = memory();
    assert.equal(takeChange({ change_id: 'a' }, store), false);
    assert.equal(takeChange({ change_id: 'a' }, store), false);
    assert.equal(takeChange({ change_id: 'b' }, store), true);
    assert.equal(takeChange({ change_id: 'b' }, store), false);
    assert.equal(takeChange({ change_id: null }, store), false);
    assert.equal(takeChange(null, store), false);
});

test('a mode opens only a page of this node, and stays when that page is in front', () => {
    assert.equal(pageFor({ layout: { open: '/node/health' } }, '/workspace'), '/node/health');
    assert.equal(pageFor({ layout: { open: '/node/health' } }, '/node/health?x=1'), null);
    assert.equal(pageFor({ layout: { open: '//other.example/x' } }, '/workspace'), null);
    assert.equal(pageFor({ layout: { open: 'https://other.example/' } }, '/workspace'), null);
    assert.equal(pageFor({ layout: { open: null } }, '/workspace'), null);
});

test('dictated words go into the focused field, with a space between', () => {
    let fired = 0;
    const field = {
        tagName: 'TEXTAREA', value: 'Dear Ann', selectionStart: 8, selectionEnd: 8,
        setRangeText(text, start, end) { this.value = this.value.slice(0, start) + text + this.value.slice(end); },
        dispatchEvent() { fired++; },
    };
    assert.equal(typeIntoFocus('see you soon', { activeElement: field }), true);
    assert.equal(field.value, 'Dear Ann see you soon');
    assert.equal(fired, 1);
    assert.equal(typeIntoFocus('words', { activeElement: { tagName: 'BUTTON' } }), false);
    assert.equal(typeIntoFocus('words', { activeElement: null }), false);
    const password = { tagName: 'INPUT', type: 'checkbox', value: '' };
    assert.equal(typeIntoFocus('words', { activeElement: password }), false);
});

test('Alt and a digit picks a mode, Alt and 0 the default', () => {
    const mode = { default: 'home', modes: [{ key: 'home' }, { key: 'network' }] };
    assert.equal(modeForKey({ altKey: true, key: '2' }, mode), 'network');
    assert.equal(modeForKey({ altKey: true, key: '0' }, mode), 'home');
    assert.equal(modeForKey({ altKey: true, key: '7' }, mode), null);
    assert.equal(modeForKey({ altKey: false, key: '2' }, mode), null);
    assert.equal(modeForKey({ altKey: true, ctrlKey: true, key: '2' }, mode), null);
});

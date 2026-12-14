// node --test tests/js/deck.test.mjs
// Lane deck-factory (W-0646): the key moves of the present view, the slide order and the text split of a slide.
import assert from 'node:assert/strict';
import test from 'node:test';
import { DECK_LAYOUTS, deckColumns, deckKeyMove, deckLines, deckMoved, deckStep } from '../../resources/js/lib/deck.js';

test('the layouts are the six fixed layouts', () => {
    assert.deepEqual(DECK_LAYOUTS, ['title', 'statement', 'two_columns', 'picture_text', 'numbers', 'ask']);
});

test('arrow keys move between slides and Back leaves', () => {
    assert.equal(deckKeyMove({ key: 'ArrowRight' }), 'next');
    assert.equal(deckKeyMove({ key: 'ArrowLeft' }), 'back');
    assert.equal(deckKeyMove({ key: 'Escape' }), 'exit');
    assert.equal(deckKeyMove({ key: 'Unidentified', keyCode: 461 }), 'exit');
    assert.equal(deckKeyMove({ key: 'ArrowRight', ctrlKey: true }), null);
    assert.equal(deckKeyMove({ key: 'ArrowRight' }, { typing: true }), null);
    assert.equal(deckKeyMove({ key: 'Enter' }, { onControl: true }), null);
    assert.equal(deckKeyMove({ key: 'ArrowRight' }, { onControl: true }), 'next');
    assert.equal(deckKeyMove({ key: 'x' }), null);
});

test('a step stays inside the deck', () => {
    assert.equal(deckStep(0, 3, 'back'), 0);
    assert.equal(deckStep(0, 3, 'next'), 1);
    assert.equal(deckStep(2, 3, 'next'), 2);
    assert.equal(deckStep(1, 3, 'last'), 2);
    assert.equal(deckStep(2, 3, 'first'), 0);
    assert.equal(deckStep(5, 0, 'next'), 0);
});

test('a slide moves one place up or down', () => {
    assert.deepEqual(deckMoved(['a', 'b', 'c'], 'b', -1), ['b', 'a', 'c']);
    assert.deepEqual(deckMoved(['a', 'b', 'c'], 'b', 1), ['a', 'c', 'b']);
    assert.equal(deckMoved(['a', 'b'], 'a', -1), null);
    assert.equal(deckMoved(['a', 'b'], 'b', 1), null);
    assert.equal(deckMoved(['a'], 'z', 1), null);
});

test('body text splits into lines and two columns', () => {
    assert.deepEqual(deckLines('one\n\n two \n'), ['one', 'two']);
    assert.deepEqual(deckColumns('a\nb\n\nc'), [['a', 'b'], ['c']]);
    assert.deepEqual(deckColumns('a\nb\nc'), [['a', 'b'], ['c']]);
});

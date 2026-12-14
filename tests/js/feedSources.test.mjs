// node --test tests/js/feedSources.test.mjs
// Lane feed-sources (W-0752): the chips and the query of the feed by source.
import assert from 'node:assert/strict';
import test from 'node:test';
import { sourceLabelKey, sourceQuery, sourcesIn, toggleSource } from '../../resources/js/lib/feedSources.js';

test('a chip is chosen and taken out again', () => {
    assert.deepEqual(toggleSource([], 'public'), ['public']);
    assert.deepEqual(toggleSource(['public', 'following'], 'public'), ['following']);
    assert.deepEqual(toggleSource(undefined, 'following'), ['following']);
});

test('no chip means every source, several chips join with commas', () => {
    assert.equal(sourceQuery([]), '');
    assert.equal(sourceQuery(['public']), '&source=public');
    assert.equal(sourceQuery(['place:a', 'public']), '&source=place%3Aa%2Cpublic');
});

test('each kind of source has its words', () => {
    assert.equal(sourceLabelKey({ type: 'place' }), 'c_personal.fsr_chip_place');
    assert.equal(sourceLabelKey({ type: 'circle' }), 'c_personal.fsr_chip_circle');
    assert.equal(sourceLabelKey({ type: 'strange' }), 'c_personal.fsr_chip_public');
});

test('the quiet sources are named in the order of the chips', () => {
    const list = [{ key: 'place:a', name: 'A' }, { key: 'public', name: '' }, { key: 'circle:c', name: 'C' }];
    assert.deepEqual(sourcesIn(list, ['circle:c', 'place:a']).map(s => s.key), ['place:a', 'circle:c']);
});

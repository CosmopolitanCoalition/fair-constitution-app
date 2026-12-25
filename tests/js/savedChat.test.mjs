import assert from 'node:assert/strict';
import test from 'node:test';
import { brainChoices, joinNewest, joinOlder } from '../../resources/js/lib/savedChat.js';

const m = (...ids) => ids.map((id) => ({ id }));
const ids = (list) => list.map((x) => x.id);

test('an older page goes in front and no message shows two times', () => {
    assert.deepEqual(ids(joinOlder(m(3, 4), m(1, 2, 3))), [1, 2, 3, 4]);
});

test('after a turn the older messages stay, the waiting line goes and the newest page takes the end', () => {
    assert.deepEqual(ids(joinNewest(m(1, 2, 3, 'pending'), m(2, 3, 4, 5))), [1, 2, 3, 4, 5]);
    assert.deepEqual(ids(joinNewest([], m(1, 2))), [1, 2]);
    assert.deepEqual(ids(joinNewest(m(1, 2), m(8, 9))), [8, 9], 'a gap is never hidden');
});

test('the model choices are the connections of the person and the one in use', () => {
    const t = (k) => k.replace('c_personal.jarvis_brain_', '');
    const list = brainChoices([{ key: 'local', name: 'the local model', model: 'tiny' }, { key: 'subkey:1', name: 'Club key', model: 'big' }], 'main', t);
    assert.deepEqual(list, [{ key: 'local', label: 'local (tiny)' }, { key: 'subkey:1', label: 'Club key (big)' }, { key: 'main', label: 'main' }]);
    assert.equal(brainChoices([{ key: 'rules', name: 'x', model: null }], 'rules', t).length, 1);
    assert.equal(brainChoices([], '', t).length, 0);
});

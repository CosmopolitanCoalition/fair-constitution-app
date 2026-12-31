import test from 'node:test';
import assert from 'node:assert/strict';
import { backTo, cameFrom, goDown } from '../../resources/js/lib/mediaTrail.js';

test('Back goes up the folders the person went down, and a new visit starts a new trail', () => {
    goDown('a'); goDown('a/b');
    assert.ok(cameFrom('a'));
    assert.equal(backTo('a'), 'a/b');
    assert.ok(cameFrom(''));
    assert.equal(backTo(''), 'a');
    assert.equal(backTo(''), null);
    assert.equal(backTo('x/y'), null);
    assert.ok(!cameFrom('x'));
});

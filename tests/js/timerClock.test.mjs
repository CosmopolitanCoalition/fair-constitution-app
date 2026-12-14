// node --test tests/js/timerClock.test.mjs
//
// Pin: timers (W-0623). A screen counts down from the node's end time and the node's clock,
// never from its own clock alone.
import test from 'node:test';
import assert from 'node:assert/strict';
import { clockOffset, formatLeft, isRinging, nextRead, secondsLeft } from '../../resources/js/lib/timerClock.js';

const NODE_NOW = '2026-12-27T10:00:00.000+00:00';
const running = (ends) => ({ id: 't1', status: 'running', ends_at: ends, remaining_seconds: 0 });

test('a screen whose clock is two minutes slow still shows the node time left', () => {
    const screenNow = Date.parse(NODE_NOW) - 120000;
    const offset = clockOffset(NODE_NOW, screenNow, screenNow);
    assert.equal(offset, 120000);
    assert.equal(secondsLeft(running('2026-12-27T10:10:00+00:00'), screenNow, offset), 600);
    // With no offset the slow clock would show twelve minutes.
    assert.equal(secondsLeft(running('2026-12-27T10:10:00+00:00'), screenNow, 0), 720);
});

test('a paused timer shows its kept seconds and does not count', () => {
    const t = { status: 'paused', ends_at: null, remaining_seconds: 95 };
    assert.equal(secondsLeft(t, Date.now(), 0), 95);
    assert.equal(isRinging(t, Date.now(), 0), false);
});

test('a running timer rings on the screen when its time runs out, before the node answers', () => {
    const now = Date.parse('2026-12-27T10:10:00.200+00:00');
    assert.equal(isRinging(running('2026-12-27T10:10:00+00:00'), now, 0), true);
    assert.equal(isRinging({ status: 'ringing' }, now, 0), true);
    assert.equal(isRinging({ status: 'dismissed' }, now, 0), false);
});

test('the time left is shown as minutes and seconds, with hours when needed', () => {
    assert.equal(formatLeft(0), '0:00');
    assert.equal(formatLeft(247), '4:07');
    assert.equal(formatLeft(3909), '1:05:09');
});

test('a screen reads the node soon after a timer ends and often while one rings', () => {
    const now = Date.parse(NODE_NOW);
    assert.equal(nextRead([], now, 0, 15000), 15000);
    assert.equal(nextRead([running('2026-12-27T10:00:05+00:00')], now, 0, 15000), 6500);
    assert.equal(nextRead([{ status: 'ringing' }], now, 0, 15000), 4000);
    assert.equal(nextRead([running('2026-12-27T09:00:00+00:00')], now, 0, 15000), 4000);
});

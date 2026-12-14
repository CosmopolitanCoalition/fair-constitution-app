// node --test tests/js/workoutMode.test.mjs
//
// WORKOUT MODE, THE SCREEN SIDE (lib/workoutMode.js, W-0628, W-0630). Behavioural pins: each remote
// key sends one workout step, keys typed into a field and Enter on another control are left alone,
// the steps match the list the node accepts, the rest counts down from the node's end time, and the
// progress chart places its points inside the box.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { KEY_STEPS, STEPS, chartPoints, keyStep, restLeft, setsOf } from '../../resources/js/lib/workoutMode.js';

test('the remote keys send the workout steps', () => {
    assert.equal(keyStep({ key: 'Enter' }), 'done');
    assert.equal(keyStep({ key: 'ArrowRight' }), 'next');
    assert.equal(keyStep({ key: 'ArrowLeft' }), 'back');
    assert.equal(keyStep({ key: 'MediaPlayPause' }), 'toggle');
    assert.equal(keyStep({ key: 'MediaPause' }), 'pause');
    assert.equal(keyStep({ key: 'MediaPlay' }), 'resume');
    // Up and down keep moving the focus between the controls.
    assert.equal(keyStep({ key: 'ArrowUp' }), null);
    assert.equal(keyStep({ key: 'ArrowDown' }), null);
});

test('keys in a field, keys with a modifier and Enter on another control are left alone', () => {
    assert.equal(keyStep({ key: 'ArrowRight' }, { typing: true }), null);
    assert.equal(keyStep({ key: 'Enter', ctrlKey: true }), null);
    assert.equal(keyStep({ key: 'Enter', defaultPrevented: true }), null);
    assert.equal(keyStep({ key: 'Enter' }, { onOtherControl: true }), null);
    assert.equal(keyStep({ key: 'ArrowRight' }, { onOtherControl: true }), 'next');
});

test('every step a key sends is a step the node accepts', async () => {
    const php = await readFile(new URL('../../app/Services/Workouts/WorkoutLive.php', import.meta.url), 'utf8');
    const list = php.match(/public const ACTS = \[([^\]]+)\]/)[1].split(',').map(s => s.trim().replace(/'/g, ''));
    assert.deepEqual(STEPS, list);
    for (const step of Object.values(KEY_STEPS)) assert.ok(STEPS.includes(step), step);
});

test('the rest counts down from the node end time, with the clock difference', () => {
    const ends = '2026-12-28T10:02:00+00:00';
    const at = Date.parse('2026-12-28T10:00:00Z');
    assert.equal(restLeft({ ends_at: ends, paused: false }, at), 120);
    // This screen's clock is 30 seconds behind the node: the offset brings it back.
    assert.equal(restLeft({ ends_at: ends, paused: false }, at - 30000, 30000), 120);
    assert.equal(restLeft({ ends_at: ends, paused: false }, at + 500000), 0);
    assert.equal(restLeft({ ends_at: null, seconds_left: 45, paused: true }, at), 45);
    assert.equal(restLeft(null, at), 0);
});

test('the sets done of the current exercise are picked from the session', () => {
    const live = { current: { name: 'Squat' }, session: { sets: [{ name: 'Squat' }, { name: 'Row' }, { name: 'Squat' }] } };
    assert.equal(setsOf(live).length, 2);
    assert.deepEqual(setsOf(null), []);
});

test('the chart points stay inside the box and skip empty values', () => {
    const { points, min, max } = chartPoints([40, null, 45, 50], 320, 120, 12);
    assert.deepEqual([min, max], [40, 50]);
    assert.deepEqual(points.map(p => p.i), [0, 2, 3]);
    for (const p of points) {
        assert.ok(p.x >= 12 && p.x <= 308, `x ${p.x}`);
        assert.ok(p.y >= 12 && p.y <= 108, `y ${p.y}`);
    }
    assert.equal(points[0].y, 108, 'The lowest value sits at the bottom.');
    assert.equal(points[2].y, 12, 'The highest value sits at the top.');
    assert.deepEqual(chartPoints([7], 320, 120).points, [{ x: 160, y: 60, i: 0, v: 7 }]);
    assert.deepEqual(chartPoints([], 320, 120).points, []);
});

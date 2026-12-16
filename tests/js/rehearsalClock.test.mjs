// Setup flow wave V1 (W-0769, design R5): the sample clock of the setup rehearsal.
import test from 'node:test';
import assert from 'node:assert/strict';
import {
    CLOCK_JUMPS, CLOCK_SPEEDS, CLOCK_STATES, SAMPLE_BYTES_PER_SECOND, SAMPLE_TOTAL_BYTES, STOPPED, clockReset, clockStepAction, clockTick,
    jumpTo, taskAt,
} from '../../resources/js/lib/rehearsalClock.js';

const KEYS = ['label', 'done', 'total', 'percent', 'elapsed_s', 'eta_s', 'state'];

test('the answer has the shape a long-task card polls', () => {
    const a = taskAt({ elapsedSeconds: 10, speed: 1, state: 'running' });
    assert.deepEqual(Object.keys(a).sort(), [...KEYS].sort());
    assert.equal(a.total, SAMPLE_TOTAL_BYTES);
    assert.equal(a.done, 10 * SAMPLE_BYTES_PER_SECOND);
    assert.equal(a.elapsed_s, 10);
    assert.equal(a.state, 'running');
    assert.equal(a.eta_s, Math.ceil((SAMPLE_TOTAL_BYTES - a.done) / SAMPLE_BYTES_PER_SECOND));
    assert.ok(a.percent > 0 && a.percent < 100);
    assert.equal(typeof a.label, 'string');
});

test('three speeds: real time, 60 times and 600 times', () => {
    assert.deepEqual(CLOCK_SPEEDS, [1, 60, 600]);
    const one = taskAt({ elapsedSeconds: 2, speed: 1 });
    const sixty = taskAt({ elapsedSeconds: 2, speed: 60 });
    const six = taskAt({ elapsedSeconds: 2, speed: 600 });
    assert.equal(one.done, 2 * SAMPLE_BYTES_PER_SECOND);
    assert.equal(sixty.done, 120 * SAMPLE_BYTES_PER_SECOND);
    assert.equal(six.done, 1200 * SAMPLE_BYTES_PER_SECOND);
    assert.equal(sixty.elapsed_s, 120);
    // A speed that is not on the list is real time.
    assert.equal(taskAt({ elapsedSeconds: 2, speed: 7 }).done, one.done);
});

test('four jumps: start, half, almost done and done', () => {
    assert.deepEqual(Object.keys(CLOCK_JUMPS), ['start', 'half', 'almost', 'done']);
    for (const speed of CLOCK_SPEEDS) {
        const at = (j) => taskAt({ elapsedSeconds: jumpTo(j, { speed }), speed });
        assert.equal(at('start').percent, 0);
        assert.equal(at('start').state, 'running');
        assert.equal(at('half').percent, 50);
        assert.equal(at('almost').percent, 95);
        assert.equal(at('almost').state, 'running');
        assert.equal(at('done').percent, 100);
        assert.equal(at('done').state, 'done');
        assert.equal(at('done').eta_s, 0);
    }
});

test('each state', () => {
    assert.deepEqual(CLOCK_STATES, ['running', 'halted', 'connection_lost', 'disk_full', 'needs_review', 'done']);
    const half = jumpTo('half');
    for (const state of ['halted', 'connection_lost', 'disk_full']) {
        const a = taskAt({ elapsedSeconds: half, state });
        assert.equal(a.state, state);
        assert.equal(a.percent, 50);
        assert.equal(a.eta_s, null);
    }
    const review = taskAt({ elapsedSeconds: half, state: 'needs_review' });
    assert.equal(review.state, 'needs_review');
    assert.equal(review.done, review.total);
    assert.equal(review.eta_s, 0);
    const done = taskAt({ elapsedSeconds: 0, state: 'done' });
    assert.equal(done.state, 'done');
    assert.equal(done.percent, 100);
    const running = taskAt({ elapsedSeconds: half, state: 'running' });
    assert.equal(running.state, 'running');
    assert.ok(running.eta_s > 0);
    // An unknown state runs.
    assert.equal(taskAt({ elapsedSeconds: 1, state: 'other' }).state, 'running');
});

test('the function is pure and never goes past the total', () => {
    const a = taskAt({ elapsedSeconds: 1e9, speed: 600 });
    assert.equal(a.done, a.total);
    assert.equal(a.state, 'done');
    assert.deepEqual(taskAt({ elapsedSeconds: 33, speed: 60 }), taskAt({ elapsedSeconds: 33, speed: 60 }));
    assert.equal(taskAt({ elapsedSeconds: -5 }).done, 0);
    assert.equal(taskAt({ totalBytes: 0 }).percent, 100);
});

test('after Reset the clock is stopped at zero and starts only on the next step action', () => {
    // The clock ran to half way, then Reset.
    let clock = clockStepAction({ elapsed: 0, stopped: false }, jumpTo('half'));
    assert.equal(taskAt({ elapsedSeconds: clock.elapsed }).percent, 50);
    clock = clockReset();
    assert.deepEqual(clock, { elapsed: 0, stopped: true });
    const shown = taskAt({ elapsedSeconds: clock.elapsed, state: 'running', stopped: clock.stopped });
    assert.equal(shown.state, STOPPED);
    assert.equal(shown.done, 0);
    assert.equal(shown.percent, 0);
    assert.equal(shown.elapsed_s, 0);
    assert.equal(shown.eta_s, null);
    // 'stopped' is not a state of the picker.
    assert.equal(CLOCK_STATES.includes(STOPPED), false);

    // Seconds pass: nothing moves while it is stopped.
    for (let i = 0; i < 5; i++) clock = clockTick(clock, { state: 'running', speed: 600 });
    assert.deepEqual(clock, { elapsed: 0, stopped: true });

    // The next step action starts it again.
    clock = clockStepAction(clock);
    assert.deepEqual(clock, { elapsed: 0, stopped: false });
    clock = clockTick(clock, { state: 'running' });
    clock = clockTick(clock, { state: 'running' });
    assert.deepEqual(clock, { elapsed: 2, stopped: false });
    assert.equal(taskAt({ elapsedSeconds: clock.elapsed, stopped: clock.stopped }).state, 'running');
});

test('a tick never counts when frozen, not running, or done', () => {
    const at = { elapsed: 3, stopped: false };
    assert.deepEqual(clockTick(at, { freeze: true }), at);
    assert.deepEqual(clockTick(at, { state: 'halted' }), at);
    const end = { elapsed: jumpTo('done'), stopped: false };
    assert.deepEqual(clockTick(end, { state: 'running' }), end);
    assert.deepEqual(clockTick(at, { state: 'running' }), { elapsed: 4, stopped: false });
    // A jump is a step action: it lands where the jump says and runs.
    assert.deepEqual(clockStepAction(clockReset(), jumpTo('almost', { speed: 60 })), { elapsed: jumpTo('almost', { speed: 60 }), stopped: false });
});

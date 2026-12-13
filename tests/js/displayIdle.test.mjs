// node --test tests/js/displayIdle.test.mjs
//
// THE SHARED DISPLAY IDLE TIMER AND PIN PAD KEYS (lib/displayIdle.js). Behavioural pins with a fake
// clock: the display locks once after the wait with no use, a touch starts the wait again, playing
// media holds the wait, zero turns the timer off, and the pad keys build a PIN of 4 to 8 digits.
import assert from 'node:assert/strict';
import test from 'node:test';
import { IDLE_EVENTS, idleWatch, mediaPlaying, pinKey } from '../../resources/js/lib/displayIdle.js';

/* A clock and a timer the test moves by hand. */
function clock() {
    let t = 0, tick = null, cleared = 0;
    return {
        now: () => t,
        setTimer: fn => { tick = fn; return 1; },
        clearTimer: () => { cleared++; tick = null; },
        pass(minutes) { t += minutes * 60000; tick?.(); },
        get cleared() { return cleared; },
    };
}

test('the display locks once after the wait with no use', () => {
    const c = clock();
    let idle = 0;
    const w = idleWatch({ minutes: 10, onIdle: () => idle++, now: c.now, setTimer: c.setTimer, clearTimer: c.clearTimer });
    assert.equal(w.on, true);
    c.pass(9);
    assert.equal(idle, 0);
    c.pass(1);
    assert.equal(idle, 1);
    assert.equal(c.cleared, 1, 'the timer stops after it fired');
    w.check();
    assert.equal(idle, 1, 'it fires once');
});

test('a touch starts the wait again', () => {
    const c = clock();
    let idle = 0;
    const w = idleWatch({ minutes: 10, onIdle: () => idle++, now: c.now, setTimer: c.setTimer, clearTimer: c.clearTimer });
    c.pass(9);
    w.touch();
    c.pass(9);
    assert.equal(idle, 0);
    c.pass(1);
    assert.equal(idle, 1);
});

test('playing media holds the wait', () => {
    const c = clock();
    let idle = 0, film = true;
    idleWatch({ minutes: 10, onIdle: () => idle++, playing: () => film, now: c.now, setTimer: c.setTimer, clearTimer: c.clearTimer });
    c.pass(120);
    assert.equal(idle, 0, 'a film of two hours does not lock the display');
    film = false;
    c.pass(9);
    assert.equal(idle, 0, 'the wait starts when the film ends');
    c.pass(1);
    assert.equal(idle, 1);
});

test('zero turns the timer off', () => {
    let timers = 0;
    for (const minutes of [0, -5, null, undefined, 'x']) {
        const w = idleWatch({ minutes, onIdle: () => assert.fail('must not fire'), setTimer: () => { timers++; return 1; } });
        assert.equal(w.on, false);
        w.touch(); w.check(); w.stop();
    }
    assert.equal(timers, 0);
});

test('media counts as playing only while it runs', () => {
    const doc = list => ({ querySelectorAll: () => list });
    assert.equal(mediaPlaying(doc([])), false);
    assert.equal(mediaPlaying(doc([{ paused: true, ended: false }, { paused: false, ended: true }])), false);
    assert.equal(mediaPlaying(doc([{ paused: true, ended: false }, { paused: false, ended: false }])), true);
});

test('touch, remote keys and a pointer all count as use', () => {
    for (const name of ['pointerdown', 'keydown', 'touchstart']) assert.ok(IDLE_EVENTS.includes(name));
});

test('the pad keys build a PIN of 4 to 8 digits', () => {
    let pin = '';
    for (const key of '123456789') pin = pinKey(pin, key).pin;
    assert.equal(pin, '12345678', 'eight digits at most');
    assert.deepEqual(pinKey('1234', 'Enter'), { pin: '1234', action: 'send', used: true });
    assert.deepEqual(pinKey('123', 'Enter'), { pin: '123', action: null, used: false }, 'a short PIN is not sent');
    assert.deepEqual(pinKey('123', 'Backspace'), { pin: '12', action: null, used: true });
    assert.deepEqual(pinKey('', 'Backspace'), { pin: '', action: 'back', used: true }, 'Back on an empty PIN returns to the people');
    assert.deepEqual(pinKey('12', 'Escape'), { pin: '', action: 'back', used: true });
    assert.deepEqual(pinKey('12', 'GoBack'), { pin: '', action: 'back', used: true });
    assert.deepEqual(pinKey('12', 'ArrowLeft'), { pin: '12', action: null, used: false }, 'the arrows are left to the remote handler');
    assert.deepEqual(pinKey('12', 'a'), { pin: '12', action: null, used: false });
});

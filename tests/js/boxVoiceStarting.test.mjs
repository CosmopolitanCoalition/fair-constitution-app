// node --test tests/js/boxVoiceStarting.test.mjs
//
// A new box shows its first screens before its speech service has started (firstStart/sound.js).
//   - a 503 with state "starting": the page is told once, the browser voice reads, and the box is
//     asked again on a timer for the line on the screen;
//   - when the box answers, the line goes away and the box says the line, unless the browser voice
//     read it to its end;
//   - hush() and silence() stop the timer; after the start window the plain fault is told and the
//     timer stops; the voice sample does the same.
import assert from 'node:assert/strict';
import test, { beforeEach, mock } from 'node:test';

const WAITING = 'The voice of this box is still starting. The words stay on the screen until then.';
const DOWN = 'The speech service of this box did not answer.';
const starting = () => ({ status: 503, json: { state: 'starting', retry_seconds: 5, message: WAITING } });
const up = () => ({ status: 200 });
const down = () => ({ status: 503, json: { message: DOWN } });

let answer = starting;
let posted = [], played = [], told = [], said = [], cancelled = 0;
globalThis.document = { cookie: '', querySelector: () => null };
globalThis.fetch = async (url, o) => {
    const body = JSON.parse(o.body);
    posted.push(body.text ?? 'sample');
    const a = answer();
    if (a.throws) throw a.throws;
    return { ok: a.status < 300, status: a.status, json: async () => a.json || {}, blob: async () => body.text ?? 'sample' };
};
globalThis.URL.createObjectURL = (b) => b;
globalThis.URL.revokeObjectURL = () => {};
globalThis.Audio = class { constructor(u) { this.u = u; } pause() {} play() { played.push(this.u); return Promise.resolve(); } };
globalThis.SpeechSynthesisUtterance = class { constructor(text) { this.text = text; } };
globalThis.speechSynthesis = { speak: (u) => said.push(u), cancel: () => { cancelled++; } };

mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1000000 });
const sound = await import('../../resources/js/firstStart/sound.js');
const settle = async () => { for (let i = 0; i < 30; i++) await null; };
const pass = async (ms) => { mock.timers.tick(ms); await settle(); };

beforeEach(async () => {
    sound.silence();
    await pass(60000);
    answer = starting;
    sound.watchNoVoice((code, line) => told.push(line));
    posted = []; played = []; told = []; said = []; cancelled = 0;
});

test('the retry time is read only from an answer that says starting', () => {
    assert.equal(sound.retryAfter({ state: 'starting', retry_seconds: 5 }), 5000);
    assert.equal(sound.retryAfter({ state: 'starting' }), 5000);
    assert.equal(sound.retryAfter({ state: 'starting', retry_seconds: 0 }), 5000);
    assert.equal(sound.retryAfter({ state: 'starting', retry_seconds: 9 }), 9000);
    assert.equal(sound.retryAfter({ message: DOWN, retry_seconds: 5 }), 0);
    assert.equal(sound.retryAfter(null), 0);
});

test('the box is asked every five seconds, the page is told once, and the box voice comes in by itself', async () => {
    await sound.speak('One.');
    await pass(100);
    said[0].onstart();
    await pass(4800);
    assert.equal(posted.length, 1, 'not before the time');
    await pass(200);
    await pass(5000);
    assert.deepEqual(posted, ['One.', 'One.', 'One.']);
    assert.deepEqual(told, [WAITING]);
    assert.equal(said.length, 1, 'the browser voice reads the line once');
    answer = up;
    const stops = cancelled;
    await pass(5000);
    assert.deepEqual(told, [WAITING, '']);
    assert.deepEqual(played, ['One.'], 'the box says the line on the screen');
    assert.equal(cancelled, stops + 1, 'the browser voice stops first');
    await pass(60000);
    assert.equal(posted.length, 4, 'no more tries');
});

test('a line the browser voice read to its end is not said twice', async () => {
    await sound.speak('One.');
    await pass(100);
    said[0].onstart();
    said[0].onend();
    answer = up;
    await pass(5000);
    assert.deepEqual(told, [WAITING, '']);
    assert.deepEqual(played, []);
});

test('a browser voice that failed did not read the line: the box says it', async () => {
    await sound.speak('One.');
    await pass(100);
    said[0].onerror();
    answer = up;
    await pass(5000);
    assert.deepEqual(played, ['One.']);
});

test('a new line takes over the timer and does not add tries', async () => {
    await sound.speak('One.');
    await pass(2000);
    await sound.speak('Two.');
    assert.deepEqual(posted, ['One.'], 'the box is not asked before the time');
    answer = up;
    await pass(3000);
    assert.deepEqual(posted, ['One.', 'Two.']);
    assert.deepEqual(played, ['Two.']);
});

test('hush and silence stop the timer, and silence takes the line away', async () => {
    await sound.speak('One.');
    sound.hush();
    await pass(60000);
    assert.equal(posted.length, 1);
    await sound.speak('Two.');
    sound.silence();
    await pass(60000);
    assert.equal(posted.length, 2);
    assert.deepEqual(told, [WAITING, '']);
});

test('after the start window the plain fault is told and the timer stops', async () => {
    await sound.speak('One.');
    answer = down;
    await pass(5000);
    assert.deepEqual(told, [WAITING, DOWN]);
    await pass(60000);
    assert.equal(posted.length, 2);
});

test('a lost connection while the voice starts does not end the wait', async () => {
    await sound.speak('One.');
    answer = () => ({ throws: new TypeError('no network') });
    await pass(5000);
    answer = up;
    await pass(sound.RETRY_MS);
    assert.deepEqual(played, ['One.']);
    assert.deepEqual(told, [WAITING, '']);
});

test('the voice sample tells the same line and comes in by itself', async () => {
    await sound.hear('v', { fallbackText: 'Sample.' });
    assert.deepEqual(told, [WAITING]);
    await pass(100);
    assert.equal(said[0].text, 'Sample.');
    answer = up;
    await pass(5000);
    assert.deepEqual(played, ['sample']);
    assert.deepEqual(told, [WAITING, '']);
    answer = down;
    // A sample that was made is kept on the page, so another voice is asked for.
    await sound.hear('w', {});
    assert.equal(told.at(-1), DOWN, 'a fault that is not a start is told too');
});

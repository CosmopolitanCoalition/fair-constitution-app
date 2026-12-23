// node --experimental-vm-modules --test tests/js/tourVoice.test.mjs
//
// W-1024: the voice of a tour stays on for the whole tour (firstStart/sound.js).
//   - the speech service misses one answer: the page says so, the box voice is asked again after
//     RETRY_MS, and the plain line goes away when it answers;
//   - a step that changes while a line starts to play, or a line the box refuses, does not turn the
//     box voice off for the lines after it.
import assert from 'node:assert/strict';
import test from 'node:test';

let answer = () => ({ status: 200 });
const posted = [], played = [];
let refusePlay = null;
globalThis.document = { cookie: '', querySelector: () => null };
globalThis.fetch = async (url, o) => {
    const body = JSON.parse(o.body);
    posted.push(body.text);
    const a = answer(body);
    if (a.throws) throw a.throws;
    return { ok: a.status < 300, status: a.status, json: async () => a.json || {}, blob: async () => body.text };
};
globalThis.URL.createObjectURL = b => 'blob:' + b;
globalThis.URL.revokeObjectURL = () => {};
globalThis.Audio = class Audio {
    constructor(u) { this.u = u; Audio.last = this; }
    pause() {}
    play() { if (refusePlay) { const e = refusePlay; refusePlay = null; return Promise.reject(e); } played.push(this.u); return Promise.resolve(); }
};
const sound = await import('../../resources/js/firstStart/sound.js');

test('a missed answer of the speech service is told, and the box voice comes back', async () => {
    const told = [], realNow = Date.now;
    let now = 1000000;
    Date.now = () => now;
    try {
        sound.watchNoVoice((code, line) => told.push(line));
        answer = () => ({ status: 503, json: { message: 'The speech service of this box did not answer.' } });
        await sound.speak('One.');
        await sound.speak('Two.');
        assert.deepEqual(posted, ['One.'], 'the box is not asked again at once');
        assert.deepEqual(told, ['The speech service of this box did not answer.']);
        now += sound.RETRY_MS + 1;
        await sound.speak('Three.');
        assert.deepEqual(told.length, 1, 'the same fault is told once');
        answer = () => ({ status: 200 });
        now += sound.RETRY_MS + 1;
        await sound.speak('Four.');
        assert.deepEqual(played, ['blob:Four.']);
        assert.equal(told.at(-1), '', 'the line goes away when the voice is back');
    } finally { Date.now = realNow; }
});

test('a cut-off line, a refused line and too many calls leave the box voice on', async () => {
    played.length = 0;
    answer = () => ({ status: 200 });
    refusePlay = Object.assign(new Error('The play() request was interrupted'), { name: 'AbortError' });
    await sound.speak('Cut off.');
    for (const status of [422, 429]) {
        answer = () => ({ status });
        await sound.speak('Refused.');
    }
    answer = () => ({ status: 200 });
    await sound.speak('Said.');
    assert.deepEqual(played, ['blob:Said.']);
});

test('the page knows that the box still makes the sound of a line, until it plays, fails or is stopped', async () => {
    const fetchNow = globalThis.fetch;
    let go;
    globalThis.fetch = async (...a) => { await new Promise(r => { go = r; }); return fetchNow(...a); };
    try {
        assert.equal(sound.speechComing(), false);
        for (const status of [200, 422]) {
            answer = () => ({ status });
            const said = sound.speak('Slow.');
            assert.equal(sound.speechComing(), true);
            go();
            await said;
            assert.equal(sound.speechComing(), false);
        }
        const said = sound.speak('Stopped.');
        sound.hush();
        assert.equal(sound.speechComing(), false);
        go();
        await said;
    } finally { globalThis.fetch = fetchNow; answer = () => ({ status: 200 }); }
});

const tick = async () => { for (let i = 0; i < 10; i++) await null; };

test('a line longer than one call is said in pieces, as one line', async () => {
    const long = Array.from({ length: 30 }, (_, i) => `Sentence number ${i} of the text of a law.`).join(' ');
    const parts = sound.pieces(long);
    assert.ok(parts.length > 2 && parts.every(p => p.length <= sound.MAX_PIECE && p.endsWith('.')));
    assert.equal(parts.join(' '), long, 'no word is lost');
    assert.ok(sound.pieces('x'.repeat(1000)).every(p => p.length <= sound.MAX_PIECE), 'a text with no space');
    assert.deepEqual(sound.pieces(''), []);

    const states = [];
    sound.watchSpeech(s => states.push(s));
    posted.length = played.length = 0;
    await sound.speak(long);
    states.length = 0;
    for (let i = 0; i < parts.length; i++) { await tick(); globalThis.Audio.last.onended(); }
    await tick();
    assert.deepEqual(played, parts.map(p => 'blob:' + p));
    assert.deepEqual(states, ['idle'], 'the voice is idle only after the last piece');

    posted.length = played.length = 0;
    await sound.speak(long);
    globalThis.Audio.last.onended();
    sound.hush();
    await tick();
    assert.equal(played.length, 1, 'a stop ends the rest of the line too');
});

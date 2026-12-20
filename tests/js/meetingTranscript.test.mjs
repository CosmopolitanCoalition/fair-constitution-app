// Work row W-0967: the device side of a meeting transcript (resources/js/lib/meetingTranscript.js)
// and the meeting-transcript guide.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { downsample, encodeWav, foldLines, holdsSpeech, inForce, loudness, RATE } from '../../resources/js/lib/meetingTranscript.js';

const json = (path) => JSON.parse(readFileSync(new URL('../../' + path, import.meta.url), 'utf8'));

test('a piece of audio becomes a 16 kHz, one channel, 16 bit WAV file', () => {
    const second = new Float32Array(48000).fill(0.5);
    const down = downsample(second, 48000);
    assert.equal(down.length, RATE);
    assert.ok(Math.abs(down[100] - 0.5) < 1e-6);
    const wav = encodeWav(down);
    assert.equal(wav.length, 44 + RATE * 2);
    const view = new DataView(wav.buffer);
    assert.equal(String.fromCharCode(...wav.slice(0, 4)), 'RIFF');
    assert.equal(String.fromCharCode(...wav.slice(8, 12)), 'WAVE');
    assert.equal(view.getUint16(20, true), 1, 'plain PCM');
    assert.equal(view.getUint16(22, true), 1, 'one channel');
    assert.equal(view.getUint32(24, true), RATE);
    assert.equal(view.getUint16(34, true), 16);
    assert.equal(view.getUint32(40, true), RATE * 2);
    assert.equal(view.getInt16(44, true), Math.trunc(0.5 * 0x7fff));
    // A device below 16 kHz is never given invented samples: the file names the real rate.
    assert.equal(downsample(new Float32Array(8000), 8000).length, 8000);
    assert.equal(new DataView(encodeWav(new Float32Array(10), 8000).buffer).getUint32(24, true), 8000);
});

test('a piece with no speech is not sent', () => {
    assert.equal(loudness(new Float32Array(100)), 0);
    assert.ok(Math.abs(loudness(new Float32Array(100).fill(0.5)) - 0.5) < 1e-6);
    assert.equal(holdsSpeech([]), false);
    assert.equal(holdsSpeech(new Array(50).fill(0.002)), false, 'the quiet of a room');
    assert.equal(holdsSpeech([...new Array(40).fill(0.002), ...new Array(10).fill(0.08)]), true);
    assert.equal(holdsSpeech([...new Array(49).fill(0.002), 0.5]), false, 'one click is not speech');
});

test('a correction marks its line on the caption list and the list stays bounded', () => {
    let lines = foldLines([], [{ id: 'a', seq: 1, speaker: 'Ada', text: 'We meet at ten.' }, { id: 'b', seq: 2, speaker: 'Ben', text: 'Agreed.' }]);
    lines = foldLines(lines, [{ id: 'a', seq: 1, speaker: 'Ada', text: 'We meet at ten.' }]);
    assert.equal(lines.length, 2, 'a line read twice is one line');
    lines = foldLines(lines, [{ id: 'c', seq: 3, corrects: 'a', text: 'We meet at two.' }]);
    assert.deepEqual(lines.map((l) => [l.id, l.text, l.corrected]), [['a', 'We meet at two.', true], ['b', 'Agreed.', false]]);
    const many = Array.from({ length: 60 }, (_, i) => ({ id: 'n' + i, seq: 10 + i, speaker: null, text: 'x' }));
    assert.equal(foldLines(lines, many, 40).length, 40);
    assert.equal(inForce({ corrections: [] }), null);
    assert.equal(inForce({ corrections: [{ text: 'one' }, { text: 'two' }] }).text, 'two');
});

test('the guide and the panel have their English words, and the room pages carry the panel', () => {
    const words = json('resources/js/i18n/locales/en/c_transcript.json');
    const flow = json('resources/flows/meeting-transcript.json');
    // Work row W-1028: the guide has a practice mode, so the tour plays it.
    assert.deepEqual(flow.modes, ['real', 'practice']);
    assert.deepEqual(flow.steps.filter((s) => s.kind === 'act').map((s) => s.act.service), ['transcript.captions']);
    for (const step of flow.steps) for (const key of [step.title, step.lede, step.say]) assert.ok(words[key], step.id + ': ' + key);
    assert.ok(words[flow.title] && words[flow.learn] && words[flow.launch[0].label]);
    const used = new Set();
    for (const file of ['resources/js/Components/Civic/Room/TranscriptPanel.vue', 'resources/js/Pages/Transcripts/Show.vue']) {
        const source = readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
        for (const m of source.matchAll(/\bw\('([a-z_]+)'/g)) used.add(m[1]);
        for (const m of source.matchAll(/c_transcript\.([a-z_]+)'/g)) used.add(m[1]);
    }
    assert.ok(used.size > 40);
    for (const key of used) assert.ok(words[key], 'c_transcript.' + key);
    for (const page of ['Pages/Legislature/LiveCivicRoom.vue', 'Pages/Rooms/Institution.vue', 'Pages/Civic/PrivateRoom.vue']) {
        assert.match(readFileSync(new URL('../../resources/js/' + page, import.meta.url), 'utf8'), /<TranscriptPanel /, page);
    }
    assert.match(readFileSync(new URL('../../resources/js/Components/Civic/Room/TranscriptPanel.vue', import.meta.url), 'utf8'), /surface="rooms\.transcript"/);
});

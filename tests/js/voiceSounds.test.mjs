// node --test tests/js/voiceSounds.test.mjs
//
// Lane voice-sounds (W-0731): the browser of a display confirms a spoken turn the same way as the
// room box. A done action plays the done sound and says nothing, an answer is said, a failure plays
// the error sound and then its sentence, and a reply without the field is said as before.
import assert from 'node:assert/strict';
import test from 'node:test';
import { SOUNDS, confirmPlan, deliverConfirm, playSound, soundUrl } from '../../resources/js/lib/voiceSounds.js';

const confirm = (sound, say, text) => ({ sound, say, text, sounds: true, speak_confirmations: false });

test('every sound has an address on the node, and nothing else does', () => {
    assert.deepEqual(SOUNDS, ['wake', 'acknowledge', 'done', 'error', 'notice', 'dictation_start', 'dictation_end']);
    assert.equal(soundUrl('done'), '/voice-sounds/done.wav');
    assert.equal(soundUrl('../secret'), null);
});

test('lights off plays the done sound and says nothing', async () => {
    const heard = [];
    await deliverConfirm({ text: 'Done.', confirm: confirm('done', false, 'Done.') }, (t) => heard.push(['say', t]), async (s) => heard.push(['sound', s]));
    assert.deepEqual(heard, [['sound', 'done']]);
});

test('an answer is said, and a failure plays the error sound before its sentence', async () => {
    const heard = [];
    const say = (t) => heard.push(['say', t]);
    const play = async (s) => heard.push(['sound', s]);
    await deliverConfirm({ text: 'It is sunny.', confirm: confirm(null, true, 'It is sunny.') }, say, play);
    await deliverConfirm({ text: 'The TV refused that.', confirm: confirm('error', true, 'The TV refused that.') }, say, play);
    assert.deepEqual(heard, [['say', 'It is sunny.'], ['sound', 'error'], ['say', 'The TV refused that.']]);
});

test('a reply without the field is said as before', () => {
    assert.deepEqual(confirmPlan({ text: 'Hello.' }), { sound: null, text: 'Hello.' });
    assert.deepEqual(confirmPlan({ text: 'x', confirm: { sound: 'not_a_sound', say: false } }), { sound: null, text: '' });
});

test('a browser that cannot play a sound goes on at once', async () => {
    assert.equal(await playSound('done', undefined), false);
    class Broken { constructor() { throw new Error('no audio'); } }
    assert.equal(await playSound('done', Broken), false);
    class Plays { constructor(url) { this.url = url; } play() { setImmediate(() => this.onended()); return Promise.resolve(); } }
    assert.equal(await playSound('done', Plays), true);
});

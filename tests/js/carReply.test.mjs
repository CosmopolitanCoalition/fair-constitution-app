// node --test tests/js/carReply.test.mjs
//
// Lane voice-join: the voice button of the car bar confirms its reply the way the node says. The
// drawer is not mounted there, so the button plays the sound and reads the sentence itself.
import assert from 'node:assert/strict';
import test from 'node:test';
import { confirmCarReply, lastAssistant } from '../../resources/js/lib/carReply.js';

const confirm = (sound, say, text) => ({ sound, say, text, sounds: true, speak_confirmations: false });

function run(thread) {
    const heard = [];
    return confirmCarReply(thread, (t) => heard.push(['say', t]), async (s) => { heard.push(['sound', s]); return true; }).then(() => heard);
}

test('the newest assistant line is the one confirmed', () => {
    const thread = [{ role: 'assistant', text: 'old' }, { role: 'user', text: 'lights off' }, { role: 'assistant', text: 'Done.' }];
    assert.equal(lastAssistant(thread).text, 'Done.');
    assert.equal(lastAssistant([]), null);
    assert.equal(lastAssistant(null), null);
});

test('a device action that worked plays the done sound and says nothing', async () => {
    const heard = await run([{ role: 'user', text: 'lights off' }, { role: 'assistant', text: 'Done.', confirm: confirm('done', false, 'Done.') }]);
    assert.deepEqual(heard, [['sound', 'done']]);
});

test('an answer is said, and a failure plays the error sound before its sentence', async () => {
    assert.deepEqual(await run([{ role: 'assistant', text: 'It is sunny.', confirm: confirm(null, true, 'It is sunny.') }]), [['say', 'It is sunny.']]);
    assert.deepEqual(await run([{ role: 'assistant', text: 'The TV refused that.', confirm: confirm('error', true, 'The TV refused that.') }]),
        [['sound', 'error'], ['say', 'The TV refused that.']]);
});

test('a reply without the field is said as before, and a pending line says nothing', async () => {
    assert.deepEqual(await run([{ role: 'assistant', text: 'The node did not answer.' }]), [['say', 'The node did not answer.']]);
    assert.deepEqual(await run([{ role: 'assistant', text: '', pending: true }]), []);
});

// node --test tests/js/voiceLoopState.test.mjs
//
// THE VOICE LOOP STATE ON THE DISPLAY (lib/voiceLoopState.js, W-0551). The microphone is shown open
// only while it records a request. After an answer it shows closed. A loop that stopped reporting
// shows as not running. Every failure code has its English sentence, the same words the node and the
// loop say (VoiceFailures.php, failures.py).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { FAULTS, micView } from '../../resources/js/lib/voiceLoopState.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const php = readFileSync(new URL('../../app/Services/Assistant/Voice/VoiceFailures.php', import.meta.url), 'utf8');

test('no voice loop on this account shows nothing', () => {
    assert.equal(micView(null), null);
    assert.equal(micView({ state: 'none' }), null);
});

test('the microphone is open only while it records a request', () => {
    assert.deepEqual(micView({ state: 'listening', mic: 'open' }), { key: 'listening', open: true, fault: null, left: 0 });
    assert.equal(micView({ state: 'dictating', mic: 'open' }).open, true);
    assert.deepEqual(micView({ state: 'waiting', mic: 'open', left: 6 }), { key: 'waiting', open: true, fault: null, left: 6 });
    for (const state of ['transcribing', 'thinking', 'speaking', 'idle']) {
        assert.equal(micView({ state, mic: 'closed' }).open, false, state);
    }
});

test('after the speech ends the words are written down with the microphone closed (wi-voice-state-card)', () => {
    assert.deepEqual(micView({ state: 'transcribing', mic: 'closed' }), { key: 'transcribing', open: false, fault: null, left: 0 });
});

test('after the answer the microphone shows closed, and a window with no time left is closed', () => {
    assert.deepEqual(micView({ state: 'idle', mic: 'closed' }), { key: 'closed', open: false, fault: null, left: 0 });
    assert.deepEqual(micView({ state: 'waiting', mic: 'open', left: 0 }), { key: 'closed', open: false, fault: null, left: 0 });
});

test('a loop that stopped reporting is not shown as listening', () => {
    assert.deepEqual(micView({ state: 'offline', mic: 'open', fault: 'stt_down' }), { key: 'offline', open: false, fault: null, left: 0 });
});

test('no microphone and other failures carry their code', () => {
    assert.deepEqual(micView({ state: 'error', mic: 'none' }), { key: 'none', open: false, fault: 'no_mic', left: 0 });
    assert.deepEqual(micView({ state: 'error', mic: 'closed', fault: 'model_down' }), { key: 'error', open: false, fault: 'model_down', left: 0 });
    assert.equal(micView({ state: 'idle', mic: 'closed', fault: 'not-a-code' }).fault, null);
});

test('every state and failure has an English line, and the failure lines match the node', () => {
    for (const key of ['closed', 'listening', 'dictating', 'waiting', 'transcribing', 'thinking', 'speaking', 'none', 'offline', 'error']) {
        assert.ok(en[`vlp_state_${key}`], key);
    }
    for (const code of FAULTS) {
        const line = en[`vlp_fault_${code}`];
        assert.ok(line, code);
        assert.ok(php.includes(`'${code}' => '${line}'`), `${code} matches VoiceFailures.php`);
    }
});

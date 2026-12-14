// node --test tests/js/rawRecording.test.mjs
//
// Lane raw-recording (W-0635): the helpers of the raw recording panel, and the English keys it uses.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { RRC_STAGES, rrcRecordings, rrcStamp, rrcToggle } from '../../resources/js/lib/rawRecording.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));

test('only recordings and cuts can be prepared', () => {
    const items = [{ id: 'a', kind: 'recording' }, { id: 'b', kind: 'master' }, { id: 'c', kind: 'cut' }, { id: 'd', kind: 'transcript' }];
    assert.deepEqual(rrcRecordings(items).map(i => i.id), ['a', 'c']);
    assert.deepEqual(rrcRecordings(null), []);
});

test('a time is written as minutes and seconds, with hours when needed', () => {
    assert.equal(rrcStamp(62.5), '1:02.5');
    assert.equal(rrcStamp(3), '0:03.0');
    assert.equal(rrcStamp(3723), '1:02:03.0');
    assert.equal(rrcStamp(null), '0:00.0');
});

test('a tick adds a line once and taking it off removes it', () => {
    assert.deepEqual(rrcToggle([3, 1], 2, true), [1, 2, 3]);
    assert.deepEqual(rrcToggle([1, 2], 2, true), [1, 2]);
    assert.deepEqual(rrcToggle([1, 2], 1, false), [2]);
});

test('every key the panel uses exists in English', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Media/RawRecordingPanel.vue', import.meta.url), 'utf8');
    for (const [, key] of src.matchAll(/c_personal\.(rrc_[a-z_]+)/g)) {
        if (key.endsWith('_')) continue; // a key built from a stage or a state
        assert.ok(en[key] !== undefined, `the panel uses ${key}, which is not in c_personal.json`);
    }
    for (const stage of RRC_STAGES) assert.ok(en[`rrc_stage_${stage}`], stage);
    for (const state of ['done', 'queued', 'running', 'paused', 'failed', 'cancelled', 'review', 'ready', 'waiting']) assert.ok(en[`rrc_state_${state}`], state);
});

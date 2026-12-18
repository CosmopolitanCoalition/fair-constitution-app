// node --test tests/js/answeredBy.test.mjs
//
// Lane wb-turn-model: the Talk page shows under each answer what answered it. The label is read from
// the message, or from its stored facts (meta) when the node sends the row as stored. A row from an
// older node, a message of the person and an unknown key get no label.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { ANSWERED_BY, answeredBy, answeredLabel } from '../../resources/js/lib/answeredBy.js';

const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const t = (key, args = {}) => {
    const text = en[key.replace(/^c_personal\./, '')];
    assert.ok(typeof text === 'string', `missing key ${key}`);
    return text.replace(/\{(\w+)\}/g, (_, k) => String(args[k]));
};

test('every brain key has an English label', () => {
    for (const key of ANSWERED_BY) {
        assert.ok(en[`jarvis_by_${key}`], `jarvis_by_${key}`);
    }
    assert.ok(en.jarvis_by_model);
});

test('the key is read from the message or from its stored facts', () => {
    assert.deepEqual(answeredBy({ role: 'assistant', answered_by: 'program', answered_model: null }), { key: 'program', model: null });
    assert.deepEqual(answeredBy({ role: 'assistant', meta: '{"answered_by":"node","answered_model":"test-model-7b"}' }), { key: 'node', model: 'test-model-7b' });
});

test('no label for an older row, the person, an unknown key or broken facts', () => {
    assert.equal(answeredBy({ role: 'assistant', meta: null }), null);
    assert.equal(answeredBy({ role: 'assistant', meta: '{"denied":"no-vision"}' }), null);
    assert.equal(answeredBy({ role: 'user', answered_by: 'rules' }), null);
    assert.equal(answeredBy({ role: 'assistant', answered_by: 'Paris is the capital' }), null);
    assert.equal(answeredBy({ role: 'assistant', meta: '{not json' }), null);
    assert.equal(answeredLabel({ role: 'assistant' }, t), '');
});

test('the label is plain words, with the model name when known', () => {
    assert.equal(answeredLabel({ role: 'assistant', answered_by: 'rules' }, t), 'Answered by the built-in rules');
    assert.equal(answeredLabel({ role: 'assistant', meta: '{"answered_by":"node","answered_model":"test-model-7b"}' }, t), 'Answered by the model this node shares (test-model-7b)');
    assert.equal(answeredLabel({ role: 'assistant', answered_by: 'program' }, t), 'Answered by the agent program on this box');
});

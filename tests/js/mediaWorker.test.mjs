// node --test tests/js/mediaWorker.test.mjs
//
// Lane media-worker (W-0633): the time words of the media worker pages, and the English keys they use.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { MWK_OPEN, mwkDuration } from '../../resources/js/lib/mediaWorker.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const t = (key, params = {}) => {
    const text = en[key.replace('c_personal.', '')];
    assert.ok(text !== undefined, `missing key ${key}`);
    return text.replace(/\{(\w+)\}/g, (_, k) => String(params[k]));
};

test('a time is written in seconds, minutes or hours, and nothing is written for no value', () => {
    assert.equal(mwkDuration(t, 42), '42 s');
    assert.equal(mwkDuration(t, 300), '5 min');
    assert.equal(mwkDuration(t, 3600), '1 h');
    assert.equal(mwkDuration(t, 3900), '1 h 5 min');
    assert.equal(mwkDuration(t, null), '');
});

test('the open states are the states in which a job can still move', () => {
    assert.deepEqual(MWK_OPEN, ['queued', 'running', 'paused']);
});

test('every key the media worker pages use exists in English', () => {
    for (const file of ['Pages/Node/MediaWorker.vue', 'Pages/Personal/ContentProjects.vue', 'Pages/Personal/ContentProject.vue']) {
        const src = readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8');
        for (const [, key] of src.matchAll(/c_personal\.(mwk_[a-z_]+)/g)) {
            if (key.endsWith('_')) continue; // a key built from a state or a kind
            assert.ok(en[key] !== undefined, `${file} uses ${key}, which is not in c_personal.json`);
        }
    }
    for (const state of ['queued', 'running', 'paused', 'done', 'failed', 'cancelled']) assert.ok(en[`mwk_state_${state}`], state);
    for (const kind of ['recording', 'master', 'cut', 'captions', 'translated_captions']) assert.ok(en[`mwk_item_${kind}`], kind);
});

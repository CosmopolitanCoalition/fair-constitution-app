// node --test tests/js/outsidePosts.test.mjs
//
// Lane post-queue (W-0642, W-0644): the helpers of the outside posts page, and the English keys it uses.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { OPQ_STATES, opqByDay, opqDataUrl, opqIsoFromLocal, opqLocalInput, opqTextLeft, opqTextMax } from '../../resources/js/lib/outsidePosts.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const page = readFileSync(new URL('../../resources/js/Pages/Personal/OutsidePosts.vue', import.meta.url), 'utf8');

test('the data address names an organization and leaves out the person', () => {
    assert.equal(opqDataUrl('me'), '/workspace/posts/data');
    assert.equal(opqDataUrl(''), '/workspace/posts/data');
    assert.equal(opqDataUrl('0b9e6a3c-1111-4222-8333-944444444444'), '/workspace/posts/data?owner=0b9e6a3c-1111-4222-8333-944444444444');
});

test('the queue is grouped by local day, posts with no time first, in time order', () => {
    const a = new Date(2027, 0, 5, 9, 0).toISOString();
    const b = new Date(2027, 0, 5, 7, 30).toISOString();
    const c = new Date(2027, 0, 6, 10, 0).toISOString();
    const groups = opqByDay([{ id: 'a', publish_at: a }, { id: 'c', publish_at: c }, { id: 'n', publish_at: null }, { id: 'b', publish_at: b }]);
    assert.deepEqual(groups.map(g => g.day), ['', '2027-01-05', '2027-01-06']);
    assert.deepEqual(groups[1].posts.map(p => p.id), ['b', 'a']);
    assert.deepEqual(opqByDay(null), []);
});

test('a local time field and an ISO time turn into each other', () => {
    const iso = opqIsoFromLocal('2027-01-05T09:15');
    assert.equal(opqLocalInput(iso), '2027-01-05T09:15');
    assert.equal(opqIsoFromLocal(''), null);
    assert.equal(opqLocalInput(null), '');
});

test('the characters left follow the caption limit when the post carries files', () => {
    const rules = { text_max: 4096, text_max_with_files: 1024 };
    assert.equal(opqTextMax(rules, 0), 4096);
    assert.equal(opqTextMax(rules, 1), 1024);
    assert.equal(opqTextLeft('abc', { text_max: 5 }, 0), 2);
    assert.equal(opqTextLeft('abcdef', { text_max: 5 }, 0), -1);
    assert.equal(opqTextLeft('abc', null, 0), null);
});

test('every key the page uses is in the English file', () => {
    const used = new Set([...page.matchAll(/c_personal\.(opq_[a-z_]*[a-z])(?![a-z_])/g)].map(m => m[1]));
    for (const s of OPQ_STATES) used.add(`opq_state_${s}`);
    for (const k of ['image', 'video', 'audio', 'document', 'other']) used.add(`opq_kind_${k}`);
    for (const k of ['ask', 'approve', 'cancel']) used.add(`opq_done_${k}`);
    for (const key of used) assert.ok(typeof en[key] === 'string' && en[key].length > 0, `missing ${key}`);
});

test('the place a post goes to stands before the button that approves it, and the approval sends it back', () => {
    assert.ok(page.indexOf('{{ p.goes_to }}') > 0 && page.indexOf('{{ p.goes_to }}') < page.indexOf("act(p, 'approve')\""));
    assert.match(page, /what === 'approve' && p\.goes_to \? \{ goes_to: p\.goes_to \}/);
    assert.match(page, /chosenAccount\.goes_to/);
    assert.match(page, /catch \(e\) \{[^}]*await load\(\);\s*error\.value = e\.message;/, 'after a refusal the person reads the post as it is now');
    assert.match(page, /v-if="error && refusedAt === p\.id"/, 'the reason stands at the post, because the top of the page can be out of sight');
});

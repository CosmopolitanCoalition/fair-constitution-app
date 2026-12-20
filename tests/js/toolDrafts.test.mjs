// node --experimental-vm-modules --test tests/js/toolDrafts.test.mjs
// Work row W-0525: the tools page draws the dry run of a tool and the state of a drafted tool.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DRAFT_STATES, DRY_OUTCOMES, draftChip, draftPhrases, dryView } from '../../resources/js/lib/toolDrafts.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const en = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const page = read('resources/js/Pages/Personal/AssistantTools.vue');

test('the page has a chip and words for every outcome the dry run service gives', () => {
    const outcomes = read('app/Services/Assistant/ToolDryRun.php').match(/OUTCOMES = \[([^\]]+)\]/)[1].match(/[a-z_]+/g);
    assert.deepEqual(Object.keys(DRY_OUTCOMES), outcomes);
    for (const outcome of outcomes) assert.ok(en['tdr_out_' + outcome], `tdr_out_${outcome}`);
});

test('a dry run that would change something says whether a real call asks first, and an unknown outcome reads as failed', () => {
    const view = dryView({ tool: 'tasks', outcome: 'would_change', said: 'Adds one task.', asks_first: false, values: { action: 'add', title: 'Buy milk', stop: true } });
    assert.deepEqual([view.tool, view.outcome, view.tone, view.asksFirst], ['tasks', 'would_change', 'info', false]);
    assert.deepEqual(view.values, ['action: add', 'title: Buy milk', 'stop: ✓']);
    assert.equal(dryView({ tool: 'schedule', outcome: 'would_change', asks_first: true }).asksFirst, true);
    assert.equal(dryView({ tool: 'x', outcome: 'new-outcome' }).outcome, 'failed');
    assert.equal(dryView(null).outcome, 'failed');
    assert.deepEqual(dryView({ tool: 'agenda', outcome: 'ran', said: 'Lunch at 12.', values: [] }).values, []);
});

test('a drafted tool shows as active only in the state active, and every state has its words', () => {
    const states = [...read('app/Services/Assistant/ToolDrafts.php').matchAll(/=> '(active|withdrawn|waiting|inactive)',/g)].map((m) => m[1]);
    assert.deepEqual([...new Set(states)].sort(), Object.keys(DRAFT_STATES).sort(), 'the page knows every state the service gives');
    for (const state of Object.keys(DRAFT_STATES)) assert.ok(en['tdr_state_' + state], `tdr_state_${state}`);
    assert.equal(draftChip('active').tone, 'ok');
    for (const state of ['inactive', 'waiting', 'withdrawn', 'published', undefined]) assert.notEqual(draftChip(state).tone, 'ok', `${state} is not drawn as active`);
    assert.equal(draftChip('published').state, 'inactive');
});

test('the phrases typed in one field are split, cleaned and limited', () => {
    assert.deepEqual(draftPhrases(' I am leaving now ,time   to go;\n\ntime to go, '), ['I am leaving now', 'time to go']);
    assert.deepEqual(draftPhrases('a b, c d, e f', 2), ['a b', 'c d']);
    assert.deepEqual(draftPhrases(''), []);
});

test('the page calls the dry run and the draft routes, and no field of it hides what is typed', () => {
    for (const address of ["'/settings/tools/dry'", "'/settings/tools/drafts'", '`/settings/tools/drafts/${d.id}/publish`', '`/settings/tools/drafts/${d.id}`']) assert.ok(page.includes(address), address);
    assert.doesNotMatch(page, /type="password"/);
    // Every word of the new parts comes from the catalogue.
    for (const key of [...page.matchAll(/c_personal\.(tdr_[a-z_]+)'/g)].map((m) => m[1])) {
        if (key.endsWith('_')) continue; // a key built from a state or an outcome, checked above
        assert.ok(en[key], `${key} is in the English catalogue`);
    }
});

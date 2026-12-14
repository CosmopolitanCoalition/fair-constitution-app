// node --test tests/js/contentBoard.test.mjs
//
// Lane content-board (W-0639): the helpers of the content board page, and the English keys it uses.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { CBD_FEED_KIND, CBD_STAGES, cbdColumns, cbdCount, cbdDataUrl, cbdJobOpen } from '../../resources/js/lib/contentBoard.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));

test('the board data address names an organization and leaves out the person', () => {
    assert.equal(cbdDataUrl('me'), '/workspace/content/board/data');
    assert.equal(cbdDataUrl(''), '/workspace/content/board/data');
    assert.equal(cbdDataUrl('0b9e6a3c-1111-4222-8333-944444444444'), '/workspace/content/board/data?owner=0b9e6a3c-1111-4222-8333-944444444444');
});

test('the columns follow the stage order and a missing stage is an empty column', () => {
    const board = { stages: CBD_STAGES, columns: [{ stage: 'cut', cards: [{ id: 'a' }] }, { stage: 'recording', cards: [{ id: 'b' }, { id: 'c' }] }] };
    const cols = cbdColumns(board);
    assert.deepEqual(cols.map(c => c.stage), CBD_STAGES);
    assert.deepEqual(cols[0].cards.map(c => c.id), ['b', 'c']);
    assert.deepEqual(cols[4].cards, []);
    assert.equal(cbdCount(board), 3);
    assert.deepEqual(cbdColumns(null).map(c => c.stage), CBD_STAGES);
});

test('a card shows the step count only while its job can still move', () => {
    assert.equal(cbdJobOpen({ job: { state: 'running' } }), true);
    assert.equal(cbdJobOpen({ job: { state: 'paused' } }), true);
    assert.equal(cbdJobOpen({ job: { state: 'failed' } }), false);
    assert.equal(cbdJobOpen({ job: null }), false);
});

test('the board listens to the change feed kind the node writes', () => {
    assert.equal(CBD_FEED_KIND, 'media_project');
    const feed = readFileSync(new URL('../../app/Services/Personal/ChangeFeed.php', import.meta.url), 'utf8');
    assert.ok(feed.includes("'media_project'"), 'ChangeFeed::KINDS accepts media_project');
});

test('every key the content board uses exists in English', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/Personal/ContentBoard.vue', import.meta.url), 'utf8');
    for (const [, key] of src.matchAll(/c_personal\.((?:cbd|mwk)_[a-z_]+)/g)) {
        if (key.endsWith('_')) continue; // a key built from a stage or a state
        assert.ok(en[key] !== undefined, `ContentBoard.vue uses ${key}, which is not in c_personal.json`);
    }
    for (const stage of CBD_STAGES) assert.ok(en[`cbd_stage_${stage}`], stage);
    assert.ok(en.cbd_open_board);
});

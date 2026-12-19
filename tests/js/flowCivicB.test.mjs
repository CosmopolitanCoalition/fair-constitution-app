// node --test tests/js/flowCivicB.test.mjs
//
// Lane GF3-B - the ranked-ballot and board-chair-vote flows:
//   - every catalogue key the Ballot* and Board* screens use (through their w() helper) exists in
//     c_flow_civic_b, the catalogue of both flows (flowEngine.test.mjs checks the t() keys against
//     c_flow only);
//   - the rank screens move by buttons only (touch, keyboard, remote): no drag handlers;
//   - the ranked ballot's cast step seals its ranking, the rank step answers no names, and both
//     act steps of the board chair vote are not hands-free;
//   - each flow ends with three or four check questions.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const DIR = 'resources/js/Pages/Flows/screens/';
const MINE = readdirSync(new URL('../../' + DIR, import.meta.url)).filter((f) => /^(Ballot|Board)[A-Z]\w*\.vue$/.test(f));

test('the civic screens compile and every w() key exists in c_flow_civic_b', () => {
    const cat = json('resources/js/i18n/locales/en/c_flow_civic_b.json');
    assert.ok(MINE.length >= 8, 'the Ballot and Board screens are found');
    const missing = [];
    for (const f of MINE) {
        const src = read(DIR + f);
        const { descriptor, errors } = parse(src, { filename: f });
        assert.deepEqual(errors, [], f);
        compileScript(descriptor, { id: f });
        for (const m of src.matchAll(/\bw\('([a-z0-9_]+)'/g)) if (!(m[1] in cat)) missing.push(f + ': ' + m[1]);
    }
    assert.deepEqual(missing, []);
});

test('the flow files name only keys of c_flow_civic_b', () => {
    const cat = json('resources/js/i18n/locales/en/c_flow_civic_b.json');
    for (const id of ['ranked-ballot', 'board-chair-vote']) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_civic_b');
        const keys = [def.title, ...def.launch.map((l) => l.label)];
        for (const s of def.steps) {
            keys.push(...['title', 'lede', 'say'].map((k) => s[k]).filter(Boolean), 'ch_' + s.chapter);
            for (const q of s.questions || []) keys.push(q.q, ...q.options.map((o) => o.label));
        }
        assert.deepEqual(keys.filter((k) => !(k in cat)), [], id);
    }
});

test('the rank screens move by buttons only: no drag', () => {
    for (const f of ['BallotRanker.vue', 'BallotRank.vue', 'BoardRank.vue']) {
        const src = read(DIR + f);
        assert.doesNotMatch(src, /draggable|@drag|ondrag|@pointermove|@touchmove/, f);
    }
    const ranker = read(DIR + 'BallotRanker.vue');
    for (const act of ['add', 'up', 'down', 'remove']) assert.match(ranker, new RegExp(`data-act="${act}"`), act);
});

test('the ballot ranking is sealed; the board chair acts are not hands-free', () => {
    const rb = json('resources/flows/ranked-ballot.json');
    const cast = rb.steps.find((s) => s.id === 'cast');
    assert.equal(cast.act.form, 'F-IND-007');
    assert.deepEqual(cast.act.sealed, ['rankings']);
    assert.ok(!('rankings' in cast.act.payload), 'the ranking is never read from the run');
    assert.notEqual(cast.handsFree, true);
    assert.deepEqual(rb.steps.find((s) => s.id === 'rank').valid, { eq: ['answers.rank.ready', true] });
    // The rank screen answers { ready } only: no name and no order goes into the run.
    const rank = read(DIR + 'BallotRank.vue');
    assert.doesNotMatch(rank, /answer\(\{[^}]*(rankings|list|names)/);
    assert.match(read(DIR + 'BallotCast.vue'), /flow\.act\(\{ rankings: /);

    const bc = json('resources/flows/board-chair-vote.json');
    for (const id of ['open-ballot', 'cast']) assert.equal(bc.steps.find((s) => s.id === id).handsFree, false, id);
    assert.deepEqual(bc.audience, ['R-26', 'R-27']);
    assert.deepEqual(rb.audience, ['R-04']);
});

test('each flow ends with three or four check questions', () => {
    for (const id of ['ranked-ballot', 'board-chair-vote']) {
        const def = json('resources/flows/' + id + '.json');
        const last = def.steps[def.steps.length - 1];
        assert.equal(last.kind, 'check', id);
        assert.ok(last.questions.length >= 3 && last.questions.length <= 4, id);
    }
});

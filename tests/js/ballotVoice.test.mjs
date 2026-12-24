// node --experimental-vm-modules --test tests/js/ballotVoice.test.mjs
//
// Work row W-0962: THE WORDS OF A BALLOT, SAID WITH THE PERSON'S OWN BALLOT PAGE IN FRONT.
// The node answers such a turn of the drawer with `ballot_page` (tests/Feature/Flows/
// RankedBallotFlowTest.php proves the answer). Here the browser side is proved, on the real pages:
//   1. the drawer gives the answer to the page in front and keeps none of it in the thread or in a store;
//   2. one ranking is said on the ranked ballot page, and the order is read from the page;
//   3. one approval is said on the open ballot page, and the mark is read from the page; the request
//      is the request a tap on the switch makes.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { h } from 'vue';
import * as Say from '../../resources/js/lib/say.js';
import { mountCivic } from './lib/civicMount.mjs';
import { settle } from './lib/sfcMount.mjs';
import { BALLOT_ACT, marksFromVoice, rankedFromVoice, readBallotAct } from '../../resources/js/lib/ballotVoice.js';

/* A stand-in for lib/spokenAct.js: the page registers its handler, and the test gives the act the drawer gives. */
function spoken() {
    const handlers = {};
    return { stub: { '@/lib/spokenAct.js': { useSpoken: (act, fn) => { handlers[act] = fn; }, sayToPage() {}, holdForPage() {} } },
        give: async (arg) => { handlers[BALLOT_ACT]?.(arg); await settle(); } };
}

const race = { id: 'r1', election_id: 'e1', label: 'Council', phase: 'ranked', seats: 2, finalist_count: 3, ranked_closes_at: null };
const finalists = ['Ada', 'Ben', 'Cy'].map((name, i) => ({ candidacy_id: 'c' + i, name, profile_href: '/people/' + i }));
const ranked = (state, order, extra = {}) => ({ kind: 'ranked', election: 'e1', race: 'r1', state, order, ...extra });

test('the act: only the two kinds are read, and only for the election and the race the page shows', () => {
    assert.equal(readBallotAct(null), null);
    assert.equal(readBallotAct({ kind: 'other', election: 'e1' }), null);
    assert.equal(readBallotAct('{not json'), null);
    assert.equal(readBallotAct(JSON.stringify(ranked('ranking', ['c0']))).kind, 'ranked');
    const page = { electionId: 'e1', raceId: 'r1', finalists, current: [] };
    assert.equal(rankedFromVoice(ranked('ranking', ['c0'], { race: 'r2' }), page), null, 'another race');
    assert.equal(rankedFromVoice(ranked('ranking', ['c0'], { election: 'e2' }), page), null, 'another election');
    assert.equal(rankedFromVoice(ranked('ranking', ['c0'], { race: null }), page), null, 'no race named');
    // The said order, without a doubled id and without an id the page does not list.
    const said = rankedFromVoice(ranked('ranking', ['c2', 'zz', 'c0', 'c2']), page);
    assert.deepEqual(said.ranking.map((e) => [e.id, e.name]), [['c2', 'Cy'], ['c0', 'Ada']]);
    assert.equal(said.review, false);
    assert.equal(rankedFromVoice(ranked('review', ['c1']), page).review, true);
    assert.equal(rankedFromVoice(ranked('review', []), page).review, false, 'an empty order is not reviewed');
    assert.deepEqual(rankedFromVoice(ranked('cast', []), page), { ranking: [], review: false, reload: true });
    assert.equal(rankedFromVoice(ranked('other', ['c1']), page).ranking, null, 'the list is kept');
    const open = { kind: 'open', election: 'e1', race: 'r1', marks: [{ id: 'c1', on: true }, { id: 7, on: true }, { id: 'c2', on: 'yes' }] };
    assert.deepEqual(marksFromVoice(open, { electionId: 'e1', raceId: 'r1' }), [{ id: 'c1', on: true }]);
    assert.deepEqual(marksFromVoice(open, { electionId: 'e1', raceId: 'r9' }), []);
    assert.deepEqual(marksFromVoice(ranked('ranking', ['c1']), { electionId: 'e1', raceId: 'r1' }), []);
});

test('the file keeps nothing: no storage, no log, no request', async () => {
    const src = await readFile(new URL('../../resources/js/lib/ballotVoice.js', import.meta.url), 'utf8');
    const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    assert.doesNotMatch(code, /localStorage|sessionStorage|indexedDB|console\.|axios|fetch\(|document\.cookie/);
});

/* ---------------------------------------------------------------- 1. the drawer */

async function drawer(reply) {
    const source = await readFile(new URL('../../resources/js/composables/useAssistant.js', import.meta.url), 'utf8');
    const backoff = await readFile(new URL('../../resources/js/lib/pollBackoff.js', import.meta.url), 'utf8');
    const store = new Map();
    const posts = [];
    const events = [];
    const window = {
        location: { pathname: '/elections/e1/ranked-ballot' },
        localStorage: { getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => { store.set(k, String(v)); } },
        axios: { post: async (url, body) => { posts.push({ url, body: JSON.parse(JSON.stringify(body)) }); return { data: reply() }; } },
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        dispatchEvent: (e) => { events.push({ type: e.type, detail: e.detail }); return true; },
    };
    const document = { title: 'Ranked ballot', documentElement: { lang: 'en' }, querySelectorAll: () => [], addEventListener() {}, querySelector: () => null };
    const context = vm.createContext({ window, document, console });
    const mod = new vm.SourceTextModule(source, { context, identifier: 'useAssistant.js' });
    await mod.link((spec) => (spec === '../lib/pollBackoff.js' ? new vm.SourceTextModule(backoff, { context, identifier: 'pollBackoff.js' })
        : (([values]) => new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context }))([spec === '../lib/say.js' ? Say : Vue])));
    await mod.evaluate();
    return { api: mod.namespace.useAssistant(), posts, events, store };
}

test('the drawer gives the order to the page in front, keeps the token for the next turn, and keeps no part of the ballot', async () => {
    let n = 0;
    const answers = [
        { text: 'Your ballot page shows the order now.', mode: 'command', tool: 'flw_ballot_page', denied: null, guide: 'closed-token-9',
            ballot_page: ranked('ranking', ['cand-cyrilla-01', 'cand-adalbert-02']) },
        { text: 'Your ballot page shows the order for your review.', mode: 'command', tool: 'flw_ballot_page', denied: null, guide: 'closed-token-10',
            ballot_page: ranked('review', ['cand-cyrilla-01', 'cand-adalbert-02']) },
    ];
    const { api, posts, events, store } = await drawer(() => answers[Math.min(n++, 1)]);
    await api.send('Rank Cyrilla first, then Adalbert');
    assert.equal(posts[0].body.screen.path, '/elections/e1/ranked-ballot', 'the turn says which page is in front');
    assert.equal(JSON.stringify(events), JSON.stringify([{ type: 'jarvis:act', detail: { act: 'ballot', arg: ranked('ranking', ['cand-cyrilla-01', 'cand-adalbert-02']) } }]));
    await api.send('cast my ballot');
    assert.equal(posts[1].body.guide, 'closed-token-9', 'the next turn carries the token of the guide');
    assert.equal(events[1].detail.arg.state, 'review');
    // The thread shows the fixed line in place of the words, and no order; the browser store holds neither.
    const thread = JSON.stringify(api.thread.value);
    const kept = JSON.stringify([...store.values()]);
    for (const part of ['Cyrilla', 'Adalbert', 'cand-cyrilla-01', 'cand-adalbert-02', 'closed-token']) {
        assert.ok(!thread.includes(part), 'the thread holds ' + part);
        assert.ok(!kept.includes(part), 'the browser store holds ' + part);
    }
    assert.match(thread, /A ballot choice\. It is not kept in the conversation\./);
});

/* ---------------------------------------------------------------- 2. the ranked ballot page */

/* The names of the ranking, top to bottom, read from the drawn page: each ranked row has a Remove button. */
const shown = (page) => page.controls().map((c) => c.name).filter((n) => n.startsWith('Remove ')).map((n) => n.slice(7));

test('a ranking said by voice: after each spoken change the ranking on the page is the order that was read back', async () => {
    const voice = spoken();
    const page = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists }, { stubs: voice.stub });
    assert.equal(page.m.errors.length, 0);
    assert.deepEqual(shown(page), []);

    await voice.give(ranked('ranking', ['c2', 'c0']));
    assert.deepEqual(shown(page), ['Cy', 'Ada'], 'the page shows the said order');
    assert.ok(page.controls().some((c) => c.name === 'Add: Ben'), 'a name that was not said is still in the list to add');
    assert.ok(!page.controls().some((c) => c.name === 'Add: Cy'));
    // A spoken change.
    await voice.give(ranked('ranking', ['c0', 'c2', 'c1']));
    assert.deepEqual(shown(page), ['Ada', 'Cy', 'Ben']);
    // The hand still works on the same list, and a spoken change after it shows too.
    await page.press('Remove Cy');
    assert.deepEqual(shown(page), ['Ada', 'Ben']);
    await voice.give(ranked('ranking', ['c1', 'c0']));
    assert.deepEqual(shown(page), ['Ben', 'Ada']);
    assert.ok(page.posts.filter((p) => p.kind === 'announce').some((p) => /order you said/.test(p.data)), 'the change is said to a screen reader');
    // An act for another race changes nothing.
    await voice.give(ranked('ranking', ['c2'], { race: 'r2' }));
    assert.deepEqual(shown(page), ['Ben', 'Ada']);
    assert.equal(page.posts.filter((p) => p.kind === 'post').length, 0, 'nothing was sent');

    // "Cast my ballot": the review card of the page opens with the order. The cast is the Commit button, one post.
    assert.ok(!page.controls().some((c) => c.name === 'Commit ballot'));
    await voice.give(ranked('review', ['c1', 'c0']));
    assert.ok(page.controls().some((c) => c.name === 'Commit ballot' && !c.disabled));
    assert.equal(page.posts.filter((p) => p.kind === 'post').length, 0, 'the review casts nothing');
    await page.press('Commit ballot');
    const sent = page.posts.filter((p) => p.kind === 'post');
    assert.equal(sent.length, 1);
    assert.equal(sent[0].url, '/elections/e1/races/r1/ballots');
    assert.equal(JSON.stringify(sent[0].data), JSON.stringify({ rankings: ['c1', 'c0'] }), 'the hand path, with the order that was shown');
});

test('a ballot cast by a spoken yes: the page drops its list and reads its state again, and posts nothing itself', async () => {
    const voice = spoken();
    const page = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists }, { stubs: voice.stub });
    await voice.give(ranked('review', ['c1', 'c0']));
    await voice.give(ranked('cast', []));
    assert.deepEqual(shown(page), []);
    assert.equal(page.posts.filter((p) => p.kind === 'post').length, 0, 'one cast: the page does not cast again');
    assert.equal(page.posts.filter((p) => p.kind === 'reload').length, 1);
});

test('the ranked ballot page takes no order when it shows no ballot (voted, or a shared display)', async () => {
    for (const shared of [{ flash: { receipt_hash: 'abc123' } }, { ownPhone: { url: 'https://box.example.org/h/1', note: '' } }]) {
        const voice = spoken();
        const page = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists }, { stubs: voice.stub, page: shared });
        await voice.give(ranked('ranking', ['c2', 'c0']));
        assert.deepEqual(shown(page), []);
        assert.ok(!page.m.text().includes('Remove Cy'));
    }
});

/* ---------------------------------------------------------------- 3. the open ballot page */

test('an approval said by voice: the open ballot page shows the mark, through the request a tap makes', async () => {
    const voice = spoken();
    const calls = [];
    const router = Object.fromEntries(['get', 'post', 'delete', 'reload'].map((method) => [method, (...args) => calls.push({ method, args })]));
    // The row of a candidate, drawn with its switch state so the test reads the mark from the page.
    const CandidateRow = { props: ['candidacy', 'approved', 'approvable', 'busy', 'showSwitch'], emits: ['toggle-approve'],
        render() { return h('li', { 'data-row': this.candidacy.id, 'data-approved': String(!!this.approved) }, this.candidacy.name); } };
    const props = Vue.reactive({ surface: {}, race: { id: 'r1', election_id: 'e1', phase: 'approval', finalist_count: 3 },
        stats: { myActiveApprovals: 0, validatedCandidates: 3 }, myApprovals: [],
        standings: finalists.map((f, i) => ({ rank: i + 1, candidacy_id: f.candidacy_id, status: 'validated', approvals: 5, delta: 0,
            candidacy: { id: f.candidacy_id, name: f.name, endorsements: { orgs: [], more_organizations: false } } })),
        filters: { q: '', organization: '', endorser: 'any', incumbents: false, approved: false },
        pagination: { pageSize: 20 }, approvable: true, inFootprint: true });
    const page = await mountCivic('resources/js/Pages/Elections/OpenBallot.vue', () => props, {
        url: '/elections/e1/open-ballot',
        globals: { window: { location: { origin: 'http://fixture.invalid' } } },
        stubs: { ...voice.stub, '@/Components/Electoral/CandidateRow.vue': { default: CandidateRow },
            '@inertiajs/vue3': { Link: { render() { return h('a', this.$slots.default?.()); } }, Head: { render: () => null }, router,
                usePage: () => ({ props: { flash: {}, errors: {} }, url: '/elections/e1/open-ballot' }) },
            '@/composables/useJourneyNudge': { useJourneyNudge: () => ({ show: Vue.ref(false), dismiss() {}, href: '/journey' }) } },
    });
    assert.equal(page.m.errors.length, 0, String(page.m.errors[0]?.stack || ''));
    const mark = (id) => page.m.find((n) => n.props['data-row'] === id)[0].props['data-approved'];
    assert.deepEqual(finalists.map((f) => mark(f.candidacy_id)), ['false', 'false', 'false']);

    // "Approve Ben."
    await voice.give({ kind: 'open', election: 'e1', race: 'r1', marks: [{ id: 'c1', on: true }] });
    assert.equal(mark('c1'), 'true', 'the page shows the mark');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].method, 'post');
    assert.match(String(calls[0].args[0]), /^\/elections\/e1\/approvals/);
    assert.equal(calls[0].args[1].candidacy_id, 'c1');
    // Two names in one sentence are set one after the other, as two taps are.
    await voice.give({ kind: 'open', election: 'e1', race: 'r1', marks: [{ id: 'c0', on: true }, { id: 'c2', on: true }] });
    assert.equal(calls.length, 1, 'the next mark waits for the request in the air');
    calls[0].args.at(-1).onSuccess?.(); calls[0].args.at(-1).onFinish?.(); await settle();
    assert.equal(calls.length, 2);
    calls[1].args.at(-1).onSuccess?.(); calls[1].args.at(-1).onFinish?.(); await settle();
    assert.equal(calls.length, 3);
    calls[2].args.at(-1).onSuccess?.(); calls[2].args.at(-1).onFinish?.(); await settle();
    assert.deepEqual(finalists.map((f) => mark(f.candidacy_id)), ['true', 'true', 'true']);

    // "Clear Ben."
    await voice.give({ kind: 'open', election: 'e1', race: 'r1', marks: [{ id: 'c1', on: false }] });
    assert.equal(mark('c1'), 'false', 'the page clears the mark');
    assert.equal(calls[3].method, 'delete');
    assert.match(String(calls[3].args[0]), /^\/elections\/e1\/approvals\/c1/);
    calls[3].args.at(-1).onSuccess?.(); calls[3].args.at(-1).onFinish?.(); await settle();
    // An act for another race changes nothing.
    await voice.give({ kind: 'open', election: 'e1', race: 'r2', marks: [{ id: 'c0', on: false }] });
    assert.equal(calls.length, 4);
    assert.equal(mark('c0'), 'true');
});

// node --experimental-vm-modules --test tests/js/flowLegWalk.test.mjs
//
// Lane GF5-A: the flow page (Pages/Flows/Run.vue) walked step by step for the three legislature
// flows: speaker-session, committee-meeting and sign-petition. The page is compiled and mounted in
// a vm with its real navigator, run client and screens (Leg2Facts among them); the network is a
// stub that answers each read service in the shape its PHP service answers
// (app/Services/Flows/Civic: SpeakerSessionFlow, CommitteeMeetingFlow, PetitionFlow).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name}; a step with a read reads once;
//   - the count against its threshold shows as a meter with its words;
//   - a real run whose read says the person cannot act offers the practice of the same flow;
//   - the flow files hold the shape the lane promises: audience, group, learn, minutes, launch,
//     an act label on every act, three or four check questions, plain words ("box", never "node").
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['speaker-session', 'committee-meeting', 'sign-petition'];
const CAT = englishCatalogue();
const LEG = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_leg.')).map(([k, v]) => [k.slice('c_flow_leg.'.length), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */

const GUIDES = {
    speaker: 'app/Services/Flows/Civic/SpeakerSessionFlow.php',
    committee: 'app/Services/Flows/Civic/CommitteeMeetingFlow.php',
    petition: 'app/Services/Flows/Civic/PetitionFlow.php',
};
/** The KEYS list of a guide: every line key it may answer. */
const keysOf = (file) => [...read(file).match(/KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1]);
const SAMPLE = { by: 'Sample member A', hours: 24, place: 'Sampleton', n: 5, q: 3, days: 90, date: '2027-03-01', p: 4, more: 1, text: 'Shall we meet on Mondays?',
    yes: 2, no: 2, abstain: 0, left: 1, name: 'Sample committee', title: 'Sample bill', r: 2, need: 5, pct: '5', pop: 100, have: 4, checked: 5, valid: 4 }; // W-0870 the board's check of the signatures
const line = (key) => ({ key, args: { ...SAMPLE }, keys: {} });

function facts(service, mode, subject) {
    const found = mode === 'practice' || Boolean(subject);
    const guide = service.startsWith('petition.') ? 'petition' : service.startsWith('committee.') ? 'committee' : 'speaker';
    const first = { 'speaker.chamber': 'sp_none', 'committee.room': 'cm_none', 'petition.read': 'pt_none' }[service];
    const tag = mode === 'practice' ? { practice: true } : {};
    if (first && !found) {
        return { service, status: 'read', words: '', found: false, may_act: false, offer_practice: true, why: 'none', lines: [line(first), line('gate_practice')] };
    }
    const lines = keysOf(GUIDES[guide]).map(line);
    const meter = ['speaker.quorum', 'committee.bill', 'petition.read', 'petition.count'].includes(service) ? { meter: { have: 4, need: 5 } } : {};
    return { service, status: 'read', words: '', found: true, may_act: mode === 'practice', offer_practice: mode !== 'practice', lines, ...meter, ...tag };
}

const noop = () => {};
function network(def, run) {
    const log = [];
    const reply = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) {
            const s = def.steps.find((x) => x.id === step);
            return reply(facts(s.read.service, run.mode, run.subject));
        }
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return reply({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-SPK-001' };
            run.acts = { ...run.acts, [act]: rec };
            return reply({ act: rec, again: false, ...run });
        }
        return reply({ ...run });
    }
    return { fetch, log, reads: () => log.filter((l) => l.startsWith('GET ') && l.includes('/steps/')).length };
}

async function page(net) {
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } } },
            '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, speak: async () => {} },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), location: { pathname: '/flows/x', assign: noop } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {} }, getElementById: () => null },
            localStorage: { getItem: () => null, setItem: noop },
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/Flows/screens/', import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load('resources/js/Pages/Flows/screens/' + f) };
    }
    loader.context.__glob = () => screens;
    return loader.load('resources/js/Pages/Flows/Run.vue');
}

const runOf = (id, at, mode, extra = {}) => ({ id: 'run-1', flow: id, version: 1, mode, subject: '', at, answers: {}, acts: {}, pass: 1, finished: false, path: [], ...extra });
const LOADING = new Set(['c_flow', 'c_flow_leg'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k)).map(([, v]) => v)));
function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}

for (const id of FLOWS) {
    const def = json('resources/flows/' + id + '.json');
    const subjectKind = def.launch.find((l) => l.subject)?.subject;
    for (const [mode, subject] of [['practice', ''], ['real', subjectKind + ':0b6d2c1e-1111-4222-8333-944455556666'], ['real', '']]) {
        test(`${id} (${mode}${mode === 'real' ? (subject ? ', named' : ', nothing named') : ''}): every step resolves, leaves its loading words and shows no raw key`, async () => {
            const problems = [];
            for (const s of def.steps) {
                const run = runOf(id, s.id, mode, { subject });
                const net = network(def, run);
                const P = await page(net);
                const m = mount(P, { definition: def, run: { ...run } });
                await settle(12);
                const text = m.text();
                const where = `${id}/${s.id} (${s.kind}${s.screen ? ' ' + s.screen : ''})`;
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                if (!m.find((n) => n.props.id === 'fs-h').length) problems.push(where + ': no screen title (the screen did not resolve)');
                for (const w of LOADING) if (text.includes(w)) problems.push(where + ': still shows "' + w + '"');
                const raw = rawKeys(text);
                if (raw.length) problems.push(where + ': raw text ' + raw.join(', '));
                const reads = net.reads();
                if (reads !== (s.read ? 1 : 0)) problems.push(where + ': ' + reads + ' reads');
                if (s.read && mode === 'practice' && ['speaker.quorum', 'committee.bill', 'petition.count'].includes(s.read.service)) {
                    const meters = m.find((n) => n.tag === 'meter');
                    if (meters.length !== 1) problems.push(where + ': no meter');
                    else if (meters[0].props.value !== 4 || meters[0].props.max !== 5 || meters[0].props['aria-label'] !== '4 of 5') problems.push(where + ': meter ' + JSON.stringify(meters[0].props));
                    if (!text.includes('4 of 5')) problems.push(where + ': the meter has no words');
                }
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('a real run the person cannot act in offers the practice of the same flow', async () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        const first = def.steps[0];
        const run = runOf(id, first.id, 'real');
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const links = m.find((n) => n.tag === 'a' && String(n.props.href || '').endsWith('?mode=practice'));
        assert.equal(links.length, 1, id + ': ' + m.text());
        assert.ok(m.text().includes(LEG.gate_practice), id);
        m.unmount();
    }
});

test('the line keys of the three guides and the move labels exist in c_flow_leg', () => {
    const keys = [...keysOf(GUIDES.speaker), ...keysOf(GUIDES.committee), ...keysOf(GUIDES.petition)];
    assert.deepEqual(keys.filter((k) => !(k in LEG)), []);
    const statuses = [...read('app/Models/Petition.php').matchAll(/const STATUS_[A-Z_]+ = '([a-z_]+)'/g)].map((m) => 'pt_status_' + m[1]);
    assert.deepEqual(statuses.filter((k) => !keysOf(GUIDES.petition).includes(k)), [], 'every petition state has its line');
    for (const f of ['sample-session', 'sample-committee', 'sample-petition']) {
        for (const mv of json('resources/flows/scenarios/' + f + '.json').moves) assert.ok(LEG[mv.label], f + ': ' + mv.label);
    }
});

test('the flow files: who, where, what is learnt, an act label on every act, three or four check questions, plain words', () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_leg', id);
        assert.ok(def.audience.length && !def.audience.includes('anyone'), id + ': audience');
        assert.ok(['legislator', 'voter'].includes(def.group), id + ': group');
        assert.ok(LEG[def.learn] && Number.isInteger(def.minutes), id + ': learn, minutes');
        assert.ok(def.launch.some((l) => l.subject), id + ': a launch on the page of its act');
        assert.deepEqual(def.modes, ['real', 'practice'], id);
        for (const s of def.steps.filter((x) => x.kind === 'act')) assert.ok(LEG[s.act.label], id + '/' + s.id + ': act label');
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 3 && check.questions.length <= 4, id + ': check questions');
        // A check never gives its answer away by the order of its options.
        assert.ok(check.questions.some((q) => q.options[0].value !== q.answer), id + ': the right answer is not always first');
    }
    for (const [k, v] of Object.entries(LEG)) {
        assert.doesNotMatch(v, /—/, k);
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
    }
});

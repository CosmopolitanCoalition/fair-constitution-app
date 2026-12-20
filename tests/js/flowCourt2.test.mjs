// node --experimental-vm-modules --test tests/js/flowCourt2.test.mjs
//
// Lane GF6-A - the court room guides: jury-service, witness-testimony, judge-verdict, file-appeal.
//   - the flow page (Pages/Flows/Run.vue) walked step by step in both modes, in a vm with its real
//     navigator and screens: every step resolves to a screen, leaves its loading words, shows no raw
//     key and no unfilled {name}, and reads once. The network answers each read service in the shape
//     its PHP service answers (app/Services/Flows/Civic/CourtRoomGuide.php);
//   - every line key the guide names, and every w() key of the Crt2 screens, is in c_flow_court2;
//   - each flow has audience, group, learn, minutes, launch, an act label on every act, short
//     assistant lines, and ends with three or four check questions;
//   - the acts are the real forms and the allow-listed services of the guide.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['jury-service', 'witness-testimony', 'judge-verdict', 'file-appeal'];
const CAT = englishCatalogue();
const MINE = json('resources/js/i18n/locales/en/c_flow_court2.json');
const DIR = 'resources/js/Pages/Flows/screens/';
const SCREENS = readdirSync(new URL('../../' + DIR, import.meta.url)).filter((f) => /^Crt2[A-Z]\w*\.vue$/.test(f));
const GUIDE = read('app/Services/Flows/Civic/CourtRoomGuide.php');

/** Every line key the guide names: the literals, and the keys its stage, seat, status and outcome lines build. */
function guideKeys() {
    const keys = new Set();
    for (const m of GUIDE.matchAll(/'(cr_[a-z0-9_]*[a-z0-9])'/g)) keys.add(m[1]);
    for (const s of ['filed', 'accepted', 'paneled', 'jury_empaneled', 'heard', 'deliberation', 'decided', 'sentenced', 'closed', 'dismissed', 'appealed', 'verdict_stands']) keys.add('cr_state_' + s);
    for (const s of ['panel', 'court', 'none']) keys.add('cr_seat_' + s);
    for (const s of ['juror', 'alternate']) keys.add('cr_jy_seat_' + s);
    for (const s of ['summoned', 'screening', 'cleared', 'excused', 'empaneled', 'discharged']) keys.add('cr_jy_status_' + s);
    for (const m of GUIDE.match(/OUTCOMES = \[([^\]]*)\]/)[1].matchAll(/'([a-z_]+)'/g)) keys.add('cr_outcome_' + m[1]);
    return [...keys];
}
const KEYS = guideKeys();
const line = (key, args = {}, keys = {}) => ({ key, args, keys });
const SAMPLE = { title: 'Sample case', docket: 'case-sample-1', court: 'Sample town court', n: 3, pool: 3, seats: 3, alternates: 0,
    for: 3, against: 0, cast: 1, text: 'Sample finding.', date: '2027-01-31', days: 30 };

/* ---- The read services, in the shapes CourtRoomGuide answers. ---- */
function facts(service, mode, subject) {
    const tag = mode === 'practice' ? { practice: true } : {};
    const all = KEYS.filter((k) => !/^cr_link_|^cr_outcome_/.test(k))
        .map((k) => line(k, SAMPLE, MINE[k]?.includes('{outcome}') ? { outcome: 'cr_outcome_liable' } : {}));
    if (!subject && mode !== 'practice') {
        return { status: 'read', words: '', lines: [line('cr_try_practice')], links: [], found: false, may_act: false, why: 'none', offer_practice: true };
    }
    const links = mode === 'practice' ? [] : [{ key: 'cr_link_case', args: { title: 'Sample case' }, href: '/cases/x' },
        { key: 'cr_link_summons', href: '/judiciary/jury/x' }, { key: 'cr_link_room', href: '/rooms/court/x' }];
    switch (service) {
        case 'jury.summons': case 'witness.room': case 'verdict.case': case 'appeal.case':
            return { status: 'read', words: '', lines: all, links, found: true, may_act: true, offer_practice: false, ...tag };
        default: throw new Error('no shape for ' + service);
    }
}

/* ---- The page in a vm, with a stub network (the pattern of flowCitizen.test.mjs). ---- */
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
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-JDG-012' };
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
            fetch: (url, opts) => net.fetch(url, opts),
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../' + DIR, import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load(DIR + f) };
    }
    loader.context.__glob = () => screens;
    return loader.load('resources/js/Pages/Flows/Run.vue');
}

const runOf = (id, at, mode, extra = {}) => ({ id: 'run-1', flow: id, version: 1, mode, subject: '', at, answers: {}, acts: {}, pass: 1, finished: false, path: [], ...extra });
const LOADING = new Set(['c_flow', 'c_flow_court2'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k.slice(ns.length + 1))).map(([, v]) => v)));

function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}

for (const id of FLOWS) {
    const def = json('resources/flows/' + id + '.json');
    for (const mode of ['practice', 'real']) {
        test(`${id} (${mode}): every step resolves, leaves its loading words, reads once and shows no raw key`, async () => {
            const problems = [];
            for (const s of def.steps) {
                const run = runOf(id, s.id, mode, mode === 'real' ? { subject: 'case:0b6d2c1e-1111-4222-8333-944455556666' } : {});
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
                if (net.reads() !== (s.read ? 1 : 0)) problems.push(where + ': ' + net.reads() + ' reads');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('the facts screen with no case in real mode offers the practice run', async () => {
    const def = json('resources/flows/jury-service.json');
    const run = runOf('jury-service', 'summons', 'real');
    const net = network(def, run);
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    assert.match(m.text(), new RegExp(MINE.cr_try_practice));
    assert.match(m.text(), new RegExp(MINE.practice_open));
    m.unmount();
});

test('every line key of the guide and every w() key of the Crt2 screens is in c_flow_court2', () => {
    assert.ok(KEYS.length > 50, 'the guide keys are found');
    assert.deepEqual(KEYS.filter((k) => !(k in MINE)), []);
    assert.deepEqual(SCREENS, ['Crt2Facts.vue']);
    const missing = [];
    for (const f of SCREENS) {
        const src = read(DIR + f);
        const { descriptor, errors } = parse(src, { filename: f });
        assert.deepEqual(errors, [], f);
        compileScript(descriptor, { id: f });
        for (const m of src.matchAll(/\b(?:w|practice|loading|failed): '([a-z0-9_]+)'/g)) if (!(m[1] in MINE)) missing.push(f + ': ' + m[1]);
    }
    assert.deepEqual(missing, []);
    for (const s of ['jury', 'witness', 'judge', 'appeal']) {
        for (const mv of json('resources/flows/scenarios/sample-' + s + '-case.json').moves) assert.ok(MINE[mv.label], mv.label);
    }
});

test('each flow: audience, group, learn, minutes, launch, an act label on every act, short lines, three or four check questions', () => {
    const launch = json('resources/js/i18n/locales/en/c_flow_launch.json');
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_court2', id);
        assert.ok(def.audience.length && def.learn in MINE && def.minutes > 0 && def.launch.length, id);
        assert.ok(('group_' + def.group) in launch, id + ' group');
        for (const s of def.steps) {
            const words = String(MINE[s.say] || '').split(/\s+/).length;
            assert.ok(words <= 45, id + '/' + s.id + ': the assistant line has ' + words + ' words');
            assert.doesNotMatch(MINE[s.say] + ' ' + (MINE[s.lede] || ''), /\u2014|\u2013|\bnode\b/i, id + '/' + s.id);
        }
        for (const s of def.steps.filter((x) => x.kind === 'act')) {
            assert.ok(MINE[s.act.label], id + '/' + s.id);
            assert.notEqual(s.handsFree, true, id + '/' + s.id);
        }
        const last = def.steps[def.steps.length - 1];
        assert.equal(last.kind, 'check', id);
        assert.ok(last.questions.length >= 3 && last.questions.length <= 4, id);
        assert.equal(def.modes.includes('practice') && typeof def.practice, 'string', id);
    }
    const acts = (id) => json('resources/flows/' + id + '.json').steps.filter((s) => s.kind === 'act').map((s) => s.act.form || s.act.service);
    // Work row W-0863: the practice branch where one juror votes differently records the vote in its own step.
    assert.deepEqual(acts('jury-service'), ['jury.screening', 'jury.vote', 'jury.vote']);
    assert.deepEqual(acts('witness-testimony'), ['witness.hand']);
    assert.deepEqual(acts('judge-verdict'), ['F-JDG-012', 'F-JDG-015']);
    assert.deepEqual(acts('file-appeal'), ['F-IND-027']);
    const svc = read('app/Services/Flows/FlowActs.php');
    for (const s of ['jury.summons', 'jury.screening', 'jury.vote', 'witness.room', 'witness.hand', 'witness.stand', 'verdict.case', 'appeal.case']) {
        assert.match(svc, new RegExp("'" + s.replace('.', '\\.') + "' => \\[.*'class' => Civic\\\\CourtRoomGuide::class"), s);
    }
});

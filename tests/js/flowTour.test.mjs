// node --experimental-vm-modules --test tests/js/flowTour.test.mjs
//
// Lane T1: the grand tour of the guided flows.
//   1. the tour file (resources/flows/tour/tour.json): every flow file is in exactly one chapter, in the
//      order of a first-time viewer; the flows the tour cannot play are named with a reason the page holds;
//   2. the player (resources/js/flows/tourPlayer.js) plays EVERY flow of the tour to its end with the page's
//      own navigator and the script the server gives (the first `prove` walk of the flow's scenario): every
//      step that needs an answer gets it from the script, every act is done once, an answer that names a
//      read is the value the step read;
//   3. a check step waits for the viewer; in "watch" the tour answers it;
//   4. the controls: play, pause, one step back, one step on, skip this guide; the words and the keys;
//   5. the flow page with a `tour` prop: the tour bar in place of the practice banner, Play in the bar of
//      the page, Next is one step on; the door page states the boundary of sample data.
// The play on a database, with the proof that nothing stays: `php artisan tour:prove` (FlowPracticeProofTest).
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import * as engine from '../../resources/js/flows/engine.js';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { createTourPlayer, readSteps, readingMs, resolveRead, tourKey, tourWord } from '../../resources/js/flows/tourPlayer.js';
import { createTourListener } from '../../resources/js/flows/tourListen.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const noop = () => {};
const TOUR = json('resources/flows/tour/tour.json');
const WORDS = json('resources/js/i18n/locales/en/c_flow_tour.json');
const FLOW_IDS = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json')).map((f) => f.slice(0, -5)).sort();
const defOf = (id) => json('resources/flows/' + id + '.json');
const FACTS = { mode: 'practice', variant: null, signed_in: true, subject: { named: true } };
const ORDER = TOUR.chapters.flatMap((c) => c.flows).filter((id) => !(id in TOUR.cannot));

/** The script of a flow, as App\Services\Flows\Tour\FlowTour::script makes it. */
function scriptOf(def) {
    const walk = json('resources/flows/scenarios/' + def.practice + '.json').prove[0];
    const checks = {};
    for (const s of def.steps) if (s.kind === 'check') checks[s.id] = Object.fromEntries(s.questions.map((q) => [q.id, q.answer]));
    return { walk: walk.name, answers: walk.answers || {}, sealed: walk.sealed || {}, expect: walk.expect || {}, checks };
}

/** What the steps read: every path a script names holds a value. */
function readsOf(script) {
    const out = {};
    const walkIn = (v) => {
        if (Array.isArray(v)) v.forEach(walkIn);
        else if (v && typeof v === 'object') Object.values(v).forEach(walkIn);
        else if (typeof v === 'string' && v.startsWith('read.')) {
            const parts = v.split('.').slice(1);
            let at = out;
            parts.forEach((p, i) => { at = at[p] ??= i === parts.length - 1 ? 'value of ' + v : {}; });
        }
    };
    walkIn([script.answers, script.sealed]);
    return out;
}

/** A fake flow API over the server rules (engine.js; App\Services\Flows\FlowRuns), for a tour run. */
function server(def, script) {
    const run = { id: 'r1', flow: def.id, version: 1, mode: 'practice', subject: 'tour', variant: null, signed_in: true, at: engine.firstStep(def.steps, {}, FACTS),
        answers: {}, acts: {}, pass: 1, finished: false };
    const reads = readsOf(script);
    const calls = { acts: [], answers: [], reads: [], sealed: {} };
    const out = () => structuredClone(run);
    const stepOf = (id) => def.steps.find((s) => s.id === id);
    const refuse = (m) => { throw new Error(m); };
    return {
        run, calls,
        api: {
            answer: async (id, values) => {
                const s = stepOf(id);
                calls.answers.push(id);
                if (JSON.stringify(values).includes('"read.')) refuse('An answer that names a read was not read: ' + id);
                if (s.kind === 'check') {
                    const again = s.questions.filter((q) => values.values?.[q.id] !== q.answer).map((q) => q.id);
                    run.answers[id] = { values: values.values, right: s.questions.length - again.length, of: s.questions.length, passed: again.length === 0, again };
                } else run.answers[id] = values;
                return out();
            },
            next: async (from, skip = false) => {
                const s = stepOf(from);
                if (s.kind === 'act' && !run.acts[from]) refuse('This step files its act first.');
                if (['choice', 'input', 'check'].includes(s.kind) && !s.optional && !(from in run.answers)) refuse('Choose or fill in first.');
                if (!(skip && s.optional) && !engine.canGoOn(def.steps, from, run.answers, FACTS)) refuse('Choose or fill in first.');
                const n = engine.nextStep(def.steps, from, run.answers, FACTS);
                if (n) run.at = n; else run.finished = true;
                return out();
            },
            back: async (from) => { run.at = engine.prevStep(def.steps, from, run.answers, FACTS) || from; run.finished = false; return out(); },
            restart: async () => { run.at = engine.firstStep(def.steps, run.answers, FACTS); run.pass++; return out(); },
            finish: async () => { run.finished = true; return { next: '/', completion: null, training: [], ...out() }; },
            act: async (id, sealed) => {
                const s = stepOf(id);
                for (const k of s.act.sealed || []) {
                    const v = sealed?.[k];
                    if (v === undefined || v === null || v === '' || (Array.isArray(v) && (!v.length || v.includes(null)))) refuse('This step takes its values from its own screen.');
                    if (JSON.stringify(v).includes('"read.')) refuse('A sealed value that names a read was not read.');
                }
                if (sealed) calls.sealed[id] = sealed;
                if (run.acts[id]) return { act: run.acts[id], again: true, ...out() };
                calls.acts.push(id);
                run.acts[id] = { status: script.expect[id] || 'accepted', pass: run.pass, practice: true };
                run.answers[id] = { status: run.acts[id].status };
                return { act: run.acts[id], again: false, ...out() };
            },
            read: async (id) => { calls.reads.push(id); return reads[id] || { words: 'Sample words.' }; },
        },
    };
}

const tick = () => new Promise((r) => setImmediate(r));
async function until(fn, turns = 4000) {
    for (let i = 0; i < turns && !fn(); i++) await tick();
    return fn();
}

function playerOf(def, { watch = true, hooks = {}, sleep = async () => {} } = {}) {
    const script = scriptOf(def);
    const srv = server(def, script);
    const nav = createNavigator({ definition: def, run: structuredClone(srv.run), api: srv.api });
    const seen = { ended: [], redraws: 0, said: 0, hushed: 0, need: 0 };
    const tour = {};
    const player = createTourPlayer({
        nav, script, tour, sleep,
        hooks: { say: () => { seen.said++; }, hush: () => { seen.hushed++; }, caption: () => 'A line.', voice: () => false, speaking: () => false, readMs: () => 0,
            redraw: () => { seen.redraws++; }, watch: () => watch, need: () => { seen.need++; }, ended: (how) => { seen.ended.push(how); }, ...hooks },
    });
    return { def, script, srv, nav, tour, player, seen };
}

/* ------------------------------------------------------------ 1. the tour file */

test('every flow file is in exactly one chapter, and the chapters come in the order of a first-time viewer', () => {
    const placed = TOUR.chapters.flatMap((c) => c.flows);
    assert.deepEqual([...placed].sort(), FLOW_IDS, 'every flow file once');
    assert.equal(new Set(placed).size, placed.length, 'no flow in two chapters');
    assert.deepEqual(TOUR.chapters.map((c) => c.id), ['box', 'household', 'resident', 'legislator', 'speaker', 'executive', 'governor', 'elections', 'judge',
        'advocate', 'juror', 'organizations', 'mesh']);
    for (const c of TOUR.chapters) assert.ok(WORDS[c.title], 'the title of chapter ' + c.id);
});

test('a flow the tour cannot play is named with its reason; every other flow has a walk the tour can play', () => {
    assert.deepEqual(Object.keys(TOUR.cannot).sort(), ['first-start', 'meeting-transcript']);
    for (const [id, why] of Object.entries(TOUR.cannot)) {
        assert.ok(WORDS[why], 'the reason of ' + id);
        assert.ok(!(defOf(id).modes || []).includes('practice'), id + ' has a practice mode now: take it off `cannot`');
    }
    for (const id of ORDER) {
        const def = defOf(id);
        assert.ok((def.modes || []).includes('practice') && def.practice, id + ' has a practice mode');
        assert.ok(existsSync(new URL('../../resources/flows/scenarios/' + def.practice + '.json', import.meta.url)), id);
        assert.ok(json('resources/flows/scenarios/' + def.practice + '.json').prove?.[0], id + ' has a `prove` walk');
        assert.ok(def.holders.includes('person'), id + ' is held by a person');
    }
    assert.equal(ORDER.length, FLOW_IDS.length - 2);
});

/* ------------------------------------------------------------ 2. the player plays every flow */

for (const id of ORDER) {
    test(`the tour plays ${id} to its end: every answer from the script, every act once`, async () => {
        const p = playerOf(defOf(id));
        p.player.play();
        assert.ok(await until(() => ['ended', 'stopped', 'waiting'].includes(p.tour.status)), 'the tour came to a rest');
        assert.equal(p.tour.status, 'ended', `stopped at ${p.nav.state.at}: ${p.nav.state.error}`);
        assert.deepEqual(p.seen.ended, ['finished']);
        assert.equal(p.srv.run.finished, true);
        // The path the run took: every act on it was done once, and every scripted answer on it was kept.
        const path = engine.pathFor(p.def.steps, p.srv.run.answers, FACTS);
        const acts = path.filter((s) => p.def.steps.find((x) => x.id === s).kind === 'act');
        assert.deepEqual(p.srv.calls.acts, acts);
        for (const s of path) if (s in p.script.answers) assert.ok(p.srv.calls.answers.includes(s), 'the answer of ' + s);
        for (const s of Object.keys(p.script.sealed)) if (path.includes(s)) assert.ok(p.srv.calls.sealed[s], 'the sealed values of ' + s);
        assert.ok(p.seen.redraws >= p.srv.calls.answers.length, 'each kept answer draws its screen again');
    });
}

test('an answer that names a read is the value the step read', async () => {
    const reads = { rank: { candidates: [{ id: 'a' }, { id: 'b' }] }, race: { race_id: 'r' } };
    assert.deepEqual(resolveRead({ rankings: ['read.rank.candidates.1.id', 'read.rank.candidates.0.id'], race: 'read.race.race_id', plain: 'yes' }, reads),
        { rankings: ['b', 'a'], race: 'r', plain: 'yes' });
    assert.deepEqual(resolveRead('read.rank.candidates.*.id', reads), ['a', 'b']);
    assert.equal(resolveRead('read.rank.nothing', reads), null);
    assert.deepEqual([...readSteps({ a: ['read.rank.candidates.0.id'], b: 'read.race.race_id', c: 'x' })], ['rank', 'race']);

    const p = playerOf(defOf('ranked-ballot'));
    p.player.play();
    await until(() => p.tour.status === 'ended');
    assert.deepEqual(p.srv.calls.sealed.cast, { rankings: ['value of read.rank.candidates.1.id', 'value of read.rank.candidates.0.id'] });
    assert.ok(p.srv.calls.reads.includes('rank'));
});

/* ------------------------------------------------------------ 3. the check questions */

test('a check step waits for the viewer; Next goes on when the viewer has answered; "watch" answers it', async () => {
    const def = defOf('add-task');
    const p = playerOf(def, { watch: false });
    p.player.play();
    assert.ok(await until(() => p.tour.status !== 'playing'));
    assert.equal(p.tour.status, 'waiting');
    assert.equal(p.tour.doing, 'wait_check');
    assert.equal(p.nav.state.at, 'check');
    assert.ok(!p.srv.calls.answers.includes('check'), 'the tour did not answer for the viewer');

    // Next with no answer: the tour stays and says so.
    assert.equal(await p.player.nextStep(), 'wait');
    assert.equal(p.seen.need, 1);
    assert.equal(p.nav.state.at, 'check');

    // The viewer answers on the screen (the Check screen keeps the picks), then Next.
    await p.nav.answer({ values: p.script.checks.check });
    assert.equal(await p.player.nextStep(), 'finished');
    assert.equal(p.tour.status, 'ended');

    // In "watch" the same flow ends with no viewer.
    const w = playerOf(def, { watch: true });
    w.player.play();
    await until(() => w.tour.status === 'ended');
    assert.ok(w.srv.calls.answers.includes('check'));
    assert.equal(w.srv.run.answers.check.passed, true);
});

/* ------------------------------------------------------------ 4. the controls */

test('pause, one step back, one step on, skip this guide', async () => {
    let voice = true;
    const p = playerOf(defOf('chamber-vote'), { hooks: { voice: () => voice, speaking: () => voice }, sleep: () => new Promise((r) => setTimeout(r, 2)) });
    // The voice speaks and does not end: the tour waits on the first step.
    p.player.play();
    await tick();
    assert.equal(p.tour.status, 'playing');
    assert.equal(p.seen.said, 1, 'Play says the line of the step');
    assert.equal(p.nav.state.at, 'floor');

    p.player.pause();
    assert.equal(p.tour.status, 'paused');
    assert.ok(p.seen.hushed >= 1, 'Pause stops the voice');
    for (let i = 0; i < 50; i++) await tick();
    assert.equal(p.nav.state.at, 'floor', 'a paused tour does not move');

    // One step on, paused: the tour does the step and stays paused. It never waits for the voice.
    assert.equal(await p.player.nextStep(), 'moved');
    assert.equal(p.nav.state.at, 'quorum');
    assert.equal(p.tour.status, 'paused');
    assert.equal(await p.player.nextStep(), 'moved');
    assert.equal(await p.player.nextStep(), 'moved');
    assert.equal(p.nav.state.at, 'branch');
    assert.equal(await p.player.nextStep(), 'moved');
    assert.deepEqual(p.srv.run.answers.branch, { value: 'pass' }, 'one step on gives the sample answer');

    // One step back: the tour pauses there.
    await p.player.backStep();
    assert.equal(p.nav.state.at, 'branch');
    assert.equal(p.tour.status, 'paused');

    // The voice ends: Play goes on from here to the end.
    voice = false;
    p.player.command('toggle');
    assert.equal(p.tour.status, 'playing');
    await until(() => p.tour.status === 'ended', 200000);
    assert.deepEqual(p.seen.ended, ['finished']);

    // Skip this guide: the flow ends as skipped, with no act of the rest.
    const q = playerOf(defOf('chamber-vote'));
    q.player.command('skip');
    assert.equal(q.tour.status, 'ended');
    assert.deepEqual(q.seen.ended, ['skipped']);
    assert.deepEqual(q.srv.calls.acts, []);
    assert.equal(q.player.command('sing'), false);
});

test('a step that does not go on stops the tour; it never loops', async () => {
    const def = defOf('add-task');
    const p = playerOf(def);
    p.srv.api.act = async () => { throw new Error('The box is busy.'); };
    p.player.play();
    await until(() => p.tour.status !== 'playing');
    assert.equal(p.tour.status, 'stopped');
    assert.equal(p.nav.state.at, 'file');
    assert.equal(p.nav.state.error, 'The box is busy.');
});

test('the spoken words and the keys of a remote', () => {
    const lists = Object.fromEntries(['next', 'back', 'pause', 'play', 'skip'].map((k) => [k, WORDS['words_' + k]]));
    assert.equal(tourWord('Next.', lists), 'next');
    assert.equal(tourWord(' go back ', lists), 'back');
    assert.equal(tourWord('PAUSE', lists), 'pause');
    assert.equal(tourWord('resume', lists), 'play');
    assert.equal(tourWord('skip this guide', lists), 'skip');
    // Only a whole phrase counts: a line the voice itself says never moves the tour.
    assert.equal(tourWord('choose next to go on', lists), null);
    assert.equal(tourWord('', lists), null);
    for (const k of Object.keys(lists)) assert.ok(lists[k].split(',').length >= 2, 'words_' + k);

    assert.equal(tourKey({ key: 'MediaPlayPause' }), 'toggle');
    assert.equal(tourKey({ key: 'MediaPause' }), 'pause');
    assert.equal(tourKey({ key: 'MediaPlay' }), 'play');
    assert.equal(tourKey({ key: 'MediaTrackNext' }), 'skip');
    assert.equal(tourKey({ key: 'MediaFastForward' }), 'next');
    assert.equal(tourKey({ key: 'MediaRewind' }), 'back');
    assert.equal(tourKey({ key: ' ' }, true), 'toggle', 'Space with the focus on no control');
    assert.equal(tourKey({ key: ' ' }, false), null, 'Space on a control is that control');
    assert.equal(tourKey({ key: 'ArrowRight' }, true), null, 'the arrows stay the arrows of a remote');
    assert.equal(tourKey({ key: 'Enter' }, true), null);
    assert.equal(readingMs(0), 1500);
    assert.equal(readingMs(100000), 9000);
});

test('the microphone: a control word moves the tour, it listens on after a pause, a refusal turns it off', () => {
    const made = [];
    class Service { constructor() { made.push(this); } start() { this.started = true; } stop() { this.stopped = true; } }
    const heard = [];
    const states = [];
    const mic = createTourListener({ lang: 'en', lists: { next: 'next, go on', pause: 'pause' }, onWord: (w) => heard.push(w), onState: (s) => states.push(s), service: Service });
    assert.equal(mic.supported, true);
    assert.equal(mic.start(), true);
    assert.equal(made[0].continuous, true);
    made[0].onresult({ results: [[{ transcript: 'the garden bill' }]] });
    made[0].onresult({ results: [[{ transcript: 'the garden bill' }], [{ transcript: 'Go on' }]] });
    assert.deepEqual(heard, ['next']);
    made[0].onend();
    assert.equal(made.length, 2, 'it listens on');
    made[1].onerror({ error: 'not-allowed' });
    assert.deepEqual(states, [true, false]);
    made[1].onend();
    assert.equal(made.length, 2, 'off stays off');
    assert.equal(createTourListener({ service: null }).supported, false);
});

/* ------------------------------------------------------------ 5. the pages */

const CAT = englishCatalogue();

async function page(def, srv, { unlocked = false } = {}) {
    const log = [];
    const reply = (body) => ({ ok: true, json: async () => body });
    async function fetch(url, opts = {}) {
        const u = new URL(url, 'http://box');
        log.push((opts.method || 'GET') + ' ' + u.pathname + u.search);
        const body = opts.body ? JSON.parse(opts.body) : {};
        const m = u.pathname.match(/\/api\/flows\/[a-z0-9-]+(?:\/([a-z]+)(?:\/([a-z0-9-]+))?)?$/);
        if (m[1] === 'steps') return reply(await srv.api.read(m[2]));
        if (m[1] === 'answer') return reply(await srv.api.answer(body.step, body.answer));
        if (m[1] === 'next') return reply(await srv.api.next(body.from, body.skip));
        if (m[1] === 'back') return reply(await srv.api.back(body.from));
        if (m[1] === 'acts') return reply(await srv.api.act(m[2], body.sealed));
        return reply(structuredClone(srv.run));
    }
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } } },
            '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, unlocked: () => unlocked, blip: noop, hush: noop, silence: noop, speak: async () => {} },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), location: { pathname: '/tour/flows/x', assign: noop } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {} }, getElementById: () => null, body: {} },
            localStorage: { getItem: () => null, setItem: noop },
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/Flows/screens/', import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load('resources/js/Pages/Flows/screens/' + f) };
    }
    loader.context.__glob = () => screens;
    return { Page: await loader.load('resources/js/Pages/Flows/Run.vue'), log };
}

test('the flow page in the tour: the tour bar, Play, and Next is one step on with the sample answer', async () => {
    const def = defOf('add-task');
    const script = scriptOf(def);
    const srv = server(def, script);
    const { Page, log } = await page(def, srv);
    const chapters = TOUR.chapters.map((c) => ({ id: c.id, title: c.title,
        flows: c.flows.map((id) => ({ id, catalogue: defOf(id).catalogue, title: defOf(id).title, minutes: 1, plays: !(id in TOUR.cannot), why: TOUR.cannot[id] || null })) }));
    const tour = { flow: 'add-task', script, index: ORDER.indexOf('add-task'), of: ORDER.length, prev: ORDER[ORDER.indexOf('add-task') - 1], next: ORDER[ORDER.indexOf('add-task') + 1],
        chapter: 'household', chapters };
    const m = mount(Page, { definition: def, run: structuredClone(srv.run), signed_in: true, tour });
    await settle(12);
    assert.deepEqual(m.errors, []);
    let text = m.text();
    assert.ok(text.includes(WORDS.banner), 'the tour says that its people and places are samples');
    assert.ok(text.includes('Guide ' + (tour.index + 1) + ' of ' + ORDER.length));
    assert.ok(text.includes(WORDS.ch_household));
    assert.equal(m.find((n) => String(n.props?.class || '').split(' ').includes('fs-practice')).length, 0, 'the tour bar stands where the practice banner stands');
    assert.equal(m.find((n) => String(n.props?.class || '').split(' ').includes('ft-bar')).length, 1);
    // After a page load no touch has come: the tour waits for Play, and says that the sound starts then.
    assert.ok(text.includes(WORDS.st_sound));
    const play = m.find((n) => n.props.id === 'ft-play')[0];
    assert.ok(play && m.text().includes(WORDS.play));
    assert.ok(!text.includes(CAT['c_flow.btn_skip']), 'no "Skip for now" in the tour: the tour has its own skip');
    // The guides of the picker: only the ones the tour plays.
    const options = m.find((n) => n.tag === 'option');
    assert.equal(options.length, ORDER.length);

    // Next: one step on. The tour keeps the sample answer of the script and goes on.
    const next = m.find((n) => n.props.id === 'fs-next')[0];
    assert.equal(next.props['aria-disabled'], 'false', 'Next is open on a step with no answer yet: the tour gives it');
    await next.props.onClick();
    await settle(12);
    assert.deepEqual(srv.run.answers.title, script.answers.title);
    assert.equal(srv.run.at, 'day');
    assert.ok(log.some((l) => l.includes('mode=practice') && l.includes('subject=tour')), 'every call is on the tour run');
    assert.ok(log.every((l) => !l.includes('/finish')), 'a tour run is not finished as a practice: no completion');
    m.unmount();
});

test('the page says the tour words in English with no raw key, and the door states the boundary of sample data', () => {
    for (const [k, v] of Object.entries(WORDS)) {
        assert.equal(CAT['c_flow_tour.' + k], v);
        assert.doesNotMatch(v, /[\u2013\u2014]/, k + ': no long dash');
    }
    assert.match(WORDS.boundary, /the one place where sample people and sample places appear/);
    assert.match(WORDS.boundary, /Nothing a tour does is saved/);
    const door = read('resources/js/Pages/Tour/Flows.vue');
    assert.match(door, /w\('boundary'\)/);
    assert.match(door, /@click="unlockAudio"/, 'Start is the touch a browser needs before it plays sound');
    const bar = read('resources/js/Components/Flows/FlowTourBar.vue');
    for (const key of [...door.matchAll(/\bw\('([a-z_]+)'/g), ...bar.matchAll(/\bw\('([a-z_]+)'/g)].map((x) => x[1])) {
        if (!key.endsWith('_')) assert.ok(WORDS[key], 'c_flow_tour.' + key);
    }
    for (const s of ['paused', 'playing', 'answer', 'act', 'check', 'wait_check', 'stopped', 'ended', 'sound']) assert.ok(WORDS['st_' + s], 'st_' + s);
    const run = read('resources/js/Pages/Flows/Run.vue');
    assert.match(run, /if \(player\) \{ tourOpen\(props\.tour\.next\); return \}/, 'a flow of the tour ends by opening the next one');
    assert.match(run, /const heard = ref\(Boolean\(props\.tour\) && sound\.unlocked\(\)\)/, 'the tour plays by itself only after a touch');
});

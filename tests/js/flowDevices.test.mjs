// node --experimental-vm-modules --test tests/js/flowDevices.test.mjs
//
// Lane F29-W5: the guided-flow page and the first start on every screen class and every input.
//
// The flow space is the sixth space of the device analyzer (tests/js/lib/civicDevices.mjs, SPACE_DEFS.flows):
// Pages/Flows (Run, Held, every screen), Pages/FirstStart (every first-start screen), Learn/Flows and the
// flow cards. The two folders are read whole, so a new screen file is covered with no change. The parts:
//
//   1. the flow space: what it reads, and one ceiling per fault class (THE CEILINGS ONLY GO DOWN);
//   2. the focus rule (flows/frameInput.js): after a step change the focus never lands on a button of the
//      screen, and a second OK never does an act; every Back key of a remote goes one step back;
//   3. page walks at the phone, TV and car classes for ranked-ballot, speaker-session and first-start;
//   4. the frame at 360 wide, on touch, on a TV and in a car (the rules of first-start.css);
//   5. the language list: no 76 arrow presses (the short list first, the rest after it, type-ahead);
//   6. motion, sound and the screen reader: reduced motion, no sound before the first tap, one live region;
//   7. resume: a run left open shows "Continue: <chapter>" on its card.
//
// `node tests/js/lib/civicDevices.mjs flows` prints every fault of the space with its file and line.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { ref } from 'vue';
import { analyze, FAULT_CLASSES, spacePages } from './lib/civicDevices.mjs';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import * as engine from '../../resources/js/flows/engine.js';
import { ENTRY, entryTarget, guardsGo, isBackKey } from '../../resources/js/flows/frameInput.js';
import { restList, shortList, typeAhead } from '../../resources/js/firstStart/languages.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const CAT = englishCatalogue();
const noop = () => {};
const CSS = read('resources/css/cga/first-start.css');
const RUN = read('resources/js/Pages/Flows/Run.vue');

/* ------------------------------------------------------------ 1. the flow space */

const result = analyze(null, 'flows');
const ZERO = Object.fromEntries(FAULT_CLASSES.map((c) => [c, 0]));
/* Before this lane: fixed_size 1 (the assistant column's 16rem floor), remote_reach 1 (the held page's
   scroll box), modal 2 (the opening tap drawn as a dialog with no Escape and no trap). Every class is zero now. */
const CEILING = { ...ZERO };

test('the flow space reads the flow page, every screen, the first-start screens, the Learn page and the cards', () => {
    const pages = spacePages('flows');
    const dir = (d) => readdirSync(new URL('../../resources/js/Pages/' + d + '/', import.meta.url)).filter((f) => f.endsWith('.vue')).map((f) => 'resources/js/Pages/' + d + '/' + f);
    // Every screen file of both folders, a new one too (the "More" screens of a sibling lane).
    for (const f of [...dir('Flows'), ...dir('Flows/screens'), ...dir('FirstStart/steps')]) assert.ok(pages.includes(f), f + ' is read');
    for (const f of ['Pages/Learn/Flows.vue', 'Components/Flows/FlowCard.vue', 'Components/Flows/FlowLaunchCards.vue', 'Components/Flows/FlowOffers.vue']) {
        assert.ok(result.files.includes('resources/js/' + f), f + ' is read');
    }
    // The first-start components the screens use are read with them.
    assert.ok(result.files.some((f) => f.endsWith('Components/FirstStart/FsOption.vue')));
    assert.ok(result.files.length >= 70, 'files read ' + result.files.length);
});

for (const cls of FAULT_CLASSES) {
    test(`ceiling: flows ${cls} is at most ${CEILING[cls]}`, () => {
        const list = result.faults.filter((f) => f.cls === cls);
        assert.ok(list.length <= CEILING[cls], `flows ${cls}: ${list.length} faults, the ceiling is ${CEILING[cls]}. Fix the page; the ceiling only goes down.\n`
            + list.map((f) => `  ${f.kind}  ${f.file}:${f.line}  ${f.what}`).join('\n'));
        assert.equal(list.length, CEILING[cls], `flows ${cls} fell to ${list.length}: lower its ceiling in this file`);
    });
}

test('every field of the flow space has a name', () => {
    assert.equal(result.fields.none ?? 0, 0);
});

/* ------------------------------------------------------------ 2. the focus rule */

test('every Back key of a keyboard and a remote is Back; Backspace in a field is not', () => {
    for (const e of [{ key: 'Escape' }, { key: 'BrowserBack' }, { key: 'GoBack' }, { key: 'Unidentified', keyCode: 461 }, { key: 'XF86Back', keyCode: 10009 }, { key: 'Backspace' }]) {
        assert.ok(isBackKey(e, false), JSON.stringify(e));
    }
    assert.equal(isBackKey({ key: 'Backspace' }, true), false, 'Backspace deletes in a field');
    assert.equal(isBackKey({ key: 'Enter' }), false);
    // The page takes Back before the remote engine (capture), so the engine never leaves the page by history.
    assert.match(RUN, /window\.addEventListener\('keydown', onKey, true\)/);
    assert.match(RUN, /if \(isBackKey\(e, inField\)\) \{\s*e\.preventDefault\(\)\s*if \(hasBack\.value\) goBack\(\)/);
});

test('an act step and a step with its own go-on button guard Next; OK on the title does nothing there', () => {
    assert.equal(guardsGo({ kind: 'act' }), true);
    assert.equal(guardsGo({ kind: 'own', ownButtons: true }), true);
    assert.equal(guardsGo({ kind: 'choice' }), false);
    assert.equal(guardsGo(null), false);
    assert.match(RUN, /if \(!guardsGo\(step\.value\)\) goNext\(\)/);
});

/* A light DOM over the drawn node tree (tests/js/lib/sfcMount.mjs), for the selectors of the rule. */
const classes = (n) => String(n.props?.class || '').split(/\s+/).filter(Boolean);
function matchSimple(n, sel) {
    let m;
    if ((m = /^\[([\w-]+)="([^"]*)"\]$/.exec(sel))) return n.props?.[m[1]] !== undefined && String(n.props[m[1]]) === m[2];
    if ((m = /^\[([\w-]+)\]$/.exec(sel))) return n.props?.[m[1]] !== undefined && n.props[m[1]] !== false && n.props[m[1]] !== null;
    if ((m = /^([a-z][a-z0-9]*)?((?:\.[\w-]+)*)$/.exec(sel))) {
        if (m[1] && n.tag !== m[1]) return false;
        const want = m[2].split('.').filter(Boolean);
        return Boolean(m[1] || want.length) && want.every((c) => classes(n).includes(c));
    }
    throw new Error('selector not in the light DOM: ' + sel);
}
const matches = (n, list) => n.type === 'el' && list.split(',').some((s) => matchSimple(n, s.trim()));
function el(n) {
    if (!n) return null;
    const walk = (x, out = []) => { for (const c of x.children || []) { if (c.type === 'el') out.push(c); walk(c, out); } return out; };
    return {
        node: n, tag: n.tag, id: n.props.id, type: n.props.type, disabled: n.props.disabled === true || n.props.disabled === '',
        getAttribute: (k) => (n.props[k] === undefined || n.props[k] === null ? null : String(n.props[k])),
        closest: (sel) => { for (let p = n; p && p.type === 'el'; p = p.parent) if (matches(p, sel)) return el(p); return null; },
        querySelector: (sel) => el(walk(n).find((x) => matches(x, sel))),
        querySelectorAll: (sel) => walk(n).filter((x) => matches(x, sel)).map(el),
    };
}

test('the rule: the chosen option, else the first option or field, else Next; never a button of the screen', () => {
    const tree = (kids) => {
        const root = { type: 'el', tag: 'main', props: {}, children: [], parent: null };
        for (const k of kids) { k.parent = root; k.type = 'el'; k.children = k.children || []; root.children.push(k); }
        return el(root);
    };
    const ids = { 'fs-h': { id: 'fs-h' }, 'fs-next': { id: 'fs-next' } };
    const byId = (id) => ids[id];
    const act = { tag: 'button', props: { class: 'fs-btn fs-btn--primary' } };
    const opt = { tag: 'button', props: { class: 'fs-opt', role: 'radio', 'aria-checked': 'false' } };
    const chosen = { tag: 'button', props: { class: 'fs-opt', role: 'radio', 'aria-checked': 'true' } };
    const field = { tag: 'input', props: { type: 'text' } };
    const pick = (kids, step = { kind: 'choice' }, remote = true) => entryTarget({ stage: tree(kids), step, remote, byId });
    assert.equal(pick([act, opt, chosen]).node, chosen, 'the chosen option');
    assert.equal(pick([act, opt]).node, opt, 'the first option, never the button before it');
    assert.equal(pick([act, field]).node, field, 'the first field');
    assert.equal(pick([act], { kind: 'info' }).id, 'fs-next', 'Next when the screen has no option');
    assert.equal(pick([act], { kind: 'act' }).id, 'fs-h', 'the title on an act step: OK there does nothing');
    assert.equal(pick([act], { kind: 'own', ownButtons: true }).id, 'fs-h', 'the title where Next presses the screen\'s own button');
    assert.equal(pick([opt], { kind: 'choice' }, false).id, 'fs-h', 'a pointer gives the title, for a screen reader');
    assert.equal(pick([{ tag: 'li', props: { class: 'fs-opt fs-opt--compact' } }], { kind: 'act' }).id, 'fs-h', 'a review line is no control');
    assert.match(ENTRY, /button\.fs-opt/);
    assert.doesNotMatch(ENTRY, /fs-btn|\.btn\b/, 'no button of a screen takes the focus');
});

/* ------------------------------------------------------------ the page in a vm */

const SAMPLE_RACE = { status: 'read', race_id: 'race-1', election_id: 'el-1', jurisdiction_id: 'j-1', place: 'Sampleton', seats: 5, closes_at: '2026-12-31T12:00:00Z' };
const FS_DATA = {
    language: { locales: [{ code: 'en', name: 'English' }, { code: 'fr', name: 'Français' }], current: 'en' },
    voice: { voices: [], speeds: [{ key: 'slower', tempo: 0.85 }, { key: 'normal', tempo: 1 }], box_voice: '', mine: null },
    accounts: { signed_in: true, list: { owner: { type: 'user', id: 'u1', label: 'Sample person' }, groups: [{ id: 'accounts', items: [{ id: 'google', name: 'Google account', does: 'Calendar and mail.', state: 'open', remind_at: null, href: '/connections/services/google/setup?from=first-start', first: true }] }], counts: { connected: 0, later: 0, no: 0, open: 1 } }, owners: [], whens: ['tonight', 'tomorrow', 'weekend', 'week', 'date'], offer: null, payments: null, model_keys: null, all_services: null, keys_page: null },
    people: { signed_in: true, household: { id: 'h1', name: 'Sample home', members: [], link_invites: [], my_role: 'owner' }, organizations: [], uses: ['household'] },
    community: { places: [], community_on: false, may_switch: true, open: [] },
};
function readOf(service, mode) {
    const tag = mode === 'practice' ? { practice: true } : {};
    if (service === 'ballot.race') return { service, ...SAMPLE_RACE, ...tag, open: true, many: false, candidates: [{ id: 'c1', name: 'Ada' }, { id: 'c2', name: 'Bo' }] };
    if (service === 'ballot.races') return { service, status: 'read', races: [SAMPLE_RACE], ...tag };
    return { service, status: 'read', words: '', found: true, may_act: true, offer_practice: false, lines: [], ...tag };
}

function network(def, run) {
    const log = [];
    const facts = () => ({ mode: run.mode, variant: run.variant || null, signed_in: true, subject: { named: run.mode === 'practice' } });
    const reply = (body) => ({ ok: true, status: 200, json: async () => structuredClone(body) });
    async function fetch(url, opts = {}) {
        const u = new URL(url, 'http://box.test');
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : {};
        log.push(method + ' ' + u.pathname);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) {
            const s = def.steps.find((x) => x.id === step);
            return reply(def.id === 'first-start' ? FS_DATA[step] || {} : readOf(s?.read?.service, run.mode));
        }
        if (u.pathname.endsWith('/answer')) run.answers = { ...run.answers, [body.step]: body.answer };
        if (u.pathname.endsWith('/next')) {
            const next = engine.nextStep(def.steps, body.from, run.answers, facts());
            if (next) run.at = next; else run.finished = true;
        }
        if (u.pathname.endsWith('/back')) run.at = engine.prevStep(def.steps, body.from, run.answers, facts()) || run.at;
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form' };
            run.acts = { ...run.acts, [act]: rec };
            return reply({ act: rec, again: false, ...run });
        }
        if (u.pathname.endsWith('/finish')) { run.finished = true; return reply({ next: '/', completion: null, ...run }); }
        return reply({ ...run });
    }
    return { fetch, log, acts: () => log.filter((l) => l.startsWith('POST') && l.includes('/acts/')) };
}

async function page(def, net, device) {
    const screen = device === 'tv' ? 'tv' : device === 'desktop' ? 'monitor' : 'touch';
    const keys = [];
    const win = {
        addEventListener: (type, fn) => { if (type === 'keydown') keys.push(fn); }, removeEventListener: noop,
        matchMedia: () => ({ matches: true }), scrollTo: noop, location: { pathname: '/flows/' + def.id, origin: 'http://box.test', assign: noop },
        innerHeight: 800,
    };
    const appearance = () => ({ theme: { value: 'dark' }, contrast: { value: 'normal' }, scheme: { value: 'standard' }, textSize: { value: 'normal' }, set: async () => {} });
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/lib/csrf': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } }, setLocale: async () => {} },
            '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, chime: noop, ambientStart: noop, speechComing: () => false, ambientStop: noop, hear: noop, speak: async () => {} },
            '@/lib/deviceMode.js': { useDeviceMode: () => ({ mode: ref(device) }) },
            '@/composables/useAppearance.js': { useAppearance: appearance },
            '@/lib/passkeys': { addPasskey: async () => {}, deviceLockAvailable: async () => false, passkeysSupported: () => false },
            '@/Components/Reach/ReachCheckStep.vue': { default: { render: () => null } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
        },
        globals: {
            window: win,
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: { screen, device }, lang: 'en', dir: 'ltr' }, getElementById: () => null,
                visibilityState: 'visible', addEventListener: noop, removeEventListener: noop, activeElement: null },
            localStorage: { getItem: () => null, setItem: noop }, sessionStorage: { getItem: () => null, setItem: noop, removeItem: noop },
            navigator: { language: 'en', languages: ['en'] }, Intl, fetch: (url, opts) => net.fetch(url, opts),
        },
    });
    const dir = def.screens === 'first-start' ? 'FirstStart/steps' : 'Flows/screens';
    const prefix = def.screens === 'first-start' ? '../FirstStart/steps/' : './screens/';
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/' + dir + '/', import.meta.url))) {
        screens[prefix + f] = { default: await loader.load('resources/js/Pages/' + dir + '/' + f) };
    }
    loader.context.__glob = (pattern) => (pattern.startsWith(prefix) ? screens : {});
    return { Page: await loader.load('resources/js/Pages/Flows/Run.vue'), keys };
}

const textOf = (n) => (n.type === 'text' ? n.text : n.type === 'comment' ? '' : n.children.map(textOf).join(' ')).replace(/\s+/g, ' ').trim();
const byText = (m, words) => m.find((n) => n.tag === 'button' && textOf(n) === words)[0] || null;
const press = async (n) => { await n.props.onClick?.({ target: n, currentTarget: n, preventDefault: noop, stopPropagation: noop }); await settle(10); };

const SAMPLE = {
    'ranked-ballot': { mode: 'practice', answers: { race: { why: 'open', many: false, race_id: 'race-1', jurisdiction_id: 'j-1' }, rank: { ranked: 2 } } },
    'speaker-session': { mode: 'practice', answers: { question: { text: 'Sample question' }, tie: { value: 'yes' }, minutes: { minutes: 'Sample minutes' } } },
    'first-start': { mode: 'real', variant: 'box', answers: { language: { locale: 'en' }, start: { choice: 'new' } } },
};
const WALK = Object.keys(SAMPLE);
const runOf = (def, at) => ({ id: 'run-1', flow: def.id, version: 1, mode: SAMPLE[def.id].mode, subject: '', variant: SAMPLE[def.id].variant || null, signed_in: true,
    at, answers: structuredClone(SAMPLE[def.id].answers), acts: {}, pass: 1, finished: false, path: [] });

async function mountAt(def, at, device) {
    const run = runOf(def, at);
    const net = network(def, run);
    const { Page, keys } = await page(def, net, device);
    const m = mount(Page, { definition: def, run: { ...run }, signed_in: true, box_name: 'Sample box' });
    await settle(12);
    const tap = m.find((n) => 'data-fs-begin' in n.props)[0];
    if (tap) await press(tap);
    return { m, net, keys, run };
}
const stageOf = (m) => m.find((n) => n.tag === 'main' && classes(n).includes('fs-stage'))[0];
const byIdOf = (m) => (id) => el(m.find((n) => n.props.id === id)[0]);
const pathOf = (def) => {
    const s = SAMPLE[def.id];
    return engine.pathFor(def.steps, s.answers, { mode: s.mode, variant: s.variant || null, signed_in: true, subject: { named: s.mode === 'practice' } });
};

for (const id of WALK) {
    test(`${id}: after each step change the focus lands on an option, a field, Next or the title; a double OK never acts`, async () => {
        const def = json('resources/flows/' + id + '.json');
        const problems = [];
        for (const at of pathOf(def)) {
            const s = def.steps.find((x) => x.id === at);
            const { m, net, keys } = await mountAt(def, at, 'tv');
            const where = `${id}/${at} (${s.kind}${s.screen ? ' ' + s.screen : ''})`;
            if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
            const target = entryTarget({ stage: el(stageOf(m)), step: s, remote: true, byId: byIdOf(m) });
            if (!target) { problems.push(where + ': no focus target'); m.unmount(); continue; }
            const n = target.node;
            const heading = n.props.id === 'fs-h' || /^h[1-6]$/.test(n.tag);
            const lawful = heading || (n.props.id === 'fs-next' && !guardsGo(s)) || matches(n, ENTRY);
            if (!lawful) problems.push(where + ': the focus would land on ' + n.tag + ' ' + classes(n).join('.'));
            if (n.props.id === 'fs-next' && guardsGo(s)) problems.push(where + ': Next takes the focus on a step that guards it');
            // Two presses of OK on what has the focus: a control is pressed; on the title the page's own Enter runs.
            for (let i = 0; i < 2; i++) {
                if (heading) for (const k of keys) await k({ key: 'Enter', target: { id: n.props.id || '', tagName: n.tag.toUpperCase() }, preventDefault: noop });
                else await press(n);
                await settle(6);
            }
            if (net.acts().length) problems.push(where + ': OK twice did an act (' + net.acts().join(', ') + ')');
            m.unmount();
        }
        assert.deepEqual(problems, []);
    });
}

/* ------------------------------------------------------------ 3. page walks at phone, TV and car */

for (const device of ['phone', 'tv', 'car']) {
    for (const id of WALK) {
        test(`${device}: ${id} draws every step with its title, Back and Next, and the rules of the class`, async () => {
            const def = json('resources/flows/' + id + '.json');
            const problems = [];
            const path = pathOf(def);
            for (const at of path) {
                const s = def.steps.find((x) => x.id === at);
                // The opening screen is the greeting: beginning goes past the hero step (firstStartPageWalk.test.mjs).
                if (s.hero && def.steps.some((x) => x.overlay)) continue;
                const { m } = await mountAt(def, at, device);
                const where = `${device} ${id}/${at}`;
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                const titled = m.find((n) => n.props.id === 'fs-h' || (s.ownButtons && n.tag === 'h1')).length > 0;
                if (!titled && at !== 'reach') problems.push(where + ': no title');
                if (!m.find((n) => n.props.id === 'fs-next').length) problems.push(where + ': no Next');
                const back = m.find((n) => n.tag === 'button' && classes(n).includes('fs-btn--ghost') && !classes(n).includes('fs-say')).length > 0;
                if (back !== (path.indexOf(at) > 0)) problems.push(where + ': Back is ' + (back ? 'shown' : 'missing'));
                const live = m.find((n) => n.props['data-fs-live'] !== undefined);
                if (live.length !== 1) problems.push(where + ': ' + live.length + ' live regions');
                const say = m.find((n) => classes(n).includes('fs-say'));
                if ((device === 'car') !== (say.length === 1)) problems.push(where + ': the "Say it" button is ' + (say.length ? 'shown' : 'missing'));
                if (device === 'car') {
                    const parked = m.find((n) => classes(n).includes('fs-parked')).length > 0;
                    if (parked !== (s.spoken === 'screen')) problems.push(where + ': the parked notice is ' + (parked ? 'shown' : 'missing'));
                    if (parked) {
                        await press(byText(m, CAT['c_flow.car_parked_show']));
                        if (m.find((n) => classes(n).includes('fs-parked')).length) problems.push(where + ': "I am parked" did not show the step');
                    }
                    const note = m.find((n) => classes(n).includes('fs-car-say')).length > 0;
                    if (s.kind === 'input' && !note) problems.push(where + ': a text step with no "Say it" line');
                }
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

/* ------------------------------------------------------------ 4. the frame on each class */

const rule = (sel) => {
    const at = CSS.indexOf(sel + ' {');
    assert.ok(at >= 0, 'rule ' + sel);
    return CSS.slice(at, CSS.indexOf('}', at));
};
test('phone, 360 wide: the assistant above the step, no sideways scroll, the bar wraps, long labels wrap', () => {
    const narrow = CSS.slice(CSS.indexOf('@media (max-aspect-ratio: 1/1) and (max-width: 63.99rem), (max-width: 29.99rem)'));
    assert.match(narrow, /\.fs \{ grid-template-areas: "top" "asst" "stage" "nav";/, 'the assistant row above the step');
    assert.match(narrow, /\.fs-nav \{ flex-wrap: wrap; \}/);
    assert.match(narrow, /\.fs-nav \.fs-btn \{ white-space: normal;/);
    assert.match(CSS, /\.fs-opt-t, \.fs-opt-d \{ overflow-wrap: anywhere; \}/);
    assert.match(rule('.fs-stage'), /overflow-x: hidden/);
    assert.match(CSS, /grid-template-columns: minmax\(min\(16rem, 40%\), 32%\) minmax\(0, 1fr\);/, 'the assistant column never forces a width');
    // The on-screen keyboard: the frame takes the height above it, so Back and Next stay in reach.
    assert.match(RUN, /window\.visualViewport\?\.addEventListener\?\.\('resize', fitViewport\)/);
    assert.match(RUN, /el\.style\.height = short \? vv\.height \+ 'px' : ''/);
});
test('7-inch touch: the touch target, no hover-only rule; a phone sideways keeps the sound buttons at the touch size', () => {
    assert.match(CSS, /:root\[data-screen='touch'\] \.fs \{ --fs-target: 3\.5rem; \}/);
    for (const m of CSS.matchAll(/^[^\n]*:hover[^\n]*$/gm)) assert.match(m[0], /data-screen='monitor'/, 'a hover rule is for a mouse screen only: ' + m[0]);
    const short = CSS.slice(CSS.indexOf('@media (max-height: 33rem) and (min-aspect-ratio: 1/1)'));
    assert.match(short, /\.fs-icon \{ width: 2\.75rem; height: 2\.75rem; \}/);
});
test('TV: the arrows hint, the focus ring; car: the car target, no brand words, text fields and video hidden', () => {
    assert.match(CSS, /:root\[data-screen='tv'\] \.fs-hint-tv \{ display: inline; \}/);
    assert.match(CSS, /:root\[data-screen='tv'\] \.fs :focus-visible \{ outline: 5px solid var\(--gov-focus\);/);
    assert.match(CSS, /:root\[data-device='car'\] \.fs \{ --fs-target: var\(--target-min, 4\.5rem\); \}/);
    assert.match(CSS, /:root\[data-device='car'\] \.fs video \{ display: none !important; \}/);
    assert.match(CSS, /:root\[data-device='car'\] \.fs-stage :is\(textarea, input:not/);
    // "Say it" is the voice button of this frame: the car bar's own voice entry, found by Ui/CarSayIt.vue too.
    assert.match(RUN, /class="fs-btn fs-btn--ghost fs-say shell-menu-voice"/);
    assert.match(RUN, /import\('@\/Layouts\/carVoice\.js'\)/);
});
test('the opening tap is the first screen, not a dialog; the rest of the page is inert under it', () => {
    const tap = read('resources/js/Pages/FirstStart/steps/TapToBegin.vue');
    assert.doesNotMatch(tap, /role="dialog"|aria-modal/);
    for (const part of ['<header class="fs-top" :inert="!started">', ':inert="!started">', '<div class="fs-stage-wrap" :inert="!started">', '<footer class="fs-nav" :inert="!started">']) assert.ok(RUN.includes(part), part);
    // The sound buttons stay outside: they work on the tap screen.
    assert.match(RUN, /<div class="fs-sound">/);
});

/* ------------------------------------------------------------ 5. the language list */

const LOCALES = Array.from({ length: 76 }, (_, i) => ({ code: 'l' + i, name: 'Lang ' + String.fromCharCode(65 + (i % 26)) + i }));
LOCALES.push({ code: 'en', name: 'English' }, { code: 'es', name: 'Español' }, { code: 'fr', name: 'Français' }, { code: 'de', name: 'Deutsch' }, { code: 'el', name: 'Ελληνικά' });
test('the language list: the short list first, the rest after it, nothing moves under the focus', () => {
    const short = shortList(LOCALES, ['fr-FR'], null);
    assert.equal(short[0].code, 'fr', 'the device language first');
    assert.ok(short.length <= 14, 'a short list of ' + short.length);
    const rest = restList(LOCALES, short);
    assert.equal(rest.length + short.length, LOCALES.length, 'every language once');
    assert.ok(!rest.some((l) => short.includes(l)));
    const vue = read('resources/js/Pages/FirstStart/steps/Language.vue');
    assert.match(vue, /if \(rest\.value\.length\) focusCode\(rest\.value\[0\]\.code\)/, 'the focus goes to the first of the rest');
    assert.match(vue, /:data-code="l\.code"/);
    assert.match(vue, /type="search"/, 'a phone keyboard and the TV on-screen keyboard find any language');
});
test('type-ahead: a letter goes to the next language that starts with it, around the end, accents aside', () => {
    const list = [{ name: 'Deutsch' }, { name: 'English' }, { name: 'Español' }, { name: 'Français' }, { name: 'Ελληνικά' }, { name: 'Éire' }];
    assert.equal(typeAhead(list, -1, 'e'), 1);
    assert.equal(typeAhead(list, 1, 'e'), 2);
    assert.equal(typeAhead(list, 2, 'E'), 5, 'É counts as E');
    assert.equal(typeAhead(list, 5, 'e'), 1, 'around the end');
    assert.equal(typeAhead(list, 0, 'ε'), 4);
    assert.equal(typeAhead(list, 0, 'z'), -1);
    assert.equal(typeAhead(list, 0, 'Enter'), -1, 'a named key is not a letter');
});

/* ------------------------------------------------------------ 6. motion, sound, the screen reader */

test('reduced motion stops every animation of the frame; the aura, the orb and the step move only without it', () => {
    assert.match(CSS, /@media \(prefers-reduced-motion: reduce\) \{\s*\.fs \*, \.fs \*::before, \.fs \*::after \{ animation: none !important; transition: none !important; \}/);
    assert.match(RUN, /prefers-reduced-motion: reduce\)'\)\.matches/, 'the leaving fade waits on nothing in reduced motion');
});
test('no sound before the first tap or key; the sound buttons are on every step', () => {
    assert.match(RUN, /if \(voiceOn\.value && heard\.value\) Promise\.resolve\(sound\.speak/, 'the voice waits for a touch or a key');
    assert.match(RUN, /if \(s && all && music\) sound\.ambientStart\(\)/, 'the music waits for the person to begin');
    assert.match(RUN, /function blip\(\) \{\s*if \(soundState\.value\.all && heard\.value\) sound\.blip\(\)/);
});
test('one live region: the step title and the assistant line once; the practice banner once per run', async () => {
    assert.doesNotMatch(RUN, /aria-live="polite"/, 'the caption is no live region');
    assert.match(RUN, /<p v-if="practice" class="fs-screen fs-practice">/, 'the banner is no live region');
    assert.equal((RUN.match(/role="status"/g) || []).length, 1, 'one status region');
    assert.match(RUN, /if \(practice\.value && !practiceSaid\) \{ practiceSaid = true; parts\.push\(t\('practice_banner'\)\) \}/);
    assert.match(RUN, /if \(!onTitle && titleEl\?\.textContent\) parts\.push/, 'the title only when the focus is not on it');
    // The progress bar has a text value.
    assert.match(RUN, /role="progressbar"[\s\S]*?:aria-valuetext="t\('progress_text'/);
});

/* ------------------------------------------------------------ 7. resume */

test('a run left open: the card says "Continue: <chapter>" and opens the run where it stopped', async () => {
    const loader = createLoader({ stubs: {} });
    const Card = await loader.load('resources/js/Components/Flows/FlowCard.vue');
    const base = { id: 'add-task', catalogue: 'c_flow_personal', title: 'at_title', learn: null, minutes: 2, real: true, may_act: true, subject: '',
        href: '/flows/add-task', practice: true, practice_href: '/flows/add-task?mode=practice', practice_done: null };
    const def = json('resources/flows/add-task.json');
    const cat = def.catalogue;
    const chapter = 'ch_' + def.steps.find((s) => s.id === 'title').chapter;
    const links = (m) => m.find((n) => n.tag === 'a').map((a) => [textOf(a), a.props.href]);
    let m = mount(Card, { card: { ...base, catalogue: cat, open: { mode: 'real', at: 'title', chapter, href: '/flows/add-task' } } });
    await settle();
    const want = CAT['c_flow_launch.continue_at'].replace('{step}', CAT[cat + '.' + chapter] || CAT['c_flow.' + chapter]);
    assert.deepEqual(links(m)[0], [want, '/flows/add-task']);
    assert.ok(!links(m).some(([w]) => w === CAT['c_flow_launch.start']), 'Continue takes the place of Start');
    m.unmount();
    m = mount(Card, { card: { ...base, catalogue: cat, open: { mode: 'practice', at: 'title', chapter, href: '/flows/add-task?mode=practice' } } });
    await settle();
    assert.equal(links(m)[0][1], '/flows/add-task?mode=practice');
    assert.ok(!links(m).some(([w]) => w === CAT['c_flow_launch.practice_first']), 'Continue takes the place of the practice button');
    m.unmount();
    // Every listed flow: each step has a chapter, so "Continue" always names where the run stopped.
    for (const f of readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((x) => x.endsWith('.json'))) {
        const d = json('resources/flows/' + f);
        if (d.listed === false) continue;
        for (const s of d.steps) assert.ok(typeof s.chapter === 'string', `${d.id}/${s.id} has a chapter`);
    }
    assert.match(read('app/Services/Flows/FlowLaunch.php'), /'open' => \$this->openOf\(/);
});

/* What this file cannot prove. A person checks these on a real device, at 360, 768, 1280 and 1920 wide and on a TV:
     - the frame's height above an on-screen keyboard on Android Chrome and iOS Safari (visualViewport);
     - the order the arrows of a real remote take through the options and the Back / Next bar;
     - the remote's own Back key on webOS (461) and Tizen (10009) staying in the flow on the first step;
     - "Say it" in a car: the frame's voice button heard the words and the assistant answered;
     - the language list on a TV: the on-screen keyboard in the search field, and the scroll with the focus;
     - a screen reader (TalkBack, VoiceOver, NVDA) saying the title and the assistant line once per step. */

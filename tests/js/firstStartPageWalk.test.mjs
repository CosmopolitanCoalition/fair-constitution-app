// node --experimental-vm-modules --test tests/js/firstStartPageWalk.test.mjs
//
// Lane GF7: the first start on the one flow page (Pages/Flows/Run.vue, presentation "welcome").
// The page is compiled and mounted in a vm with its real navigator, run client and the real
// first-start screens (Pages/FirstStart/steps). The network is a stub that keeps the run by the
// same path rules as the server (flows/engine.js).
//   - every step of the box list, the owner list and the person list resolves to its screen on a
//     phone, a TV and a monitor, with no raw catalogue key and no error;
//   - the welcome look: the hero on the first step, two sound buttons on every step, the words of
//     Next the step names, Skip only on an optional step, no "Say it again" and no "Start again";
//   - the opening tap lies over the page until the person begins; nothing is said before;
//   - Next asks the server (POST /next); Skip sends skip; Back asks /back; the last Next finishes
//     and opens the page the server names;
//   - a sound button keeps the extra answer "sound" in the run; "all sound" also keeps "hearing";
//   - a screen with its own buttons: flow.next() goes on whatever the page's own check says;
//   - flow.answer of a first-start screen resolves to the kept answer and rejects on a refusal;
//   - "Where is this box?" asks for a location only on a secure page, and says what the box can search;
//   - "Your places" counts the places that were not found;
//   - the page draws the path of the run's variant, and of a person who signed in on the page.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import * as engine from '../../resources/js/flows/engine.js';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { flowView } from '../../resources/js/flows/flowView.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const DEF = JSON.parse(read('resources/flows/first-start.json'));
const STEPS = DEF.steps;
const CAT = englishCatalogue();
const fs = (k) => CAT['c_firststart.' + k];
const noop = () => {};

/* The answers of the full walk (tests/Feature/FirstStart/FirstStartTrueRunTest.php), by step. */
const ANSWERS = {
    language: { locale: 'en' }, look: { theme: 'dark', contrast: 'high' }, colours: { scheme: 'blue-orange' }, size: { text: 'large' },
    hearing: { sounds: true, captions: false, volume: 130 }, sound: { all: true, music: false }, assistant: { mode: 'voice' },
    voice: { voice: null, speed: 'slower', tempo: 0.85 }, start: { choice: 'new' },
    who: { user_id: 'u1', name: 'Sample person', box_name: 'Sample box', sign_in: 'pair' },
    home: { member: 'live', household: 'Sample home', just_you: true },
    uses: { uses: ['household', 'business', 'community'], steps: ['people', 'reach', 'organization', 'community'], kits: [], from_main: [], skipped: false },
    where: { label: 'Sample place', mode: 'place' }, places: { places: [], residency: 'none', skipped: false }, ready: { done: true },
    people: { invited: [] }, reach: { way: 'home', chosen: 'home' }, orgstart: { name: 'Sample co-op', shape: 'coop' }, community: { community_on: true },
};
const factsOf = (run) => ({ variant: run.variant, mode: 'real', signed_in: run.signed_in });

/* The lists a server step shows (FirstStartStep::data), in shapes the screens take. */
const DATA = {
    language: { locales: [{ code: 'en', name: 'English' }, { code: 'fr', name: 'Français' }], current: 'en' },
    voice: { voices: [], speeds: [{ key: 'slower', tempo: 0.85 }, { key: 'normal', tempo: 1 }], box_voice: '', mine: null },
    accounts: { signed_in: true, list: { owner: { type: 'user', id: 'u1', label: 'Sample person' }, groups: [{ id: 'accounts', items: [{ id: 'google', name: 'Google account', does: 'Calendar and mail.', state: 'open', remind_at: null, href: '/connections/services/google/setup?from=first-start', first: true }] }], counts: { connected: 0, later: 0, no: 0, open: 1 } }, owners: [], whens: ['tonight', 'tomorrow', 'weekend', 'week', 'date'], offer: null, payments: null, model_keys: null, all_services: null, keys_page: null },
    people: { signed_in: true, household: { id: 'h1', name: 'Sample home', members: [], link_invites: [], my_role: 'owner' }, organizations: [], uses: ['household'] },
    community: { places: [], community_on: false, may_switch: true, open: [] },
};

function network(run, { refuse = null } = {}) {
    const log = [];
    const reply = (body, ok = true) => ({ ok, status: ok ? 200 : 422, json: async () => structuredClone(body) });
    async function fetch(url, opts = {}) {
        const u = new URL(url, 'http://box.test');
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : {};
        log.push({ method, path: u.pathname, body });
        if (!u.pathname.startsWith('/api/flows/first-start')) return reply({});
        const rest = u.pathname.slice('/api/flows/first-start'.length);
        if (refuse && refuse(method, rest, body)) return reply({ message: 'That did not save.' }, false);
        const step = rest.match(/^\/steps\/([a-z0-9-]+)$/)?.[1];
        if (step) return reply(DATA[step] || {});
        if (rest === '/answer') run.answers = { ...run.answers, [body.step]: body.answer };
        if (rest === '/next') {
            const next = engine.nextStep(STEPS, body.from, run.answers, factsOf(run));
            if (next) run.at = next; else run.finished = true;
        }
        if (rest === '/back') run.at = engine.prevStep(STEPS, body.from, run.answers, factsOf(run)) || run.at;
        if (rest === '/finish') { run.finished = true; return reply({ next: '/spaces/household', completion: null, ...run }); }
        return reply({ ...run });
    }
    const calls = (path) => log.filter((l) => l.path === '/api/flows/first-start' + path);
    return { fetch, log, calls };
}

async function page(net, screen, opened = []) {
    const dataset = screen ? { screen } : {};
    const said = [];
    const sound = {
        watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, chime: noop, ambientStart: noop, speechComing: () => false, ambientStop: noop,
        hear: noop, speak: async (text) => { said.push(text); },
    };
    const appearance = () => ({ theme: { value: 'dark' }, contrast: { value: 'normal' }, scheme: { value: 'standard' }, textSize: { value: 'normal' }, set: async () => {} });
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/lib/csrf': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } }, setLocale: async () => {} },
            '@/firstStart/sound.js': sound,
            '@/composables/useAppearance.js': { useAppearance: appearance },
            '@/lib/passkeys': { addPasskey: async () => {}, deviceLockAvailable: async () => false, passkeysSupported: () => false },
            '@/Components/Reach/ReachCheckStep.vue': { default: { render: () => null } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), scrollTo: noop,
                location: { pathname: '/first-start', origin: 'http://box.test', assign: (to) => opened.push(to) } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset, lang: 'en', dir: 'ltr' }, getElementById: () => null,
                visibilityState: 'visible', addEventListener: noop, removeEventListener: noop },
            localStorage: { getItem: () => null, setItem: noop }, sessionStorage: { getItem: () => null, setItem: noop, removeItem: noop },
            navigator: { language: 'en', languages: ['en'] }, Intl, fetch: (url, opts) => net.fetch(url, opts),
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url))) {
        screens['../FirstStart/steps/' + f] = { default: await loader.load('resources/js/Pages/FirstStart/steps/' + f) };
    }
    loader.context.__glob = (pattern) => (pattern.startsWith('../FirstStart/') ? screens : {});
    return { Page: await loader.load('resources/js/Pages/Flows/Run.vue'), said };
}

const runOf = (variant, at, answers = {}) => ({
    id: 'run-1', flow: 'first-start', version: 1, mode: 'real', subject: '', variant, signed_in: variant !== 'box',
    at, answers: structuredClone(answers), acts: {}, pass: 1, finished: false, path: [],
});

function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}
const classOf = (n) => {
    const c = n.props.class;
    return typeof c === 'string' ? c : '';
};
const byClass = (m, name) => m.find((n) => classOf(n).split(/\s+/).includes(name));
const button = (m, words) => m.find((n) => n.tag === 'button').find((b) => textOfNode(b) === words) || null;
function textOfNode(n) {
    if (n.type === 'text') return n.text;
    if (n.type === 'comment') return '';
    return n.children.map(textOfNode).join(' ').replace(/\s+/g, ' ').trim();
}
const press = async (node) => { await node.props.onClick?.({ target: node, currentTarget: node }); await settle(10); };
async function begin(m) {
    const tap = m.find((n) => 'data-fs-begin' in n.props)[0];
    assert.ok(tap, 'the opening tap shows');
    await press(tap);
}

const CSS = read('resources/css/cga/first-start.css');

for (const screen of ['phone', 'tv', 'monitor']) {
    for (const variant of ['box', 'owner', 'person']) {
        test(`${screen}, the ${variant} list: every step resolves with the welcome look and no raw key`, async () => {
            const path = engine.pathFor(STEPS, ANSWERS, { variant, mode: 'real' });
            assert.ok(path.length >= 9, path.join(', '));
            const problems = [];
            for (const id of path) {
                const s = STEPS.find((x) => x.id === id);
                const run = runOf(variant, id, ANSWERS);
                const net = network(run);
                const { Page } = await page(net, screen);
                const m = mount(Page, { definition: DEF, run: { ...run }, signed_in: variant !== 'box', box_name: 'Sample box' });
                await settle(12);
                const where = `${variant}/${id} (${s.screen}) on ${screen}`;
                // The opening tap first: over the page, on every load.
                if (!byClass(m, 'fs-tap').length) problems.push(where + ': no opening tap');
                // The greeting is the opening screen: beginning goes past the hero step.
                if (s.hero) { m.unmount(); continue; }
                await begin(m);
                if (byClass(m, 'fs-tap').length) problems.push(where + ': the opening tap stayed');
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                // A screen has its title: #fs-h, or the h1 of a screen with its own buttons. (The reach
                // check is a stand-in here: resources/js/Components/Reach has its own tests.)
                const titled = m.find((n) => n.props.id === 'fs-h' || (s.ownButtons && n.tag === 'h1')).length > 0;
                if (!titled && id !== 'reach') problems.push(where + ': no screen title (the screen did not resolve)');
                const raw = rawKeys(m.text());
                if (raw.length) problems.push(where + ': raw text ' + raw.join(', '));
                // The welcome look.
                const root = byClass(m, 'fs')[0];
                if (!root) problems.push(where + ': no frame');
                if (root && classOf(root).includes('fs-flow')) problems.push(where + ': the plain look');
                if (root && classOf(root).includes('fs-hero') !== Boolean(s.hero)) problems.push(where + ': the hero look is wrong');
                const sounds = byClass(m, 'fs-sound')[0]?.children.filter((c) => c.tag === 'button') || [];
                if (sounds.length !== 2) problems.push(where + ': ' + sounds.length + ' sound buttons');
                if (button(m, CAT['c_flow.btn_repeat'])) problems.push(where + ': "Say it again" shows');
                const next = m.find((n) => n.props.id === 'fs-next')[0];
                const words = textOfNode(next);
                if (s.next && words !== fs(s.next)) problems.push(where + ': Next says "' + words + '"');
                if (!s.next && !s.ownButtons && words !== fs('btn_next')) problems.push(where + ': Next says "' + words + '"');
                if (Boolean(button(m, fs('btn_skip'))) !== Boolean(s.optional) && !s.ownButtons) problems.push(where + ': Skip is wrong');
                if (Boolean(button(m, fs('btn_back'))) !== (path.indexOf(id) > 0)) problems.push(where + ': Back is wrong');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
    test(`${screen}: the layout has rules for this screen class`, () => {
        if (screen === 'tv') assert.match(CSS, /:root\[data-screen='tv'\] \.fs/);
        if (screen === 'phone') assert.match(CSS, /max-aspect-ratio: 1\/1/);
        if (screen === 'monitor') assert.match(CSS, /\.fs \{[^}]*grid-template-rows: auto minmax\(0, 1fr\) auto;/);
    });
}

test('nothing is said under the opening tap; the first caption is said after the person begins', async () => {
    const run = runOf('box', 'welcome', { sound: { all: false, music: false } });
    const net = network(run);
    const { Page, said } = await page(net, 'phone');
    const m = mount(Page, { definition: DEF, run: { ...run } });
    await settle(10);
    assert.deepEqual(said, []);
    // All sound is off: the tap says so, and the begin is silent.
    assert.ok(m.text().includes(fs('tap_note_silent')));
    await begin(m);
    assert.deepEqual(said, [], 'sound is off: the caption shows and nothing is said');
    assert.ok(m.text().includes(fs('say_welcome') + ' ' + fs('say_language')), 'the caption shows');
    m.unmount();

    const run2 = runOf('box', 'welcome', {});
    const { Page: P2, said: said2 } = await page(network(run2), 'phone');
    const m2 = mount(P2, { definition: DEF, run: { ...run2 } });
    await settle(10);
    assert.deepEqual(said2, []);
    await begin(m2);
    await new Promise((r) => setTimeout(r, 1400));
    assert.deepEqual(said2, [fs('say_welcome') + ' ' + fs('say_language')], 'the greeting follows the chime');
    m2.unmount();
});

test('the language of the installer is not asked again; Change asks; Back from the language shows the opening screen', async () => {
    const open = async (answers = {}, at = 'welcome') => {
        const run = runOf('box', at, answers);
        const net = network(run);
        const { Page } = await page(net, 'tv');
        const m = mount(Page, { definition: DEF, run: { ...run }, box_language: { code: 'es', name: 'Espanol' } });
        await settle(10);
        return { m, net };
    };
    const a = await open();
    assert.ok(a.m.text().includes('Language: Espanol'));
    assert.ok(a.m.text().includes(fs('welcome_title')));
    await begin(a.m);
    assert.deepEqual(a.net.calls('/answer').map((c) => c.body), [{ step: 'language', answer: { locale: 'es' } }]);
    assert.deepEqual(a.net.calls('/next').map((c) => c.body), [{ from: 'welcome' }, { from: 'language' }]);
    assert.ok(a.m.text().includes(fs('look_title')));
    a.m.unmount();

    const b = await open();
    await press(button(b.m, CAT['c_personal.vrt_change']));
    assert.ok(b.m.text().includes(fs('language_title')), 'Change opens the language step');
    await press(button(b.m, fs('btn_back')));
    assert.equal(byClass(b.m, 'fs-tap').length, 1, 'Back shows the opening screen');
    b.m.unmount();

    const c = await open({ language: { locale: 'es' } }, 'colours');
    assert.ok(!c.m.text().includes('Language: Espanol'), 'a reload in the middle asks nothing');
    await begin(c.m);
    assert.deepEqual(c.net.calls('/next'), []);
    c.m.unmount();
});

test('Next asks the server, Skip sends skip, Back asks the server, and the last Next opens the page the server names', async () => {
    const run = runOf('person', 'welcome', {});
    const net = network(run);
    const opened = [];
    const { Page } = await page(net, 'monitor', opened);
    const m = mount(Page, { definition: DEF, run: { ...run }, signed_in: true });
    await settle(10);
    await begin(m);
    const next = () => m.find((n) => n.props.id === 'fs-next')[0];
    // One start screen: "Let's begin" goes past the greeting.
    assert.deepEqual(net.calls('/next').map((c) => c.body), [{ from: 'welcome' }]);
    assert.ok(m.text().includes(fs('language_title')), 'the language step shows');
    // The language screen took the language of the box as its answer (flow.data, then flow.answer).
    assert.deepEqual(net.calls('/answer').map((c) => c.body), [{ step: 'language', answer: { locale: 'en' } }]);
    await press(next());
    assert.ok(m.text().includes(fs('look_title')));
    // Next on a screen that shows a default keeps the default as the answer (flow.confirm).
    await press(next());
    assert.deepEqual(net.calls('/answer').at(-1).body, { step: 'look', answer: { theme: 'dark', contrast: 'normal' } });
    assert.ok(m.text().includes(fs('colours_title')));
    // Skip keeps nothing and says skip.
    await press(button(m, fs('btn_skip')));
    assert.deepEqual(net.calls('/next').at(-1).body, { from: 'colours', skip: true });
    assert.equal(run.answers.colours, undefined);
    await press(button(m, fs('btn_back')));
    assert.deepEqual(net.calls('/back').at(-1).body, { from: 'size' });
    assert.ok(m.text().includes(fs('colours_title')));
    m.unmount();

    // The last step: Next finishes, and the page opens what the server names.
    const end = runOf('person', 'done', ANSWERS);
    const net2 = network(end);
    const { Page: P2 } = await page(net2, 'monitor', opened);
    const m2 = mount(P2, { definition: DEF, run: { ...end }, signed_in: true });
    await settle(10);
    await begin(m2);
    assert.equal(textOfNode(m2.find((n) => n.props.id === 'fs-next')[0]), fs('btn_open_home'));
    await press(m2.find((n) => n.props.id === 'fs-next')[0]);
    assert.equal(net2.calls('/finish').length, 1);
    assert.deepEqual(opened, ['/spaces/household']);
    m2.unmount();
});

test('a sound button keeps the extra answer "sound"; all sound keeps "hearing" in step with it', async () => {
    const run = runOf('box', 'look', { language: { locale: 'en' }, hearing: { sounds: true, captions: true, volume: 100 } });
    const net = network(run);
    const { Page } = await page(net, 'tv');
    const m = mount(Page, { definition: DEF, run: { ...run } });
    await settle(10);
    const [music, all] = byClass(m, 'fs-sound')[0].children.filter((c) => c.tag === 'button');
    assert.equal(music.props['aria-pressed'], 'true');
    await press(music);
    assert.deepEqual(net.calls('/answer').map((c) => c.body), [{ step: 'sound', answer: { all: true, music: false } }]);
    await press(byClass(m, 'fs-sound')[0].children.filter((c) => c.tag === 'button')[1]);
    assert.deepEqual(net.calls('/answer').slice(1).map((c) => c.body), [
        { step: 'sound', answer: { all: false, music: false } },
        { step: 'hearing', answer: { sounds: false, captions: true, volume: 100 } },
    ]);
    const now = byClass(m, 'fs-sound')[0].children.filter((c) => c.tag === 'button');
    assert.deepEqual(now.map((b) => b.props['aria-pressed']), ['false', 'false']);
    assert.ok(all);
    m.unmount();
});

/* ---- the navigator and the screen contract, without the page ---- */

function apiOver(run, { failAnswer = false } = {}) {
    const order = [];
    const out = () => structuredClone(run);
    return {
        order,
        answer: async (step, values) => {
            order.push('answer:' + step);
            await new Promise((r) => setTimeout(r, 15));
            if (failAnswer) throw new Error('The server refused it.');
            run.answers = { ...run.answers, [step]: { ...values, kept: true } };
            return out();
        },
        next: async (from, skip) => {
            order.push('next:' + from + (skip ? ':skip' : ''));
            const next = engine.nextStep(STEPS, from, run.answers, factsOf(run));
            if (next) run.at = next; else run.finished = true;
            return out();
        },
        read: async (step) => ({ step }),
    };
}

test('flow.answer of a first-start screen resolves to the kept answer, rejects on a refusal, and is never dropped', async () => {
    const run = runOf('box', 'start', {});
    const api = apiOver(run);
    const nav = createNavigator({ definition: DEF, run: structuredClone(run), api });
    const view = (contract) => flowView({ step: STEPS.find((s) => s.id === 'start'), nav, state: nav.state, t: (k) => k, cite: noop, next: noop, back: noop, say: noop, blip: noop, contract });
    const flow = view('first-start');
    // The screen answers and goes on at once: the move waits its turn behind the answer.
    const kept = flow.answer({ choice: 'new' });
    const moved = nav.next({ decided: true });
    assert.deepEqual(await kept, { choice: 'new', kept: true }, 'what the server kept');
    assert.equal(await moved, 'moved');
    assert.deepEqual(api.order, ['answer:start', 'next:start']);
    assert.equal(nav.state.at, 'who');
    assert.equal(flow.variant, 'box');
    assert.deepEqual(await flow.data(), { step: 'start' });
    // Two answers at once: both reach the server, in order.
    await Promise.all([nav.keep('sound', { all: false }), nav.keep('hearing', { sounds: false })]);
    assert.deepEqual(api.order.slice(2), ['answer:sound', 'answer:hearing']);
    // A refusal rejects and shows its words.
    const bad = createNavigator({ definition: DEF, run: structuredClone(run), api: apiOver(run, { failAnswer: true }) });
    const badFlow = flowView({ step: STEPS[2], nav: bad, state: bad.state, t: (k) => k, cite: noop, next: noop, back: noop, say: noop, blip: noop, contract: 'first-start' });
    await assert.rejects(() => badFlow.answer({ locale: 'xx' }), /The server refused it/);
    assert.equal(bad.state.error, 'The server refused it.');
    // The plain contract is unchanged: a refusal resolves to null.
    const plain = flowView({ step: STEPS[2], nav: bad, state: bad.state, t: (k) => k, cite: noop, next: noop, back: noop, say: noop, blip: noop });
    assert.equal(await plain.answer({ locale: 'xx' }), null);
});

test('the page draws the path of the run\'s variant; a run with no variant draws as before', () => {
    const ids = (run) => {
        const nav = createNavigator({ definition: DEF, run, api: {} });
        return nav.progress().count;
    };
    const count = (variant) => engine.pathFor(STEPS, {}, { variant, mode: 'real' }).length;
    assert.equal(ids(runOf('box', 'welcome')), count('box'));
    assert.equal(ids(runOf('owner', 'welcome')), count('owner'));
    assert.equal(ids(runOf('person', 'welcome')), count('person'));
    assert.notEqual(count('box'), count('person'));
    // The owner made in the middle of the box run keeps the box list (the run keeps its variant).
    const mid = createNavigator({ definition: DEF, run: { ...runOf('box', 'who', { start: { choice: 'new' } }), signed_in: false }, api: {} });
    mid.signIn();
    assert.equal(mid.state.signedIn, true);
    assert.equal(mid.progress().count, engine.pathFor(STEPS, { start: { choice: 'new' } }, { variant: 'box', mode: 'real' }).length);
    // Another flow: no variant in its run, every step with no `variants` shows.
    const task = JSON.parse(read('resources/flows/add-task.json'));
    const t = createNavigator({ definition: task, run: { mode: 'real', subject: '', at: 'title', answers: {}, acts: {}, pass: 1 }, api: {} });
    assert.equal(t.hasBack(), false);
    assert.ok(t.progress().count >= 3);
});

/* ------------------------------------------------ "Where is this box?" and "Your places" */

async function part(name, { win = {}, nav = {}, answer = {}, props = {} } = {}) {
    const loader = createLoader({
        stubs: { './firstStartApi.js': { firstStartPost: async () => structuredClone(answer), arrowFocus: noop } },
        globals: { window: win, navigator: nav },
    });
    const m = mount(await loader.load('resources/js/Components/FirstStart/' + name + '.vue'), props);
    await settle();
    return m;
}
const tile = (m, words) => m.find((n) => n.tag === 'button' && 'data-tile' in n.props).find((b) => textOfNode(b).startsWith(words));

test('a page that is not secure says so in place of the location button; a secure page asks the device', async () => {
    let asked = 0;
    const geolocation = { getCurrentPosition: () => { asked++; } };
    const plain = await part('WhereStep', { win: { isSecureContext: false }, nav: { geolocation } });
    await press(tile(plain, fs('where_mode_current')));
    assert.ok(plain.text().includes(fs('where_geo_insecure')));
    assert.equal(button(plain, fs('where_locate_button')), null, 'no button that cannot work');
    assert.ok(!plain.text().includes(fs('where_geo_denied')));
    assert.equal(asked, 0);

    const secure = await part('WhereStep', { win: { isSecureContext: true }, nav: { geolocation } });
    await press(tile(secure, fs('where_mode_current')));
    await press(button(secure, fs('where_locate_button')));
    assert.equal(asked, 1);
    assert.ok(!secure.text().includes(fs('where_geo_insecure')));

    const none = await part('WhereStep', { win: { isSecureContext: true }, nav: {} });
    await press(tile(none, fs('where_mode_current')));
    assert.ok(none.text().includes(fs('where_geo_unavailable')), 'a secure page with no location service is not called insecure');
});

test('no match: a box that knows names only says that it knows no streets', async () => {
    for (const [source, key] of [['names', 'where_no_matches_names'], ['address', 'where_no_matches']]) {
        const m = await part('WhereStep', { win: {}, nav: {}, answer: { source, points: [], places: [] } });
        await press(tile(m, fs('where_mode_address')));
        const field = m.find((n) => n.tag === 'input' && n.props.autocomplete === 'street-address')[0];
        field.props['onUpdate:modelValue']('123 Main St');
        await settle();
        await press(button(m, fs('where_search_button')));
        assert.ok(m.text().includes(fs(key)), source);
        assert.ok(m.text().includes(fs('where_address_hint')));
    }
});

test('"Your places" says how many places were not found, and one check-in day or many', async () => {
    for (const [n, days] of [[1, 1], [3, 30]]) {
        const m = await part('PlacesStep', {
            props: { places: [{ label: 'Home', mode: 'place', jurisdiction_id: 'j1', chain: [] }] },
            answer: { places: [], residency: 'waiting', rule: { instant: false, days }, unplaced: Array(n).fill('x') },
        });
        await press(button(m, fs('continue')));
        const form = (key) => fs(key).split(' | ')[n === 1 ? 0 : 1].replace('{n}', n).replace('{days}', days);
        assert.ok(m.text().includes(form('places_unplaced')), m.text());
        assert.ok(m.text().includes(form('places_rule_days')), m.text());
        assert.ok(!m.text().includes(' | '));
    }
});

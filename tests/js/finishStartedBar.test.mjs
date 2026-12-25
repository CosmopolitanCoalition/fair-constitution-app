// node --experimental-vm-modules --test tests/js/finishStartedBar.test.mjs
//
// Setup flow wave V2, lane personal (W-0776, W-0787):
//   - the rules of the 'Finish getting started' bar (lib/finishStartedBar.js);
//   - the bar mounts headless, reads GET /api/setup/steps, and shows while S1.5 is open;
//   - the signed-in shell mounts the bar once;
//   - the bar, the S1.5 page, the S8.4a page and the organization Finish card compile, and every
//     text key they name is in the English catalogue, with no long dash.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';
import { BAR_HREF, DISMISS_PREFIX, MARK_URL, NOTICE_SPACE, STEPS_URL, barShows, dismissed, noticeShows, quietPage, rememberDismissed, stepState } from '../../resources/js/lib/finishStartedBar.js';
import { stubFor } from './lib/enI18nStub.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const BAR = 'resources/js/Components/Setup/FinishStartedBar.vue';
const FILES = [BAR, 'resources/js/Pages/Node/AssistantStart.vue', 'resources/js/Pages/Personal/Payments.vue', 'resources/js/Components/Setup/OrgFinishCard.vue'];

function englishCatalogue() {
    const dir = path.join(root, 'resources/js/i18n/locales/en');
    const out = {};
    for (const file of readdirSync(dir).filter((f) => f.endsWith('.json'))) {
        const ns = file.replace(/\.json$/, '');
        const flat = (obj, prefix) => {
            for (const [k, v] of Object.entries(obj)) {
                if (v && typeof v === 'object') flat(v, prefix + k + '.');
                else out[prefix + k] = v;
            }
        };
        flat(JSON.parse(readFileSync(path.join(dir, file), 'utf8')), ns + '.');
    }
    return out;
}

const answer = (state) => ({ built: true, stages: [{ id: 'S1', steps: [{ id: 'S1.1', state: 'done' }, ...(state ? [{ id: 'S1.5', state }] : [])] }] });

test('the bar rules: open until S1.5 is done or skipped, never on a setup page', () => {
    assert.equal(STEPS_URL, '/api/setup/steps');
    assert.equal(BAR_HREF, '/setup/walk/S1.5');
    assert.equal(MARK_URL, '/api/setup/steps/S1.5/state');
    assert.equal(stepState(answer('not_started')), 'not_started');
    assert.equal(stepState(answer(null)), null);
    assert.equal(stepState(null), null);
    for (const state of ['not_started', 'parked', 'running']) assert.equal(barShows(answer(state), '/households/1'), true, state);
    for (const state of ['done', 'skipped']) assert.equal(barShows(answer(state), '/households/1'), false, state);
    // A person the step is not asked of: no row, no bar.
    assert.equal(barShows(answer(null), '/workspace'), false);
    for (const url of ['/setup/walk/S1.5', '/setup/stage/S1', '/node/assistant/start', '/setup', '/login']) {
        assert.equal(quietPage(url), true, url);
        assert.equal(barShows(answer('not_started'), url), false, url);
    }
    assert.equal(quietPage('/setupx'), false);
    assert.equal(quietPage('/workspace?x=1'), false);
});

test('lane F2: the notice shows on the Me home only, and Not now is kept per person on the device', () => {
    assert.equal(NOTICE_SPACE, 'me');
    assert.equal(noticeShows(answer('not_started'), '/workspace', 'me', false), true);
    for (const space of ['household', 'organizations', 'community', 'box']) {
        assert.equal(noticeShows(answer('not_started'), '/workspace', space, false), false, space);
    }
    assert.equal(noticeShows(answer('not_started'), '/workspace', 'me', true), false, 'dismissed');
    assert.equal(noticeShows(answer('done'), '/workspace', 'me', false), false);
    // The Me home only: no other page of the Me space shows it (the desk saw it on every page, 2026-12-18).
    assert.equal(noticeShows(answer('not_started'), '/workspace/?tab=x', 'me', false), true);
    for (const url of ['/workspace/calendar', '/settings', '/connections/services', '/messages', '/keys']) {
        assert.equal(noticeShows(answer('not_started'), url, 'me', false), false, url);
    }
    const kept = new Map();
    const storage = { getItem: (k) => kept.get(k) ?? null, setItem: (k, v) => kept.set(k, v) };
    assert.equal(dismissed('ann', storage), false);
    rememberDismissed('ann', storage);
    assert.equal(kept.get(DISMISS_PREFIX + 'ann'), '1');
    assert.equal(dismissed('ann', storage), true);
    assert.equal(dismissed('bo', storage), false, 'another person is asked as before');
    assert.equal(dismissed('', storage), false);
    // A closed store never throws.
    const closed = { getItem() { throw new Error('closed'); }, setItem() { throw new Error('closed'); } };
    assert.equal(dismissed('ann', closed), false);
    rememberDismissed('ann', closed);
});

test('lane F2: the bar is a small notice of the frame slot, not a full row', () => {
    const bar = read(BAR);
    assert.match(bar, /class="frame-notice frame-notice--small"/);
    assert.doesNotMatch(bar, /finish-started-bar/);
    assert.match(bar, /rememberDismissed\(person\)/);
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<FinishStartedBar v-if="user" :url="page\.url" :person="String\(user\.id\)" :space="spaceId" \/>/);
    const css = read('resources/css/cga/frame.css');
    assert.match(css, /\.frame-notice--small \{/);
});

test('the files compile and every key is in the English catalogue', () => {
    const cat = englishCatalogue();
    const missing = [];
    for (const file of FILES) {
        const { descriptor, errors } = parse(read(file), { filename: file });
        assert.deepEqual(errors, [], file + ' parses');
        assert.ok(compileScript(descriptor, { id: path.basename(file), inlineTemplate: true }).content.length > 0, file + ' compiles');
        for (const m of read(file).matchAll(/['"`](c_[a-z_]+\.[A-Za-z0-9_]+)['"`]/g)) {
            if (!(m[1] in cat)) missing.push(file + ': ' + m[1]);
        }
    }
    assert.deepEqual(missing, []);
    // Keys built from a tile id.
    for (const tile of ['calendar_mail', 'home_devices', 'films_music', 'posts_streams', 'phone_texts', 'work_money', 'community']) {
        assert.ok(cat['c_setuppersonal.tile_' + tile], tile);
    }
    for (const tile of ['dues', 'jobs', 'sell', 'shares', 'outside']) assert.ok(cat['c_setuppersonal.org_tile_' + tile], tile);
    for (const w of ['open', 'not_open', 'no_money']) assert.ok(cat['c_setuppersonal.org_wallet_' + w], w);
    for (const [key, value] of Object.entries(cat).filter(([k]) => k.startsWith('c_setuppersonal.'))) {
        assert.ok(!/[—–]/.test(value), 'dash in ' + key);
    }
});

test('the signed-in shell mounts the bar once, and the S1.5 page saves through the setup helper', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /import FinishStartedBar from '@\/Components\/Setup\/FinishStartedBar\.vue'/);
    assert.equal(shell.match(/<FinishStartedBar /g)?.length, 1);
    assert.match(shell, /<FinishStartedBar v-if="user"/);
    const start = read('resources/js/Pages/Node/AssistantStart.vue');
    assert.match(start, /useSetupSubmit\(\(\) => props\.setup/);
    assert.doesNotMatch(start, /usePage\(|localStorage|sessionStorage/);
    const pay = read('resources/js/Pages/Personal/Payments.vue');
    assert.match(pay, /useSetupSubmit\(\(\) => props\.setup/);
});

/* A headless renderer: the bar mounts with stub modules and a fake fetch. */
function element(tag, text = '') {
    return Vue.markRaw({ tag, text, children: [], parent: null, props: {}, addEventListener() {}, removeEventListener() {} });
}
const renderer = Vue.createRenderer({
    createElement: element, createText: (t) => element('#text', t), createComment: (t) => element('#comment', t),
    insert(el, parent, anchor) {
        el.parent = parent;
        const at = anchor ? parent.children.indexOf(anchor) : -1;
        if (at >= 0) parent.children.splice(at, 0, el); else parent.children.push(el);
    },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
    patchProp(el, key, old, value) { el.props[key] = value; },
    setText: (el, t) => { el.text = t; }, setElementText: (el, t) => { el.text = t; el.children = []; },
    parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
});
const textOf = (el) => (el.text || '') + el.children.map(textOf).join(' ');

async function mountBar(state, url) {
    const { descriptor } = parse(read(BAR), { filename: BAR });
    const fetches = [];
    const marks = [];
    const context = vm.createContext({
        console,
        fetch: async (...args) => { fetches.push(args); return { ok: true, json: async () => answer(state) }; },
    });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'bar', inlineTemplate: true }).content, { context });
    const lib = await import('../../resources/js/lib/finishStartedBar.js');
    const Link = { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) };
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name.endsWith('/listText.js') ? stubFor(name)
            : name === 'vue-i18n' ? { useI18n: () => ({ t: (key) => key }) }
            : name === '@inertiajs/vue3' ? { Link }
            : name === '@/lib/csrf' ? { csrfFetch: async (...args) => { marks.push(args); return { ok: true }; } }
            : name === '@/lib/finishStartedBar.js' ? lib
            : {};
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    const rootEl = element('root');
    const app = renderer.createApp(mod.namespace.default, { url });
    app.mount(rootEl);
    for (let i = 0; i < 5; i++) await Vue.nextTick();
    await new Promise((r) => setTimeout(r, 10));
    await Vue.nextTick();
    return { rootEl, app, fetches, marks };
}

test('the bar shows on the Me home while S1.5 is open', async () => {
    const { rootEl, app, fetches } = await mountBar('not_started', '/workspace');
    try {
        assert.equal(fetches.length, 1);
        assert.equal(fetches[0][0], '/api/setup/steps');
        const text = textOf(rootEl);
        assert.match(text, /c_frame\.setup_you_name/);
        const link = (function find(el) { return el.tag === 'a' ? el : el.children.map(find).find(Boolean); })(rootEl);
        assert.equal(link?.props.href, '/setup/walk/S1.5');
    } finally {
        app.unmount();
    }
});

test('the bar stays hidden on any page but the Me home, and asks nothing there', async () => {
    const { rootEl, app, fetches } = await mountBar('not_started', '/households/abc');
    try {
        assert.equal(fetches.length, 0);
        assert.doesNotMatch(textOf(rootEl), /setup_you_name/);
    } finally {
        app.unmount();
    }
});

test('the bar stays hidden when S1.5 is done', async () => {
    const { rootEl, app } = await mountBar('done', '/workspace');
    try {
        assert.doesNotMatch(textOf(rootEl), /setup_you_name/);
    } finally {
        app.unmount();
    }
});

test('the bar stays hidden on the step page itself and asks nothing there', async () => {
    const { rootEl, app, fetches } = await mountBar('not_started', '/setup/walk/S1.5');
    try {
        assert.equal(fetches.length, 0);
        assert.doesNotMatch(textOf(rootEl), /setup_you_name/);
    } finally {
        app.unmount();
    }
});

/* The bar inside a parent that changes the signed-in person, so one module (one memo) serves both. */
async function mountBarFor(states, url) {
    const { descriptor } = parse(read(BAR), { filename: BAR });
    const fetches = [];
    const marks = [];
    const person = Vue.ref('ann');
    const context = vm.createContext({
        console,
        fetch: async (...args) => { fetches.push([...args, person.value]); return { ok: true, json: async () => answer(states[person.value]) }; },
    });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'bar2', inlineTemplate: true }).content, { context });
    const lib = await import('../../resources/js/lib/finishStartedBar.js');
    const Link = { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) };
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name.endsWith('/listText.js') ? stubFor(name)
            : name === 'vue-i18n' ? { useI18n: () => ({ t: (key) => key }) }
            : name === '@inertiajs/vue3' ? { Link }
            : name === '@/lib/csrf' ? { csrfFetch: async (...args) => { marks.push([...args, person.value]); return { ok: true }; } }
            : name === '@/lib/finishStartedBar.js' ? lib
            : {};
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    const Bar = mod.namespace.default;
    const rootEl = element('root');
    const app = renderer.createApp({ setup: () => () => Vue.h(Bar, { url, person: person.value }) });
    app.mount(rootEl);
    const settle = async () => {
        for (let i = 0; i < 5; i++) await Vue.nextTick();
        await new Promise((r) => setTimeout(r, 10));
        await Vue.nextTick();
    };
    await settle();
    return { rootEl, app, fetches, marks, person, settle };
}

const findAll = (el, pred) => [...(pred(el) ? [el] : []), ...el.children.flatMap((c) => findAll(c, pred))];

test('the bar memo belongs to one person: Not now closes it for that person only', async () => {
    // Lane F2: a device store, so 'Not now' is kept per person on this device.
    const kept = new Map();
    globalThis.localStorage = { getItem: (k) => kept.get(k) ?? null, setItem: (k, v) => kept.set(k, v) };
    const { rootEl, app, fetches, marks, person, settle } = await mountBarFor({ ann: 'not_started', bo: 'not_started' }, '/workspace');
    try {
        assert.match(textOf(rootEl), /setup_you_name/);
        const notNow = findAll(rootEl, (el) => el.tag === 'button' && /bar_not_now/.test(textOf(el)))[0];
        assert.ok(notNow, 'the Not now button');
        await notNow.props.onClick();
        await settle();
        assert.equal(marks.length, 1);
        assert.equal(marks[0][0], '/api/setup/steps/S1.5/state');
        assert.equal(JSON.parse(marks[0][1].body).state, 'skipped');
        assert.doesNotMatch(textOf(rootEl), /setup_you_name/, 'closed for Ann');

        // Another person signs in on the same screen: the memo of Ann is not used.
        person.value = 'bo';
        await settle();
        assert.equal(fetches.at(-1)[2], 'bo', 'the steps are read again for Bo');
        assert.match(textOf(rootEl), /setup_you_name/, 'open for Bo');

        // Ann again: her 'Not now' is kept on this device, so nothing is asked and nothing shows.
        const before = fetches.length;
        person.value = 'ann';
        await settle();
        assert.equal(fetches.length, before, 'no read for Ann');
        assert.doesNotMatch(textOf(rootEl), /setup_you_name/, 'still closed for Ann');
        assert.equal(kept.get('cga.notice.aboutYou.ann'), '1');
    } finally {
        app.unmount();
        delete globalThis.localStorage;
    }
});

/* The S1.5 page, headless, with stub components and a fake save, mark and visit. */
async function mountStart(props) {
    const file = 'resources/js/Pages/Node/AssistantStart.vue';
    const { descriptor } = parse(read(file), { filename: file });
    const marks = [];
    const visits = [];
    const sends = [];
    const context = vm.createContext({ console, JSON });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'start', inlineTemplate: true }).content, { context });
    const lib = await import('../../resources/js/lib/finishStartedBar.js');
    const slotsOf = (tag) => ({ setup: (p, { slots }) => () => Vue.h(tag, null, [slots.intro?.(), slots.default?.()]) });
    const Btn = { setup: (p, { slots }) => () => Vue.h('button', null, slots.default?.()) };
    const Field = { props: ['label', 'hint'], setup: (p, { slots }) => () => Vue.h('label', null, [p.label, slots.control?.({ id: 'f' })]) };
    const Link = { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) };
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name.endsWith('/listText.js') ? stubFor(name)
            : name === 'vue-i18n' ? { useI18n: () => ({ t: (key) => key }) }
            : name === '@inertiajs/vue3' ? { Link, router: { visit: (url) => visits.push(url) } }
            : name === '@/lib/csrf' ? { csrfFetch: async (...args) => { marks.push(args); return { ok: true }; } }
            : name === '@/lib/finishStartedBar.js' ? lib
            : name === '@/composables/useSetupSubmit' ? { useSetupSubmit: () => ({ busy: Vue.ref(false), error: Vue.ref(null), send: async (body) => { sends.push(body); } }) }
            : name === '@/Components/Node/NodeFrame.vue' ? { default: slotsOf('main') }
            : name === '@/Components/Ui/Btn.vue' ? { default: Btn }
            : name === '@/Components/Ui/Field.vue' ? { default: Field }
            : { default: {} };
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    const rootEl = element('root');
    const app = renderer.createApp(mod.namespace.default, props);
    app.mount(rootEl);
    await Vue.nextTick();
    return { rootEl, app, marks, visits, sends };
}

const interview = (extra = {}) => ({ questions: ['call', 'quiet'], tiles: [], memory_on: true, assistant_set_up: false, chosen: [], known: ['Call me Sam.'], ...extra });
const button = (rootEl, key) => findAll(rootEl, (el) => el.tag === 'button' && textOf(el) === key)[0];

test('the S1.5 page: Answer the questions again opens the greeting of a finished step', async () => {
    const setup = { mode: 'real', step: 'S1.5', next_url: '/workspace', locked: false };
    const { rootEl, app } = await mountStart({ finished: true, interview: interview(), setup });
    try {
        assert.match(textOf(rootEl), /c_setuppersonal\.gtk_done/);
        const again = button(rootEl, 'c_setuppersonal.gtk_again');
        assert.ok(again, 'the Answer the questions again button');
        again.props.onClick();
        await Vue.nextTick();
        assert.doesNotMatch(textOf(rootEl), /gtk_done/);
        assert.match(textOf(rootEl), /c_setuppersonal\.gtk_hello/);
        // The first question opens from the greeting.
        button(rootEl, 'c_setuppersonal.gtk_start').props.onClick();
        await Vue.nextTick();
        assert.match(textOf(rootEl), /c_setuppersonal\.q_call/);
    } finally {
        app.unmount();
    }
    // A set-once run again shows no such button.
    const locked = await mountStart({ finished: true, interview: interview(), setup: { ...setup, locked: true } });
    try {
        assert.equal(button(locked.rootEl, 'c_setuppersonal.gtk_again'), undefined);
    } finally {
        locked.app.unmount();
    }
});

test('the S1.5 page: Not now on the greeting marks the step skipped, then goes on', async () => {
    const setup = { mode: 'real', step: 'S1.5', next_url: '/workspace', locked: false };
    const { rootEl, app, marks, visits } = await mountStart({ finished: false, interview: interview(), setup });
    try {
        const later = button(rootEl, 'c_setuppersonal.gtk_later');
        assert.ok(later, 'Not now is a button');
        await later.props.onClick();
        assert.equal(marks.length, 1);
        assert.equal(marks[0][0], '/api/setup/steps/S1.5/state');
        assert.equal(JSON.parse(marks[0][1].body).state, 'skipped');
        assert.deepEqual(visits, ['/workspace']);
    } finally {
        app.unmount();
    }
    // The rehearsal marks nothing.
    const r = await mountStart({ finished: false, interview: interview(), setup: { ...setup, mode: 'rehearsal', next_url: '/setup/rehearsal/S1.6' } });
    try {
        await button(r.rootEl, 'c_setuppersonal.gtk_later').props.onClick();
        assert.equal(r.marks.length, 0);
        assert.deepEqual(r.visits, ['/setup/rehearsal/S1.6']);
    } finally {
        r.app.unmount();
    }
});

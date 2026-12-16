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
import { BAR_HREF, MARK_URL, STEPS_URL, barShows, quietPage, stepState } from '../../resources/js/lib/finishStartedBar.js';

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

test('the bar shows on an invite destination while S1.5 is open', async () => {
    const { rootEl, app, fetches } = await mountBar('not_started', '/households/abc');
    try {
        assert.equal(fetches.length, 1);
        assert.equal(fetches[0][0], '/api/setup/steps');
        const text = textOf(rootEl);
        assert.match(text, /c_setuppersonal\.bar_title/);
        const link = (function find(el) { return el.tag === 'a' ? el : el.children.map(find).find(Boolean); })(rootEl);
        assert.equal(link?.props.href, '/setup/walk/S1.5');
    } finally {
        app.unmount();
    }
});

test('the bar stays hidden when S1.5 is done', async () => {
    const { rootEl, app } = await mountBar('done', '/households/abc');
    try {
        assert.doesNotMatch(textOf(rootEl), /bar_title/);
    } finally {
        app.unmount();
    }
});

test('the bar stays hidden on the step page itself and asks nothing there', async () => {
    const { rootEl, app, fetches } = await mountBar('not_started', '/setup/walk/S1.5');
    try {
        assert.equal(fetches.length, 0);
        assert.doesNotMatch(textOf(rootEl), /bar_title/);
    } finally {
        app.unmount();
    }
});

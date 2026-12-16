// node --experimental-vm-modules --test tests/js/finishCard.test.mjs
//
// Setup flow wave V1 (W-0774, W-0775): the Finish setting up card, the stage card page, and the
// two pages that hold them (Personal/Home.vue and Personal/Settings.vue). Checks that:
//   - the four files compile;
//   - every t() key they name exists in the English catalogue, and the keys they build from a
//     step id or a stage id exist for every row of the step list;
//   - the card takes its data as a prop and then asks the server for nothing;
//   - the card hides when every step is done or skipped, and keeps skipped and parked steps listed.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const FILES = [
    'resources/js/Components/Setup/FinishCard.vue',
    'resources/js/Pages/Setup/StageCard.vue',
    'resources/js/Pages/Personal/Home.vue',
    'resources/js/Pages/Personal/Settings.vue',
];

/** The English catalogue, flat: 'c_setupcard.card_title' -> text. */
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

test('the four files compile', () => {
    for (const file of FILES) {
        const { descriptor, errors } = parse(read(file), { filename: file });
        assert.deepEqual(errors, [], file + ' parses');
        const out = compileScript(descriptor, { id: path.basename(file), inlineTemplate: true });
        assert.ok(out.content.length > 0, file + ' compiles');
    }
});

test('every t() key the files use exists in the English catalogue', () => {
    const cat = englishCatalogue();
    const missing = [];
    for (const file of FILES) {
        const source = read(file);
        // Literal keys: t('ns.key') and the key maps ('c_setupcard.state_done').
        for (const m of source.matchAll(/['"](c_[a-z_]+\.[A-Za-z0-9_.]+)['"]/g)) {
            if (m[1].endsWith('.') || m[1].endsWith('_')) continue; // a prefix of a built key
            if (!(m[1] in cat)) missing.push(file + ': ' + m[1]);
        }
    }
    assert.deepEqual(missing, []);

    // The keys built from a step id or a stage id exist for every row.
    const steps = JSON.parse(read('resources/js/registry/setupSteps.json'));
    for (const stage of steps.stages) assert.ok(cat['c_setupflow.stage_' + stage], 'stage ' + stage);
    for (const row of steps.steps) {
        const slug = row.id.replace('.', '_');
        assert.ok(cat['c_setupflow.' + slug + '_title'], row.id + ' title');
        assert.ok(cat['c_setupflow.' + slug + '_sees'], row.id + ' sees');
    }
    for (const state of ['done', 'skipped', 'parked', 'running', 'not_started']) {
        assert.ok(cat['c_setupcard.state_' + state], 'state ' + state);
    }
    // The English text is plain: no long dash.
    for (const [key, value] of Object.entries(cat).filter(([k]) => k.startsWith('c_setupcard.'))) {
        assert.ok(!/[—–]/.test(value), 'dash in ' + key);
    }
});

test('the home page holds the card and Settings holds the two tiles', () => {
    const home = read('resources/js/Pages/Personal/Home.vue');
    assert.match(home, /import FinishCard from '@\/Components\/Setup\/FinishCard\.vue'/);
    assert.ok(home.indexOf('<FinishCard') < home.indexOf('ohm-now'), 'the card is at the top of the home');
    const settings = read('resources/js/Pages/Personal/Settings.vue');
    assert.match(settings, /href: '\/setup\/stage\/S1'/);
    assert.match(settings, /props\.is_owner \? \[\{ href: '\/setup\/rehearsal'/);
});

/* A headless renderer: the card mounts with stub modules, and the test reads the tree. */
function element(tag, text = '') {
    return Vue.markRaw({ tag, text, children: [], parent: null, props: {} });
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
const nodesOf = (node) => [node, ...node.children.flatMap(nodesOf)];
const textOf = (el) => (el.text || el.children.map(textOf).join('')).trim();

async function mountCard(props) {
    const file = 'resources/js/Components/Setup/FinishCard.vue';
    const { descriptor } = parse(read(file), { filename: file });
    const fetches = [];
    const context = vm.createContext({ console, fetch: (...args) => { fetches.push(args); return Promise.reject(new Error('no network')); } });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'finish', inlineTemplate: true }).content, { context });
    const Link = { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) };
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name === 'vue-i18n' ? { useI18n: () => ({ t: (key) => key }) }
            : name === '@inertiajs/vue3' ? { Link, router: { visit() {}, reload() {} } }
            : name === '@/lib/csrf' ? { csrfFetch: async () => ({ ok: true }) }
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
    return { rootEl, app, fetches };
}

const step = (id, state, kind = 'offered') => ({ id, state, kind, asked: ['person'], repeat: 'yes', summary: null, built: false, href: '/setup/stage/' + id });

test('the card takes its data as a prop and asks for nothing', async () => {
    const data = {
        built: true, is_owner: true, personal_done: true, community_done: false, continue: '/setup/stage/S1.5',
        stages: [
            { id: 'S1', state: 'not_started', continue: '/setup/stage/S1.5', href: '/setup/stage/S1',
                steps: [step('S1.1', 'done', 'required'), step('S1.5', 'not_started')] },
            { id: 'S2', state: 'not_started', continue: '/setup/stage/S2.1', href: '/setup/stage/S2',
                steps: [step('S2.1', 'skipped'), step('S2.3', 'parked'), step('S2.7', 'not_started')] },
        ],
    };
    const { rootEl, app, fetches } = await mountCard({ data });
    try {
        assert.equal(fetches.length, 0, 'no fetch when the data is a prop');
        const all = nodesOf(rootEl);
        const section = all.find((el) => el.tag === 'section');
        assert.ok(section, 'the card shows');
        const text = textOf(rootEl);
        assert.match(text, /c_setupcard\.card_title/);
        assert.match(text, /c_setupcard\.card_again/);
        // Done steps are not listed; skipped and parked steps stay listed.
        const listed = all.filter((el) => el.tag === 'li' && el.props['data-step']).map((el) => el.props['data-step']);
        assert.deepEqual(listed, ['S1.5', 'S2.1', 'S2.3', 'S2.7']);
        const again = all.filter((el) => el.tag === 'a' && el.props.href === '/setup/stage/S2');
        assert.equal(again.length, 1, 'Run this stage again opens the stage');
        // Skip and Not now only on an offered step that is not started.
        const buttons = all.filter((el) => el.tag === 'button');
        assert.equal(buttons.length, 4, 'two buttons on each of S1.5 and S2.7');
    } finally {
        app.unmount();
    }
});

test('the card hides when every step is done or skipped', async () => {
    const data = {
        built: true, is_owner: false, personal_done: true, community_done: false, continue: null,
        stages: [{ id: 'S1', state: 'done', continue: null, href: '/setup/stage/S1', steps: [step('S1.1', 'done'), step('S1.5', 'skipped')] }],
    };
    const { rootEl, app, fetches } = await mountCard({ data });
    try {
        assert.equal(fetches.length, 0);
        assert.equal(nodesOf(rootEl).some((el) => el.tag === 'section'), false, 'the card is hidden');
    } finally {
        app.unmount();
    }
});

test('with no prop the card fetches the steps address', async () => {
    const { app, fetches } = await mountCard({});
    try {
        assert.equal(fetches.length, 1);
        assert.equal(fetches[0][0], '/api/setup/steps');
    } finally {
        app.unmount();
    }
});

// node --experimental-vm-modules --test tests/js/nodeUpdatePage.test.mjs
//
// W-0650 - the update page after a press on Update. The answer of the server names the new run by its id
// only. On a box (2026-12-22) the page then showed the name of a text in place of the status.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { parse, compileScript } from '@vue/compiler-sfc';

const node = () => ({ children: [] });
const renderer = Vue.createRenderer({ createElement: node, createText: node, createComment: node,
    setText() {}, setElementText() {}, patchProp() {}, remove() {}, parentNode: () => null,
    nextSibling: () => null, insert(child, parent) { parent.children.push(child); } });

async function page(props, answer) {
    const calls = [];
    const source = await readFile(new URL('../../resources/js/Pages/Node/Update.vue', import.meta.url), 'utf8');
    const context = vm.createContext({ setInterval: () => 1, clearInterval() {} });
    const module = new vm.SourceTextModule(compileScript(parse(source).descriptor, { id: 'node-update' }).content, { context });
    const names = source.match(/import \{([^}]+)\} from '(?!vue')[^']+'/g).flatMap(l => l.match(/\{([^}]+)\}/)[1].split(',').map(s => s.trim()));
    const stubs = Object.fromEntries(names.map(n => [n, () => '']));
    stubs.default = {};
    stubs.useI18n = () => ({ t: k => k, locale: Vue.ref('en') });
    stubs.csrfFetch = async (url, o) => { calls.push([url, JSON.parse(o.body)]); return { ok: true, json: async () => answer }; };
    await module.link(name => {
        const values = name === 'vue' ? Vue : stubs;
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [key, value] of Object.entries(values)) this.setExport(key, value);
        }, { context });
    });
    await module.evaluate();
    const component = module.namespace.default;
    component.render = () => null;
    let exposed;
    const app = renderer.createApp({ render: () => Vue.h(component, { ...props, ref: v => { exposed = v; } }) });
    app.mount(node());
    return { state: exposed.$.setupState, calls, close: () => app.unmount() };
}

const base = { ready: true, two_factor_on: false, newer: true, busy: false, box: { reached: true, previous: { tag: 'v2027.1.0' } }, history: [], poll_seconds: 3 };

test('after Update and Roll back the page shows the status of the run that the answer names by its id', async () => {
    const run = { id: 'r1', status: 'starting', steps: [] };
    const p = await page(base, { ...base, busy: true, run: 'r1', history: [run, { id: 'r0', status: 'done' }] });
    try {
        assert.equal(p.state.state.run, null);
        p.state.password = 'typed';
        await p.state.update();
        assert.equal(p.state.state.run.status, 'starting');
        assert.equal(p.state.statusWord(p.state.state.run.status), 'c_personal.nup_status_starting');
        await p.state.rollback();
        assert.equal(p.state.state.run.id, 'r1');
        assert.deepEqual(p.calls.map(c => c[0]), ['/node/update/start', '/node/update/rollback']);
        assert.equal(p.calls[1][1].restore_data, false);
    } finally { p.close(); }
});

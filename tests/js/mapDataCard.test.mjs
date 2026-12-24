/* W-0779, W-0793 - the card of the map data and the communities of Earth on the page Tools to add. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const T = englishCatalogue();
const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const KEY = 'resources/js/Components/Node/MapDataCard.vue';
const NONE = { state: 'absent', error: null, files_done: 0, files_total: 0, bytes_done: 0, bytes_total: 0, eta_seconds: null, source_node: null, source_url: null, load: null };
const BASE = {
    ready: true, can: true, loaded: false, installed: 'leave_out', held: null, damaged: null, why: 'off', asked: false, look: { result: null, at: null }, fetch: NONE,
    share: { on: false, open: false, address: null, published: null, check: { state: 'idle', done: 0, total: 0, error: null, file: null }, rate_bytes: 8 * 1024 * 1024 },
    choices: { url: '', file_url: null, sha256: '', auto: false, keep_files: false, found: { bytes: 5 * 1024 ** 3, files: 40 } },
};

async function card(over = {}, answer = null) {
    const sent = [];
    let next = { ...BASE, ...over };
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: { render() { return h('a', this.$attrs, this.$slots.default?.()); } }, usePage: () => ({ props: {} }), router: {} },
            '@/Components/Flows/FlowStart.vue': { default: { props: ['label'], render() { return h('button', this.label); } } },
            '@/lib/csrf': { csrfFetch: async (url, o) => {
            sent.push([o.method, url, JSON.parse(o.body)]);
            const a = answer || { ok: true, body: next };
            return { ok: a.ok, status: a.ok ? 200 : 422, json: async () => a.body };
        } } },
        globals: { fetch: async () => ({ ok: true, json: async () => next }), navigator: { clipboard: { writeText: async () => {} } }, URL, setTimeout: () => 0, clearTimeout: () => {} },
    });
    const m = mount(await loader.load(KEY), { initial: next });
    await settle(10);
    return { m, sent, text: () => m.text() };
}
const button = (m, mark) => m.find((n) => n.props?.[mark] !== undefined && n.props.onClick)[0];

test('a box with no files offers them with their size, and the button asks for them', async () => {
    const { m, sent, text } = await card();
    assert.ok(text().includes(T['c_mapserve.box_title']));
    assert.ok(text().includes(T['c_mapserve.box_not_loaded']));
    assert.match(text(), /The download is 5(\.0)? GB/);
    const get = button(m, 'data-get');
    assert.ok(get, 'the button is there');
    await get.props.onClick();
    await settle(6);
    assert.deepEqual(sent, [['POST', '/node/map-data/get', {}]]);
    assert.ok(text().includes(T['c_mapserve.box_asked']));
    assert.equal(m.errors.length, 0);
});

test('a download that runs shows its part as a bar with words, and it can be stopped', async () => {
    const { m, sent, text } = await card({ why: 'running', fetch: { ...NONE, state: 'fetching', bytes_done: 256, bytes_total: 1024, eta_seconds: 90, source_url: 'https://door.example.org/map-bundle' } });
    const bar = m.find((n) => n.props?.role === 'progressbar')[0];
    assert.equal(bar.props['aria-valuenow'], 25);
    assert.ok(bar.props['aria-label']);
    assert.ok(text().includes('door.example.org'));
    assert.equal(button(m, 'data-get'), undefined);
    await button(m, 'data-stop').props.onClick();
    assert.deepEqual(sent[0].slice(0, 2), ['POST', '/node/map-data/stop']);
});

test('a refusal of the box is read out, and nothing says that it worked', async () => {
    const { m, text } = await card({}, { ok: false, body: { message: 'The files are already on their way.' } });
    await button(m, 'data-get').props.onClick();
    await settle(6);
    assert.ok(text().includes('The files are already on their way.'));
    assert.ok(m.find((n) => n.props?.role === 'alert').length > 0);
    assert.ok(!text().includes(T['c_mapserve.box_asked']));
});

test('a person who does not own the box reads the state and gets no control', async () => {
    const { m, text } = await card({ can: false, choices: null });
    assert.ok(text().includes(T['c_mapserve.box_owner_only']));
    assert.equal(button(m, 'data-get'), undefined);
    assert.equal(m.find((n) => n.tag === 'input').length, 0);
});

test('the offer to other boxes shows its address and its speed', async () => {
    const share = { ...BASE.share, on: true, open: true, address: 'https://own.example.org/map-bundle', published: { files: 40, bytes: 1024, at: '2026-12-24T00:00:00Z' } };
    const { text } = await card({ loaded: true, held: { files: 40, bytes: 1024 }, why: 'whole', share });
    assert.ok(text().includes('https://own.example.org/map-bundle'));
    assert.match(text(), /at most 8(\.0)? MB each second/);
});

test('every reason the box can give has a sentence, and the page names no raw text or fixed side', async () => {
    const src = read(KEY);
    for (const why of ['stopped', 'satellite', 'chosen', 'raw', 'no_space', 'load_failed']) assert.ok(T['c_mapserve.box_' + why], why);
    for (const [, key] of src.matchAll(/tm\('([a-z_]+)'/g)) assert.ok(T['c_mapserve.' + key], key);
    assert.ok(!/type="password"/.test(src));
    assert.ok(!/(margin|padding)-(left|right)|[^-]width:/.test(src));
    assert.ok(read('resources/js/Pages/Node/Bundles.vue').includes('<MapDataCard />'));
});

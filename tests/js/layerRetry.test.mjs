// node --test tests/js/layerRetry.test.mjs
//
// A MAP LAYER THAT DID NOT LOAD (lib/layerRetry.js and the two district pages). Pins: the waits get
// longer and end, a missing layer is named, a retry draws only what arrived, never over an open edit
// and never on another scope. The retry code of each page runs here with stand-ins for the page.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { LAYER_RETRY_SECONDS, LATE_LAYER_MS, layerRetryDelay, missingLayers } from '../../resources/js/lib/layerRetry.js';

const page = (name) => readFileSync(new URL(`../../resources/js/Pages/Legislature/${name}`, import.meta.url), 'utf8').replace(/\r\n/g, '\n');
const districts = page('Districts.vue');
const panels = page('TypeBDistricts.vue');
const tick = () => new Promise((r) => setImmediate(r));

test('the waits grow and then stop', () => {
    assert.deepEqual([0, 1, 2, 3, 4, 99].map(layerRetryDelay), [30000, 60000, 120000, 240000, null, null]);
    assert.equal(layerRetryDelay(undefined), 30000);
    assert.ok(LAYER_RETRY_SECONDS.every((s, i, all) => i === 0 || s > all[i - 1]));
    assert.ok(LATE_LAYER_MS > 0 && LATE_LAYER_MS < 30000);
});

test('a layer with no answer is missing, an empty answer is not', () => {
    const empty = { features: [] };
    assert.deepEqual(missingLayers({ children: empty, revealed: empty }), []);
    assert.deepEqual(missingLayers({ children: empty, revealed: null }), ['revealed']);
    assert.deepEqual(missingLayers({ children: null, revealed: undefined }), ['children', 'revealed']);
});

/** The retry code of a page, cut from its source, with stand-ins for what is around it. */
function retryCode(source, from, state) {
    const start = source.indexOf(from), end = source.indexOf('// ── Map layer init (called on mount', start);
    assert.ok(start > 0 && end > start, 'the retry code is in the page');
    const ref = (value) => ({ value });
    const w = {
        ref, timers: [], drawn: [], asked: [],
        editingDistrictId: ref(null), pendingAdd: ref(new Set()), pendingRemove: ref(new Set()),
        savingEdit: ref(false), drawMode: ref(false), autoseedPlan: ref(null),
        answers: { children: null, revealed: null },
    };
    const env = {
        ...w, layerRetryDelay, missingLayers,
        props: { scope: { id: 's' }, legislature: { id: 'l' }, active_map: { id: 'm' } },
        console: { error() {} },
        setTimeout: (fn, ms) => { w.timers.push({ fn, ms }); return w.timers.length; },
        clearTimeout: (id) => { w.timers[id - 1].cleared = true; },
        fetchShapePages: async (id, z, { fetchPage }) => fetchPage('children'),
        fetchJsonXhr: async (url) => {
            const name = url.includes('revealed') ? 'revealed' : 'children';
            w.asked.push(name);
            await w.gate;
            if (!w.answers[name]) throw new Error('HTTP 503');
            return w.answers[name];
        },
        reinitMapLayers: async (opts) => { w.drawn.push(opts); },
    };
    w.set = new Function(...Object.keys(env), `let _reinitRevision = 1;\n${source.slice(start, end)}\nreturn ${state};`)(...Object.values(env));
    w.lastDelay = () => { const live = w.timers.filter((x) => !x.cleared); return live.length ? live.at(-1).ms : null; };
    return w;
}
const DISTRICTS = [districts, '// ── The two place layers', `{
    begin(parts, missing) { _layerParts = parts; layersMissing.value = missing; },
    retry: retryMissingLayers, settle: settleLayers, busy: layerBusy, move() { _reinitRevision++; } }`];
const PANELS = [panels, '// ── The child layer', `{
    begin() { childLayerMissing.value = true; },
    retry: retryMissingLayers, busy: layerBusy, move() { _reinitRevision++; } }`];
const FC = { features: [{ id: 'a' }] };

test('districts: the revealed layer is asked for again, longer each time, then the page stops asking', async () => {
    const w = retryCode(...DISTRICTS);
    w.set.begin({ z: 5, children: FC, revealed: null }, ['revealed']);
    await w.set.settle();
    const delays = [w.lastDelay()];
    for (let i = 0; i < 4; i++) {
        const before = w.timers.length;
        await w.set.retry();
        delays.push(w.timers.length > before ? w.timers.at(-1).ms : null);
    }
    assert.deepEqual(delays, [30000, 60000, 120000, 240000, null]);
    assert.deepEqual(w.asked, Array(4).fill('revealed'), 'the child layer is not read again');
    assert.equal(w.drawn.length, 0);

    // The button still works after the last try, and the parts are drawn with the view kept.
    w.answers.revealed = FC;
    await w.set.retry();
    assert.equal(w.drawn.length, 1);
    assert.equal(w.drawn[0].parts.revealed, FC);
    assert.equal(w.drawn[0].keepView, true);
});

test('districts: a child layer that arrives late moves the map to its places', async () => {
    const w = retryCode(...DISTRICTS);
    w.answers.children = FC;
    w.set.begin({ z: 5, children: null, revealed: FC }, ['children']);
    await w.set.retry();
    assert.deepEqual(w.asked, ['children']);
    assert.equal(w.drawn[0].keepView, false);
});

test('districts: nothing is drawn while a person edits, and the answer is kept', async () => {
    for (const open of [(w) => { w.editingDistrictId.value = 'new'; }, (w) => { w.pendingAdd.value = new Set(['x']); },
        (w) => { w.pendingRemove.value = new Set(['x']); }, (w) => { w.drawMode.value = true; },
        (w) => { w.autoseedPlan.value = {}; }, (w) => { w.savingEdit.value = true; }]) {
        const w = retryCode(...DISTRICTS);
        w.answers.revealed = FC;
        w.set.begin({ z: 5, children: FC, revealed: null }, ['revealed']);
        open(w);
        for (let i = 0; i < 6; i++) await w.set.retry();
        assert.equal(w.drawn.length, 0);
        assert.deepEqual(w.asked, ['revealed'], 'the kept answer is not read again');
        assert.equal(w.lastDelay(), 30000, 'the next look is set');
        w.editingDistrictId.value = null; w.pendingAdd.value = new Set(); w.pendingRemove.value = new Set();
        w.drawMode.value = false; w.autoseedPlan.value = null; w.savingEdit.value = false;
        await w.set.retry();
        assert.equal(w.drawn.length, 1);
    }
});

test('an answer for another scope draws nothing and sets no new try, and two reads never run together', async () => {
    for (const code of [DISTRICTS, PANELS]) {
        const w = retryCode(...code);
        let open;
        w.answers.children = w.answers.revealed = FC;
        w.set.begin({ z: 5, children: null, revealed: null }, ['children', 'revealed']);
        w.gate = new Promise((r) => { open = r; });
        const first = w.set.retry();
        await tick();
        await w.set.retry();
        assert.equal(w.asked.length, 1, 'the second press starts no second read');
        assert.equal(w.set.busy.value, true);
        w.set.move();
        open();
        await first;
        assert.equal(w.drawn.length, 0);
        assert.equal(w.timers.length, 0);
    }
});

test('panels: the child layer is asked for again and drawn, never over an edit', async () => {
    const w = retryCode(...PANELS);
    w.set.begin();
    await w.set.retry();
    assert.equal(w.lastDelay(), 60000);
    w.answers.children = FC;
    w.editingDistrictId.value = 'd1';
    await w.set.retry();
    assert.equal(w.drawn.length, 0);
    const asked = w.asked.length;
    w.editingDistrictId.value = null;
    await w.set.retry();
    assert.equal(w.asked.length, asked);
    assert.deepEqual(w.drawn, [{ children: FC }]);
});

test('both pages: no browser limit on a layer, a lasting message, a real button, and a clean end', () => {
    for (const [source, cond] of [[districts, 'layersMissing.length'], [panels, 'childLayerMissing']]) {
        assert.match(source, /function fetchJsonXhr\(url, onBytes, timeout = 0\)/);
        assert.doesNotMatch(source, /45000|nginx allows/);
        assert.match(source, new RegExp(`<div role="status"[^>]*>\\s*<div v-if="${cond}"`));
        assert.match(source, /<button type="button"[^>]*:aria-disabled="layerBusy" @click="retryMissingLayers">/);
        const end = source.slice(source.indexOf('onUnmounted(() => {'));
        assert.match(end.slice(0, end.indexOf('\n})')), /clearLayerTimer\(\)\n\s+_reinitRevision\+\+/);
        const init = source.slice(source.indexOf('async function reinitMapLayers('));
        assert.match(init.slice(0, 2500), /\+\+_reinitRevision\n\s+clearLayerTimer\(\)/);
    }
});

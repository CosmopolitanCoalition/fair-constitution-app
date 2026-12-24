// node --experimental-vm-modules --test tests/js/downloadsCard.test.mjs
//
// Setup flow stage 4 (W-0779): the Downloads card and the stage 4 page. Checks that:
//   - the card and the page compile, and every t() key they name exists in the English catalogue;
//   - with the 'baseline' key the card shows the download with done, total, elapsed and time left;
//   - without the key it shows the copy from a linked box (map_source_requests);
//   - the time left comes from the server or from the measured rate, never from a guess;
//   - the card takes its data as a prop and asks for nothing; with no prop it fetches the address;
//   - the rehearsal clock tasks show as samples.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as FileSize from '../../resources/js/lib/fileSize.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const CARD = 'resources/js/Components/Setup/DownloadsCard.vue';
const PAGE = 'resources/js/Pages/Setup/Steps/CommunityData.vue';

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

test('the card and the page compile', () => {
    for (const file of [CARD, PAGE]) {
        const { descriptor, errors } = parse(read(file), { filename: file });
        assert.deepEqual(errors, [], file + ' parses');
        const out = compileScript(descriptor, { id: path.basename(file), inlineTemplate: true });
        assert.ok(out.content.length > 0, file + ' compiles');
    }
});

test('every key the card and the page use exists, and the text is plain', () => {
    const cat = englishCatalogue();
    const missing = [];
    for (const file of [CARD, PAGE]) {
        for (const m of read(file).matchAll(/['"](c_[a-z_]+\.[A-Za-z0-9_.]+)['"]/g)) {
            if (m[1].endsWith('.') || m[1].endsWith('_')) continue;
            if (!(m[1] in cat)) missing.push(file + ': ' + m[1]);
        }
    }
    assert.deepEqual(missing, []);
    // The keys the files build from a part, a card, a state or a reason.
    const built = [];
    for (const c of ['host', 'linked', 'later']) built.push('where_' + c, 'where_' + c + '_note');
    for (const c of ['download', 'copy', 'restore', 'build', 'later']) built.push('data_' + c, 'data_' + c + '_note');
    for (const c of ['file', 'service', 'both', 'none']) built.push('bg_' + c, 'bg_' + c + '_note');
    for (const c of ['city', 'region', 'planet']) built.push('bg_size_' + c);
    for (const c of ['stream', 'copy', 'skip']) built.push('films_' + c, 'films_' + c + '_note');
    for (const s of ['absent', 'listed', 'fetching', 'fetched', 'loading', 'loaded', 'failed', 'requested', 'copying', 'done', 'stopped',
        'pending', 'running', 'halted', 'connection_lost', 'disk_full', 'needs_review']) built.push('dl_state_' + s);
    for (const r of ['not_trusted', 'page_invalid', 'step_failed', 'stopped_by_operator', 'not_accepted', 'other']) built.push('dl_reason_' + r);
    for (const u of ['rows', 'files']) built.push('dl_unit_' + u);
    for (const key of built) assert.ok(cat['c_setupdata.' + key], 'c_setupdata.' + key);
    for (const [key, value] of Object.entries(cat).filter(([k]) => k.startsWith('c_setupdata.'))) {
        assert.ok(!/[—–]/.test(value), 'dash in ' + key);
    }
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

/* The t() stub writes the key and its values, so the test reads the numbers the card shows. */
const tStub = (key, values) => (values ? key + JSON.stringify(values) : key);

async function loadCard() {
    const { descriptor } = parse(read(CARD), { filename: CARD });
    const fetches = [];
    const context = vm.createContext({ console, Date, fetch: (...args) => { fetches.push(args); return Promise.reject(new Error('no network')); } });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'downloads', inlineTemplate: true }).content, { context });
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name === 'vue-i18n' ? { useI18n: () => ({ t: tStub }) }
            : name === '@/lib/fileSize.js' ? FileSize
            : name === '@/lib/csrf' ? { csrfFetch: async () => ({ ok: true }) }
            : { default: {} };
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    return { mod, fetches };
}

async function mountCard(props) {
    const { mod, fetches } = await loadCard();
    const rootEl = element('root');
    const app = renderer.createApp(mod.namespace.default, props);
    app.mount(rootEl);
    await Vue.nextTick();
    return { rootEl, app, fetches };
}

const NOW = Date.parse('2027-01-09T12:00:00Z');
const clock = () => NOW;
const GIB = 1073741824;

test('with the baseline key the card shows the download with its measured numbers', async () => {
    const data = {
        can_copy: true,
        requests: [],
        baseline: {
            state: 'fetching', files_total: 24, files_done: 6, bytes_total: 6 * GIB, bytes_done: 2 * GIB,
            started_at: '2027-01-09T11:50:00Z', eta_seconds: 1200, source_node: 'Home box', error: null,
        },
    };
    const { rootEl, app, fetches } = await mountCard({ data, live: false, clock });
    try {
        assert.equal(fetches.length, 0, 'no fetch when the data is a prop and live is off');
        const all = nodesOf(rootEl);
        const rows = all.filter((el) => el.tag === 'li' && el.props['data-download']).map((el) => el.props['data-download']);
        assert.deepEqual(rows, ['baseline']);
        const text = textOf(rootEl);
        assert.match(text, /c_setupdata\.dl_baseline/);
        assert.match(text, /c_setupdata\.dl_state_fetching/);
        assert.match(text, /"done":"2\.0 GB","total":"6\.0 GB"/);
        // Ten minutes since the start, and the server's own estimate of twenty minutes.
        assert.match(text, /c_setupdata\.dl_elapsed\{"time":"10:00"\}/);
        assert.match(text, /c_setupdata\.dl_left\{"time":"20:00"\}/);
        assert.match(text, /c_setupdata\.dl_go_on/);
        assert.match(text, /c_setupdata\.dl_from\{"box":"Home box"\}/);
        // The download has no Halt here: lane mapserve owns its controls.
        assert.equal(all.filter((el) => el.tag === 'button').length, 0);
    } finally {
        app.unmount();
    }
});

test('while the data loads into the box the card shows the tables done, and no time from the finished download (W-0779)', async () => {
    const data = {
        can_copy: true, requests: [],
        baseline: {
            state: 'loading', files_total: 24, files_done: 24, bytes_total: 6 * GIB, bytes_done: 6 * GIB, started_at: '2027-01-09T11:50:00Z',
            eta_seconds: null, source_node: null, error: null, load: { tables_total: 24, loaded: 9, indexed: 2 },
        },
    };
    const { rootEl, app } = await mountCard({ data, live: false, clock });
    try {
        const text = textOf(rootEl);
        assert.match(text, /c_mapserve\.load_progress\{"loaded":9,"indexed":2,"total":24\}/);
        assert.match(text, /c_setupdata\.dl_left_unknown/);
        assert.doesNotMatch(text, /c_setupdata\.dl_left\{/);
    } finally {
        app.unmount();
    }
});

test('a finished download shows no running time and no time left (W-0779)', async () => {
    const { mod } = await loadCard();
    const [row] = mod.namespace.downloadsFrom({ baseline: { state: 'loaded', files_total: 24, files_done: 24, bytes_total: GIB, bytes_done: GIB,
        started_at: '2027-01-09T09:00:00Z', eta_seconds: null } }, NOW);
    assert.equal(row.elapsed, null);
    assert.equal(row.left, null);
});

test('without the baseline key the card shows the copy from a linked box', async () => {
    const data = {
        can_copy: true,
        requests: [{
            id: 'r1', server_id: 's1', node_name: 'Oak', state: 'copying', reason: null, rows_copied: 500, steps: 3,
            tables: { jurisdictions: { status: 'complete', rows: 400, total: 400 }, legislatures: { status: 'open', rows: 100, total: 600 } },
            started_at: '2027-01-09T11:59:00Z', finished_at: null,
        }],
    };
    const { rootEl, app, fetches } = await mountCard({ data, live: false, clock });
    try {
        assert.equal(fetches.length, 0);
        const all = nodesOf(rootEl);
        const rows = all.filter((el) => el.tag === 'li' && el.props['data-download']).map((el) => el.props['data-download']);
        assert.deepEqual(rows, ['copy:r1']);
        const text = textOf(rootEl);
        assert.match(text, /c_setupdata\.dl_copy/);
        assert.match(text, /"done":"500","total":"1000"/);
        // 500 rows in 60 seconds: 500 rows left at the same rate is 60 seconds.
        assert.match(text, /c_setupdata\.dl_elapsed\{"time":"1:00"\}/);
        assert.match(text, /c_setupdata\.dl_left\{"time":"1:00"\}/);
        // The owner can halt a running copy.
        assert.equal(all.filter((el) => el.tag === 'button').length, 1);
    } finally {
        app.unmount();
    }
});

test('the time left is never guessed', async () => {
    const { mod } = await loadCard();
    const { downloadsFrom, timeLeft } = mod.namespace;
    assert.equal(timeLeft(0, 100, 30), null, 'nothing done yet');
    assert.equal(timeLeft(10, null, 30), null, 'no total');
    assert.equal(timeLeft(10, 100, 0), null, 'no time passed');
    assert.equal(timeLeft(25, 100, 10), 30);
    // A copy whose table totals are not all known has no total and no time left.
    const rows = downloadsFrom({ requests: [{ id: 'r2', server_id: 's', state: 'copying', rows_copied: 5,
        tables: { a: { total: 10 }, b: { total: null } }, started_at: '2027-01-09T11:59:00Z' }] }, NOW);
    assert.equal(rows[0].total, null);
    assert.equal(rows[0].left, null);
    // A download that has not started has no elapsed time.
    const waiting = downloadsFrom({ baseline: { state: 'listed', files_total: 24, files_done: 0, bytes_total: null, bytes_done: 0, started_at: null, eta_seconds: null } }, NOW);
    assert.equal(waiting[0].elapsed, null);
    assert.equal(waiting[0].left, null);
    assert.equal(waiting[0].unit, 'files');
    // An absent download, and no request: nothing to show.
    assert.equal(downloadsFrom({ baseline: { state: 'absent' }, requests: [] }, NOW).length, 0);
    // A failed copy keeps its reason in words.
    const failed = downloadsFrom({ requests: [{ id: 'r3', server_id: 's', state: 'failed', reason: 'not_accepted', rows_copied: 10, tables: {} }] }, NOW);
    assert.equal(mod.namespace.problemKey(failed[0]), 'c_setupdata.dl_reason_not_accepted');
});

test('a download that stopped says why in words, and names its source box', async () => {
    const { mod } = await loadCard();
    const { downloadsFrom, problemKey, BASELINE_REASONS } = mod.namespace;
    const cat = englishCatalogue();
    // Every reason the fetch and the load write has a sentence.
    const php = ['app/Services/Node/BaselineFetch.php', 'app/Services/Node/BaselineLoad.php', 'app/Jobs/Node/FetchBaselineJob.php'].map(read).join('\n');
    const written = new Set();
    for (const m of php.matchAll(/fail\(\$(?:id|this->fetchId), '([a-z_]+)'|'error' => '([a-z_]+)'|NOT_ACCEPTED = '([a-z_]+)'|\? '([a-z_]+)' : '([a-z_]+)'|\? '([a-z_]+)' : self::/g)) {
        for (const code of m.slice(1)) if (code) written.add(code);
    }
    assert.ok(written.has('not_accepted') && written.has('accept_failed') && written.has('bad_checksum') && written.has('stopped'), [...written].join(' '));
    for (const code of written) {
        assert.ok(BASELINE_REASONS.includes(code), 'the card does not know the reason ' + code);
        assert.equal(typeof cat['c_mapserve.reason_' + code], 'string', 'missing c_mapserve.reason_' + code);
    }
    const rows = downloadsFrom({ requests: [], baseline: { state: 'failed', error: 'not_accepted', files_total: 24, files_done: 24,
        source_node: { server_id: 's', name: 'Home box' } } }, NOW);
    assert.equal(rows[0].source, 'Home box');
    assert.equal(problemKey(rows[0]), 'c_mapserve.reason_not_accepted');
    assert.equal(problemKey({ kind: 'baseline', error: 'something_new' }), 'c_mapserve.reason_other');
    assert.equal(downloadsFrom({ baseline: { state: 'fetching', source_node: 'Sample box' } }, NOW)[0].source, 'Sample box');
});

test('with no data the card fetches the downloads address', async () => {
    const { app, fetches } = await mountCard({ live: false, clock });
    try {
        assert.equal(fetches.length, 1);
        assert.equal(fetches[0][0], '/api/setup/data/downloads');
    } finally {
        app.unmount();
    }
});

test('the quiet card shows nothing when no task is listed, and shows a listed task', async () => {
    const empty = await mountCard({ data: { requests: [], baseline: { state: 'absent' } }, quiet: true, clock });
    try {
        assert.equal(nodesOf(empty.rootEl).filter((el) => el.tag === 'section').length, 0, 'no empty card on the home page');
    } finally {
        empty.app.unmount();
    }
    const loud = await mountCard({ data: { requests: [] }, live: false, clock });
    try {
        assert.match(textOf(loud.rootEl), /c_setupdata\.dl_none/, 'the step page still says that nothing downloads');
    } finally {
        loud.app.unmount();
    }
    const data = { requests: [], baseline: { state: 'fetching', files_total: 24, files_done: 6, started_at: '2027-01-09T11:50:00Z' } };
    const shown = await mountCard({ data, quiet: true, live: false, clock });
    try {
        assert.match(textOf(shown.rootEl), /c_setupdata\.dl_baseline/);
    } finally {
        shown.app.unmount();
    }
});

test('the rehearsal clock tasks show as samples and ask for nothing', async () => {
    const tasks = [{ label: 'c_rehearsal.clk_task', done: GIB, total: 6 * GIB, percent: 16.7, elapsed_s: 256, eta_s: 1280, state: 'running' }];
    const { rootEl, app, fetches } = await mountCard({ tasks, clock });
    try {
        assert.equal(fetches.length, 0);
        const text = textOf(rootEl);
        assert.match(text, /c_setupdata\.dl_samples/);
        assert.match(text, /c_setupdata\.dl_elapsed\{"time":"4:16"\}/);
        assert.match(text, /c_setupdata\.dl_left\{"time":"21:20"\}/);
    } finally {
        app.unmount();
    }
});

test('the film copy shows with the numbers the server measured', async () => {
    const data = { films: { status: 'running', bytes_done: GIB, bytes_total: 4 * GIB, elapsed_seconds: 90, eta_seconds: 270, error: null } };
    const { rootEl, app } = await mountCard({ data, live: false, clock });
    try {
        const text = textOf(rootEl);
        assert.match(text, /c_setupdata\.dl_films/);
        assert.match(text, /c_setupdata\.dl_elapsed\{"time":"1:30"\}/);
        assert.match(text, /c_setupdata\.dl_left\{"time":"4:30"\}/);
    } finally {
        app.unmount();
    }
});

test('a halted film copy has Resume and a running one has Halt, for an operator only', async () => {
    const halted = { can_control_films: true, films: { status: 'halted', bytes_done: GIB, bytes_total: 4 * GIB, elapsed_seconds: 90, eta_seconds: null, error: null } };
    let mounted = await mountCard({ data: halted, live: false, clock });
    try {
        const text = textOf(mounted.rootEl);
        assert.match(text, /c_setupdata\.dl_state_halted/);
        assert.match(text, /c_setupdata\.dl_resume/);
        assert.doesNotMatch(text, /c_setupdata\.dl_halt/);
    } finally {
        mounted.app.unmount();
    }

    const running = { can_control_films: true, films: { ...halted.films, status: 'running', eta_seconds: 270 } };
    mounted = await mountCard({ data: running, live: false, clock });
    try {
        const text = textOf(mounted.rootEl);
        assert.match(text, /c_setupdata\.dl_halt/);
        assert.doesNotMatch(text, /c_setupdata\.dl_resume/);
    } finally {
        mounted.app.unmount();
    }

    // A person who is not an operator sees the numbers and no buttons.
    mounted = await mountCard({ data: { ...halted, can_control_films: false }, live: false, clock });
    try {
        const text = textOf(mounted.rootEl);
        assert.doesNotMatch(text, /c_setupdata\.dl_resume/);
        assert.doesNotMatch(text, /c_setupdata\.dl_halt/);
    } finally {
        mounted.app.unmount();
    }

    const { mod } = await loadCard();
    const { controlFor } = mod.namespace;
    // The map download has no control on the card (lane mapserve owns it).
    const baseline = controlFor({ kind: 'baseline', running: true, state: 'fetching' }, true, true);
    assert.equal(baseline.halt, false);
    assert.equal(baseline.resume, false);
});

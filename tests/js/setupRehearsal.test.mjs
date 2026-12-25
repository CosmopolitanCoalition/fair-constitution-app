// Setup flow wave V1 (W-0767, W-0769, design R4, R6, R7): the browser state of the setup
// rehearsal, the feedback block, and the page-only overrides of the secure address and the layout.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';
import {
    ANSWERS_KEY, CLOCK_KEY, CLOCK_STOPPED_KEY, NOTES_KEY, PREFIX, START_URL, answerLines, answersFor, clearNotes, feedbackBlock,
    getAnswers, getNotes, isClockStopped, listenAnswers, noteCount, rehearsalKeys, rehearsalUrl, reset, setClock, setNote,
    showsDownloads, showsSampleTask, stageOpen, startClock, visitStep, withAnswers, wordKey,
} from '../../resources/js/lib/setupRehearsal.js';
import { jumpTo, taskAt } from '../../resources/js/lib/rehearsalClock.js';
import { stubFor } from './lib/enI18nStub.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

/** A storage like window.localStorage that counts its writes. */
function fakeStorage(initial = {}) {
    const map = new Map(Object.entries(initial));
    const s = {
        writes: 0,
        get length() { return map.size; },
        key: (i) => [...map.keys()][i] ?? null,
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => { s.writes++; map.set(k, String(v)); },
        removeItem: (k) => { s.writes++; map.delete(k); },
        clear: () => { s.writes++; map.clear(); },
        keys: () => [...map.keys()],
    };
    return s;
}

test('every key carries the one prefix', () => {
    assert.equal(PREFIX, 'setup.rehearsal.');
    for (const k of [NOTES_KEY, ANSWERS_KEY, CLOCK_KEY, CLOCK_STOPPED_KEY]) assert.ok(k.startsWith(PREFIX), k);
});

test('reset removes every key of the prefix and keeps the notes', () => {
    const s = fakeStorage({ 'cga.deviceMode': 'phone', 'other.key': 'x', [PREFIX + 'something']: '1' });
    setNote({ step: 'S1.2', title: 'What kind of box is this', variant: 'satellite', device: 'phone', state: null, verdict: 'change', text: 'Shorter words' }, s);
    setClock(120, s);
    const target = new EventTarget();
    const stop = listenAnswers(target, s);
    target.dispatchEvent(Object.assign(new Event('setup:answered'), { detail: { step: 'S1.3', body: { name: 'Sam' } } }));
    stop();
    assert.deepEqual(getAnswers(s), { 'S1.3': { name: 'Sam' } });
    assert.equal(rehearsalKeys(s).length, 4);

    assert.equal(isClockStopped(s), false);
    assert.equal(reset(s), START_URL);
    // The notes stay, and the clock is stopped at zero until the next step action.
    assert.deepEqual(rehearsalKeys(s).sort(), [CLOCK_STOPPED_KEY, NOTES_KEY].sort());
    assert.equal(isClockStopped(s), true);
    assert.equal(s.getItem(CLOCK_KEY), null);
    assert.equal(noteCount(s), 1);
    assert.equal(s.getItem('cga.deviceMode'), 'phone');
    assert.equal(s.getItem('other.key'), 'x');
    assert.deepEqual(getAnswers(s), {});
});

test('clear notes asks once and keeps the notes on a no', () => {
    const s = fakeStorage();
    setNote({ step: 'S1.1', variant: 'owner_full', device: 'tv', verdict: 'good', text: '' }, s);
    let asked = 0;
    assert.equal(clearNotes(s, () => { asked++; return false; }), false);
    assert.equal(asked, 1);
    assert.equal(noteCount(s), 1);
    assert.equal(clearNotes(s, () => { asked++; return true; }), true);
    assert.equal(asked, 2);
    assert.equal(noteCount(s), 0);
});

test('the feedback block has one line per note with the seven fields', () => {
    const s = fakeStorage();
    setNote({ step: 'S1.2', title: 'What kind of box is this', variant: 'satellite', device: 'phone', state: null, verdict: 'change', text: 'Say box,\nnot node | please' }, s);
    setNote({ step: 'S4.1', title: 'Get the community data', variant: 'owner_full', device: 'desktop', state: 'halted', verdict: 'broken', text: 'Halt did not stop' }, s);
    setNote({ step: 'S1.1', title: 'Language', variant: 'owner_full', device: null, state: null, verdict: 'good', text: '' }, s);
    // An empty note is not kept.
    setNote({ step: 'S2.1', variant: 'owner_full', device: null, verdict: null, text: '   ' }, s);
    const block = feedbackBlock(getNotes(s));
    const lines = block.split('\n');
    assert.equal(lines.length, 3);
    for (const line of lines) assert.equal(line.split(' | ').length, 7, line);
    assert.deepEqual(lines[0].split(' | '), ['S1.2', 'What kind of box is this', 'satellite', 'phone', 'none', 'change', 'Say box, not node / please']);
    assert.deepEqual(lines[1].split(' | '), ['S4.1', 'Get the community data', 'owner_full', 'desktop', 'halted', 'broken', 'Halt did not stop']);
    assert.deepEqual(lines[2].split(' | '), ['S1.1', 'Language', 'owner_full', 'any', 'none', 'good', '']);
});

test('a rehearsal address holds the step and every choice', () => {
    assert.equal(rehearsalUrl('S1.2', { variant: 'satellite', device: 'phone' }), '/setup/rehearsal/S1.2?variant=satellite&device=phone');
    assert.equal(rehearsalUrl('S4.1', { variant: 'owner_full', secure: false, online: '1', state: 'halted', speed: '600', freeze: '1', view: null }),
        '/setup/rehearsal/S4.1?variant=owner_full&secure=0&online=1&state=halted&speed=600&freeze=1');
    assert.equal(rehearsalUrl(null, {}), '/setup/rehearsal');
});

test('the overrides of installedApp.js and deviceMode.js never write storage (source check)', () => {
    const body = (src, name) => {
        const at = src.indexOf(`export function ${name}(`);
        assert.ok(at >= 0, name + ' is missing');
        const end = src.indexOf('\n}\n', at);
        return src.slice(at, end);
    };
    const app = readFileSync(new URL('../../resources/js/lib/installedApp.js', import.meta.url), 'utf8');
    const device = readFileSync(new URL('../../resources/js/lib/deviceMode.js', import.meta.url), 'utf8');
    for (const [src, name] of [[app, 'secureAddress'], [app, 'setSecureAddressOverride'], [device, 'setDeviceModeOverride']]) {
        assert.doesNotMatch(body(src, name), /localStorage|sessionStorage|setItem|removeItem/, name);
    }
    // registerAppWorker keeps reading the real browser value.
    assert.match(body(app, 'registerAppWorker'), /window\.isSecureContext/);
    assert.doesNotMatch(body(app, 'registerAppWorker'), /secureAddress\(/);
});

test('the overrides change the value for this page and never write storage (fake storage)', async () => {
    const storage = fakeStorage({ 'cga.deviceMode': 'desktop' });
    const listeners = {};
    globalThis.window = {
        isSecureContext: false,
        localStorage: storage,
        navigator: { standalone: false, userAgent: 'node' },
        innerWidth: 1440,
        innerHeight: 900,
        matchMedia: () => ({ matches: false }),
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };
    const app = await import('../../resources/js/lib/installedApp.js');
    assert.equal(app.secureAddress(), false);
    app.setSecureAddressOverride(true);
    assert.equal(app.secureAddress(), true);
    app.setSecureAddressOverride(null);
    assert.equal(app.secureAddress(), false);

    const dm = await import('../../resources/js/lib/deviceMode.js');
    dm.startDeviceMode();
    const before = storage.writes;
    const { mode } = dm.useDeviceMode();
    assert.equal(mode.value, 'desktop');
    dm.setDeviceModeOverride('tv');
    assert.equal(mode.value, 'tv');
    dm.setDeviceModeOverride('car');
    assert.equal(mode.value, 'car');
    dm.setDeviceModeOverride(null);
    assert.equal(mode.value, 'desktop');
    assert.equal(storage.writes, before);
    assert.equal(storage.getItem('cga.deviceMode'), 'desktop');
});

test('a step action starts the clock again after a reset', () => {
    const s = fakeStorage();
    reset(s);
    assert.equal(isClockStopped(s), true);
    startClock(s);
    assert.equal(isClockStopped(s), false);
    assert.deepEqual(rehearsalKeys(s), []);
});

test('every value of asked, repeat and kind in the step list has a plain English key', () => {
    const steps = JSON.parse(read('resources/js/registry/setupSteps.json'));
    const cat = JSON.parse(read('resources/js/i18n/locales/en/c_rehearsal.json'));
    const missing = [];
    for (const row of steps.steps) {
        for (const [field, values] of [['asked', row.asked], ['repeat', [row.repeat]], ['kind', [row.kind]]]) {
            for (const value of values ?? []) {
                const key = wordKey(field, value);
                assert.ok(key.startsWith('c_rehearsal.'), key);
                const text = cat[key.slice('c_rehearsal.'.length)];
                if (typeof text !== 'string' || text.trim() === '') missing.push(row.id + ' ' + key);
                else assert.ok(!/[_—–]/.test(text), 'plain words in ' + key);
            }
        }
    }
    assert.deepEqual(missing, []);
});

test('typed sample answers show again after Back', () => {
    const s = fakeStorage();
    const target = new EventTarget();
    const seen = [];
    const stop = listenAnswers(target, s, (all) => seen.push(all));
    target.dispatchEvent(Object.assign(new Event('setup:answered'), { detail: { step: 'S1.3', body: { name: 'Sam', email: 'sam@example.org', extra: 'x' } } }));
    stop();
    assert.deepEqual(seen, [{ 'S1.3': { name: 'Sam', email: 'sam@example.org', extra: 'x' } }]);

    // Back: the page of S1.3 mounts again and reads the stored answers.
    const stored = getAnswers(s);
    const sample = { name: 'Sample person', email: null, count: 2, setup: { mode: 'rehearsal' } };
    const shown = withAnswers(sample, answersFor('S1.3', stored));
    assert.equal(shown.name, 'Sam');
    assert.equal(shown.email, 'sam@example.org');
    assert.equal(shown.count, 2);
    assert.deepEqual(shown.setup, { mode: 'rehearsal' });
    assert.equal('extra' in shown, false, 'no prop the page does not know');
    // A value of another kind is not laid over, and a step with no answers keeps its samples.
    assert.equal(withAnswers({ count: 2 }, { count: 'many' }).count, 2);
    assert.deepEqual(withAnswers(sample, answersFor('S1.4', stored)), sample);
    assert.deepEqual(answerLines(answersFor('S1.3', stored)), [
        { key: 'name', label: 'Name', value: 'Sam' }, { key: 'email', label: 'Email', value: 'sam@example.org' }, { key: 'extra', label: 'Extra', value: 'x' },
    ]);
    assert.deepEqual(answersFor('S1.3', null), {});
});

test('the sample task shows on S4.1 and S4.2, the Downloads card from stage 4 on', () => {
    assert.equal(showsSampleTask('S4.1'), true);
    assert.equal(showsSampleTask('S4.2'), true);
    assert.equal(showsSampleTask('S4.3'), false);
    assert.equal(showsDownloads('S4.1'), false);
    for (const id of ['S4.3', 'S4.4', 'S5.1', 'S7.2', 'S8.1', 'S9.1']) assert.equal(showsDownloads(id), true, id);
    for (const id of ['S0.0', 'S1.1', 'S3.4', 'G.1', 'R0']) assert.equal(showsDownloads(id), false, id);
});

test('stage 8 opens when the sample task is done', () => {
    const half = taskAt({ elapsedSeconds: jumpTo('half'), state: 'running' });
    const done = taskAt({ elapsedSeconds: jumpTo('done'), state: 'running' });
    assert.equal(done.state, 'done');
    assert.equal(stageOpen('S8.1', half), false);
    assert.equal(stageOpen('S8.4a', taskAt({ elapsedSeconds: 0, stopped: true })), false);
    assert.equal(stageOpen('S8.1', taskAt({ state: 'halted' })), false);
    assert.equal(stageOpen('S8.1', done), true);
    assert.equal(stageOpen('S8.1', taskAt({ state: 'done' })), true);
    // Other stages never wait.
    assert.equal(stageOpen('S7.1', half), true);
    assert.equal(stageOpen('S4.1', half), true);
});

/* A headless renderer for the sheet: the test reads the tree. */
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

async function mountSheet(props) {
    const file = 'resources/js/Pages/Setup/RehearsalSheet.vue';
    const { descriptor } = parse(read(file), { filename: file });
    const context = vm.createContext({ console });
    const code = compileScript(descriptor, { id: 'sheet', inlineTemplate: true }).content;
    const mod = new vm.SourceTextModule(code, { context, initializeImportMeta(meta) { meta.glob = () => ({}); } });
    const t = (key, params) => (params ? key + ' ' + JSON.stringify(params) : key);
    await mod.link(async (name) => {
        const values = name === 'vue' ? Vue
            : name === 'vue-i18n' ? { useI18n: () => ({ t }) }
            : name === '@/lib/rehearsalClock' ? await import('../../resources/js/lib/rehearsalClock.js')
            : name === '@/lib/setupRehearsal' ? await import('../../resources/js/lib/setupRehearsal.js')
            : /\/lib\/(numberText|listText)\.js$/.test(name) ? stubFor(name)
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
    return { rootEl, app };
}

const card = (id) => ({
    id, stage_key: 'c_setupflow.stage_S1', title_key: 'c_setupflow.S1_3_title', text_key: 'c_setupflow.S1_3_sees', mark: 'not_built',
    kind: 'deeper', asked: ['box', 'call_host'], repeat: 'once', choice_keys: [], terminal: false, lines: {},
});

test('the sheet shows plain words, typed answers, the Downloads card and the stage 8 wait', async () => {
    const running = taskAt({ elapsedSeconds: jumpTo('half'), state: 'running' });
    const { rootEl, app } = await mountSheet({
        entries: [{ id: 'S1.3', card: card('S1.3') }, { id: 'S4.1', card: card('S4.1') }, { id: 'S5.1', card: card('S5.1') }, { id: 'S8.1', card: card('S8.1') }],
        answers: { 'S1.3': { name: 'Sam' } },
        task: running,
    });
    try {
        const all = nodesOf(rootEl);
        const sections = all.filter((el) => el.tag === 'section');
        assert.equal(sections.length, 4);
        const [s13, s41, s51, s81] = sections.map((el) => nodesOf(el));
        const text = textOf(sections[0]);
        // The raw list words never show; the keys of plain words do.
        assert.match(text, /c_rehearsal\.kind_deeper/);
        assert.match(text, /c_rehearsal\.asked_box, c_rehearsal\.asked_call_host/);
        assert.match(text, /c_rehearsal\.repeat_once/);
        assert.doesNotMatch(text, /"(box, call_host|once|deeper)"/);
        // Typed answers show under the step they were typed on.
        assert.ok(s13.some((el) => el.props['data-typed-answers'] !== undefined));
        assert.match(text, /"key":"Name","value":"Sam"/);
        // S4.1: the sample task, no Downloads card. S5.1: the Downloads card.
        assert.equal(s41.some((el) => el.props['data-downloads'] !== undefined), false);
        assert.ok(s41.some((el) => textOf(el) === 'c_rehearsal.jump_half'));
        assert.ok(s51.some((el) => el.props['data-downloads'] !== undefined));
        // Stage 8 waits while the task runs: no card of the step.
        assert.ok(s81.some((el) => el.props['data-stage-waits'] !== undefined));
        assert.equal(s81.some((el) => el.tag === 'article' && el.props['data-stage-waits'] === undefined), false);
    } finally {
        app.unmount();
    }

    const done = await mountSheet({ entries: [{ id: 'S8.1', card: card('S8.1') }], answers: {}, task: taskAt({ state: 'done' }) });
    try {
        const all = nodesOf(done.rootEl);
        assert.equal(all.some((el) => el.props['data-stage-waits'] !== undefined), false);
        assert.ok(all.some((el) => el.tag === 'article'), 'the card of the step shows');
    } finally {
        done.app.unmount();
    }
});

test('the rehearsal pages compile and every key they name exists', () => {
    const cat = JSON.parse(read('resources/js/i18n/locales/en/c_rehearsal.json'));
    for (const file of ['resources/js/Pages/Setup/RehearsalSheet.vue', 'resources/js/Pages/Setup/Rehearsal.vue']) {
        const source = read(file);
        const { descriptor, errors } = parse(source, { filename: file });
        assert.deepEqual(errors, [], file);
        assert.ok(compileScript(descriptor, { id: path.basename(file), inlineTemplate: true }).content.length > 0);
        for (const m of source.matchAll(/'c_rehearsal\.([A-Za-z0-9_]+)'/g)) {
            if (m[1].endsWith('_')) continue;
            assert.ok(m[1] in cat, file + ': ' + m[1]);
        }
    }
    for (const state of ['running', 'halted', 'connection_lost', 'disk_full', 'needs_review', 'done', 'stopped']) {
        assert.ok(cat['st_' + state], 'st_' + state);
    }
    // Reset stops the clock and a step action starts it (source check of the page).
    const page = read('resources/js/Pages/Setup/Rehearsal.vue');
    assert.match(page, /clockReset\(\)/);
    assert.match(page, /const STEP_ACTION_KEYS = \['step', 'state'\]/);
    assert.match(page, /function go\(patch\) \{[\s\S]*?STEP_ACTION_KEYS\.some\([\s\S]*?\) startClock\(\)/);
    assert.match(page, /isClockStopped\(\) && visitStep\(props\.rehearsal\.step\)/);
    assert.match(page, /clockStepAction\(clock\.value\)/);
});

test('after a reset, another step shown or a sample save starts the clock; the same step does not', () => {
    // Reset, then the first page shows S1.1: the clock stays stopped and keeps S1.1.
    const s = fakeStorage();
    reset(s);
    assert.equal(visitStep('S1.1', s), true);
    assert.equal(isClockStopped(s), true);
    assert.equal(JSON.parse(s.getItem(CLOCK_STOPPED_KEY)), 'S1.1');
    // The same step again (a layout, speed or freeze choice reloads it): still stopped.
    assert.equal(visitStep('S1.1', s), true);
    assert.equal(visitStep(null, s), true);
    assert.equal(isClockStopped(s), true);
    // Another step (the page's own Next, Back, the step picker): the clock runs.
    assert.equal(visitStep('S1.2', s), false);
    assert.equal(isClockStopped(s), false);
    // With no reset, a visit changes nothing.
    assert.equal(visitStep('S4.1', s), false);
    assert.equal(s.getItem(CLOCK_STOPPED_KEY), null);

    // A sample save on a step page (the 'setup:answered' event of useSetupSubmit) starts the clock.
    const s2 = fakeStorage();
    reset(s2);
    visitStep('S1.1', s2);
    const target = new EventTarget();
    let seen = null;
    const stop = listenAnswers(target, s2, (all) => { seen = all; });
    target.dispatchEvent(Object.assign(new Event('setup:answered'), { detail: { step: 'S1.1', body: { name: 'Sam' } } }));
    stop();
    assert.ok(seen);
    assert.equal(isClockStopped(s2), false);
});

test('only a step or a task state in a bar choice is a step action', () => {
    // The page starts the clock in go() only for these keys; the bar emits one key per choice.
    const page = read('resources/js/Pages/Setup/Rehearsal.vue');
    const keys = JSON.parse(page.match(/const STEP_ACTION_KEYS = (\[[^\]]*\])/)[1].replace(/'/g, '"'));
    assert.deepEqual(keys, ['step', 'state']);
    for (const k of ['device', 'speed', 'freeze', 'secure', 'model', 'online', 'variant', 'view']) {
        assert.ok(!keys.includes(k), k);
    }
});

test('typed answers show as plain words: no raw names, codes, lists or true and false', () => {
    const lines = answerLines({ locale: 'de', day_start: '06:30', help: ['community', 'calendar_mail'], quiet: { from: '22:00', until: '07:00' }, brief: true, digest: false },
        { yes: 'Yes', no: 'No', lang: 'en' });
    assert.deepEqual(lines.map((l) => [l.label, l.value]), [
        ['Locale', 'German'], ['Day start', '06:30'], ['Help', 'community, calendar mail'], ['Quiet', '22:00, 07:00'], ['Brief', 'Yes'], ['Digest', 'No'],
    ]);
    for (const l of lines) {
        assert.doesNotMatch(l.label, /_/, l.label);
        assert.doesNotMatch(l.value, /[_{}[\]"]|^(true|false)$/, l.value);
    }
    // Without words the defaults are plain too.
    assert.deepEqual(answerLines({ on: true }), [{ key: 'on', label: 'On', value: 'yes' }]);
});

test('the kind of a step reads as a plain sentence, not a label and a code word', () => {
    const cat = JSON.parse(read('resources/js/i18n/locales/en/c_rehearsal.json'));
    assert.doesNotMatch(cat.card_kind, /Kind:/);
    for (const kind of ['required', 'offered', 'fixed', 'deeper']) {
        const text = cat['kind_' + kind];
        assert.match(text, /^[A-Z][a-z]* .+ /, kind + ': ' + text);
        assert.notEqual(text.toLowerCase(), kind);
    }
    assert.doesNotMatch(cat.kind_fixed, /^Kind|fixed\.?$/);
});

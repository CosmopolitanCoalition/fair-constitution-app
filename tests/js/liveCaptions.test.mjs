// node --experimental-vm-modules --test tests/js/liveCaptions.test.mjs
//
// W-0935 pin: live captions in calls and civic rooms, on the device of a reader. The pure parts
// (lib/liveCaptions.js) are read alone. The stage component is compiled and mounted through a
// headless renderer with a stand-in for the box. The last test reads the three room pages: the
// captions are directly under the stage.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { parse, compileScript } from '@vue/compiler-sfc';
import { stubFor } from './lib/enI18nStub.mjs';
import * as live from '../../resources/js/lib/liveCaptions.js';
import * as roomActs from '../../resources/js/lib/roomActs.js';

const { CHOICE_KEY, READ_EVERY_MS, STAGE_LINES, STAGE_SECONDS, captionMeans, captionsUrl, emptyView, readChoice, stageLines, takeCaptions, writeChoice } = live;
const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const line = (seq, speaker, text) => ({ seq, id: 'live-' + seq, speaker, text, original: text, translated: false, corrects: null });

test('W-0935 each read adds the new lines, and the words show within a few seconds', () => {
    let view = emptyView();
    assert.equal(captionsUrl('court', 'abc', view), '/rooms/captions?kind=court&id=abc', 'the first read asks for the last lines');
    view = takeCaptions(view, { source: 'live', on: true, available: true, wanted: true, kept: false, lines: [line(10, 'Sven', 'The water report is ready.')], last: 10, notes: ['n'] }, 1000);
    assert.equal(captionsUrl('court', 'abc', view), '/rooms/captions?kind=court&id=abc&after=10&source=live');
    view = takeCaptions(view, { source: 'live', on: true, available: true, wanted: true, kept: false, lines: [line(11, 'Olga', 'Thank you.')], last: 11 }, 3000);
    assert.deepEqual(view.lines.map((l) => [l.speaker, l.text, l.seenAt]), [['Sven', 'The water report is ready.', 1000], ['Olga', 'Thank you.', 3000]]);
    assert.equal(view.last, 11);
    // A read with nothing new changes nothing.
    view = takeCaptions(view, { source: 'live', on: true, available: true, wanted: true, kept: false, lines: [], last: 11 }, 5000);
    assert.equal(view.lines.length, 2);
    assert.deepEqual(stageLines(view, 5000).map((l) => l.text), ['The water report is ready.', 'Thank you.']);
    // The page reads every two seconds: a line is on the stage two seconds or less after the box has it.
    assert.ok(READ_EVERY_MS <= 2000);
});

test('W-0935 the stage holds the last few lines, and old words leave a silent room', () => {
    let view = emptyView();
    const many = Array.from({ length: 6 }, (_, i) => line(i + 1, 'Ada', 'Line ' + (i + 1)));
    view = takeCaptions(view, { source: 'live', lines: many, last: 6 }, 0);
    assert.equal(STAGE_LINES, 3);
    assert.deepEqual(stageLines(view, 1000).map((l) => l.text), ['Line 4', 'Line 5', 'Line 6']);
    assert.deepEqual(stageLines(view, (STAGE_SECONDS + 1) * 1000), [], 'after a silence the stage is empty');
});

test('W-0935 a change of source starts the list again', () => {
    let view = takeCaptions(emptyView(), { source: 'transcript', kept: true, lines: [line(4, 'Avery', 'May it please the court.')], last: 4 }, 0);
    assert.equal(view.kept, true);
    // The judge stopped the record: the box now gives lines that are not kept, counted by another place.
    view = takeCaptions(view, { source: 'live', kept: false, lines: [line(1766224800000, 'Avery', 'How old are you?')], last: 1766224800000 }, 10);
    assert.deepEqual(view.lines.map((l) => l.text), ['How old are you?']);
    assert.equal(view.last, 1766224800000);
    assert.equal(view.kept, false);
    // And back: the place of the transcript is small again and is taken as it is.
    view = takeCaptions(view, { source: 'transcript', kept: true, lines: [line(5, 'Avery', 'We are on the record.')], last: 5 }, 20);
    assert.equal(view.last, 5);
    assert.deepEqual(view.lines.map((l) => l.text), ['We are on the record.']);
});

test('W-0935 who may turn captions on, and the choice stays on the device', () => {
    assert.equal(captionMeans({ available: true, kept: false }), 'wish', 'a person who may read the room tells the box');
    assert.equal(captionMeans({ available: false, kept: true }), 'local', 'a reader with no account reads the public transcript lines');
    assert.equal(captionMeans({ available: false, kept: false }), 'none');
    const store = new Map();
    const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) };
    assert.equal(readChoice(storage), false);
    writeChoice(true, storage);
    assert.equal(store.get(CHOICE_KEY), '1');
    assert.equal(readChoice(storage), true);
    writeChoice(false, storage);
    assert.equal(readChoice(storage), false);
    // A device that refuses storage keeps no choice and breaks nothing.
    const broken = { getItem() { throw new Error('no'); }, setItem() { throw new Error('no'); }, removeItem() { throw new Error('no'); } };
    assert.equal(readChoice(broken), false);
    writeChoice(true, broken);
});

function makeElement() {
    return function element(tag, text = '') {
        return Vue.markRaw({ tag, text, children: [], parent: null, props: {}, setAttribute(n, v) { this.props[n] = v; }, removeAttribute(n) { delete this.props[n]; } });
    };
}
function makeRenderer(element) {
    return Vue.createRenderer({
        createElement: element, createText: (text) => element('#text', text), createComment: (text) => element('#comment', text),
        insert(el, parent) { el.parent = parent; parent.children.push(el); },
        remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
        patchProp(el, key, old, value) { el.props[key] = value; },
        setText: (el, t) => { el.text = t; }, setElementText: (el, t) => { el.text = t; el.children = []; },
        parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
    });
}
const nodesOf = (root) => [root, ...root.children.flatMap(nodesOf)];
const textOf = (node) => (node.text || '') + node.children.map(textOf).join('');
const settle = async () => { for (let i = 0; i < 8; i++) { await new Promise((r) => setImmediate(r)); await Vue.nextTick(); } };

/** Mounts RoomCaptions with a stand-in for the box. `box.answer(url, body)` gives each answer. */
async function mount(t, box, stored = null) {
    const { descriptor } = parse(read('resources/js/Components/Civic/Room/RoomCaptions.vue'));
    const store = new Map(stored ? [[CHOICE_KEY, stored]] : []);
    const timers = [];
    const spoken = [];
    const context = vm.createContext({
        console, Date,
        document: { visibilityState: 'visible' },
        setInterval: (fn, ms) => { timers.push({ fn, ms }); return timers.length; }, clearInterval: (id) => { if (timers[id - 1]) timers[id - 1].off = true; },
    });
    const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) };
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'roomcaptions', inlineTemplate: true }).content, { context });
    const Btn = { props: ['pressed', 'disabled', 'variant', 'size'], emits: ['click'], setup: (p, { slots, emit }) => () => Vue.h('button', { 'aria-pressed': p.pressed === undefined ? undefined : String(p.pressed), disabled: p.disabled, onClick: () => !p.disabled && emit('click') }, slots.default?.()) };
    await mod.link((name) => {
        const values = name === 'vue' ? Vue
            : name === '@/lib/csrf.js' ? { csrfFetch: async (url, options) => { const body = options.body ? JSON.parse(options.body) : null; box.calls.push([options.method, url, body]); const a = box.answer(url, body); return { ok: !a.error, json: async () => a }; } }
            : name === '@/lib/liveCaptions.js' ? { ...live, readChoice: () => live.readChoice(storage), writeChoice: (on) => live.writeChoice(on, storage) }
            : name === '@/Components/Ui/Btn.vue' ? { default: Btn }
            : name === '@/lib/roomActs.js' ? roomActs
            : name === '@/lib/liveRoomActs.js' ? { LIVE_PART: 'live_room_part' }
            : name === '@/lib/spokenAct.js' ? { useSpoken: (act, handler) => spoken.push([act, handler]) }
            : stubFor(name);
        assert.ok(values, 'the test knows the module ' + name);
        return new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    });
    await mod.evaluate();
    const element = makeElement();
    const root = element('root');
    const app = makeRenderer(element).createApp(mod.namespace.default, { kind: 'private', id: '11111111-1111-4111-8111-111111111111' });
    app.mount(root); t.after(() => app.unmount());
    await settle();
    const button = () => nodesOf(root).find((el) => el.tag === 'button');
    const stage = () => nodesOf(root).find((el) => el.props.role === 'log');
    const tick = async () => { for (const timer of timers) if (!timer.off) timer.fn(); await settle(); };
    // A spoken act for the page in front, as the overlay gives it.
    const say = async (act, arg) => { for (const [name, handler] of spoken) if (name === act) handler(arg); await settle(); };
    return { root, button, stage, tick, timers, store, say, spoken };
}

test('W-0935 a participant turns captions on with one button and the words of each speaker show under the stage', async (t) => {
    const box = { calls: [], on: false, lines: [] };
    box.answer = (url) => {
        if (url === '/rooms/captions/on') box.on = true;
        if (url === '/rooms/captions/off') box.on = false;
        const after = Number(new URL('http://x' + url).searchParams.get('after') || 0);
        const lines = box.lines.filter((l) => l.seq > after);
        return { available: true, on: box.on, wanted: box.on, kept: false, source: 'live', notes: ['The captions are not kept.'], lines, last: lines.length ? lines[lines.length - 1].seq : after };
    };
    const ui = await mount(t, box);
    assert.equal(textOf(ui.button()).trim(), 'Turn captions on');
    assert.equal(ui.button().props['aria-pressed'], 'false');
    assert.equal(ui.button().props.disabled, false);
    assert.equal(ui.stage(), undefined, 'no captions until the person asks');
    assert.equal(ui.timers.filter((x) => !x.off).length, 0, 'and no reads');

    ui.button().props.onClick(); await settle();
    assert.deepEqual(box.calls.find((c) => c[0] === 'POST'), ['POST', '/rooms/captions/on', { kind: 'private', id: '11111111-1111-4111-8111-111111111111' }]);
    assert.equal(ui.button().props['aria-pressed'], 'true');
    assert.equal(textOf(ui.button()).trim(), 'Turn captions off');
    assert.equal(ui.stage().props['aria-live'], 'polite', 'a screen reader hears each new line');
    assert.match(textOf(ui.stage()), /No words yet/);
    assert.match(textOf(ui.root), /The captions are not kept\./);
    assert.equal(ui.store.get(CHOICE_KEY), '1', 'the choice stays on the device');
    assert.equal(ui.timers.filter((x) => !x.off)[0].ms, READ_EVERY_MS);

    // Two people speak. The next read shows the words of each, with the name.
    box.lines.push(line(101, 'Sven', 'The water report is ready.'), line(102, 'Olga', 'Thank you. We vote at ten.'));
    await ui.tick();
    assert.match(textOf(ui.stage()), /SvenThe water report is ready\./);
    assert.match(textOf(ui.stage()), /OlgaThank you\. We vote at ten\./);
    assert.equal(box.calls.at(-1)[1], '/rooms/captions?kind=private&id=11111111-1111-4111-8111-111111111111', 'the first read with captions on');
    await ui.tick();
    assert.match(box.calls.at(-1)[1], /&after=102&source=live$/, 'the next read asks only for what is new');

    // Off: the box is told, the stage and the reads end.
    ui.button().props.onClick(); await settle();
    assert.equal(box.calls.at(-1)[1], '/rooms/captions/off');
    assert.equal(ui.stage(), undefined);
    assert.equal(ui.timers.filter((x) => !x.off).length, 0);
    assert.equal(ui.store.has(CHOICE_KEY), false);
});

test('W-0935 the choice of the device turns captions on with no new act, and a room with no captions says why', async (t) => {
    const on = { calls: [], answer: (url) => ({ available: true, on: url !== '/rooms/captions?kind=private&id=11111111-1111-4111-8111-111111111111' || on.calls.some((c) => c[1] === '/rooms/captions/on'), wanted: true, kept: true, source: 'transcript', notes: [], lines: [], last: 0 }) };
    const ui = await mount(t, on, '1');
    assert.ok(on.calls.some((c) => c[1] === '/rooms/captions/on'), 'the box is told at once');
    assert.ok(ui.stage(), 'the stage shows with no press');
    assert.match(textOf(ui.root), /This room keeps a transcript\. These lines are part of it\./, 'a reader is told when the words are kept');

    const sealed = { calls: [], answer: () => ({ available: false, on: false, wanted: false, kept: false, source: 'live', notes: ['An encrypted room has no captions. The box cannot hear it.'], lines: [], last: 0 }) };
    const none = await mount(t, sealed, '1');
    assert.equal(none.button().props.disabled, true);
    assert.match(textOf(none.root), /An encrypted room has no captions/);
    assert.equal(sealed.calls.filter((c) => c[0] === 'POST').length, 0);
});

test('W-0935 the captions are directly under the stage on the three room pages, and every word is in the catalogue', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_transcript.json'));
    for (const file of ['resources/js/Components/Civic/Room/RoomCaptions.vue', 'resources/js/Components/Civic/Room/TranscriptPanel.vue']) {
        for (const m of read(file).matchAll(/\bw\('([a-z_]+)'/g)) assert.ok(words[m[1]], file + ': c_transcript.' + m[1]);
    }
    // A chamber or a court (two pages): the stage is the live room, or the floor when no call is joined. The captions are the next thing.
    const institution = read('resources/js/Pages/Rooms/Institution.vue');
    assert.match(institution, /<LiveRoom v-if="mayJoin"[\s\S]*?<CivicFloor v-else [^>]*\/>\s*<\/div>\s*<!--[^>]*-->\s*<RoomCaptions v-if="guestCall" :kind="guestCall\.kind" :id="guestCall\.id" \/>/);
    const sitting = read('resources/js/Pages/Legislature/LiveCivicRoom.vue');
    assert.match(sitting, /<LiveRoom v-if="voice\.enabled[\s\S]*?<CivicFloor v-else [^>]*\/>\s*<!--[^>]*-->\s*<RoomCaptions v-if="guestCall" :kind="guestCall\.kind" :id="guestCall\.id" \/>/);
    // A private room (a call): the captions are under the live room, inside the call part.
    const priv = read('resources/js/Pages/Civic/PrivateRoom.vue');
    assert.match(priv, /<LiveRoom\s[\s\S]*?:chat-key="'private:' \+ room\.id"\s*\/>\s*<!--[^>]*-->\s*<RoomCaptions v-if="guestCall && roomId" :kind="guestCall\.kind" :id="guestCall\.id" \/>\s*<\/template>/);
    for (const page of [institution, sitting, priv]) {
        assert.match(page, /import RoomCaptions from '@\/Components\/Civic\/Room\/RoomCaptions\.vue'/);
        assert.match(page, /<TranscriptPanel /, 'the transcript panel of the page tells the call which record the room has');
    }
    // One sender: the stage component reads no microphone. The transcript panel sends for both uses and says so to each speaker.
    const stage = read('resources/js/Components/Civic/Room/RoomCaptions.vue');
    assert.doesNotMatch(stage, /getUserMedia|startCapture/);
    const panel = read('resources/js/Components/Civic/Room/TranscriptPanel.vue');
    // Work row W-1119: the one sender belongs to the call (lib/callSpeech.js). It sends only while the box asks and the microphone is on.
    assert.doesNotMatch(panel, /getUserMedia|startCapture/);
    assert.match(panel, /takeSpeechState\(props, next\)/);
    assert.match(read('resources/js/lib/callSpeech.js'), /const shouldSend = computed\(\(\) => micLive\.value && box\.value\.key === key\.value && box\.value\.send\);/);
    assert.match(panel, /<p v-else-if="state\.captions_wanted" class="transcript-panel__note" role="status">/);
    assert.match(panel, /w\('captions_sending'\)/);
    // The stage: large type on a TV, a plain button, a polite live region.
    assert.match(stage, /:global\(\[data-screen="tv"\] \.room-captions__stage\) \{ font-size: 2\.2rem;/);
    assert.match(stage, /role="log" aria-live="polite"/);
});

test('W-0935 the words turn on captions and turn off captions press the caption button', async (t) => {
    const box = { calls: [], answer: (url) => (url.startsWith('/rooms/captions?') ? { available: true, on: box.on, wanted: box.on, kept: false, source: 'live', lines: [], last: 0, notes: [] } : (box.on = url.endsWith('/on'), { on: box.on })), on: false };
    const page = await mount(t, box);
    assert.deepEqual(page.spoken.map(([act]) => act).sort(), ['live_room_part', 'room'], 'a civic room and a private room both give the act');
    assert.equal(page.button().props['aria-pressed'], 'false');

    await page.say('room', 'captions_on');
    assert.ok(box.calls.some(([method, url]) => method === 'POST' && url === '/rooms/captions/on'), 'the box is told, as by the press');
    assert.equal(page.button().props['aria-pressed'], 'true');
    assert.equal(page.store.get(CHOICE_KEY) !== undefined, true, 'the choice stays on the device');

    // The words said again change nothing.
    const before = box.calls.filter(([method]) => method === 'POST').length;
    await page.say('room', 'captions_on');
    assert.equal(box.calls.filter(([method]) => method === 'POST').length, before);

    // In a private room the call passes the act on.
    await page.say('live_room_part', 'captions_off');
    assert.ok(box.calls.some(([method, url]) => method === 'POST' && url === '/rooms/captions/off'));
    assert.equal(page.button().props['aria-pressed'], 'false');
    // An act of another part does nothing here.
    const posts = box.calls.filter(([method]) => method === 'POST').length;
    await page.say('room', 'mute');
    await page.say('live_room_part', 'go_live');
    assert.equal(box.calls.filter(([method]) => method === 'POST').length, posts);
});

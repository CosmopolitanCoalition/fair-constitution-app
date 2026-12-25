// node --experimental-vm-modules --test tests/js/callRecording.test.mjs
//
// Work row W-1119, lane 3: the recording of a call from the browser: the pieces go in order and survive a lost
// connection and a lost answer, a recording goes on after a reload and ends with the call, and everyone is told, also
// before the entry.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';

const root = new URL('../../resources/js/', import.meta.url);
const read = (file) => readFile(new URL(file, root), 'utf8');
const settle = async () => { for (let i = 0; i < 14; i++) { await new Promise(setImmediate); await Vue.nextTick(); } };
const words = JSON.parse(await read('i18n/locales/en/c_dock.json'));
const say = (key, values = {}) => { const text = words[key.slice(7)]; assert.ok(text, key); return text.replace(/\{(\w+)\}/g, (_, k) => values[k]); };
const plain = (x) => JSON.parse(JSON.stringify(x));

async function load(file, globals, imports) {
    const context = vm.createContext({ console, Promise, Blob, URLSearchParams, AbortController, ...globals });
    const make = (values) => new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    const source = file.endsWith('.vue') ? compileScript(parse(await read(file)).descriptor, { id: 'x', inlineTemplate: true }).content : await read(file);
    const mod = new vm.SourceTextModule(source, { context, identifier: file });
    await mod.link((name) => { const m = name === 'vue' ? Vue : imports[name]; assert.ok(m, 'unexpected import ' + name); return make(m); });
    await mod.evaluate();
    return mod.namespace;
}

function fakeCall() {
    const session = Vue.ref(null);
    return { session, phase: Vue.ref('idle'), isFor: (r) => session.value?.room === r, entry: null, askBeforeEntry(fn) { this.entry = fn; },
        voice: { connectionState: Vue.ref('disconnected'), roomFacts: Vue.ref({}), participants: Vue.ref([]) } };
}

/** The recorder with a stand-in browser and a stand-in box. `answer(url, body)` gives { status, json }. */
async function recorder(answer, { kept = {}, call = fakeCall(), types = ['video/webm;codecs=vp8,opus'] } = {}) {
    const log = { posts: [], pictures: [], recorders: [], closed: 0 };
    class MediaRecorder {
        static isTypeSupported(x) { return types.includes(x); }
        constructor(stream, how) { this.how = how; this.state = 'inactive'; log.recorders.push(this); }
        start(ms) { this.ms = ms; this.state = 'recording'; }
        stop() { this.state = 'inactive'; setImmediate(() => { this.ondataavailable({ data: new Blob(['end']) }); this.onstop?.(); }); }
    }
    const m = await load('lib/callRecording.js', {
        window: { MediaRecorder }, MediaRecorder, sessionStorage: { getItem: (k) => kept[k] ?? null, setItem: (k, v) => { kept[k] = v; }, removeItem: (k) => { delete kept[k]; } },
        document: { addEventListener() {}, removeEventListener() {} }, setInterval: () => 1, clearInterval() {}, setTimeout: (fn, ms) => (ms < 9000 && ms !== 3000 ? setImmediate(fn) : 0), Date,
    }, {
        '@/lib/callBroadcast.js': { callPeople: (r) => () => [r], inCallOf: (r) => call.isFor(r) && ['active', 'retrying'].includes(call.phase.value) },
        '@/lib/callSession.js': { useCall: () => call },
        '@/lib/csrf.js': { csrfFetch: async (url, o) => {
            const body = typeof o.body === 'string' ? JSON.parse(o.body) : await o.body.text();
            log.posts.push([url, body]);
            const a = answer(url, body);
            if (!a) throw new Error('no connection');
            return { ok: (a.status ?? 200) < 300, status: a.status ?? 200, json: async () => a.json ?? {} };
        } },
        '@/lib/roomBroadcast.js': { roomPicture: (how) => { log.pictures.push(how); return { stream: {}, audio: { state: 'running' }, close: () => { log.closed += 1; } }; } },
    });
    return { m, log, kept, call };
}
const picture = { width: 1280, height: 720, video_kbps: 1500, audio_kbps: 96, piece_seconds: 2 };
const box = (url) => (url === '/rooms/recording' ? { json: { id: 'a1', part: 1, picture } } : url.endsWith('/part') ? { json: { id: 'a1', part: 2, picture } } : { json: {} });

test('a recording starts with the picture of the room, sends its pieces in order and its last piece before the end', async () => {
    const s = await recorder(box);
    assert.equal(await s.m.startRecording({ room: 'r', publish: 'manual', participants: () => [], nameOf: (x) => x }), null);
    assert.deepEqual(plain(s.log.posts[0]), ['/rooms/recording', { room: 'r', type: 'video/webm', publish: 'manual' }]);
    assert.equal(s.log.pictures[0].onAir, false, 'the scene and the sound switch of a broadcast do not change a recording');
    const r = s.log.recorders[0];
    assert.deepEqual([r.ms, r.how.videoBitsPerSecond, s.m.recording.phase], [2000, 1500000, 'on']);
    assert.ok(s.kept['cga.call.recording'], 'this tab goes on after a reload');
    r.ondataavailable({ data: new Blob(['one']) });
    r.ondataavailable({ data: new Blob([]) });
    await settle();
    r.ondataavailable({ data: new Blob(['three']) });
    await settle();
    await s.m.stopRecording();
    assert.deepEqual(plain(s.log.posts.slice(1)), [['/rooms/recording/a1/piece/1?at=0', 'one'], ['/rooms/recording/a1/piece/1?at=3', 'three'], ['/rooms/recording/a1/piece/1?at=8', 'end'], ['/rooms/recording/a1/stop', {}]]);
    assert.deepEqual([s.m.recording.phase, s.log.closed, s.kept['cga.call.recording']], ['idle', 1, undefined]);
});

test('a lost connection and a lost answer lose no piece and send none twice', async () => {
    let down = 2, has = 0;
    const store = [];
    const late = [];
    const { m } = await recorder(box);
    const line = m.pieceLine({
        put: async (at, blob) => {
            const text = await blob.text();
            if (down > 0) { down -= 1; if (down === 0) { store.push(text); has += text.length; } throw new Error('gone'); } // the second one arrived, its answer did not
            if (at !== has) return { ok: false, status: 409, json: { received_bytes: has } };
            store.push(text); has += text.length;
            return { ok: true, status: 200, json: { received_bytes: has } };
        },
        late: (on) => late.push(on), ended: () => assert.fail('it goes on'), wait: async () => {},
    });
    for (const x of ['aa', 'bbb', 'c']) line.add(new Blob([x]));
    await line.idle();
    assert.equal(store.join(''), 'aabbbc');
    assert.ok(late.includes(true));
    assert.equal(late.at(-1), false);
});

test('when the box ends it or gives a refusal, the browser stops and says why', async () => {
    for (const [status, json, key, error] of [[410, { error: 'over' }, 'rc_ended', null], [507, { error: 'The disk is full.' }, null, 'The disk is full.']]) {
        const s = await recorder((url) => (url.includes('/piece/') ? { status, json } : box(url)));
        await s.m.startRecording({ room: 'r', participants: () => [], nameOf: (x) => x });
        s.log.recorders[0].ondataavailable({ data: new Blob(['x']) });
        await settle(); await settle();
        assert.deepEqual([s.m.recording.phase, s.m.recording.errorKey, s.m.recording.error, s.log.closed], ['idle', key, error, 1]);
        assert.ok(!s.log.posts.some(([url]) => url.endsWith('/stop')), 'the box ended it already');
        if (key) assert.ok(words[key]);
    }
    const no = await recorder(() => ({ status: 403, json: { error: 'Only the host.' } }));
    assert.equal(await no.m.startRecording({ room: 'r', participants: () => [], nameOf: (x) => x }), 'fault');
    assert.deepEqual([no.m.recording.phase, no.m.recording.error, no.log.recorders.length], ['idle', 'Only the host.', 0]);
    const old = await recorder(box, { types: [] });
    await old.m.startRecording({ room: 'r', participants: () => [], nameOf: (x) => x });
    assert.deepEqual([old.m.recording.errorKey, old.log.posts.length], ['rc_no_recorder', 0], 'nobody is told of a recording that cannot run');
});

test('it goes on after a reload when the same call is back, and ends when the person leaves the call', async () => {
    const s = await recorder(box, { kept: { 'cga.call.recording': JSON.stringify({ id: 'a1', room: 'r' }) } });
    s.m.startCallRecording();
    s.m.startCallRecording();
    await settle();
    assert.equal(s.log.posts.length, 0, 'not before the call is back');
    s.call.session.value = { room: 'r' };
    s.call.phase.value = 'active';
    s.call.voice.connectionState.value = 'connected';
    await settle();
    assert.deepEqual(plain(s.log.posts), [['/rooms/recording/a1/part', { type: 'video/webm' }]]);
    s.call.phase.value = 'retrying';
    s.call.voice.connectionState.value = 'connecting';
    await settle();
    assert.equal(s.m.recording.phase, 'on', 'a call that connects again keeps its recording');
    s.call.session.value = null;
    s.call.phase.value = 'idle';
    await settle(); await settle();
    assert.deepEqual([s.m.recording.phase, s.log.posts.at(-1)[0]], ['idle', '/rooms/recording/a1/stop']);
});

/* ------------------------------------------------------------ the notice */

const asked = [];
const notice = (items) => load('lib/recordingNotice.js', {
    window: {}, setTimeout, clearTimeout,
    fetch: async (url) => { asked.push(url); if (items === null) throw new Error('down'); return { ok: true, json: async () => ({ items }) }; },
}, {});

test('a person who joins a recorded call is asked before the entry, and only then', async () => {
    const on = [{ key: 'recording', on: true, mine: false, by: 'Ann', audience: 'members' }];
    const n = await notice(on);
    let went = null;
    n.askEntry({ mode: 'private', room: 'r', title: 'Room' }).then((x) => { went = x; });
    await settle();
    assert.deepEqual([went, n.entry.open, n.entry.by, asked.at(-1)], [null, true, 'Ann', '/rooms/meeting?room=r']);
    n.closeEntry(false);
    await settle();
    assert.equal(went, false);
    const first = n.askEntry({ mode: 'private', room: 'r', title: 'Room' });
    await settle();
    assert.deepEqual([await n.askEntry({ mode: 'private', room: 'r' }), await first], [true, true], 'to say join again is the yes');
    assert.deepEqual([n.wasAccepted('r'), n.wasAccepted('r')], [true, false]);
    assert.equal(await (await notice([{ key: 'recording', on: true, mine: true }])).askEntry({ room: 'r' }), true, 'the person who records comes back with no question');
    assert.equal(await (await notice([{ key: 'recording', on: false }])).askEntry({ mode: 'guest', room: 'guest:1' }), true);
    assert.equal(asked.at(-1), '/guest-call/meeting');
    assert.equal(await (await notice(null)).askEntry({ room: 'r' }), true, 'a box that does not answer keeps nobody out');
});

test('the call begins only after the answer, and a call that is held already is not asked again', async () => {
    const text = await read('lib/callSession.js');
    const start = text.slice(text.indexOf('async function startCall('), text.indexOf('/** The person pressed Leave. */'));
    const ask = start.indexOf('await entryQuestion(descriptor)');
    assert.ok(ask > 0 && ask < start.indexOf('session.value = {') && ask < start.indexOf('takeLease()'), 'nothing of the call starts before the answer');
    assert.match(start, /session\.value\?\.room !== descriptor\.room/);
});

function element(tag, text = '') {
    return Vue.markRaw({ tag, text, children: [], parent: null, props: {}, setAttribute(n, v) { this.props[n] = v; }, removeAttribute(n) { delete this.props[n]; }, addEventListener() {}, removeEventListener() {}, focus() {} });
}
const body = element('body');
const renderer = Vue.createRenderer({
    createElement: element, createText: (text) => element('#text', text), createComment: () => element('#comment'),
    insert(el, parent, anchor) { el.parent = parent; const at = anchor ? parent.children.indexOf(anchor) : -1; at < 0 ? parent.children.push(el) : parent.children.splice(at, 0, el); },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
    patchProp(el, key, old, value) { el.props[key] = value; },
    setText: (el, x) => { el.text = x; }, setElementText: (el, x) => { el.text = x; el.children = []; },
    parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
    querySelector: () => body, // the notice goes to the body of the page
});
const textOf = (n) => (n.text || '') + n.children.map(textOf).join('');
const nodes = (n) => [n, ...n.children.flatMap(nodes)];

test('every person in the call sees and hears the start and the end, also one whose box holds no state of the room', async (t) => {
    const call = fakeCall();
    const items = Vue.ref([]);
    const heard = [], reads = [];
    const entry = Vue.shallowReactive({ open: false, room: null, title: '', by: null, audience: null });
    let yes = false;
    const mod = await load('Components/Shell/RecordingNotice.vue', { setTimeout: () => 1, clearTimeout() {}, document: { activeElement: null } }, {
        vue: Vue, 'vue-i18n': { useI18n: () => ({ t: say }) }, '@/Components/Ui/Icon.vue': { default: { setup: () => () => Vue.h('icon') } }, '@/lib/callSession.js': { useCall: () => call },
        '@/lib/focusTrap.js': { trapFocus() {} }, '@/lib/meetingState.js': { useMeeting: () => ({ items }), readMeeting: (r) => reads.push(r) },
        '@/lib/recordingNotice.js': { askEntry: 'ask', closeEntry: () => { entry.open = false; }, entry, sayAloud: (x) => heard.push(x), wasAccepted: () => yes },
    });
    const page = renderer.createApp(mod.default);
    page.mount(element('root'));
    t.after(() => page.unmount());
    assert.equal(call.entry, 'ask');
    call.session.value = { room: 'r' };
    call.phase.value = 'active';
    items.value = [{ key: 'recording', on: false }];
    await settle();
    assert.equal(heard.length, 0);
    items.value = [{ key: 'recording', on: true, by: 'Ann', audience: 'members' }];
    await settle();
    assert.match(textOf(body), /Ann records it\. Only the members/);
    assert.equal(nodes(body).find((n) => n.props.role === 'alert') !== undefined, true);
    items.value = [{ key: 'recording', on: false }];
    await settle();
    assert.match(textOf(body), /has ended/);
    assert.deepEqual(heard, [words.rn_say_on, words.rn_say_off]);
    // A room of another box: only the call server tells.
    items.value = [];
    call.voice.roomFacts.value = { recording: true };
    await settle();
    assert.equal(heard.length, 3);
    assert.deepEqual(reads, ['r'], 'the state is read at once, not at the next turn');
    call.session.value = null;
    await settle();
    assert.equal(textOf(body), '', 'no old line stays after the call');
    yes = true;
    call.session.value = { room: 'r' };
    await settle();
    assert.equal(heard.length, 3, 'a person who said yes before the entry is not told a second time');
    Object.assign(entry, { open: true, room: 'r', title: 'Room', by: 'Ann', audience: 'public' });
    await settle();
    assert.match(textOf(body), /This call is recorded: Room/);
    assert.equal(nodes(body).filter((n) => n.tag === 'button').length, 2);
});

test('the length of a recording is written as a clock', async () => {
    const m = await load('lib/recordingPlayer.js', {}, {});
    assert.deepEqual([0, 65, 3725].map(m.clockTime), ['0:00', '1:05', '1:02:05']);
});

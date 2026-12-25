// node --experimental-vm-modules --test tests/js/callFollows.test.mjs
//
// Work row W-1119, lane 1: the call follows the person. The sender of the person's words and the list
// of people of a broadcast belong to the call, not to a page; the call and a stream go in a small
// window on top; a stream plays on after its page; the choice of what to share.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';

const root = new URL('../../resources/js/', import.meta.url);
const read = (file) => readFile(new URL(file, root), 'utf8');
const settle = async () => { for (let i = 0; i < 8; i++) await new Promise(setImmediate); };

/** One module of the app with stand-ins for what it imports. */
async function load(file, globals, imports = {}, dynamic = {}) {
    const context = vm.createContext({ console, Promise, ...globals });
    const make = (values) => new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    const mod = new vm.SourceTextModule(await read(file), {
        context, identifier: file,
        importModuleDynamically: async (name) => { const m = make(dynamic[name]); await m.link(() => {}); await m.evaluate(); return m; },
    });
    await mod.link((name) => {
        if (name === 'vue') return make(Vue);
        assert.ok(imports[name], 'unexpected import ' + name);
        return make(imports[name]);
    });
    await mod.evaluate();
    return mod.namespace;
}

function fakeCall(extra = {}) {
    const session = Vue.ref(null);
    return {
        session, phase: Vue.ref('idle'), isFor: (room) => session.value?.room === room,
        voice: { micEnabled: Vue.ref(false), participants: Vue.ref([]), selectedDevices: Vue.ref({ mic: '' }) }, ...extra,
    };
}

/* ------------------------------------------------------------ the words of the person */

async function speech(t, answer) {
    const call = fakeCall();
    const asked = [], captures = [];
    let tick = null, now = 1_000_000;
    const box = { answer };
    const gate = { wait: null };
    const m = await load('lib/callSpeech.js', {
        window: {}, Date: { now: () => now }, setInterval: (fn) => { tick = fn; return 1; }, encodeURIComponent,
        fetch: async (url) => { asked.push(url); const a = box.answer(url); return { ok: !a.status, status: a.status ?? 200, json: async () => a }; },
    }, {
        '@/lib/callSession.js': { useCall: () => call },
        '@/lib/meetingTranscript.js': { startCapture: async (how) => {
            if (gate.wait) await gate.wait;
            const c = { how, stopped: false, stop() { c.stopped = true; } };
            captures.push(c);
            how.onState('sending');
            return c;
        } },
    });
    m.startCallSpeech();
    m.startCallSpeech(); // a page starts it again: still one sender
    return { m, call, asked, captures, box, gate, live: () => captures.filter((c) => !c.stopped), beat: async (ms = 10_000) => { now += ms; tick(); await settle(); } };
}
const room = (id = 'r1', record = { kind: 'private', id: 's1' }) => ({ room: id, mode: 'private', transcript: record });

test('the words of the person are sent with no room page open, for as long as the box asks and the microphone is on', async (t) => {
    const s = await speech(t, () => ({ send_audio: true, chunk_seconds: 6 }));
    // No page is mounted here. The call alone knows its record, as after a change of page or a reload.
    s.call.session.value = room();
    await settle();
    assert.deepEqual(s.asked, ['/rooms/transcript/panel?kind=private&id=s1']);
    assert.equal(s.live().length, 0, 'the microphone is off');
    s.call.voice.micEnabled.value = true;
    await settle();
    assert.equal(s.live().length, 1);
    assert.deepEqual([s.live()[0].how.kind, s.live()[0].how.id, s.live()[0].how.seconds], ['private', 's1', 6]);
    assert.equal(s.m.sending.value, 'sending', 'the person can see it');
    await s.beat();
    assert.equal(s.asked.length, 2);
    assert.equal(s.captures.length, 1, 'the same answer does not open the microphone again');
    s.box.answer = () => ({ send_audio: false });
    await s.beat();
    assert.equal(s.live().length, 0, 'the transcript is off: the microphone is let go');
    assert.equal(s.m.sending.value, null);
});

test('muting, leaving, another room and a refusal each stop the words', async (t) => {
    const s = await speech(t, (url) => ({ send_audio: url.endsWith('id=s1') }));
    s.call.session.value = room();
    s.call.voice.micEnabled.value = true;
    await settle();
    assert.equal(s.live().length, 1);
    s.call.voice.micEnabled.value = false;
    await settle();
    assert.equal(s.live().length, 0);
    s.call.voice.micEnabled.value = true;
    await settle();
    assert.equal(s.live().length, 1);
    s.call.session.value = room('r2', { kind: 'private', id: 's2' });
    await settle();
    assert.equal(s.live().length, 0, 'the other room keeps no transcript');
    s.call.session.value = room();
    await settle();
    assert.equal(s.live().length, 1);
    s.box.answer = () => ({ status: 403 });
    await s.beat();
    assert.equal(s.live().length, 0, 'the box says no: nothing is sent');
    s.box.answer = () => ({ send_audio: true });
    await s.beat();
    assert.equal(s.live().length, 1);
    s.call.session.value = null;
    await settle();
    assert.equal(s.live().length, 0);
    s.call.session.value = { ...room(), mode: 'guest' };
    await settle();
    assert.equal(s.live().length, 0, 'a guest with no account sends no words');
});

test('a microphone that opens after the person muted is let go at once', async (t) => {
    const s = await speech(t, () => ({ send_audio: true }));
    let open;
    s.gate.wait = new Promise((ok) => { open = ok; });
    s.call.session.value = room();
    s.call.voice.micEnabled.value = true;
    await settle();
    s.call.voice.micEnabled.value = false;
    await settle();
    open();
    await settle();
    assert.equal(s.captures.length, 1);
    assert.equal(s.live().length, 0);
    assert.equal(s.m.sending.value, null);
});

test('the panel of an open room page asks the box, so the sender does not ask twice', async (t) => {
    const s = await speech(t, () => ({ send_audio: true }));
    s.m.takeSpeechState({ kind: 'private', id: 's1' }, { send_audio: true, chunk_seconds: 5 });
    s.call.session.value = room();
    s.call.voice.micEnabled.value = true;
    await settle();
    assert.equal(s.asked.length, 0);
    assert.equal(s.live().length, 1);
});

test('the page of another room does not stop the words of the call', async (t) => {
    const s = await speech(t, () => ({ send_audio: true }));
    s.call.session.value = room();
    s.call.voice.micEnabled.value = true;
    await settle();
    // The person looks at room 2 while the call is in room 1. The panel of room 2 says what the box answers for room 2.
    for (let i = 0; i < 3; i++) {
        s.m.takeSpeechState({ kind: 'private', id: 's2' }, { send_audio: false });
        await s.beat();
    }
    assert.equal(s.live().length, 1, 'the words of the call go on');
    assert.equal(s.captures.length, 1, 'with no gap');
    assert.ok(s.asked.length >= 3, 'the sender still asks for its own room');
    s.m.takeSpeechState({ kind: 'private', id: 's2' }, { send_audio: true });
    s.box.answer = () => ({ send_audio: false });
    await s.beat();
    assert.equal(s.live().length, 0, 'only the room of the call says yes or no');
});

test('the room pages tell the call its record, and the panel holds no microphone', async () => {
    const panel = await read('Components/Civic/Room/TranscriptPanel.vue');
    assert.match(panel, /call\.setTranscript\(props\.callRoom, props\)/);
    assert.doesNotMatch(panel, /startCapture|getUserMedia/);
    const host = await read('Components/Shell/DockHost.vue');
    for (const part of ['startCallSpeech();', 'startCallBroadcast();', '<TopWindow />', '<StreamWindow />', '<ShareChoice ']) assert.ok(host.includes(part), part);
    for (const file of ['DockWindow', 'TopWindow']) assert.match(await read(`Components/Shell/${file}.vue`), /c_dock\.words_sent/, file + ' says that the words are sent');
});

/* ------------------------------------------------------------ the broadcast */

async function onAir() {
    const call = fakeCall();
    const broadcast = Vue.reactive({ phase: 'idle', info: null });
    const stops = [];
    const m = await load('lib/callBroadcast.js', {}, {
        '@/lib/callSession.js': { useCall: () => call },
        '@/lib/roomBroadcast.js': { broadcast, stopBroadcast: async () => { stops.push(broadcast.info.room); broadcast.phase = 'idle'; } },
    });
    m.startCallBroadcast();
    call.session.value = { room: 'a' };
    call.phase.value = 'active';
    Object.assign(broadcast, { phase: 'live', info: { room: 'a' } });
    await settle();
    return { m, call, broadcast, stops };
}

test('a person who joins after the broadcaster left the room page is in the picture', async () => {
    const f = await onAir();
    const people = f.m.callPeople('a');
    f.call.voice.participants.value = [{ identity: 'ada' }];
    assert.deepEqual(people().map((p) => p.identity), ['ada']);
    f.call.voice.participants.value = [{ identity: 'ada' }, { identity: 'ben' }];
    assert.deepEqual(people().map((p) => p.identity), ['ada', 'ben']);
    const panel = await read('Components/Civic/Room/BroadcastPanel.vue');
    assert.equal(panel.match(/participants: callPeople\(props\.room\)/g).length, 2);
});

test('the broadcast ends with its call on any page, lives through a new connection, and never shows another room', async () => {
    const f = await onAir();
    const people = f.m.callPeople('a');
    f.call.phase.value = 'retrying';
    await settle();
    assert.deepEqual(f.stops, [], 'the call connects again: the broadcast waits');
    f.call.voice.participants.value = [{ identity: 'someone of room b' }];
    f.call.session.value = { room: 'b' };
    f.call.phase.value = 'active';
    assert.equal(people().length, 0, 'at once, before the broadcast ends');
    await settle();
    assert.deepEqual(f.stops, ['a']);
    const g = await onAir();
    g.call.session.value = null;
    g.call.phase.value = 'idle';
    await settle();
    assert.deepEqual(g.stops, ['a'], 'Leave pressed in the small window ends it too');
});

/* ------------------------------------------------------------ what to share */

test('this app or another screen, with the sound of the computer as an option', async () => {
    const m = await load('lib/screenShare.js', {});
    const app = m.shareOptions({ source: 'app', sound: true });
    assert.equal(app.preferCurrentTab, true);
    assert.equal(app.selfBrowserSurface, 'include');
    assert.equal(app.audio, false, 'the call is heard already: its sound again is an echo');
    const other = m.shareOptions({ source: 'other', sound: false });
    assert.deepEqual([other.audio, other.video.displaySurface, other.selfBrowserSurface, other.systemAudio, other.preferCurrentTab], [false, 'window', 'exclude', 'exclude', undefined]);
    const loud = m.shareOptions({ source: 'other', sound: true });
    assert.equal(loud.audio.restrictOwnAudio, true, 'the voices of the call stay out of the shared sound');
    assert.deepEqual([loud.video.displaySurface, loud.systemAudio, loud.surfaceSwitching], ['monitor', 'include', 'include']);
    assert.equal(m.canShareScreen({ mediaDevices: {} }), false);
    assert.equal(m.canShareScreen({}), false);
    assert.equal(m.canShareScreen({ mediaDevices: { getDisplayMedia() {} } }), true);
    // Every place opens the one choice. None starts a share by itself.
    for (const file of ['Components/Shell/CallButtons.vue', 'Components/Shell/DockWindow.vue', 'Components/Civic/Room/LiveRoom.vue', 'Components/Messages/ConversationCall.vue']) {
        const src = await read(file);
        assert.match(src, /askShare/, file);
        assert.doesNotMatch(src, /@click="[^"]*toggleScreenShare\(\)/, file);
    }
});

/* ------------------------------------------------------------ on top of other programs */

function element(tag = 'div') {
    const el = {
        tag, attributes: [], childNodes: [], parentNode: null, listeners: {}, className: '',
        hasAttribute: (n) => el.attributes.some((a) => a.name === n),
        getAttribute: (n) => el.attributes.find((a) => a.name === n)?.value ?? null,
        setAttribute: (n, value) => { el.removeAttribute(n); el.attributes.push({ name: n, value }); },
        removeAttribute: (n) => { el.attributes = el.attributes.filter((a) => a.name !== n); },
        appendChild: (c) => { c.remove?.(); el.childNodes.push(c); c.parentNode = el; return c; },
        remove: () => { if (el.parentNode) el.parentNode.childNodes = el.parentNode.childNodes.filter((c) => c !== el); el.parentNode = null; },
        addEventListener: (n, fn) => { (el.listeners[n] ??= []).push(fn); },
        removeEventListener: (n, fn) => { el.listeners[n] = (el.listeners[n] ?? []).filter((x) => x !== fn); },
        fire: (n) => (el.listeners[n] ?? []).slice().forEach((fn) => fn()),
    };
    return el;
}
const page = () => ({ documentElement: element('html'), head: element('head'), body: element('body'), createElement: element, styleSheets: [], title: 'App' });

async function topWith({ refuse = false, pip = true, video = false } = {}) {
    const d = page();
    d.documentElement.setAttribute('dir', 'rtl');
    d.documentElement.setAttribute('data-theme', 'dark');
    d.styleSheets = [{ href: 'https://box.test/app.css', media: { mediaText: '' } }, { cssRules: [{ cssText: 'a{color:red}' }] }];
    d.pictureInPictureEnabled = video;
    const opened = [];
    const watched = [];
    const w = { document: d };
    if (pip) w.documentPictureInPicture = { requestWindow: async (size) => {
        if (refuse) throw Object.assign(new Error('press first'), { name: 'NotAllowedError' });
        const x = { ...element('window'), document: page(), size, closed: false, close() { x.closed = true; x.fire('pagehide'); } };
        x.addEventListener = (n, fn) => { (x.listeners[n] ??= []).push(fn); };
        x.fire = (n) => (x.listeners[n] ?? []).forEach((fn) => fn());
        opened.push(x);
        return x;
    } };
    const m = await load('lib/keepOnTop.js', { window: w, document: d, MutationObserver: class { constructor(fn) { this.fn = fn; } observe() { watched.push(this); } disconnect() { watched.splice(watched.indexOf(this), 1); } } });
    return { m, d, opened, watched };
}

test('the call goes in a real window with the look, the language and the direction of the app', async () => {
    const f = await topWith();
    assert.equal(f.m.topMeans(), 'window');
    assert.equal(await f.m.openTop('call'), true);
    const w = f.opened[0];
    assert.equal(f.m.top.kind, 'call');
    assert.equal(f.m.top.body, w.document.body);
    assert.equal(w.document.documentElement.getAttribute('dir'), 'rtl');
    assert.equal(w.document.documentElement.getAttribute('data-theme'), 'dark');
    assert.deepEqual(w.document.head.childNodes.map((n) => n.href ?? n.textContent), ['https://box.test/app.css', 'a{color:red}']);
    f.d.documentElement.setAttribute('data-theme', 'light');
    f.watched[0].fn();
    assert.equal(w.document.documentElement.getAttribute('data-theme'), 'light', 'a change of theme reaches the window');
    await f.m.openTop('stream');
    assert.equal(f.opened.length, 1, 'one window: it takes the stream now');
    assert.equal(f.m.top.kind, 'stream');
    w.fire('pagehide'); // the person closes the window
    assert.deepEqual([f.m.top.kind, f.m.top.body, f.watched.length], [null, null, 0]);
    await f.m.openTop('call');
    f.m.closeTop();
    assert.equal(f.opened[1].closed, true);
    assert.equal(f.m.top.kind, null);
});

test('a refusal keeps the window in the app; asked by voice, a button for one press shows', async () => {
    const f = await topWith({ refuse: true });
    assert.equal(await f.m.openTop('call'), false);
    assert.deepEqual([f.m.top.kind, f.m.top.fault, f.m.top.wanted], [null, true, null]);
    await f.m.wantTop('call');
    assert.deepEqual([f.m.top.fault, f.m.top.wanted], [false, 'call']);
    const none = await topWith({ pip: false });
    assert.equal(none.m.topMeans(), 'none');
    await none.m.wantTop('call');
    assert.equal(none.m.top.wanted, null, 'no button for a window this browser does not have');
});

test('a browser with a small video window only shows one picture there', async () => {
    const f = await topWith({ pip: false, video: true });
    assert.equal(f.m.topMeans(), 'video');
    assert.equal(await f.m.openTop('call'), false, 'no picture to show');
    const v = element('video');
    v.requestPictureInPicture = async () => {};
    assert.equal(await f.m.openTop('call', { video: v }), true);
    assert.deepEqual([f.m.top.kind, f.m.top.means, f.m.top.body], ['call', 'video', null]);
    v.fire('leavepictureinpicture');
    assert.equal(f.m.top.kind, null);
});

/* ------------------------------------------------------------ the stream */

async function player() {
    const videos = [];
    const d = { createElement: (tag) => {
        const v = Object.assign(element(tag), { paused: true, muted: false, canPlayType: () => '', load() {}, plays: 0,
            play() { v.paused = false; v.plays++; return Promise.resolve(); }, pause() { v.paused = true; } });
        videos.push(v);
        return v;
    } };
    const sources = [];
    class Hls {
        static isSupported() { return true; }
        static Events = { MANIFEST_PARSED: 'parsed', ERROR: 'error' };
        constructor() { this.on = (n, fn) => { this[n] = fn; }; this.dead = false; sources.push(this); }
        loadSource(url) { this.url = url; }
        attachMedia(el) { this.el = el; }
        destroy() { this.dead = true; }
    }
    const checks = [];
    const box = { status: 'live' };
    const m = await load('lib/streamPlayer.js', {
        document: d, setTimeout: () => 1, clearTimeout: () => {}, setInterval: (fn) => { checks.push(fn); return checks.length; }, clearInterval: () => {},
        fetch: async () => ({ json: async () => ({ status: box.status }) }),
    }, {}, { 'hls.js': { default: Hls } });
    return { m, videos, sources, checks, box };
}
const item = (id = 'b1') => ({ id, title: 'Town hall', status: 'live', hls_url: '/hls/' + id });

test('a stream that plays goes on in the small window with the same picture and sound', async () => {
    const f = await player();
    const dock = element(), slot = element();
    f.m.openStream(item(), slot, '/live/b1');
    f.m.seat('dock', dock); // the shell has a place as soon as a stream is open
    await settle();
    f.sources[0].parsed();
    const v = f.videos[0];
    v.muted = false; // the person turned the sound on
    assert.equal(v.parentNode, slot);
    f.m.leaveStreamPage('b1');
    assert.equal(v.parentNode, dock, 'moved, not made again');
    assert.deepEqual([f.videos.length, f.sources.length, f.sources[0].dead, v.paused, v.muted], [1, 1, false, false, false]);
    assert.equal(f.m.stream.onPage, false);
    // The window on top takes it, and gives it back.
    const top = element();
    f.m.seat('top', top);
    assert.equal(v.parentNode, top);
    f.m.seat('top', null);
    assert.equal(v.parentNode, dock);
    // Back on the watch page: the same stream, not loaded again.
    f.m.openStream(item(), slot, '/live/b1');
    assert.equal(v.parentNode, slot);
    assert.equal(f.sources.length, 1);
    f.m.closeStream();
    assert.equal(f.m.stream.item, null);
    assert.equal(f.sources[0].dead, true);
});

test('a stream that waits, is paused, or has no place closes with its page; an ended one says so', async () => {
    const f = await player();
    f.m.seat('dock', element());
    f.m.openStream(item(), element());
    await settle();
    f.m.leaveStreamPage('b1');
    assert.equal(f.m.stream.item, null, 'it never started');
    f.m.openStream(item('b2'), element());
    await settle();
    f.sources.at(-1).parsed();
    f.videos[0].pause();
    f.m.leaveStreamPage('b2');
    assert.equal(f.m.stream.item, null, 'the person paused it');
    f.m.seat('dock', null);
    f.m.openStream(item('b3'), element());
    await settle();
    f.sources.at(-1).parsed();
    f.m.leaveStreamPage('b3');
    assert.equal(f.m.stream.item, null, 'the car frame has no small window');
    f.m.openStream(item('b4'), element());
    await settle();
    f.box.status = 'ended';
    await f.checks.at(-1)();
    assert.equal(f.m.stream.state, 'ended');
    assert.equal(f.sources.at(-1).dead, true);
});

/* ------------------------------------------------------------ the words, and the components */

test('a spoken act changes only what runs, and a repeated word changes nothing', async () => {
    const m = await load('lib/callWindowActs.js', {});
    const step = m.callWindowStep;
    for (const act of m.CALL_WINDOW_ACTS) assert.equal(step(act), null, act + ' with nothing running');
    const on = { inCall: true, connected: true };
    assert.equal(step('share', on), 'openShare');
    assert.equal(step('share_stop', on), null);
    assert.equal(step('share_stop', { ...on, sharing: true }), 'stopShare');
    assert.equal(step('top', on), 'topCall');
    assert.equal(step('top', { ...on, top: 'call' }), null);
    assert.equal(step('top_off', { top: 'call' }), 'closeTop');
    assert.equal(step('mute', on), null);
    assert.equal(step('mute', { ...on, micOn: true }), 'toggleMic');
    assert.equal(step('stream_top', { streaming: true }), 'topStream');
    assert.equal(step('stream_close', { streaming: true }), 'closeStream');
    assert.equal(m.replyCallAct({ call_act: 'top' }), 'top');
    assert.equal(m.replyCallAct({ call_act: 'top', denied: 'no' }), null);
    assert.equal(m.replyCallAct({ call_act: 'format the disk' }), null);
    let running = false;
    m.tellLive({ call: () => running, stream: () => true });
    assert.deepEqual([...m.liveNow()], ['stream']);
    running = true;
    assert.deepEqual([...m.liveNow()], ['call', 'stream']);
    // The shell knows a step for every act.
    const host = await read('Components/Shell/DockHost.vue');
    for (const name of ['openShare', 'stopShare', 'topCall', 'topStream', 'closeTop', 'closeStream', 'toggleMic', 'toggleCamera', 'leave']) assert.match(host, new RegExp(`\\n    ${name}: \\(\\) =>`));
    // The acts of the server are the acts of the shell.
    const php = await readFile(new URL('../../app/Services/Assistant/Voice/CallWindowVoice.php', import.meta.url), 'utf8');
    assert.deepEqual([...php.matchAll(/^ {8}'([a-z_]+)' => \['/gm)].map((x) => x[1]).sort(), [...m.CALL_WINDOW_ACTS].sort());
});

test('the new parts compile, hold no raw text, and every text is in the English list', async () => {
    const words = JSON.parse(await read('i18n/locales/en/c_dock.json'));
    for (const file of ['Components/Shell/CallButtons.vue', 'Components/Shell/ShareChoice.vue', 'Components/Shell/TopWindow.vue', 'Components/Shell/StreamWindow.vue', 'Components/Shell/StreamTopButton.vue', 'Components/Shell/DockHost.vue', 'Components/Shell/DockWindow.vue', 'Pages/Live/Watch.vue', 'Pages/Invite/GuestJoin.vue']) {
        const src = await read(file);
        const { descriptor, errors } = parse(src, { filename: file });
        assert.deepEqual(errors, [], file);
        const { bindings } = compileScript(descriptor, { id: file });
        assert.deepEqual(compileTemplate({ id: file, filename: file, source: descriptor.template.content, compilerOptions: { bindingMetadata: bindings } }).errors, [], file);
        for (const [, key] of src.matchAll(/t\('c_dock\.([a-z_]+)'/g)) assert.ok(words[key], `${file}: c_dock.${key}`);
    }
    // A person with no account hears the call too: the guest page has no frame, so it plays the voices itself.
    assert.match(await read('Pages/Invite/GuestJoin.vue'), /<CallAudio \/>/);
});

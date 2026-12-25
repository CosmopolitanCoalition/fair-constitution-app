// node --experimental-vm-modules --test tests/js/callSession.test.mjs
//
// THE ONE LIVE CALL (lib/callSession.js). Behavioural pins with the voice room, storage, timers and
// network mocked: the call outlives the page, Leave ends it, a lost connection is retried, a recent
// call is rejoined after a reload, two tabs never fight, and a call taken over elsewhere is not
// taken back in a loop. Plus structural pins for the pieces that make the call keep playing.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';

const root = new URL('../../resources/js/', import.meta.url);
const source = await readFile(new URL('lib/callSession.js', root), 'utf8');

function moduleOf(context, values) {
    return new vm.SyntheticModule(Object.keys(values), function () {
        for (const [key, value] of Object.entries(values)) this.setExport(key, value);
    }, { context });
}

async function fixture(t, { storage = {}, serverCall = null, session = null, csrfReply = null } = {}) {
    const timers = [];
    let now = 1_000_000;
    const store = new Map(Object.entries(storage));
    const localStorage = {
        getItem: (k) => (store.has(k) ? store.get(k) : null),
        setItem: (k, v) => { store.set(k, String(v)); },
        removeItem: (k) => { store.delete(k); },
    };
    const listeners = {};
    const win = { addEventListener: (n, f) => { (listeners[n] ??= []).push(f); } };
    const doc = { visibilityState: 'visible', addEventListener: (n, f) => { (listeners['doc:' + n] ??= []).push(f); } };
    const puts = [];

    // A controllable stand-in for useVoiceRoom().
    const voiceState = {
        connectionState: Vue.ref('disconnected'), error: Vue.ref(null), degraded: Vue.ref(false), micEnabled: Vue.ref(false),
        cameraEnabled: Vue.ref(false), screenShareEnabled: Vue.ref(false),
        participants: Vue.ref([]), joins: [], leaves: 0, mic: 0,
    };
    const voice = {
        ...voiceState,
        join: async (args) => {
            voiceState.joins.push(args);
            voiceState.connectionState.value = 'connecting';
            await Promise.resolve();
            if (voiceState.failNext) { voiceState.failNext = false; voiceState.error.value = 'sfu_connect_failed'; voiceState.connectionState.value = 'error'; throw new Error('x'); }
            voiceState.connectionState.value = 'connected';
        },
        leave: async () => { voiceState.leaves++; voiceState.connectionState.value = 'disconnected'; },
        toggleMic: async () => { voiceState.mic++; voice.micEnabled.value = true; },
        toggleCamera: async () => { voiceState.cam = (voiceState.cam || 0) + 1; voice.cameraEnabled.value = true; },
    };

    const context = vm.createContext({
        console, localStorage, sessionStorage: session, window: win, document: doc, crypto: { randomUUID: () => 'tab-' + Math.random() },
        Date: class extends Date { static now() { return now; } },
        setTimeout: (fn, ms) => { const id = timers.length + 1; timers.push({ id, fn, ms, live: true }); return id; },
        clearTimeout: (id) => { const x = timers.find((y) => y.id === id); if (x) x.live = false; },
        setInterval: () => 0, clearInterval: () => {},
        fetch: async () => ({ ok: !!serverCall, json: async () => ({ state: { call: serverCall } }) }),
        JSON, Math, String, Promise,
    });
    const mod = new vm.SourceTextModule(source, { context, identifier: 'callSession.js' });
    await mod.link(async (specifier) => {
        if (specifier === 'vue') return moduleOf(context, Vue);
        if (specifier === '@/lib/csrf.js') return moduleOf(context, { csrfFetch: async (url, opts) => { puts.push({ url, opts }); return csrfReply?.(url) ?? { ok: true, status: 200, json: async () => ({}) }; } });
        if (specifier === '@/lib/deviceIdentity.js') return moduleOf(context, { requestPrivateVoiceToken: async () => ({}) });
        if (specifier === '@/composables/useVoiceRoom.js') return moduleOf(context, { useVoiceRoom: () => voice, default: () => voice });
        throw new Error('unexpected import ' + specifier);
    });
    await mod.evaluate();
    const api = mod.namespace.useCall();
    const tick = async () => { for (let i = 0; i < 6; i++) await new Promise(setImmediate); };
    const runTimers = async () => { for (const x of timers.filter((y) => y.live)) { x.live = false; await x.fn(); } await tick(); };
    t.after(() => {});
    return { api, voice, voiceState, store, listeners, puts, timers, tick, runTimers, advance: (ms) => { now += ms; } };
}

const room = { mode: 'private', room: '!r:x', jurisdictionId: 'j', pseudonym: '@u-a', subjectUserId: 'u1', title: 'Friends', href: '/civic/rooms/1', variant: 'commons' };

test('a started call joins once and stays after the page that started it is gone', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.tick();
    assert.equal(f.voiceState.joins.length, 1);
    assert.equal(f.api.session.value.room, '!r:x');
    assert.equal(f.api.phase.value, 'active');
    assert.equal(f.voiceState.leaves, 0, 'nothing leaves the call when a page unmounts');
    assert.ok(JSON.parse(f.store.get('cga.call.session')).descriptor.room === '!r:x', 'the descriptor is kept for a reload');
});

test('Leave ends the call and forgets it everywhere', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.api.endCall();
    assert.equal(f.api.session.value, null);
    assert.equal(f.api.phase.value, 'idle');
    assert.equal(f.store.has('cga.call.session'), false);
    assert.ok(f.puts.some((p) => JSON.parse(p.opts.body).call === null), 'the server copy is cleared');
});

test('W-1119 joining the same room again keeps its record, so the words of the person still arrive; another room gets none', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    f.api.setTranscript('!r:x', { kind: 'private', id: 's1' });
    // The Join button of the room page after a lost call: its descriptor names no record, and the room stays the same.
    await f.api.startCall(room);
    await f.tick();
    assert.deepEqual({ ...f.api.session.value.transcript }, { kind: 'private', id: 's1' });
    assert.equal(JSON.parse(f.store.get('cga.call.session')).descriptor.transcript.id, 's1', 'a reload has it too');
    await f.api.startCall({ ...room, room: '!other:x' });
    assert.equal(f.api.session.value.transcript, undefined);
});

test('joining a different room leaves the first one', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.api.startCall({ ...room, room: '!other:x', title: 'Other' });
    assert.equal(f.voiceState.leaves, 1);
    assert.equal(f.api.session.value.room, '!other:x');
});

test('a lost connection is retried with a wait, and rejoined when it works', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.tick();
    f.voiceState.connectionState.value = 'error';
    f.voiceState.error.value = 'room_disconnected';
    await f.tick();
    assert.equal(f.api.phase.value, 'retrying');
    assert.ok(f.timers.some((x) => x.live && x.ms === 2000), 'the first wait is two seconds');
    await f.runTimers();
    assert.equal(f.voiceState.joins.length, 2, 'it joined the same room again');
    assert.equal(f.api.phase.value, 'active');
});

test('a refused room is not retried', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.tick();
    f.voiceState.error.value = 'room_not_accessible';
    f.voiceState.connectionState.value = 'error';
    await f.tick();
    assert.equal(f.api.phase.value, 'lost');
    assert.equal(f.timers.filter((x) => x.live).length, 0);
});

test('a call taken over again and again from elsewhere stops instead of looping', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(room);
    await f.tick();
    for (let i = 0; i < 4; i++) {
        f.advance(1000); // dropped one second after connecting
        f.voiceState.connectionState.value = 'error';
        f.voiceState.error.value = 'room_disconnected';
        await f.tick();
        if (f.api.phase.value === 'lost') break;
        await f.runTimers();
    }
    assert.equal(f.api.phase.value, 'lost');
});

test('a recent call is rejoined after a reload, an old one is not', async (t) => {
    const recent = { descriptor: { ...room, mic: true }, beat: 1_000_000 - 60_000 };
    const f = await fixture(t, { storage: { 'cga.call.session': JSON.stringify(recent) } });
    await f.api.recover();
    await f.tick();
    assert.equal(f.voiceState.joins.length, 1);
    assert.equal(f.voiceState.mic, 1, 'the microphone is restored when it was on');

    const old = { descriptor: room, beat: 1_000_000 - 11 * 60_000 };
    const g = await fixture(t, { storage: { 'cga.call.session': JSON.stringify(old) } });
    await g.api.recover();
    assert.equal(g.voiceState.joins.length, 0);
});

test('a reloaded tab recognises its own lease and rejoins; a different tab does not', async (t) => {
    const mine = new Map([['cga.call.tab', 'tab-1']]);
    const sessionStorage = { getItem: (k) => (mine.has(k) ? mine.get(k) : null), setItem: (k, v) => { mine.set(k, String(v)); } };
    const storage = {
        'cga.call.session': JSON.stringify({ descriptor: room, beat: 1_000_000 - 2000 }),
        'cga.call.lease': JSON.stringify({ tab: 'tab-1', ts: 1_000_000 - 2000 }),
    };
    const same = await fixture(t, { storage, session: sessionStorage });
    await same.api.recover();
    await same.tick();
    assert.equal(same.voiceState.joins.length, 1, 'the reloaded tab holds the lease it left, so it rejoins at once');

    const other = await fixture(t, { storage, session: { getItem: () => null, setItem: () => {} } });
    await other.api.recover();
    assert.equal(other.voiceState.joins.length, 0, 'a different tab waits for the lease to go stale');
});

test('a rejoin restores the camera and asks the person to share the screen again', async (t) => {
    const f = await fixture(t, { storage: { 'cga.call.session': JSON.stringify({ descriptor: { ...room, mic: false, cam: true, screen: true }, beat: 1_000_000 - 30_000 }) } });
    await f.api.recover();
    await f.tick();
    assert.equal(f.voiceState.cam, 1, 'the camera comes back by itself');
    assert.equal(f.api.shareLost.value, true, 'a screen share cannot start without a click, so the person is told');
    f.api.clearShareLost();
    assert.equal(f.api.shareLost.value, false);
});

test('another tab that holds the call blocks a second recovery', async (t) => {
    const f = await fixture(t, {
        storage: {
            'cga.call.session': JSON.stringify({ descriptor: room, beat: 1_000_000 - 1000 }),
            'cga.call.lease': JSON.stringify({ tab: 'someone-else', ts: 1_000_000 - 1000 }),
        },
    });
    await f.api.recover();
    assert.equal(f.voiceState.joins.length, 0);
});

test('another device is only taken over from the server copy after it has gone quiet', async (t) => {
    const live = await fixture(t, { serverCall: { descriptor: room, beat: 1_000_000 - 10_000 } });
    await live.api.recover();
    assert.equal(live.voiceState.joins.length, 0, 'a device beating 10 seconds ago still has the call');
    const quiet = await fixture(t, { serverCall: { descriptor: room, beat: 1_000_000 - 120_000 } });
    await quiet.api.recover();
    await quiet.tick();
    assert.equal(quiet.voiceState.joins.length, 1);
});

test('structure: the call lives in a detached scope, the dock plays the audio, the shells mount the dock', async () => {
    const read = (p) => readFile(new URL(p, root), 'utf8');
    assert.match(source, /effectScope\(true\)/, 'detached from every page');
    const room = await read('Components/Civic/Room/LiveRoom.vue');
    assert.doesNotMatch(room, /useVoiceRoom/, 'the page no longer owns the connection');
    assert.match(room, /useCall\(\)/);
    const tile = await read('Components/Civic/Room/ParticipantTile.vue');
    assert.doesNotMatch(tile, /<audio/, 'the tile never plays audio, so leaving the page cannot cut it');
    const audio = await read('Components/Shell/CallAudio.vue');
    assert.match(audio, /RemoteAudio/);
    assert.match(audio, /v-for="a in remoteAudio"/, 'the audio host plays every remote voice whatever the window shows');
    // ONE floating window holds the call and its chat; no second box.
    const win = await read('Components/Shell/DockWindow.vue');
    assert.match(win, /presenting/, 'a shared screen shows in the window');
    assert.match(win, /v-for="p in cameras"/, 'cameras show in the window');
    assert.match(win, /cga\.call\.minimized/, 'the window can be minimized and remembers it');
    assert.match(win, /callOn = computed\(\(\) => !!session\.value && !onRoomPage\.value\)/, 'the call section hides on the room page, which shows it');
    assert.match(win, /dock-win__thread/, 'the chat is in the same window as the call');
    assert.match(win, /dock-win__call/, 'the call is in the same window as the chat');
    for (const gone of ['Components/Shell/CallDock.vue', 'Components/Shell/MessengerDock.vue']) {
        await assert.rejects(read(gone), 'the two separate boxes are gone');
    }
    const host = await read('Components/Shell/DockHost.vue');
    assert.match(host, /<Teleport to="body">/, 'rendered into the body so no page stacking context (a map) can cover it');
    assert.match(host, /z-index: 5000/);
    // The room pages lay the call and the chat out together.
    const layout = await read('Components/Civic/Room/CallChatLayout.vue');
    assert.match(layout, /call-chat--live/);
    for (const page of ['Pages/Civic/PrivateRoom.vue', 'Pages/Civic/MatrixCommons.vue']) {
        const src = await read(page);
        assert.match(src, /<CallChatLayout/, page);
        assert.match(src, /chat-key=/, page + ' tells the call which chat belongs to it');
    }
    for (const shell of ['Layouts/AppShellV2.vue']) assert.match(await read(shell), /<DockHost( header-launch)? \/>/);
});

// ── Setup flow 19 (W-0784): a call guest with no account ────────────────────────────────────────
const guestRoom = { mode: 'guest', room: 'guest:seat-1', jurisdictionId: '', pseudonym: '@guest-0123456789abcdef:guest.invalid', subjectUserId: 'seat-1', title: 'Council', href: '/guest-call', variant: 'legislature' };

test('a guest call asks the seat for its pass, never the device-signed or member path', async (t) => {
    const pass = { sfu_url: 'ws://x', token: 'tok', can_publish: true, sources: ['microphone', 'camera'] };
    const f = await fixture(t, { csrfReply: (url) => (url === '/guest-call/token' ? { ok: true, status: 200, json: async () => pass } : null) });
    await f.api.startCall(guestRoom);
    await f.tick();
    const args = f.voiceState.joins[0];
    assert.equal(typeof args.tokenRequester, 'function', 'a guest call carries its own requester');
    const got = await args.tokenRequester({ room: guestRoom.room });
    assert.equal(got.token, 'tok');
    assert.ok(f.puts.some((p) => p.url === '/guest-call/token' && p.opts.method === 'POST'), 'the pass comes from POST /guest-call/token');
});

test('a guest call keeps no server copy: no account, no /messenger/state', async (t) => {
    const f = await fixture(t);
    await f.api.startCall(guestRoom);
    await f.tick();
    await f.api.endCall();
    assert.equal(f.puts.filter((p) => p.url === '/messenger/state').length, 0, 'nothing is written for a guest');
    assert.equal(f.store.has('cga.call.session'), false, 'Leave forgets the guest call on this browser');
});

test('a removed, refused or ended guest gets a final refusal, not a retry', async (t) => {
    const f = await fixture(t, { csrfReply: (url) => (url === '/guest-call/token' ? { ok: false, status: 403, json: async () => ({ error: 'The host ended your visit.' }) } : null) });
    await f.api.startCall(guestRoom);
    await f.tick();
    await assert.rejects(() => f.voiceState.joins[0].tokenRequester({ room: guestRoom.room }), (e) => e.message === 'room_not_accessible' && e.response.status === 403);
    f.voiceState.error.value = 'room_not_accessible';
    f.voiceState.connectionState.value = 'error';
    await f.tick();
    assert.equal(f.api.phase.value, 'lost');
    assert.equal(f.timers.filter((x) => x.live).length, 0);
});

test('a guest pass that finds no call server degrades like any other call (503)', async (t) => {
    const f = await fixture(t, { csrfReply: () => ({ ok: false, status: 503, json: async () => ({}) }) });
    await f.api.startCall(guestRoom);
    await f.tick();
    await assert.rejects(() => f.voiceState.joins[0].tokenRequester({}), (e) => e.response.status === 503);
});

test('a guest who takes a seat gets a new page, so the page asks for the seat and does not say that the call has ended', async () => {
    // Inertia keeps the state of a page after a form unless the form says otherwise, and the seat opens on the same page.
    assert.match(await readFile(new URL('../../resources/js/Pages/Invite/GuestJoin.vue', import.meta.url), 'utf8'), /form\.post\(props\.join_url, \{ preserveScroll: true, preserveState: 'errors' \}\)/);
});

test('a person who leaves a private room leaves its call too', async () => {
    assert.match(await readFile(new URL('../../resources/js/Pages/Civic/PrivateRoom.vue', import.meta.url), 'utf8'), /function leave\(\) \{\s+if \(props\.roomId && call\.isFor\(props\.roomId\)\) void call\.endCall\(\);\s+router\.post/);
});

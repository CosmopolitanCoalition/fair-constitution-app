// node --experimental-vm-modules --test tests/js/meetingControls.test.mjs
//
// Work row W-1119, lane 2: one state of the running parts of a meeting for every place that shows the call, and the
// one control bar drawn from it: the signs for everyone, the switches for the people who may change a part, the two
// acts that ask first (a written reason, the places of a broadcast) and the spoken words.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';

const root = new URL('../../resources/js/', import.meta.url);
const read = (file) => readFile(new URL(file, root), 'utf8');
const settle = async () => { for (let i = 0; i < 12; i++) { await new Promise(setImmediate); await Vue.nextTick(); } };
const words = JSON.parse(await read('i18n/locales/en/c_dock.json'));
const say = (key, values = {}) => { const text = key.startsWith('c_dock.') ? words[key.slice(7)] : key; assert.ok(text, key); return text.replace(/\{(\w+)\}/g, (_, k) => values[k]); };

const item = (key, more = {}) => ({ key, on: false, mine: false, by: null, by_rule: false, can_on: false, can_off: false, needs: null, others: 0, why: null, ...more });

/** The store with a stand-in box. `box.items` is what the box says; a POST is kept in `box.posts` and changes it. */
async function store(box) {
    const session = Vue.shallowRef(null);
    const records = [];
    const call = { session, phase: Vue.ref('active'), isFor: (r) => session.value?.room === r, setTranscript: (room, record) => { records.push([room, record]); }, voice: { participants: Vue.ref([]), roomFacts: Vue.ref({}) } };
    const captionChoice = Vue.shallowReactive({ on: false, bars: 0 });
    const broadcast = Vue.reactive({ phase: 'idle', info: null, error: null, errorKey: null });
    const tape = Vue.reactive({ phase: 'idle', room: null, error: null, errorKey: null });
    const log = { tapes: [], ended: 0, reads: [], posts: [], stops: 0, starts: [], timers: [], records };
    const answer = () => ({ room: 'r', kind: 'private', id: 's1', items: box.items });
    const context = vm.createContext({
        console, URLSearchParams,
        setInterval: (fn, ms) => { log.timers.push({ fn, ms }); return log.timers.length; }, clearInterval: (id) => { if (log.timers[id - 1]) log.timers[id - 1].off = true; },
        fetch: async (url) => { log.reads.push(url); return { ok: !box.status, status: box.status ?? 200, json: async () => answer() }; },
    });
    const captions = { captionChoice, readChoice: () => captionChoice.on, writeChoice: (on) => { captionChoice.on = on; } };
    const room = { broadcast, stopBroadcast: async () => { log.stops += 1; broadcast.info = null; broadcast.phase = 'idle'; }, startBroadcast: async (o) => { log.starts.push(o); }, listBroadcasts: async () => ({ accounts: [{ key: 'yt', name: 'Channel' }] }) };
    const mods = {
        vue: Vue, '@/lib/callSession.js': { useCall: () => call }, '@/lib/liveCaptions.js': captions, '@/lib/roomBroadcast.js': room,
        '@/lib/callRecording.js': {
            recording: tape, isRecordingRoom: (r) => tape.room === r && tape.phase !== 'idle', stopRecording: async () => { log.ended += 1; tape.phase = 'idle'; }, startCallRecording() {},
            startRecording: async (o) => { log.tapes.push(o); if (box.tapeFault) { tape.errorKey = box.tapeFault; return 'fault'; } Object.assign(tape, { phase: 'on', room: o.room }); return null; },
        },
        '@/lib/csrf.js': { csrfFetch: async (url, o) => { const body = JSON.parse(o.body); log.posts.push([url, body]); if (box.refuse) return { ok: false, json: async () => ({ error: box.refuse }) }; box.onPost?.(body); return { ok: true, json: async () => answer() }; } },
    };
    const make = (values) => new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    const mod = new vm.SourceTextModule(await read('lib/meetingState.js'), { context });
    await mod.link((name) => { assert.ok(mods[name], 'unexpected import ' + name); return make(mods[name]); });
    await mod.evaluate();
    return { m: mod.namespace, tape, call, captionChoice, broadcast, log, context, mods, make };
}

function element(tag, text = '') {
    return Vue.markRaw({ tag, text, children: [], parent: null, props: {}, setAttribute(n, v) { this.props[n] = v; }, removeAttribute(n) { delete this.props[n]; }, addEventListener() {}, removeEventListener() {}, querySelector: () => null });
}
const renderer = Vue.createRenderer({
    createElement: element, createText: (text) => element('#text', text), createComment: () => element('#comment'),
    insert(el, parent, anchor) { el.parent = parent; const at = anchor ? parent.children.indexOf(anchor) : -1; at < 0 ? parent.children.push(el) : parent.children.splice(at, 0, el); },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
    patchProp(el, key, old, value) { el.props[key] = value; },
    setText: (el, x) => { el.text = x; }, setElementText: (el, x) => { el.text = x; el.children = []; },
    parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
});
const nodes = (n) => [n, ...n.children.flatMap(nodes)];
const textOf = (n) => (n.text || '') + n.children.map(textOf).join('');

async function bar(t, s, props = {}) {
    const { descriptor } = parse(await read('Components/Shell/MeetingControls.vue'));
    // The template uses v-model of the browser; here a model only sets the value.
    const V = { ...Vue, vModelText: {}, vModelCheckbox: {}, vModelRadio: {} };
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'bar', inlineTemplate: true }).content, { context: s.context });
    const stub = (name) => ({ default: { name, inheritAttrs: false, setup: (_, { attrs, slots }) => () => Vue.h(name, attrs, slots.default?.()) } });
    await mod.link((name) => s.make({
        ...s.mods, vue: V, 'vue-i18n': { useI18n: () => ({ t: say }) }, '@inertiajs/vue3': { Link: stub('a').default },
        '@/Components/Ui/Icon.vue': stub('icon'), '@/Components/Civic/Room/RoomCaptions.vue': stub('captionlines'), '@/Components/Shell/StreamsInPanel.vue': stub('streamspanel'),
        '@/lib/streamsIn.js': { actOnStream: async (_, id, act) => { (s.log.streams ??= []).push([id, act]); return null; } },
        '@/Components/Civic/Room/roomPresentation.js': { personLabel: (p) => p.display_name },
        '@/lib/callBroadcast.js': { callPeople: () => () => [], inCallOf: (r) => s.call.isFor(r), startCallBroadcast() {} }, '@/lib/meetingState.js': s.m,
    }[name]));
    await mod.evaluate();
    const at = element('root');
    const app = renderer.createApp(mod.namespace.default, { room: 'r', ...props });
    app.mount(at); t.after(() => app.unmount());
    await settle();
    const switches = () => nodes(at).filter((n) => n.props.role === 'switch');
    return { at, app, switches, names: () => switches().map((n) => textOf(n).trim()), form: () => nodes(at).find((n) => n.tag === 'form'), press: async (label) => { switches().find((n) => textOf(n).includes(label)).props.onClick(); await settle(); }, text: () => textOf(at) };
}

test('one reader for a room, for as long as one place shows it, and the call learns the record of its room', async () => {
    const box = { items: [item('transcript', { on: true })] };
    const s = await store(box);
    const [a, b] = [Vue.effectScope(), Vue.effectScope()];
    a.run(() => s.m.useMeeting(() => ({ room: 'r', mode: 'private', jurisdictionId: 'space' })));
    b.run(() => s.m.useMeeting(() => ({ room: 'r' })));
    await settle();
    assert.deepEqual(s.log.reads, ['/rooms/meeting?room=r'], 'one read, and the space of a private room is no public place');
    assert.equal(s.log.timers.length, 1);
    assert.equal(s.log.records[0][0], 'r');
    assert.equal(s.log.records[0][1].id, 's1', 'words said in a call with no room page reach its record');
    assert.equal(s.m.meetingItem('r', 'transcript').on, true);
    a.stop();
    assert.equal(s.log.timers[0].off, undefined);
    // A person who may not see the room any more keeps no old sign.
    box.status = 403;
    s.log.timers[0].fn(); await settle();
    assert.equal(s.m.meetingItem('r', 'transcript'), null);
    b.stop();
    assert.equal(s.log.timers[0].off, true);
    const g = Vue.effectScope();
    g.run(() => s.m.useMeeting(() => ({ room: 'guest:1', mode: 'guest' })));
    assert.equal(s.log.reads.at(-1), '/guest-call/meeting');
    g.stop();
});

test('every person sees the signs; only a person who may change a part gets its switch', async (t) => {
    const s = await store({ items: [item('transcript', { on: true, by: 'Ann', why: 'Only the owner changes this.' }), item('captions', { can_on: true }), item('broadcast', { on: true, by: 'Ben' })] });
    const full = await bar(t, s);
    assert.match(full.text(), /Ann turned it on/);
    assert.match(full.text(), /Ben sends it/);
    assert.match(full.text(), /Transcript: Only the owner changes this\./);
    assert.deepEqual(full.names(), ['Captions off']);
    const guest = await bar(t, s, { guest: true, room: 'guest:1' });
    assert.match(guest.text(), /Ann turned it on/);
    assert.equal(guest.switches().length, 0);
    const pill = await bar(t, s, { marks: true });
    assert.deepEqual(nodes(pill.at).filter((n) => n.tag === 'icon').map((n) => n.props.name), ['file-text', 'radio']);
});

test('a switch turns a part on, and the end of a public transcript asks for the reason first', async (t) => {
    const box = { items: [item('transcript', { can_on: true }), item('captions', { can_on: true })] };
    box.onPost = (b) => { box.items = box.items.map((x) => (x.key === b.item ? item(b.item, { on: b.on, can_off: b.on, can_on: !b.on, needs: b.on && b.item === 'transcript' ? 'reason' : null }) : x)); };
    const s = await store(box);
    const ui = await bar(t, s);
    await ui.press('Transcript');
    assert.deepEqual(JSON.parse(JSON.stringify(s.log.posts)), [['/rooms/meeting', { room: 'r', jurisdiction_id: null, item: 'transcript', on: true }]]);
    assert.equal(ui.switches()[0].props['aria-checked'], 'true');
    await ui.press('Transcript');
    assert.equal(s.log.posts.length, 1, 'nothing is sent before the reason');
    assert.match(textOf(ui.form()), /Why does the transcript stop\?/);
    box.refuse = 'The body did not give this power.';
    ui.form().props.onSubmit({ preventDefault() {} }); await settle();
    assert.match(ui.text(), /The body did not give this power\./);
    assert.ok(ui.form(), 'the form and its words stay after a refusal');
    // Captions belong to the device: the lines follow the switch at once.
    box.refuse = null;
    await ui.press('Captions');
    assert.equal(s.captionChoice.on, true);
    assert.equal(s.log.posts.at(-1)[1].item, 'captions');
});

test('a broadcast asks where it goes, starts only in the call, and the broadcast of another person ends after a yes', async (t) => {
    const box = { items: [item('broadcast', { can_on: true, needs: 'places' })] };
    const s = await store(box);
    const ui = await bar(t, s, { title: 'Room' });
    assert.equal(ui.switches()[0].props.disabled, true);
    assert.match(ui.text(), /Join the call first/);
    s.call.session.value = { room: 'r', mode: 'private' };
    await settle();
    await ui.press('Broadcast');
    assert.match(textOf(ui.form()), /Channel/);
    ui.form().props.onSubmit({ preventDefault() {} }); await settle();
    assert.equal(s.log.starts.length, 1);
    assert.deepEqual([s.log.starts[0].room, s.log.starts[0].onNode], ['r', true]);
    // On a room page the panel of the page holds the choice.
    let asked = 0;
    const page = await bar(t, s, { page: true, panel: true, onBroadcast: () => { asked += 1; } });
    await page.press('Broadcast');
    assert.deepEqual([asked, page.form()], [1, undefined]);
    assert.equal(s.m.barHolds('r', 'broadcast'), true);
    assert.equal(s.captionChoice.bars, 1);
    page.app.unmount();
    assert.deepEqual([s.m.barHolds('r', 'broadcast'), s.captionChoice.bars], [false, 0]);

    box.items = [item('broadcast', { on: true, can_off: true, others: 1, by: 'Ben' })];
    await s.m.readMeeting('r'); await settle();
    await ui.press('Broadcast');
    assert.equal(s.log.posts.length, 0);
    assert.match(textOf(ui.form()), /ends the broadcast of the other people/);
    ui.form().props.onSubmit({ preventDefault() {} }); await settle();
    assert.equal(s.log.posts[0][1].on, false);
    // The own one stops in this browser, so its picture stops with it.
    s.broadcast.info = { room: 'r' }; s.broadcast.phase = 'live';
    await s.m.endMeetingBroadcast({ room: 'r' });
    assert.deepEqual([s.log.stops, s.log.posts.length], [1, 1]);
});

test('a recording says who is told and who may watch before it starts, and its browser ends it itself', async (t) => {
    const box = { items: [item('recording', { can_on: true, needs: 'publish', audience: 'public', auto: true, hours: 3, past: '/recordings?kind=legislature&id=x' })] };
    const s = await store(box);
    s.call.session.value = { room: 'r', mode: 'private' };
    const ui = await bar(t, s);
    assert.match(ui.text(), /Earlier recordings/);
    await ui.press('Recording');
    assert.equal(s.log.tapes.length, 0, 'nothing starts before the yes');
    assert.match(textOf(ui.form()), /Every person in the call is told/);
    assert.match(textOf(ui.form()), /Publish the recording when it ends/);
    box.tapeFault = 'rc_no_recorder';
    ui.form().props.onSubmit({ preventDefault() {} }); await settle();
    assert.match(ui.text(), /This browser cannot record/);
    box.tapeFault = null; s.tape.errorKey = null;
    box.items = [item('recording', { on: true, mine: true, can_off: true, by: 'Ann', audience: 'public' })];
    ui.form().props.onSubmit({ preventDefault() {} }); await settle();
    assert.deepEqual([s.log.tapes.at(-1).room, s.log.tapes.at(-1).publish], ['r', 'auto'], 'published by itself is the default');
    assert.match(ui.text(), /Ann records it/);
    await ui.press('Recording');
    assert.deepEqual([s.log.ended, s.log.posts.length], [1, 0], 'the last piece goes before the end');
    await ui.press('Recording');
    assert.deepEqual([s.log.ended, s.log.posts.at(-1)[1].item, s.log.posts.at(-1)[1].on], [1, 'recording', false], 'another browser asks the box');

    // A private room: no publication is offered.
    const p = await store({ items: [item('recording', { can_on: true, needs: 'publish', audience: 'members', auto: false, hours: null, past: null })] });
    p.call.session.value = { room: 'r', mode: 'private' };
    const own = await bar(t, p);
    await p.m.meetingAct(p.call.session.value, 'recording_on'); await settle();
    assert.match(textOf(own.form()), /Only its members can watch/);
    assert.doesNotMatch(textOf(own.form()), /Publish the recording/);
    // A room of another box: the sign comes from the call server.
    const far = await store({ items: [] });
    far.call.session.value = { room: 'r', mode: 'cohost' };
    far.call.voice.roomFacts.value = { recording: true };
    const seen = await bar(t, far);
    assert.match(seen.text(), /This call is recorded/);
    assert.equal(seen.switches().length, 0);
});

test('the caption lines show in a small window, where the page has no stage for them', async (t) => {
    const s = await store({ items: [item('captions', { can_on: true })] });
    s.call.session.value = { room: 'r', mode: 'private', transcript: { kind: 'private', id: 's1' } };
    const ui = await bar(t, s, { lines: true, always: true });
    const lines = () => nodes(ui.at).find((n) => n.tag === 'captionlines');
    assert.equal(lines(), undefined);
    s.captionChoice.on = true; await settle();
    assert.deepEqual([lines().props.kind, lines().props.id, lines().props.always], ['private', 's1', true]);
});

test('a spoken word does the act, opens the form that is needed, and changes nothing when it is done already', async (t) => {
    const box = { items: [item('transcript', { can_on: true }), item('captions', { can_on: true }), item('broadcast', { can_on: true, needs: 'places' })] };
    const s = await store(box);
    s.call.session.value = { room: 'r', mode: 'private' };
    const ui = await bar(t, s);
    const act = async (name) => { await s.m.meetingAct(s.call.session.value, name); await settle(); };
    await act('transcript_on');
    assert.equal(s.log.posts.at(-1)[1].item, 'transcript');
    await act('captions_on');
    assert.equal(s.captionChoice.on, true);
    await act('broadcast_on');
    assert.match(textOf(ui.form()), /broadcast\.where/);
    const sent = s.log.posts.length;
    box.items = [item('transcript', { on: true, can_off: true, needs: 'reason' })];
    await act('transcript_on');
    assert.equal(s.log.posts.length, sent, 'the box turned it on before it answered');
    await act('transcript_off');
    assert.match(textOf(ui.form()), /Why does the transcript stop\?/);
    box.items = [item('transcript', { on: true, why: 'No.' })];
    await act('transcript_off');
    assert.equal(s.log.posts.length, sent, 'a person who may not change it sends nothing');
    await s.m.meetingAct({ room: 'guest:1', mode: 'guest' }, 'transcript_on');
    assert.equal(s.log.posts.length, sent);
});

test('the bar stands in every place that shows a call, and the parts compile with words of the English list', async () => {
    for (const file of ['Components/Shell/DockWindow.vue', 'Components/Shell/TopWindow.vue', 'Components/Civic/Room/LiveRoom.vue', 'Components/Messages/ConversationCall.vue', 'Pages/Invite/GuestJoin.vue']) {
        assert.match(await read(file), /<MeetingControls /, file);
    }
    for (const file of ['Components/Shell/MeetingControls.vue', 'Components/Shell/DockWindow.vue', 'Components/Shell/DockHost.vue', 'Components/Shell/TopWindow.vue', 'Components/Civic/Room/LiveRoom.vue', 'Components/Civic/Room/RoomCaptions.vue',
        'Components/Civic/Room/BroadcastPanel.vue', 'Components/Civic/Room/TranscriptPanel.vue', 'Components/Messages/ConversationCall.vue', 'Pages/Invite/GuestJoin.vue']) {
        const src = await read(file);
        const { descriptor, errors } = parse(src, { filename: file });
        assert.deepEqual(errors, [], file);
        const { bindings } = compileScript(descriptor, { id: file });
        assert.deepEqual(compileTemplate({ id: file, filename: file, source: descriptor.template.content, compilerOptions: { bindingMetadata: bindings } }).errors, [], file);
        for (const [, key] of src.matchAll(/t\('c_dock\.([a-z_]+)'/g)) assert.ok(words[key], `${file}: c_dock.${key}`);
    }
    // While a call runs the shell reads its state on every page, so a spoken word finds it.
    assert.match(await read('Components/Shell/DockHost.vue'), /useMeeting\(\(\) => \(signedIn\.value \? call\.session\.value : null\)\)/);
    assert.match(await read('Components/Shell/DockHost.vue'), /meeting: \(act\) => meetingAct\(call\.session\.value, act\)/);
    // The parts of the box are the parts the bar can name.
    const php = await readFile(new URL('../../app/Services/Rooms/MeetingState.php', import.meta.url), 'utf8');
    const bar = await read('Components/Shell/MeetingControls.vue');
    for (const [, key] of php.matchAll(/public const [A-Z]+ = '([a-z_]+)';/g)) assert.match(bar, new RegExp(`ICONS = \\{[^}]*${key}:`), key);
});

test('the names of the speakers are a switch of the host, and each person reads what it means for them', async (t) => {
    const box = { items: [item('transcript', { on: true, can_off: true }), item('speakers', { can_on: true, waits: false, voice: 'off' })] };
    box.onPost = (b) => { box.items = [box.items[0], item('speakers', { on: b.on, can_off: b.on, can_on: !b.on, by: 'Ann', waits: false, voice: 'off' })]; };
    const s = await store(box);
    const own = await bar(t, s);
    assert.ok(own.names().includes('Speaker names off'), own.names().join('|'));
    assert.doesNotMatch(own.text(), /You did not agree/);
    await own.press('Speaker names');
    assert.deepEqual([s.log.posts.at(-1)[1].item, s.log.posts.at(-1)[1].on], ['speakers', true]);
    assert.match(own.text(), /Ann turned it on\. It names only people who agreed\./);
    assert.match(own.text(), /You did not agree that meetings use your voice print/);
    const page = nodes(own.at).find((n) => n.props.href === '/settings/voice-print');
    assert.equal(textOf(page).trim(), 'Your voice');

    // A person with no switch sees the sign, and learns that a service is away.
    box.items = [item('speakers', { on: true, waits: true, voice: 'none' })];
    const other = await store(box);
    const seen = await bar(t, other);
    assert.deepEqual(seen.names(), []);
    assert.match(seen.text(), /The speaker service does not answer now/);
    assert.match(seen.text(), /This box does not know your voice/);
    // A guest has no voice page.
    assert.doesNotMatch((await bar(t, await store(box), { guest: true })).text(), /This box does not know your voice/);
});

test('a stream at the door is named for the host with one button, and the streams have a panel and no switch', async (t) => {
    const waiting = { id: 's1', name: 'Hall camera', state: 'waiting', can_admit: true, can_end: true };
    const box = { items: [item('streams', { can_on: true, can_off: true, needs: 'address', waiting: 1, streams: [waiting] })] };
    const s = await store(box);
    const b = await bar(t, s);
    assert.match(b.text(), /A stream waits for you: Hall camera/);
    assert.equal(b.switches().length, 0);
    const press = async (label) => { nodes(b.at).find((n) => n.tag === 'button' && textOf(n).trim() === label).props.onClick(); await settle(); };
    await press('Let in');
    assert.deepEqual(s.log.streams, [['s1', 'admit']]);
    await press('Streams (1)');
    assert.ok(nodes(b.at).some((n) => n.tag === 'streamspanel'));
    // The spoken word opens the same panel. The other words were done by the box already.
    await press('Streams (1)');
    const c = b;
    s.call.session.value = { room: 'r', mode: 'private' };
    await s.m.meetingAct(s.call.session.value, 'streams_mute'); await settle();
    assert.equal(nodes(c.at).some((n) => n.tag === 'streamspanel'), false);
    await s.m.meetingAct(s.call.session.value, 'streams_on'); await settle();
    assert.ok(nodes(c.at).some((n) => n.tag === 'streamspanel'));
    assert.deepEqual(s.log.posts, []);
    // A guest reads the sign of a stream that is in, and no more.
    box.items = [item('streams', { on: true, by: 'Hall camera', waiting: 0, streams: [] })];
    const g = await bar(t, await store(box), { guest: true });
    assert.match(g.text(), /In this call from another tool: Hall camera/);
});

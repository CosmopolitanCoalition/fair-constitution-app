// node --experimental-vm-modules --test tests/js/streamsIn.test.mjs
//
// Work row W-1119, lane 5: the panel of the streams of other tools, the acts it sends, and the place of a stream
// among the people of a call.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { renderToString } from '@vue/server-renderer';
import { compileScript, parse } from '@vue/compiler-sfc';
import { isStreamIdentity, peopleOf, roomSeating } from '../../resources/js/Components/Civic/Room/roomPresentation.js';

const root = new URL('../../resources/js/', import.meta.url);
const read = (file) => readFile(new URL(file, root), 'utf8');
const words = JSON.parse(await read('i18n/locales/en/c_dock.json'));
const say = (key, values = {}) => { const text = words[key.replace('c_dock.', '')]; assert.ok(text, key); return text.replace(/\{(\w+)\}/g, (_, k) => values[k]); };
const STREAM = '@stream-' + '0a'.repeat(16) + ':stream.invalid';

async function load(file, mods, context = vm.createContext({ window: { location: { hostname: 'box.home' } }, navigator: {}, console })) {
    const source = await read(file);
    const code = file.endsWith('.vue') ? compileScript(parse(source).descriptor, { id: 'x', inlineTemplate: true, templateOptions: { ssr: true, ssrCssVars: [] } }).content : source;
    const mod = new vm.SourceTextModule(code, { context });
    await mod.link((name) => {
        assert.ok(mods[name], 'unexpected import ' + name);
        return new vm.SyntheticModule(Object.keys(mods[name]), function () { for (const [k, v] of Object.entries(mods[name])) this.setExport(k, v); }, { context });
    });
    await mod.evaluate();
    return mod.namespace;
}

const one = (more = {}) => ({ id: 's1', name: 'Hall camera', state: 'waiting', muted: false, fault: false, mine: false, by: 'Ana', can_admit: true, can_mute: false, can_end: true, ...more });
async function panel(item) {
    const stub = (tag) => ({ default: { setup: (_, { slots }) => () => Vue.h(tag, slots.default?.()) } });
    const page = await load('Components/Shell/StreamsInPanel.vue', {
        vue: Vue, 'vue/server-renderer': await import('@vue/server-renderer'), 'vue-i18n': { useI18n: () => ({ t: say }) }, '@inertiajs/vue3': { Link: stub('a').default },
        '@/Components/Ui/Icon.vue': stub('i'), '@/lib/streamsIn.js': { actOnStream() {}, offerStream() {} },
    });
    const app = Vue.createSSRApp(page.default, { item: { can_on: true, why: null, streams: [], ...item }, source: { room: 'r' } });
    return (await renderToString(app)).replace(/<!--.*?-->/g, '');
}

test('the panel shows each stream with the acts this person has, and each button names its stream', async () => {
    const host = await panel({ streams: [one(), one({ id: 's2', name: 'Second', state: 'in', muted: true, can_admit: false, can_mute: true })] });
    assert.match(host, /aria-label="Let Hall camera in"/);
    assert.match(host, /It arrives and waits for the host\./);
    assert.match(host, /aria-label="Give Second the sound back"/);
    assert.match(host, /In the call, with no sound\./);
    const member = await panel({ streams: [one({ can_admit: false, can_end: false })] });
    assert.doesNotMatch(member, /<button[^>]*aria-label/);
    assert.match(await panel({}), /Make a send address/);
    assert.match(await panel({ can_on: false, why: 'Closed.' }), /Closed\./);
});

test('the key of a stream is no password field and is kept nowhere', async () => {
    const source = await read('Components/Shell/StreamsInPanel.vue');
    assert.doesNotMatch(source, /type="password"|localStorage|sessionStorage/);
    assert.doesNotMatch(source, /(margin|padding)-(left|right)|text-align: (left|right)/);
});

test('an act goes to the box, a refusal comes back as its sentence, and the state is read again', async () => {
    const sent = [], reads = [];
    let answer = { ok: true, json: async () => ({ id: 's1', key: 'k', server: null, port: 1935 }) };
    const lib = await load('lib/streamsIn.js', {
        '@/lib/csrf.js': { csrfFetch: async (url, o) => { sent.push([url, JSON.parse(o.body)]); return answer; } },
        '@/lib/meetingState.js': { readMeeting: async (room) => { reads.push(room); } },
    });
    const made = await lib.offerStream({ room: 'r' }, '  ', {});
    assert.deepEqual([made.id, made.key, made.port], ['s1', 'k', 1935]);
    assert.equal(await lib.actOnStream({ room: 'r' }, 's1', 'admit', {}), null);
    answer = { ok: false, json: async () => ({ error: 'No.' }) };
    assert.equal(await lib.actOnStream({ room: 'r' }, 's1', 'end', {}), 'No.');
    assert.deepEqual(sent.map((x) => x[0]), ['/rooms/streams', '/rooms/streams/s1/admit', '/rooms/streams/s1/end']);
    assert.deepEqual(sent[0][1], { room: 'r', name: null });
    assert.deepEqual(reads, ['r', 'r', 'r']);
});

test('a stream is a picture of the call and never a person in a seat', () => {
    const people = [{ identity: '@u-ana:box' }, { identity: STREAM, screenTrack: {} }];
    assert.equal(isStreamIdentity(STREAM), true);
    for (const no of ['@stream-ana:box', '@u-ana:box', '@stream-' + '0a'.repeat(16) + ':box', null]) assert.equal(isStreamIdentity(no), false);
    assert.equal(peopleOf(people).length, 1);
    const seated = roomSeating({ variant: 'committee', participants: people }).flatMap((z) => z.people.map((p) => p.identity));
    assert.deepEqual(seated, ['@u-ana:box']);
});

test('no window of a call counts or names a stream as a person', async () => {
    for (const file of ['Components/Shell/DockWindow.vue', 'Components/Shell/TopWindow.vue', 'Components/Messages/ConversationCall.vue']) {
        const source = await read(file);
        assert.match(source, /peopleOf\(v\.participants\.value\)/, file);
        assert.doesNotMatch(source, /v\.participants\.value\.(length|map\(\(p\) => personLabel)/, file);
    }
});

test('a broadcast draws the shared screen of a person before a stream, and gives a stream no tile of a person', async () => {
    const source = await read('lib/roomBroadcast.js');
    assert.match(source, /seated\.find\(\(p\) => p\.screenTrack\) \?\? people\.find/);
    assert.match(source, /const speaking = seated\.find/);
});

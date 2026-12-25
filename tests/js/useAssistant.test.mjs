// node --experimental-vm-modules --test tests/js/useAssistant.test.mjs
//
// THE ASSISTANT DRAWER STATE (composables/useAssistant.js). Behavioural pins with the browser,
// storage and axios faked: the drawer opens and closes, one turn posts to the node and fills the
// reply, the stored thread holds 60 lines at most, the screen payload has a fixed shape, and a
// failed call writes the failure line into the thread. One conversation (W-0588): the drawer
// reads its thread from the node when it opens, polls only while it is open, sends the device and
// the channel with a turn, and drops a cached thread that belongs to another person.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import * as Say from '../../resources/js/lib/say.js';

const source = await readFile(new URL('../../resources/js/composables/useAssistant.js', import.meta.url), 'utf8');
const backoffSource = await readFile(new URL('../../resources/js/lib/pollBackoff.js', import.meta.url), 'utf8');
const META = 'cga.assistant.conversation';
const STORE = 'cga.assistant.thread';
const FAILURE = 'The box did not answer. Check your connection and try again.';

/* Loads a fresh copy of the module in its own context, so each test starts with its own thread. */
async function fixture({ stored = null, meta = null, path = '/workspace/tasks', title = 'Tasks', mainText = '  Buy   milk\n today ', reply = null, fail = false, speech = false, server = null, device = null } = {}) {
    const store = new Map(stored === null ? [] : [[STORE, typeof stored === 'string' ? stored : JSON.stringify(stored)]]);
    if (meta !== null) store.set(META, JSON.stringify(meta));
    const posts = [];
    const gets = [];
    const deletes = [];
    const timers = [];
    const removedSelectors = [];
    const listeners = {};
    const window = {
        location: { pathname: path },
        localStorage: {
            getItem: k => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => { store.set(k, String(v)); },
        },
        axios: {
            post: async (url, body) => {
                // The body is copied at call time, the way a real request serializes it.
                posts.push({ url, body: JSON.parse(JSON.stringify(body)) });
                if (fail) throw new Error('network');
                if (url === '/assistant-conversation/new') return { data: { id: 'c-new', rev: '0.0', changed: true, summary: null, turns: [] } };
                return { data: reply ?? { text: 'Done.', mode: 'router', tool: 'tasks', denied: null } };
            },
        },
    };
    // A node that keeps the conversation: `server` is a function that answers a read.
    if (server) {
        window.axios.get = async (url, options) => { gets.push({ url, options: JSON.parse(JSON.stringify(options || {})) }); return { data: server(options?.params || {}) }; };
        window.axios.delete = async url => { deletes.push(url); return { data: { id: null, rev: null, changed: false, summary: null, turns: [] } }; };
    }
    if (speech) {
        window.SpeechRecognition = class { start() { window.started = this; } stop() { window.stopped = true; } };
    }
    const document = {
        title,
        documentElement: { lang: 'en-GB', ...(device ? { dataset: { device } } : {}) },
        querySelectorAll: () => [],
        addEventListener: (name, fn) => { (listeners[name] ??= []).push(fn); },
        querySelector: sel => (sel === 'main' ? {
            cloneNode: () => ({
                textContent: mainText,
                querySelectorAll: s => { removedSelectors.push(s); return [{ remove() {} }]; },
            }),
        } : null),
    };
    // Timers are caught, so a test runs the next poll by hand and no real timer is left behind.
    const setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
    const clearTimeout = n => { if (timers[n - 1]) timers[n - 1].fn = null; };
    const context = vm.createContext({ window, document, console, ...(server ? { setTimeout, clearTimeout } : {}) });
    const mod = new vm.SourceTextModule(source, { context, identifier: 'useAssistant.js' });
    await mod.link(spec => {
        if (spec === '../lib/pollBackoff.js') return new vm.SourceTextModule(backoffSource, { context, identifier: 'pollBackoff.js' });
        const values = spec === '../lib/say.js' ? Say : Vue;
        assert.ok(values === Say || spec === 'vue', 'the composable imports nothing but vue, the poll pace and the catalogue call');
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    const navigate = to => { window.location.pathname = to; (listeners['inertia:navigate'] || []).forEach(fn => fn()); };
    const saved = () => JSON.parse(store.get(STORE) ?? 'null');

    const settle = async () => { for (let i = 0; i < 8; i++) await new Promise(r => setImmediate(r)); };

    return { api: mod.namespace.useAssistant(), window, posts, gets, deletes, timers, settle, navigate, saved, removedSelectors, store };
}

const line = n => ({ id: 'm' + n, role: n % 2 ? 'assistant' : 'user', text: 'line ' + n, at: '2026-01-01T00:00:00.000Z' });

test('the drawer opens, closes and toggles', async () => {
    const { api } = await fixture();
    assert.equal(api.isOpen.value, false);
    api.open();
    assert.equal(api.isOpen.value, true);
    api.toggle();
    assert.equal(api.isOpen.value, false);
    api.toggle();
    assert.equal(api.isOpen.value, true);
    api.close();
    assert.equal(api.isOpen.value, false);
    assert.equal(api.listening.value, false, 'closing also stops the microphone');
});

test('one turn posts to the node and fills the reply into the waiting line', async () => {
    const { api, posts } = await fixture({ reply: { text: 'Added milk.', mode: 'router', tool: 'tasks', denied: null } });
    const turn = api.send('  add milk  ', { path: '/workspace/tasks' });
    assert.equal(api.thread.value.length, 2, 'the words and a waiting line show at once');
    assert.equal(api.thread.value[1].pending, true);
    await turn;

    assert.equal(posts.length, 1);
    assert.equal(posts[0].url, '/node/assistant/chat');
    assert.equal(posts[0].body.message, 'add milk', 'the message is trimmed');
    assert.deepEqual(posts[0].body.history, [], 'the first turn carries no history');
    const [mine, theirs] = api.thread.value;
    assert.equal(mine.role, 'user');
    assert.equal(mine.text, 'add milk');
    assert.deepEqual(mine.context, { path: '/workspace/tasks' });
    assert.equal(theirs.role, 'assistant');
    assert.equal(theirs.text, 'Added milk.');
    assert.equal(theirs.mode, 'router');
    assert.equal(theirs.tool, 'tasks');
    assert.equal(theirs.pending, false);
    assert.notEqual(mine.id, theirs.id);
});

test('an empty message sends nothing', async () => {
    const { api, posts } = await fixture();
    await api.send('   ');
    await api.send(null);
    assert.equal(posts.length, 0);
    assert.equal(api.thread.value.length, 0);
});

test('the history holds the last 12 finished lines as role and text only', async () => {
    const { api, posts } = await fixture({ stored: Array.from({ length: 20 }, (_, i) => line(i)) });
    await api.send('next');
    const { history } = posts[0].body;
    assert.equal(history.length, 12);
    assert.deepEqual(history[0], { role: 'user', text: 'line 8' });
    assert.deepEqual(history[11], { role: 'assistant', text: 'line 19' });
    assert.ok(history.every(h => Object.keys(h).join() === 'role,text'), 'ids, times and context stay in the browser');
});

test('the thread cap is 60: a longer stored thread loads its last 60 and saves no more than 60', async () => {
    const { api, saved } = await fixture({ stored: Array.from({ length: 70 }, (_, i) => line(i)) });
    assert.equal(api.thread.value.length, 60);
    assert.equal(api.thread.value[0].text, 'line 10', 'the oldest lines are dropped');
    assert.equal(api.thread.value[59].text, 'line 69');

    await api.send('one more');
    await Vue.nextTick();
    const kept = saved();
    assert.equal(kept.length, 60, 'the saved thread never grows past 60');
    assert.equal(kept[59].text, 'Done.');
    assert.equal(kept[58].text, 'one more');
    assert.equal(kept[0].text, 'line 12');
});

test('a broken or wrong stored thread starts empty, and clear empties the saved thread', async () => {
    assert.equal((await fixture({ stored: '{not json' })).api.thread.value.length, 0);
    assert.equal((await fixture({ stored: { a: 1 } })).api.thread.value.length, 0);

    const { api, saved } = await fixture({ stored: [line(0), line(1)] });
    assert.equal(api.thread.value.length, 2);
    api.clear();
    await Vue.nextTick();
    assert.deepEqual(saved(), []);
});

test('the screen payload is path, title, text and trail, each within its limit', async () => {
    const { api, posts, navigate, removedSelectors } = await fixture({
        path: '/node', title: 'T'.repeat(300), mainText: '  Buy   milk\n today ' + 'x'.repeat(3000),
    });
    for (const p of ['/a', '/b', '/c', '/d', '/e', '/f', '/workspace/tasks']) navigate(p);
    navigate('/workspace/tasks');
    await api.send('add milk');

    const { screen } = posts[0].body;
    assert.deepEqual(Object.keys(screen).sort(), ['item', 'path', 'text', 'title', 'trail']);
    assert.equal(screen.item, null, 'no item is marked on this page');
    assert.equal(screen.path, '/workspace/tasks');
    assert.equal(screen.title.length, 200);
    assert.equal(screen.text.length, 1500);
    assert.ok(screen.text.startsWith('Buy milk today'), 'white space is collapsed and trimmed');
    assert.deepEqual(screen.trail, ['/b', '/c', '/d', '/e', '/f'], 'the trail is the pages before this one, six at most with it');
    // Controls, the drawer itself and the assistant card are cut out of the text that is sent.
    for (const part of ['button', 'input', 'textarea', '[data-assistant-drawer]', '[data-jarvis-card]']) {
        assert.ok(removedSelectors[0].includes(part), part + ' is removed from the screen text');
    }
    assert.ok(!('trail' in JSON.parse(JSON.stringify(api.thread.value[0]))), 'the trail is not kept in the thread');
});

test('the screen payload fits what the node accepts', async () => {
    const php = await readFile(new URL('../../app/Http/Controllers/Node/AssistantChatController.php', import.meta.url), 'utf8');
    for (const key of ['screen.path', 'screen.title', 'screen.text', 'screen.trail']) {
        assert.ok(php.includes(`'${key}'`), key + ' is validated by the node');
    }
    assert.match(php, /'screen\.title' => \['nullable', 'string', 'max:200'\]/);
    assert.match(php, /'screen\.trail' => \['nullable', 'array', 'max:8'\]/);
    assert.match(php, /'history' => \['nullable', 'array', 'max:40'\]/);
    const textMax = Number(php.match(/'screen\.text' => \['nullable', 'string', 'max:(\d+)'\]/)[1]);
    assert.ok(textMax >= 1500, 'the node accepts the longest text the drawer sends');
});

test('a shared picture rides beside the screen with its consent mark, and the thread never holds it', async () => {
    const { api, posts, saved } = await fixture({ reply: { text: 'I see a list.', mode: 'model', tool: null, denied: null, picture: { seen: true, kept: null, keep_problem: null } } });
    await api.send('look at my screen', { path: '/workspace/tasks' }, { data: 'data:image/jpeg;base64,AAAA', type: 'image/jpeg', width: 4, height: 4, quality: 0.8, source: 'page', keep: false });
    await Vue.nextTick();

    assert.deepEqual(posts[0].body.picture, { data: 'data:image/jpeg;base64,AAAA', type: 'image/jpeg', consent: true, keep: false });
    assert.deepEqual(Object.keys(posts[0].body.screen).sort(), ['item', 'path', 'text', 'title', 'trail'], 'the picture is not part of the screen text');
    assert.equal(api.thread.value[0].pictured, true);
    assert.deepEqual(JSON.parse(JSON.stringify(api.thread.value[1].picture)), { seen: true, kept: null, keep_problem: null });
    assert.ok(!JSON.stringify(saved()).includes('base64'), 'the picture is not kept in the browser');

    // A turn with no picture sends no picture key at all.
    await api.send('add milk');
    assert.ok(!('picture' in posts[1].body));
    assert.equal(api.thread.value[2].pictured, undefined);
});

test('a failed call writes the failure line and keeps the words the person sent', async () => {
    const { api, posts, saved } = await fixture({ fail: true });
    await api.send('what is on today?');
    await Vue.nextTick();

    assert.equal(posts.length, 1);
    assert.equal(api.thread.value.length, 2);
    assert.equal(api.thread.value[0].text, 'what is on today?');
    assert.equal(api.thread.value[1].text, FAILURE);
    assert.equal(api.thread.value[1].pending, false);
    assert.equal(api.thread.value[1].tool, undefined);
    assert.equal(saved()[1].text, FAILURE, 'the failure line is saved with the thread');
});

test('suggestions follow the page, and the first matching prefix wins', async () => {
    const { api } = await fixture();
    assert.deepEqual(Array.from(api.suggestionsFor('/workspace/tasks')), ['Add a task for tomorrow', 'What is overdue?']);
    assert.deepEqual(Array.from(api.suggestionsFor('/node/data')), ['What may the assistant read here?', 'Who can see my calendar?']);
    assert.deepEqual(Array.from(api.suggestionsFor('/node/assistant/tools')), ['What does this box host?']);
    assert.deepEqual(Array.from(api.suggestionsFor('/workspace/ads')), ['How are my ads doing?', 'Stop my ad']);
    assert.deepEqual(Array.from(api.suggestionsFor('/nodes')), ['What can you do on this page?', 'What may you read for me?']);
});

test('suggestions and the failure line are read from the catalogue in the language of the reader', async () => {
    const { api } = await fixture({ fail: true });
    Say.setTranslator((key) => `[${key}]`);
    try {
        for (const path of ['/workspace/tasks', '/node/data', '/nodes']) {
            for (const words of api.suggestionsFor(path)) assert.match(words, /^\[c_pagewords\.ask_\w+\]$/, `${path}: ${words}`);
        }
    } finally {
        Say.setTranslator(null);
    }
});

test('speech is offered only when the browser has it, and it starts once', async () => {
    const none = await fixture();
    assert.equal(none.api.speechSupported.value, false);
    assert.equal(none.api.startListening(() => {}), false);

    const { api, window } = await fixture({ speech: true });
    assert.equal(api.speechSupported.value, true);
    const heard = [];
    assert.equal(api.startListening(t => heard.push(t)), true);
    assert.equal(api.listening.value, true);
    assert.equal(window.started.lang, 'en-GB', 'the page language is used');
    assert.equal(api.startListening(() => {}), false, 'a second start while listening does nothing');
    window.started.onresult({ results: [[{ transcript: 'add' }], [{ transcript: 'milk' }]] });
    assert.deepEqual(heard, ['add milk']);
    api.stopListening();
    assert.equal(api.listening.value, false);
    assert.equal(window.stopped, true);
});

/* ---- One conversation on the node (W-0588) ---- */

const turn = (id, role, text, extra = {}) => ({ id, role, text, at: '2026-12-22T10:00:0' + id.slice(-1) + '+00:00', channel: 'typed', device_id: 'b-1', device_kind: 'desktop', mode: null, tool: null, denied: null, ...extra });

test('the drawer loads the conversation from the node when it opens, and the browser copy is only a cache', async () => {
    const serverTurns = [turn('t1', 'user', 'what is on today?'), turn('t2', 'assistant', 'Two events.'), turn('t3', 'user', 'and tomorrow?', { channel: 'spoken', device_kind: 'voice' })];
    const { api, gets, settle, saved, store } = await fixture({
        stored: [line(0), line(1)], meta: { owner: 'u1', id: 'c1', rev: '1.1' },
        server: () => ({ id: 'c1', rev: '3.3', changed: true, summary: null, turns: serverTurns }),
    });
    api.attach('u1');
    assert.equal(api.thread.value.length, 2, 'the cached thread of the same person shows first');
    assert.equal(gets.length, 0, 'nothing is read while the drawer is closed');

    api.open();
    await settle();
    assert.equal(gets.length, 1);
    assert.equal(gets[0].url, '/assistant-conversation');
    assert.deepEqual(gets[0].options.params, { rev: '1.1' }, 'the change mark the browser holds goes with the read');
    assert.ok(gets[0].options.timeout > 0, 'a slow node is given up on');
    assert.deepEqual(Array.from(api.thread.value, m => m.text), ['what is on today?', 'Two events.', 'and tomorrow?'], 'the node thread replaces the cache');
    assert.equal(api.thread.value[2].channel, 'spoken');
    assert.equal(api.thread.value[2].device_kind, 'voice');
    await Vue.nextTick();
    assert.equal(saved().length, 3, 'the cache follows the node');
    assert.deepEqual(JSON.parse(store.get(META)), { owner: 'u1', id: 'c1', rev: '3.3' });
});

test('the poll runs only while the drawer is open, and it waits longer when nothing changes', async () => {
    let n = 0;
    const { api, gets, timers, settle } = await fixture({
        server: params => (++n === 1 ? { id: 'c1', rev: '2.2', changed: true, summary: null, turns: [turn('t1', 'user', 'hello'), turn('t2', 'assistant', 'Hi.')] } : { id: 'c1', rev: '2.2', changed: params.rev !== '2.2' }),
    });
    api.attach('u1');
    api.open();
    await settle();
    assert.equal(timers.length, 1, 'one next read is set');
    assert.equal(timers[0].ms, 4000, 'a read that brought turns keeps the normal pace');

    await timers[0].fn();
    await settle();
    assert.equal(gets.length, 2);
    assert.deepEqual(gets[1].options.params, { rev: '2.2' });
    assert.equal(api.thread.value.length, 2, 'an unchanged answer leaves the thread alone');
    assert.equal(timers.length, 2);
    assert.ok(timers[1].ms > 4000, 'an unchanged answer makes the next wait longer');

    api.close();
    await settle();
    assert.equal(timers[1].fn, null, 'closing the drawer stops the poll');
    assert.equal(gets.length, 2, 'a closed drawer reads nothing');
});

test('a turn carries its channel and device, and takes the ids the node stored it under', async () => {
    const { api, posts, settle } = await fixture({
        device: 'phone', speech: true,
        reply: { text: 'Added.', mode: 'router', tool: 'tasks', denied: null, conversation: { id: 'c1', said: 's-1', answer: 's-2' } },
        server: () => ({ id: 'c1', rev: '2.2', changed: true, summary: null, turns: [turn('s-1', 'user', 'add milk'), turn('s-2', 'assistant', 'Added.')] }),
    });
    api.attach('u1');
    await api.send('add milk', { path: '/workspace/tasks' });
    assert.equal(posts[0].body.channel, 'typed');
    assert.equal(posts[0].body.device.kind, 'phone');
    assert.match(posts[0].body.device.id, /^[A-Za-z0-9:_-]{1,64}$/, 'the device id fits what the node accepts');
    assert.deepEqual(Array.from(api.thread.value, m => m.id), ['s-1', 's-2']);

    // The same lines come back from the node. What only this browser knows about a line stays on it.
    api.open();
    await settle();
    assert.equal(api.thread.value.length, 2, 'the node lines match the lines already shown');
    assert.deepEqual(JSON.parse(JSON.stringify(api.thread.value[0].context)), { path: '/workspace/tasks' });
});

test('words from the microphone are sent as a spoken turn', async () => {
    const { api, posts, window } = await fixture({ speech: true });
    api.startListening(() => {});
    window.started.onresult({ results: [[{ transcript: 'what is' }], [{ transcript: 'on today' }]] });
    await api.send('what is on today');
    assert.equal(posts[0].body.channel, 'spoken');
    await api.send('what is on today');
    assert.equal(posts[1].body.channel, 'typed', 'the next turn is typed again');
    assert.equal(posts[0].body.device.id, posts[1].body.device.id, 'one browser keeps one device id');
});

test('a cached thread of another person is dropped before it shows', async () => {
    const { api, saved } = await fixture({ stored: [line(0), line(1)], meta: { owner: 'u1', id: 'c1', rev: '1.1' } });
    api.attach('u2');
    assert.equal(api.thread.value.length, 0);
    assert.equal(api.conversation.value.id, null);
    await Vue.nextTick();
    assert.deepEqual(saved(), []);

    // A thread with no owner on record is dropped too: nobody can say whose it was.
    const legacy = await fixture({ stored: [line(0)] });
    legacy.api.attach('u1');
    assert.equal(legacy.api.thread.value.length, 0);
});

test('new conversation and delete act on the node, and the thread here follows', async () => {
    const { api, posts, deletes, saved } = await fixture({
        stored: [line(0), line(1)], meta: { owner: 'u1', id: 'c1', rev: '1.1' },
        server: () => ({ id: 'c-new', rev: '0.0', changed: false }),
    });
    api.attach('u1');
    assert.equal(await api.removeConversation(), true);
    assert.deepEqual(deletes, ['/assistant-conversation/c1']);
    assert.equal(api.thread.value.length, 0);
    assert.equal(api.conversation.value.id, null);

    assert.equal(await api.startNew(), true);
    assert.equal(posts[0].url, '/assistant-conversation/new');
    assert.equal(api.conversation.value.id, 'c-new');
    await Vue.nextTick();
    assert.deepEqual(saved(), []);
});

test('the routes the drawer calls exist on the node with their own throttle names', async () => {
    const routes = await readFile(new URL('../../routes/web.php', import.meta.url), 'utf8');
    assert.match(routes, /prefix\('assistant-conversation'\)/);
    for (const name of ['jv-ocv-read', 'jv-ocv-new', 'jv-ocv-delete']) assert.ok(routes.includes(name), name);
    const php = await readFile(new URL('../../app/Http/Controllers/Node/AssistantChatController.php', import.meta.url), 'utf8');
    assert.match(php, /'channel' => \['nullable', 'string', 'in:typed,spoken'\]/);
    assert.match(php, /'device\.id' => \['nullable', 'string', 'max:64'\]/);
});

test('W-0867: a typed guide turn keeps its token for the next turn, in memory only, and opens the guide on this screen', async () => {
    const reply = { text: 'Practice: Sign a petition. Say next to go on.', mode: 'command', tool: 'flw_guide', denied: null,
        guide: 'closed-token-1', open: '/flows/sign-petition?mode=practice', flow: 'sign-petition' };
    const { api, posts, window, store } = await fixture({ reply });
    const opened = [];
    window.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
    window.dispatchEvent = (e) => { opened.push([e.type, e.detail.href]); return true; };
    await api.send('show me how to sign a petition');
    assert.equal(posts[0].body.guide, undefined, 'the first turn has no token');
    assert.deepEqual(opened, [['assistant:open', '/flows/sign-petition?mode=practice']]);
    await api.send('next');
    assert.equal(posts[1].body.guide, 'closed-token-1', 'the next turn carries the token');
    assert.doesNotMatch(JSON.stringify([...store.values()]), /closed-token-1/, 'the token is never stored in the browser');
    // An open address of another site is never opened.
    reply.open = '//example.test/x';
    await api.send('next');
    assert.equal(opened.length, 2, 'the same local guide again, nothing else');
});

test('W-0867: an answer that is not a guide ends the token', async () => {
    const reply = { text: 'Step', mode: 'command', tool: 'flw_guide', denied: null, guide: 'closed-token-2' };
    const { api, posts } = await fixture({ reply });
    await api.send('start the hearing guide');
    reply.tool = 'tasks';
    delete reply.guide;
    await api.send('stop');
    await api.send('add milk');
    assert.equal(posts[1].body.guide, 'closed-token-2');
    assert.equal(posts[2].body.guide, undefined, 'a turn the guide did not answer ends the token');
});

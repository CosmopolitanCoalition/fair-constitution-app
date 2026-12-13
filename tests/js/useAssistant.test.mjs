// node --experimental-vm-modules --test tests/js/useAssistant.test.mjs
//
// THE ASSISTANT DRAWER STATE (composables/useAssistant.js). Behavioural pins with the browser,
// storage and axios faked: the drawer opens and closes, one turn posts to the node and fills the
// reply, the stored thread holds 60 lines at most, the screen payload has a fixed shape, and a
// failed call writes the failure line into the thread.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';

const source = await readFile(new URL('../../resources/js/composables/useAssistant.js', import.meta.url), 'utf8');
const STORE = 'cga.assistant.thread';
const FAILURE = 'The node did not answer. Check your connection and try again.';

/* Loads a fresh copy of the module in its own context, so each test starts with its own thread. */
async function fixture({ stored = null, path = '/workspace/tasks', title = 'Tasks', mainText = '  Buy   milk\n today ', reply = null, fail = false, speech = false } = {}) {
    const store = new Map(stored === null ? [] : [[STORE, typeof stored === 'string' ? stored : JSON.stringify(stored)]]);
    const posts = [];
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
                return { data: reply ?? { text: 'Done.', mode: 'router', tool: 'tasks', denied: null } };
            },
        },
    };
    if (speech) {
        window.SpeechRecognition = class { start() { window.started = this; } stop() { window.stopped = true; } };
    }
    const document = {
        title,
        documentElement: { lang: 'en-GB' },
        querySelectorAll: () => [],
        addEventListener: (name, fn) => { (listeners[name] ??= []).push(fn); },
        querySelector: sel => (sel === 'main' ? {
            cloneNode: () => ({
                textContent: mainText,
                querySelectorAll: s => { removedSelectors.push(s); return [{ remove() {} }]; },
            }),
        } : null),
    };
    const context = vm.createContext({ window, document, console });
    const mod = new vm.SourceTextModule(source, { context, identifier: 'useAssistant.js' });
    await mod.link(spec => {
        assert.equal(spec, 'vue', 'the composable imports nothing but vue');
        return new vm.SyntheticModule(Object.keys(Vue), function () {
            for (const [k, v] of Object.entries(Vue)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    const navigate = to => { window.location.pathname = to; (listeners['inertia:navigate'] || []).forEach(fn => fn()); };
    const saved = () => JSON.parse(store.get(STORE) ?? 'null');

    return { api: mod.namespace.useAssistant(), window, posts, navigate, saved, removedSelectors, store };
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
    assert.deepEqual(Array.from(api.suggestionsFor('/node/assistant/tools')), ['What does this node host?']);
    assert.deepEqual(Array.from(api.suggestionsFor('/nodes')), ['What can you do on this page?', 'What may you read for me?']);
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

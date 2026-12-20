// node --experimental-vm-modules --test tests/js/drawerPageVoice.test.mjs
//
// Work row W-1027: the assistant drawer on a phone and a desktop runs the voice commands of the page in front.
//
// One command runs through the drawer (composables/useAssistant.js) at a phone width and at a desktop
// width. The page in front is a fake of the few DOM calls lib/pageVoice.js reads, and the shell's own
// reader (startPageVoice) runs on it. The node is faked with the answer the node gives
// (tests/Feature/DrawerPageVoiceTest.php pins that answer). The pins:
//   - the turn carries the report of the page: each labelled control as a name and a kind, nothing else;
//   - the answer's page act presses, sets or focuses the control of this page, as on a box display;
//   - a control that files only gets the focus; it is pressed after its approval card is approved;
//   - a secret field takes no value; a page that shows a ballot sends no text and is sealed;
//   - the drawer passes the device analyzer at every width (no fault of any class).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { analyze } from './lib/civicDevices.mjs';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { detectDeviceMode } = await import('../../resources/js/lib/deviceMode.js');
const { startPageVoice, VOICE_SLOT } = await import('../../resources/js/lib/pageVoice.js');

const PATH = '/legislature/bills/1';

/** A fake element of the page: a tag, its attributes and its words. */
function el(tag, attrs = {}, text = '', { label = null } = {}) {
    return {
        tagName: tag.toUpperCase(), textContent: text, attrs, value: '',
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        closest: (sel) => (sel === 'label' ? (label ? { textContent: label } : null) : null),
        labels: label ? [{ textContent: label }] : undefined,
        clicked: 0, focused: 0, events: [],
        click() { this.clicked++; }, focus() { this.focused++; }, scrollIntoView() {},
        dispatchEvent(e) { this.events.push(e.type); },
    };
}

/* The browser: one window for the shell and the drawer. The node answers each post with the next answer. */
const listeners = {};
const posts = [];
let answers = [];
const store = new Map();
class FakeEvent { constructor(type) { this.type = type; } }
class FakeCustomEvent { constructor(type, init) { this.type = type; this.detail = init?.detail; } }
const win = {
    location: { pathname: PATH },
    localStorage: { getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => { store.set(k, String(v)); } },
    addEventListener: (n, fn) => { (listeners[n] ??= []).push(fn); },
    removeEventListener: (n, fn) => { listeners[n] = (listeners[n] || []).filter((f) => f !== fn); },
    dispatchEvent: (e) => { (listeners[e.type] || []).forEach((fn) => fn(e)); return true; },
    CustomEvent: FakeCustomEvent, Event: FakeEvent,
    axios: { post: async (url, body) => { posts.push({ url, body: JSON.parse(JSON.stringify(body)) }); return { data: answers.shift() }; } },
};
let mainText = 'Bill 12 Clean water';
let sealedPart = false;
const doc = {
    title: 'Bill 12',
    documentElement: { lang: 'en', dataset: {} },
    addEventListener: () => {},
    querySelectorAll: () => [],
    getElementById: () => null,
    querySelector: (sel) => (sel === 'main' ? { cloneNode: () => ({ textContent: mainText, querySelectorAll: () => [] }) } : null),
};
globalThis.window = win;
globalThis.document = doc;
const { useAssistant } = await import('../../resources/js/composables/useAssistant.js');

/* The page in front: a button, a field, a secret field and a control that files. */
const comment = el('button', { type: 'button' }, 'Add a comment');
const field = el('textarea', {}, '', { label: 'Comment' });
const secret = el('input', { type: 'password', name: 'access_key' }, '', { label: 'Access key' });
const endorse = el('button', { type: 'button', class: 'btn btn--primary' }, 'Endorse this bill');
const controls = [comment, field, secret, endorse];
const root = { querySelectorAll: () => controls, querySelector: (sel) => (sel === '[data-voice-sealed]' && sealedPart ? {} : null) };
const stop = startPageVoice({ win, doc, root: () => root, path: () => win.location.pathname });

const act = (o) => JSON.stringify({ path: PATH, ...o });

for (const [device, facts] of [['phone', { width: 390, coarse: true, fine: false }], ['desktop', { width: 1440, coarse: false, fine: true, hover: true }]]) {
    test(`a page command runs through the drawer at a ${device} width`, async () => {
        assert.equal(detectDeviceMode(facts), device);
        doc.documentElement.dataset.device = detectDeviceMode(facts);
        controls.forEach((c) => { c.clicked = 0; c.focused = 0; c.value = ''; });
        posts.length = 0;
        const api = useAssistant();

        // The node pressed the button of this page by its name.
        answers = [{ text: 'Done.', mode: 'command', tool: null, denied: null, page_act: act({ verb: 'press', name: 'add a comment', kind: 'button' }) }];
        await api.send('press add a comment', { path: PATH });
        const body = posts[0].body;
        assert.equal(body.device.kind, device, 'the turn says which device it came from');
        assert.deepEqual(body.screen.voice, { sealed: false, controls: [
            { n: 'add a comment', k: 'button' }, { n: 'comment', k: 'field' }, { n: 'access key', k: 'secret' }, { n: 'endorse this bill', k: 'act' },
        ] }, 'each labelled control as a name and a kind, no value of any field');
        assert.equal(comment.clicked, 1, 'the control of the page is pressed');

        // A field is set; a secret field takes no value, whatever the node sent.
        answers = [{ text: 'Done.', mode: 'command', tool: null, denied: null, page_act: act({ verb: 'set', name: 'comment', kind: 'field', value: 'I support Section 2' }) }];
        await api.send('set comment to I support Section 2', { path: PATH });
        assert.equal(field.value, 'I support Section 2');
        assert.deepEqual(field.events.slice(-2), ['input', 'change'], 'the page hears the new value');
        answers = [{ text: 'Done.', mode: 'command', tool: null, denied: null, page_act: act({ verb: 'set', name: 'access key', kind: 'secret', value: 'abc' }) }];
        await api.send('set access key to abc', { path: PATH });
        assert.equal(secret.value, '', 'a secret field takes no value');

        // A control that files: the answer gives the focus and the card. Nothing is pressed before the yes.
        answers = [{ text: 'Endorse this bill files something.', mode: 'command', tool: null, denied: 'approval-pending',
            approval: { id: 'card-' + device, title: 'Press this control on the page: endorse this bill', detail: null, risk: 'normal', expires_at: 'x' },
            page_act: act({ verb: 'focus', name: 'endorse this bill', kind: 'act' }) }];
        await api.send('press endorse this bill', { path: PATH });
        assert.equal(endorse.clicked, 0, 'not pressed on the words alone');
        assert.equal(endorse.focused, 1, 'the focus went to it');
        const line = api.thread.value[api.thread.value.length - 1];
        assert.equal(line.approval.id, 'card-' + device, 'the drawer shows the card');
        // The press the node sends without the approval mark is refused by the page too.
        win.dispatchEvent(new FakeCustomEvent('jarvis:act', { detail: { act: 'page', arg: act({ verb: 'press', name: 'endorse this bill', kind: 'act' }) } }));
        assert.equal(endorse.clicked, 0);
        // The person approves the card in the drawer. The node sends the press with the mark. It runs once.
        answers = [{ ran: null, page_act: act({ verb: 'press', name: 'endorse this bill', ok: true }) }];
        await api.decide(line, true);
        assert.equal(posts[posts.length - 1].url, '/workspace/overlay/decide');
        assert.equal(endorse.clicked, 1, 'pressed after the yes');
        await api.decide(line, true);
        assert.equal(endorse.clicked, 1, 'a decided card is not decided again');
        api.thread.value = [];
    });
}

test('a page that shows a ballot sends no text and is sealed', async () => {
    sealedPart = true;
    mainText = 'Ann Lee 1 Omar Diaz 2';
    posts.length = 0;
    answers = [{ text: 'This page shows a ballot.', mode: 'command', tool: null, denied: null }];
    await useAssistant().send('what can I say here', { path: PATH });
    assert.equal(posts[0].body.screen.text, '', 'no word of the ballot page leaves it');
    assert.equal(posts[0].body.screen.voice.sealed, true);
    sealedPart = false;
    mainText = 'Bill 12 Clean water';
});

test('the drawer passes the device analyzer, and the shell keeps the reader the drawer reads', () => {
    const rel = 'resources/js/Components/Node/AssistantDrawer.vue';
    const result = analyze(new Map([[rel, readFileSync(new URL('../../' + rel, import.meta.url), 'utf8')]]));
    assert.deepEqual(result.faults.map((f) => `${f.cls}/${f.kind}:${f.line}`), [], 'no fault of any class at any width');
    assert.equal(typeof win[VOICE_SLOT], 'function');
    const composable = readFileSync(new URL('../../resources/js/composables/useAssistant.js', import.meta.url), 'utf8');
    assert.match(composable, /window\.__cgaPageVoice/, 'the drawer reads the slot the shell keeps (VOICE_SLOT)');
    assert.equal(VOICE_SLOT, '__cgaPageVoice');
    stop();
});

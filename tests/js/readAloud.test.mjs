// node --experimental-vm-modules --test tests/js/readAloud.test.mjs
//
// W-0524: the assistant drawer reads a reply aloud on request (lib/readAloud.js).
//   - the text is made plain, and a long reply is cut at a sentence end before the limit;
//   - the box's own voice reads first: the drawer posts to /node/assistant/speak with the language;
//   - a language the box has no voice for (409) and a box with no speech service (503) fall back to
//     the browser's own voice;
//   - the drawer has one read-aloud button on each finished reply, and a second press stops it;
//   - the microphone button shows only where the browser has speech to text, so typing stays.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const noop = () => {};

/* The browser around sound.js: fetch, Audio and the browser's speech, all recorded. */
const posted = [];
const played = [];
const browserSaid = [];
let answer = () => ({ status: 200 });
globalThis.document = { cookie: '', querySelector: () => null };
globalThis.fetch = async (url, opts) => {
    const body = JSON.parse(opts.body);
    posted.push({ url, body });
    const a = answer(body);
    return { ok: a.status >= 200 && a.status < 300, status: a.status, json: async () => a.json || {}, blob: async () => ({ wav: body.text }) };
};
globalThis.URL.createObjectURL = (blob) => 'blob:' + blob.wav;
globalThis.URL.revokeObjectURL = noop;
globalThis.Audio = class {
    constructor(url) { this.url = url; }
    play() { played.push(this.url); return Promise.resolve(); }
    pause() {}
};
globalThis.speechSynthesis = { speak: (u) => browserSaid.push({ text: u.text, lang: u.lang }), cancel: noop };
globalThis.SpeechSynthesisUtterance = class { constructor(text) { this.text = text; } };

const { readAloud, speakableText, SPEAK_URL, SPEAK_MAX } = await import('../../resources/js/lib/readAloud.js');
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

test('the text is plain and a long reply is cut at a sentence end', () => {
    assert.equal(speakableText('  One  line.\n\nTwo lines. '), 'One line. Two lines.');
    assert.equal(speakableText(''), '');
    const long = 'A short sentence here. '.repeat(200);
    const cut = speakableText(long);
    assert.ok(cut.length <= SPEAK_MAX);
    assert.ok(cut.endsWith('.'), 'cut at a sentence end');
    assert.equal(SPEAK_MAX, 2000, 'the same limit as AssistantChatController::SPEAK_MAX');
});

test('the box voice reads first, with the language of the screens', async () => {
    posted.length = 0; played.length = 0;
    const states = [];
    await readAloud('You have two tasks.', { lang: 'en-GB', onState: (s) => states.push(s) });
    assert.deepEqual(posted.map((p) => [p.url, p.body.text, p.body.lang]), [[SPEAK_URL, 'You have two tasks.', 'en']]);
    assert.deepEqual(played, ['blob:You have two tasks.']);
    assert.equal(SPEAK_URL, '/node/assistant/speak');
});

test('no box voice for the language: the browser voice reads', async () => {
    posted.length = 0; browserSaid.length = 0;
    answer = (b) => (b.lang === 'de' ? { status: 409, json: { no_voice: true, message: 'No German voice.' } } : { status: 200 });
    await readAloud('Guten Tag.', { lang: 'de' });
    await wait(100);
    assert.deepEqual(browserSaid, [{ text: 'Guten Tag.', lang: 'de' }]);
});

test('a box with no speech service: the browser voice reads', async () => {
    browserSaid.length = 0;
    answer = () => ({ status: 503 });
    await readAloud('Hello.', { lang: 'en' });
    await wait(100);
    assert.deepEqual(browserSaid, [{ text: 'Hello.', lang: 'en' }]);
});

test('the drawer has a read-aloud button on each finished reply and typing stays without speech', () => {
    const drawer = read('resources/js/Components/Node/AssistantDrawer.vue');
    assert.match(drawer, /import \{ readAloud, stopReading \} from '@\/lib\/readAloud\.js'/);
    assert.match(drawer, /v-if="m\.role === 'assistant' && !m\.pending && m\.text"[^>]*@click="aloud\(m\)"/);
    assert.match(drawer, /if \(reading\.value === m\.id\) \{ stopReading\(\);/, 'a second press stops the reading');
    assert.match(drawer, /v-if="speechSupported"/, 'the microphone shows only where the browser hears');
    assert.match(drawer, /<textarea id="assistant-input"/, 'the person can always type');
    const en = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    assert.equal(en.asd_aloud, 'Read aloud');
    assert.equal(en.asd_aloud_stop, 'Stop reading');
});

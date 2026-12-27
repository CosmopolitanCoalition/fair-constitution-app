// node --experimental-vm-modules --test tests/js/firstStartBoxVoiceLanguage.test.mjs
//
// W-0839: the box's own voice speaks the language the person chose in the first start.
//   - speak() sends the language of the screens to the speak address; the box answers a WAV in the
//     voice of that language (LanguageVoices on the server) and the page plays it;
//   - a language the box has no voice for (409, no_voice): the page is told once with the plain line,
//     the browser's own voice reads in that language, and the box is not asked again for it;
//   - English and every other language keep the box voice after that;
//   - the language step says in plain words when the box has no voice for the chosen language;
//   - the flow page shows the plain line under the caption when the box answers it has no voice.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const CAT = englishCatalogue();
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
    return {
        ok: a.status >= 200 && a.status < 300, status: a.status,
        json: async () => a.json || {}, blob: async () => ({ wav: body.text }),
    };
};
globalThis.URL.createObjectURL = (blob) => 'blob:' + blob.wav;
globalThis.URL.revokeObjectURL = noop;
globalThis.Audio = class {
    constructor(url) { this.url = url; }
    play() { played.push(this.url); return Promise.resolve(); }
};
globalThis.SpeechSynthesisUtterance = class { constructor(text) { this.text = text; } };
globalThis.speechSynthesis = { speak: (u) => browserSaid.push({ text: u.text, lang: u.lang }), cancel: noop };

const sound = await import('../../resources/js/firstStart/sound.js');
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

test('the box voice is asked in the language of the screens', async () => {
    answer = () => ({ status: 200 });
    await sound.speak('Hallo.', { lang: 'de' });
    await sound.speak('Olá.', { lang: 'pt-BR' });
    await sound.speak('你好', { lang: 'zh-Hans' });
    await sound.speak('Hello.', { lang: 'en' });
    assert.deepEqual(posted.map((p) => p.body.lang), ['de', 'pt', 'zh-Hans', 'en']);
    assert.deepEqual(played, ['blob:Hallo.', 'blob:Olá.', 'blob:你好', 'blob:Hello.'], 'each language is said by the box');
    assert.deepEqual(browserSaid, []);
    assert.equal(sound.langCode('pt_BR'), 'pt');
    assert.equal(sound.langCode(''), 'en');
});

test('a language with no box voice: the page is told once, the browser reads, the box keeps its other languages', async () => {
    posted.length = 0; played.length = 0; browserSaid.length = 0;
    const told = [];
    sound.watchNoVoice((code, message) => told.push([code, message]));
    answer = (body) => (body.lang === 'am'
        ? { status: 409, json: { no_voice: true, lang: 'am', message: 'This box has no voice for አማርኛ.' } }
        : { status: 200 });
    await sound.speak('ሰላም', { lang: 'am' });
    await wait(80);
    assert.deepEqual(told, [['am', 'This box has no voice for አማርኛ.']]);
    assert.deepEqual(browserSaid, [{ text: 'ሰላም', lang: 'am' }], 'the browser voice reads in the chosen language');
    assert.equal(sound.boxSpeaks('am'), false);

    await sound.speak('ሰላም ነው', { lang: 'am' });
    await wait(80);
    assert.equal(posted.filter((p) => p.body.lang === 'am').length, 1, 'the box is asked once for a language it has no voice for');
    assert.equal(told.length, 1, 'the line is given once');

    await sound.speak('Bonjour.', { lang: 'fr' });
    await sound.speak('Hello.', { lang: 'en' });
    assert.deepEqual(played, ['blob:Bonjour.', 'blob:Hello.'], 'the box still speaks French and English');
    assert.equal(sound.boxSpeaks('fr'), true);
    sound.watchNoVoice(null);
});

function loaderFor(fetchFn, soundStub) {
    return createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: fetchFn },
            '@/lib/csrf': { csrfFetch: fetchFn },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } }, setLocale: async () => {} },
            '@/firstStart/sound.js': soundStub,
            '@/composables/useAppearance.js': { useAppearance: () => ({ theme: { value: 'dark' }, contrast: { value: 'normal' }, scheme: { value: 'standard' }, textSize: { value: 'normal' }, set: async () => {} }) },
            '@/lib/passkeys': { addPasskey: async () => {}, deviceLockAvailable: async () => false, passkeysSupported: () => false },
            '@/Components/Reach/ReachCheckStep.vue': { default: { render: () => null } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), scrollTo: noop,
                location: { pathname: '/first-start', origin: 'http://box.test', assign: noop } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {}, lang: 'en', dir: 'ltr' }, getElementById: () => null,
                visibilityState: 'visible', addEventListener: noop, removeEventListener: noop },
            localStorage: { getItem: () => null, setItem: noop }, sessionStorage: { getItem: () => null, setItem: noop, removeItem: noop },
            navigator: { language: 'en', languages: ['en'] }, Intl, fetch: fetchFn,
        },
    });
}

async function languageStep(current, boxVoices) {
    const loader = loaderFor(async () => ({ ok: true, json: async () => ({}) }), {});
    const Language = await loader.load('resources/js/Pages/FirstStart/steps/Language.vue');
    const flow = {
        mine: { locale: current }, confirm: noop, blip: noop, answer: async () => ({}),
        data: async () => ({ locales: [{ code: 'en', name: 'English' }, { code: 'fr', name: 'Français' }, { code: 'am', name: 'አማርኛ' }], current, box_voices: boxVoices }),
    };
    const m = mount(Language, { flow });
    await settle(8);
    return m;
}

test('the language step says in plain words when the box has no voice for the chosen language', async () => {
    const none = await languageStep('am', ['en', 'fr']);
    const line = none.find((n) => n.props['data-no-box-voice'] !== undefined);
    assert.equal(line.length, 1);
    const words = CAT['c_firststart.no_box_voice'].replaceAll('{language}', 'አማርኛ');
    assert.ok(none.text().includes(words), none.text());

    const fr = await languageStep('fr', ['en', 'fr']);
    assert.equal(fr.find((n) => n.props['data-no-box-voice'] !== undefined).length, 0, 'French has a box voice: no line');
    const en = await languageStep('en', ['en', 'fr']);
    assert.equal(en.find((n) => n.props['data-no-box-voice'] !== undefined).length, 0);
});

test('the flow page shows the plain line under the caption when the box has no voice', async () => {
    const DEF = JSON.parse(read('resources/flows/first-start.json'));
    let tell = null;
    const soundStub = {
        watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, chime: noop, ambientStart: noop, speechComing: () => false, ambientStop: noop,
        hear: noop, speak: async () => {}, unlocked: () => false, watchNoVoice: (fn) => { tell = fn; },
    };
    const run = { id: 'run-1', flow: 'first-start', version: 1, mode: 'real', subject: '', variant: 'box', signed_in: false,
        at: 'language', answers: {}, acts: {}, pass: 1, finished: false, path: [] };
    const fetchFn = async () => ({ ok: true, status: 200, json: async () => ({ ...run, locales: [], current: 'en' }) });
    const loader = loaderFor(fetchFn, soundStub);
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url))) {
        screens['../FirstStart/steps/' + f] = { default: await loader.load('resources/js/Pages/FirstStart/steps/' + f) };
    }
    loader.context.__glob = (pattern) => (pattern.startsWith('../FirstStart/') ? screens : {});
    const Page = await loader.load('resources/js/Pages/Flows/Run.vue');
    const m = mount(Page, { definition: DEF, run, signed_in: false, box_name: 'Sample box' });
    await settle(10);
    assert.equal(typeof tell, 'function', 'the page listens for a language with no box voice');
    assert.equal(m.find((n) => n.props['data-no-box-voice'] !== undefined).length, 0);
    tell('am', 'This box has no voice for አማርኛ.');
    await settle(4);
    const line = m.find((n) => n.props['data-no-box-voice'] !== undefined);
    assert.equal(line.length, 1);
    // The page has one status region. That region says the line; the line on the screen is not a second one.
    assert.equal(line[0].props.role, undefined, 'the line on the screen is no live region of its own');
    await new Promise((r) => setTimeout(r, 120));
    await settle(2);
    const live = m.find((n) => n.props['data-fs-live'] !== undefined);
    assert.equal(live.length, 1, 'one live region');
    assert.equal(live[0].props.role, 'status');
    const words = (n) => (n.type === 'text' ? n.text : (n.children || []).map(words).join(''));
    assert.ok(words(live[0]).includes('This box has no voice for አማርኛ.'), 'the one live region says the line');
    assert.ok(m.text().includes('This box has no voice for አማርኛ.'));
});

/* W-1024: the sample person of a branch may pick a quiet assistant. The tour of that branch is still said. */
async function quietRun(tour) {
    const DEF = JSON.parse(read('resources/flows/first-start.json'));
    const said = [];
    const soundStub = {
        watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, chime: noop, ambientStart: noop, speechComing: () => false, ambientStop: noop,
        hear: noop, speak: async (text) => { said.push(text); }, unlocked: () => true, watchNoVoice: noop,
    };
    const run = { id: 'run-1', flow: 'first-start', version: 1, mode: 'practice', subject: '', variant: 'box', signed_in: false,
        at: 'start', answers: { assistant: { mode: 'quiet' } }, acts: {}, pass: 1, finished: false, path: [] };
    const loader = loaderFor(async () => ({ ok: true, status: 200, json: async () => ({ ...run, locales: [], current: 'en' }) }), soundStub);
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/FirstStart/steps/', import.meta.url))) {
        screens['../FirstStart/steps/' + f] = { default: await loader.load('resources/js/Pages/FirstStart/steps/' + f) };
    }
    loader.context.__glob = (pattern) => (pattern.startsWith('../FirstStart/') ? screens : {});
    const Page = await loader.load('resources/js/Pages/Flows/Run.vue');
    const m = mount(Page, { definition: DEF, run, signed_in: false, box_name: 'Sample box', ...(tour ? { tour } : {}) });
    await settle(12);
    // "Say it again" says the line of the step on screen.
    m.find((n) => String(n.props?.class || '').split(' ').includes('fs-cap-say') || n.props?.['data-tour'] === 'repeat').forEach((n) => n.props.onClick?.());
    await settle(6);
    return { said, m };
}

test('a tour says its lines in the branch of a quiet assistant too', async () => {
    const tour = { flow: 'first-start', script: { answers: {}, sealed: {} }, index: 0, of: 2, prev: null, next: 'voice-setup', walk: 'join-a-box', walk_index: 1, walk_of: 2,
        walks: [], next_stop: { flow: 'voice-setup', walk: null }, chapter: 'start', chapters: [] };
    const on = await quietRun(tour);
    assert.deepEqual(on.m.errors, []);
    assert.ok(on.said.length > 0, 'the voice says the line of the tour');
    on.m.unmount(); // the player of the tour stops with its page
});

test('a line that a newer one replaced (204) is not said, by the box or by the browser', async () => {
    posted.length = 0; played.length = 0; browserSaid.length = 0;
    answer = () => ({ status: 204 });
    await sound.speak('An old line.', { lang: 'en' });
    await wait(80);
    assert.deepEqual([posted.length, played.length, browserSaid.length], [1, 0, 0]);
    answer = () => ({ status: 200 });
    await sound.speak('The new line.', { lang: 'en' });
    assert.deepEqual(played, ['blob:The new line.'], 'the box voice stays on');
});

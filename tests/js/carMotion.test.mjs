// node --experimental-vm-modules --test tests/js/carMotion.test.mjs
//
// THE DRIVING RULE OF THE CAR LAYOUT (work row W-0925): lib/carMotion.js, Pages/Device/Car.vue,
// Pages/Personal/Texts.vue, Pages/Personal/Phone.vue, Layouts/carVoice.js, Layouts/AppShellV2.vue.
// Done-when: while moving, typing fields and message bodies are replaced by voice and read-aloud;
// parked restores them; proven with a simulated speed source.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { MOTION_DEFAULTS, motionRule, motionStep, parkedState } from '../../resources/js/lib/carMotion.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const CAT = englishCatalogue();
const en = (key, values = {}) => String(CAT['c_personal.' + key]).replace(/\{(\w+)\}/g, (_, k) => String(values[k]));

test('the rule: moving at once, parked only after the hold time, no speed changes nothing', () => {
    const rule = motionRule({ moving_mps: 2, parked_after_s: 10 });
    let s = parkedState();
    assert.equal(s.moving, false, 'with no speed known the screen is parked');
    s = motionStep(s, { mps: null, at: 0 }, rule);
    assert.equal(s.moving, false, 'a reading with no speed changes nothing');
    s = motionStep(s, { mps: 1.9, at: 0 }, rule);
    assert.equal(s.moving, false, 'below the limit is parked');
    s = motionStep(s, { mps: 2, at: 1000 }, rule);
    assert.equal(s.moving, true, 'at the limit is moving, at once');
    s = motionStep(s, { mps: 0, at: 2000 }, rule);
    assert.equal(s.moving, true, 'a stop does not park at once');
    s = motionStep(s, { mps: 0, at: 11999 }, rule);
    assert.equal(s.moving, true, 'one millisecond before the hold time ends');
    s = motionStep(s, { mps: NaN, at: 50000 }, rule);
    assert.equal(s.moving, true, 'a reading with no speed does not park');
    s = motionStep(s, { mps: 0, at: 5000 }, rule);
    s = motionStep(s, { mps: 9, at: 6000 }, rule);
    s = motionStep(s, { mps: 0, at: 7000 }, rule);
    s = motionStep(s, { mps: 0, at: 16999 }, rule);
    assert.equal(s.moving, true, 'moving again starts the hold time again');
    s = motionStep(s, { mps: 0, at: 17000 }, rule);
    assert.equal(s.moving, false, 'parked after the speed stayed low for the hold time');
    // The limits: a missing or unusable value gives the default.
    assert.deepEqual(motionRule(), { ...MOTION_DEFAULTS });
    assert.deepEqual(motionRule({ moving_mps: 'x', parked_after_s: -4 }), { ...MOTION_DEFAULTS });
    assert.deepEqual(motionRule({ moving_mps: 5, parked_after_s: 0 }), { movingMps: 5, parkedAfterS: 0 });
});

/* A window for the vm: events, a speech service that keeps what it was asked to say, no position service. */
function world() {
    const said = [];
    const win = new EventTarget();
    win.speechSynthesis = { cancel() {}, speak: (u) => said.push(u.text) };
    win.navigator = {};
    const doc = { documentElement: { lang: 'en', dataset: {} } };
    const timers = [];
    class Utterance { constructor(text) { this.text = text; } }
    return { said, win, doc, timers, globals: { window: win, document: doc, CustomEvent, Event, SpeechSynthesisUtterance: Utterance,
        setInterval: (fn) => { timers.push(fn); return timers.length; }, clearInterval: () => {} } };
}
const btn = { default: { inheritAttrs: false, props: ['variant', 'pressed', 'disabled', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, disabled: p.disabled }, slots.default?.()) } };
const field = { default: { props: ['label'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f' })]) } };
const pass = { default: { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.actions?.(), slots.default?.()]) } };
const none = { default: { render: () => null } };
const typing = (m) => m.find((n) => n.tag === 'input' || n.tag === 'textarea');
const voiceParts = (m) => m.find((n) => n.props && n.props['data-car-moving-voice'] !== undefined);
const button = (m, words) => m.find((n) => n.tag === 'button').find((n) => m.text && textIn(n).includes(words));
function textIn(n) { return n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '); }

test('the car home: moving puts the Talk button in place of the typing field, parked brings the field back', async () => {
    const w = world();
    let talks = 0;
    const thread = (await import('vue')).ref([{ id: 'a1', role: 'assistant', text: 'Ann wrote: see you at six' }]);
    const send = async (text) => { thread.value.push({ id: 'u2', role: 'user', text }, { id: 'a2', role: 'assistant', text: 'Bo wrote: call me' }); };
    w.win.addEventListener('car:talk', () => { talks++; });
    const loader = createLoader({
        stubs: {
            '@/Layouts/CarShell.vue': pass, '@/Components/Ui/Btn.vue': btn,
            '@inertiajs/vue3': { Head: none.default },
            '@/composables/useAssistant': { useAssistant: () => ({ thread, listening: { value: false }, send }) },
        },
        globals: w.globals,
    });
    const motion = await loader.load('resources/js/lib/carMotion.js', { module: true });
    const Page = await loader.load('resources/js/Pages/Device/Car.vue');
    const car = { pages: [], navigation_url: '', motion: { source: 'simulated', moving_mps: 2, parked_after_s: 10 } };
    motion.startCarMotion({ car: true, ...car.motion });
    const m = mount(Page, { car, on_car_screen: true, glance: null });
    await settle(3);
    assert.deepEqual(m.errors, []);
    assert.equal(typing(m).length, 1, 'parked: the typing field is shown');
    assert.ok(m.text().includes('see you at six'), 'parked: the talk is shown');
    assert.equal(voiceParts(m).length, 0);
    assert.ok(m.text().includes(en('drv_sim_state_parked')));

    // The simulated source: the Simulate moving button of the page says a speed.
    button(m, en('drv_sim_moving')).props.onClick();
    await settle(3);
    assert.equal(motion.useCarMotion().moving.value, true);
    assert.equal(w.doc.documentElement.dataset.carMoving, '1', 'the page root carries the mark');
    assert.equal(typing(m).length, 0, 'moving: no typing field');
    assert.equal(voiceParts(m).length, 1);
    assert.ok(m.text().includes(en('drv_moving_note')));
    assert.ok(m.text().includes(en('drv_sim_state_moving')));
    button(m, en('dvs_car_voice')).props.onClick();
    assert.equal(talks, 1, 'the large Talk button presses the voice button of the bar');
    // A reply can hold the text of a message: it is heard, not shown. A ready question reads its reply aloud.
    assert.ok(!m.text().includes('see you at six'), 'moving: the talk is not shown');
    button(m, en('drv_read_one')).props.onClick();
    assert.equal(w.said.at(-1), 'Ann wrote: see you at six');
    button(m, en('dvs_car_ask_mail')).props.onClick();
    await settle(3);
    assert.equal(w.said.at(-1), 'Bo wrote: call me');
    assert.ok(!m.text().includes('call me'));

    // Simulate parked: the speed is zero, and the screen is parked after the hold time only.
    const t0 = Date.now();
    button(m, en('drv_sim_parked')).props.onClick();
    await settle(3);
    assert.equal(typing(m).length, 0, 'a stop does not bring the field back at once');
    motion.tickMotion(t0 + 11000);
    await settle(3);
    assert.equal(motion.useCarMotion().moving.value, false);
    assert.equal(w.doc.documentElement.dataset.carMoving, undefined);
    assert.equal(typing(m).length, 1, 'parked: the typing field is back');
    assert.equal(voiceParts(m).length, 0);
    assert.ok(m.text().includes('call me'), 'parked: the talk is back');

    // A screen that is not a car screen never moves, and a node with the device source ignores the simulator.
    motion.startCarMotion({ car: false, source: 'simulated' });
    motion.simulateSpeed(30);
    assert.equal(motion.useCarMotion().moving.value, false);
    motion.startCarMotion({ car: true, source: 'device' });
    motion.simulateSpeed(30);
    assert.equal(motion.useCarMotion().moving.value, false);
    motion.stopCarMotion();
    m.unmount();
});

test('the device source reads the speed of the position service', async () => {
    const w = world();
    let watch = null;
    let cleared = null;
    w.win.navigator = { geolocation: { watchPosition: (ok) => { watch = ok; return 7; }, clearWatch: (id) => { cleared = id; } } };
    const loader = createLoader({ globals: w.globals });
    const motion = await loader.load('resources/js/lib/carMotion.js', { module: true });
    motion.startCarMotion({ car: true, source: 'device', moving_mps: 2, parked_after_s: 0 });
    assert.equal(typeof watch, 'function');
    watch({ coords: { speed: null } });
    assert.equal(motion.useCarMotion().moving.value, false, 'no speed known: parked');
    watch({ coords: { speed: 13.4 } });
    assert.equal(motion.useCarMotion().moving.value, true);
    watch({ coords: { speed: 0 } });
    assert.equal(motion.useCarMotion().moving.value, false, 'a hold time of zero parks at once');
    motion.stopCarMotion();
    assert.equal(cleared, 7);
});

test('the texts page: moving hides the message text and the fields; the messages are read aloud and the reply is spoken', async () => {
    const w = world();
    const posts = [];
    const threads = [{ with: '+15555550100', messages: [{ direction: 'in', body: 'See you at six' }, { direction: 'out', body: 'Fine by me' }] }];
    const listening = (await import('vue')).ref(false);
    let hear = null;
    const loader = createLoader({
        stubs: {
            '@/Components/Me/MePage.vue': pass, '@/Components/Ui/Btn.vue': btn, '@/Components/Ui/Icon.vue': none, '@/Components/Ui/Field.vue': field,
            '@/Components/Frame/EmptyState.vue': none,
            '@/lib/spokenAct': { useSpoken: () => {} },
            '@/lib/workspaceApi': { wapi: async (path, method, data) => { if (method === 'POST') { posts.push(data); return {}; } return { data: threads }; } },
            '@/composables/useAssistant': { useAssistant: () => ({
                listening, speechSupported: { value: true },
                startListening: (cb) => { hear = cb; listening.value = true; return true; },
                stopListening: () => { listening.value = false; },
            }) },
        },
        globals: w.globals,
    });
    const motion = await loader.load('resources/js/lib/carMotion.js', { module: true });
    const Page = await loader.load('resources/js/Pages/Personal/Texts.vue');
    motion.startCarMotion({ car: true, source: 'simulated', moving_mps: 2, parked_after_s: 10 });
    const m = mount(Page, {});
    await settle(4);
    assert.deepEqual(m.errors, []);
    // Parked: the conversation opens with its text and its fields, as before.
    button(m, '+15555550100').props.onClick();
    await settle(3);
    assert.ok(m.text().includes('See you at six') && m.text().includes('Fine by me'));
    assert.equal(typing(m).length, 4, 'search, reply, number and new message');

    motion.simulateSpeed(20);
    await settle(3);
    assert.ok(!m.text().includes('See you at six') && !m.text().includes('Fine by me'), 'moving: no message text on the screen');
    assert.equal(typing(m).length, 0, 'moving: no typing field');
    assert.equal(voiceParts(m).length, 2, 'the open conversation and the new message card');
    // Read-aloud takes the place of the message text.
    button(m, en('drv_read_thread')).props.onClick();
    assert.equal(w.said.length, 1);
    assert.ok(w.said[0].includes(en('drv_read_from', { who: '+15555550100', body: 'See you at six' })));
    assert.ok(w.said[0].includes(en('drv_read_mine', { body: 'Fine by me' })));
    button(m, en('drv_read_one')).props.onClick();
    assert.equal(w.said[1], en('drv_read_from', { who: '+15555550100', body: 'See you at six' }));
    // Voice takes the place of the reply field: the words are heard, read back, and sent with Send.
    button(m, en('drv_speak_reply')).props.onClick();
    await settle(2);
    assert.ok(button(m, CAT['c_personal.dvs_car_voice_stop']), 'the button stops the listening');
    hear('On my way');
    listening.value = false;
    await settle(3);
    assert.equal(w.said[2], en('drv_reply_heard', { body: 'On my way' }));
    assert.ok(!m.text().includes('On my way'), 'the reply text is not shown while moving');
    button(m, CAT['c_personal.jarvis_send']).props.onClick();
    await settle(3);
    assert.equal(JSON.stringify(posts), JSON.stringify([{ to: '+15555550100', body: 'On my way' }]));

    // Parked: the text and the fields are back.
    motion.feedSpeed(0, 1000);
    motion.feedSpeed(0, 11000);
    await settle(3);
    assert.ok(m.text().includes('See you at six'));
    assert.equal(typing(m).length, 4);
    assert.equal(voiceParts(m).length, 0);
    motion.stopCarMotion();
    m.unmount();
});

test('the phone page: moving hides the number field and the pad, parked brings them back', async () => {
    const w = world();
    const loader = createLoader({
        stubs: {
            '@/Components/Me/MePage.vue': pass, '@/Components/Ui/Btn.vue': btn, '@/Components/Ui/Icon.vue': none, '@/Components/Ui/Field.vue': field,
            '@/Components/Frame/EmptyState.vue': none,
            '@/lib/workspaceApi': { wapi: async () => ({ state: 'ready' }), parseTs: v => new Date(v) },
            '@/lib/csrf': { csrfFetch: async () => ({ ok: true, json: async () => ({ calls: [] }) }) }, // W-0548: the recent calls
        },
        globals: w.globals,
    });
    const motion = await loader.load('resources/js/lib/carMotion.js', { module: true });
    const Page = await loader.load('resources/js/Pages/Personal/Phone.vue');
    motion.startCarMotion({ car: true, source: 'simulated', moving_mps: 2, parked_after_s: 0 });
    const m = mount(Page, {});
    await settle(3);
    assert.deepEqual(m.errors, []);
    assert.equal(typing(m).length, 1);
    assert.ok(button(m, '7'), 'the pad');
    motion.simulateSpeed(20);
    await settle(3);
    assert.equal(typing(m).length, 0);
    assert.equal(button(m, '7'), undefined, 'no pad while moving');
    assert.ok(m.text().includes(en('drv_dial_voice')));
    assert.ok(button(m, CAT['c_personal.ph_hangup']), 'the call buttons stay');
    motion.simulateSpeed(0);
    await settle(3);
    assert.equal(typing(m).length, 1);
    motion.stopCarMotion();
    m.unmount();
});

test('the shell starts the rule, the voice button answers a page, replies are read aloud while moving, and the node names the source', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /startCarMotion\(\{ car: carSession\.value, \.\.\.\(page\.props\.car\?\.motion \?\? \{\}\) \}\)/);
    assert.match(shell, /window\.addEventListener\(TALK_EVENT, pressVoice\)/);
    assert.match(shell, /stopCarMotion\(\); window\.removeEventListener\(TALK_EVENT, pressVoice\)/);
    assert.match(shell, /voiceListening \|\| \(!carMoving && \(voiceHeard \|\| voiceReply\)\)/, 'the reply bar shows no text while moving');
    const voice = read('resources/js/Layouts/carVoice.js');
    assert.match(voice, /if \(moving\.value && !confirmPlan\(lastAssistant\(thread\.value\) \?\? \{\}\)\.text\) readAloud\(lastReply\.value\);\s*await confirmCarReply\(thread\.value, readAloud\);/);
    const css = read('resources/css/cga/device-modes.css');
    assert.match(css, /html\[data-car-moving\] \.app-shell--lean :is\(input:not\(/, 'a field no page replaced is not shown while moving');
    const php = read('app/Services/Devices/DeviceDisplay.php');
    assert.match(php, /'motion' => self::carMotion\(\)/);
    assert.match(php, /config\('devices\.car_speed_source'\) === 'simulated' \? 'simulated' : 'device'/);
    // Every text of the rule is in the English catalogue.
    const used = new Set();
    for (const f of ['resources/js/Pages/Device/Car.vue', 'resources/js/Pages/Personal/Texts.vue', 'resources/js/Pages/Personal/Phone.vue']) {
        for (const x of read(f).matchAll(/c_personal\.(drv_[a-z_]+)/g)) used.add(x[1]);
    }
    assert.ok(used.size >= 15, String(used.size));
    for (const k of used) assert.equal(typeof CAT['c_personal.' + k], 'string', k);
});

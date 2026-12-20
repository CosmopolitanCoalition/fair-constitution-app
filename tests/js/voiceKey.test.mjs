// node --test tests/js/voiceKey.test.mjs
//
// THE VOICE KEY OF A REMOTE STARTS THE ASSISTANT (work row W-0924).
// lib/voiceKey.js, lib/tvInput.js (the held Enter), Components/Node/AssistantDrawer.vue.
// Synthetic key events pin: a voice or assistant key opens the drawer listening; on a remote with
// no such key a long press of Enter does; a short press of Enter still presses the control, once.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { DEVICE_MODES } from '../../resources/js/lib/deviceMode.js';
import { resetEnterHold, tvKeydown } from '../../resources/js/lib/tvInput.js';
import { HOLD_MS, VOICE_EVENT, VOICE_KEYS, askVoice, isVoiceKey, voiceKeyStart } from '../../resources/js/lib/voiceKey.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');

/* A made-up television page. `drawer` says whether an assistant drawer listens on the window. */
function tv({ drawer = true, focused = null } = {}) {
    const timers = [], listeners = new Map(), asked = [];
    const win = {
        innerWidth: 1920, innerHeight: 1080, scrollX: 0, scrollY: 0, location: { pathname: '/workspace' },
        getComputedStyle: () => ({ visibility: 'visible', display: 'block' }),
        CustomEvent: class { constructor(type, init) { this.type = type; this.cancelable = init?.cancelable; } },
        // dispatchEvent answers false when a listener took the message, as the browser does.
        dispatchEvent(ev) { asked.push(ev.type); return !drawer; },
        setTimeout(fn, ms) { timers.push({ fn, ms, on: true }); return timers.length; },
        clearTimeout(id) { if (timers[id - 1]) timers[id - 1].on = false; },
        addEventListener(type, fn) { listeners.set(type, fn); },
        removeEventListener(type, fn) { if (listeners.get(type) === fn) listeners.delete(type); },
    };
    const body = {};
    const doc = { body, documentElement: {}, activeElement: focused || body, querySelector: () => null, querySelectorAll: () => [], dispatchEvent: () => true };
    return {
        doc, win, asked, timers,
        down(key, over = {}) {
            const e = { key, isTrusted: true, taken: 0, preventDefault() { this.taken++; }, ...over };
            return { did: tvKeydown(e, { mode: 'tv', doc, win }), taken: e.taken };
        },
        up(key = 'Enter') { listeners.get('keyup')?.({ key }); },
        /* The time passes: every timer that is still set runs. */
        wait() { for (const t of timers.splice(0)) if (t.on) t.fn(); },
        listening: () => listeners.has('keyup'),
    };
}
const button = () => ({
    tagName: 'BUTTON', type: 'button', disabled: false, clicks: 0, isConnected: true,
    getAttribute: () => null, closest: () => null, matches: sel => sel.split(',').some(s => s.trim() === 'button'),
    getBoundingClientRect: () => ({ left: 10, top: 10, right: 110, bottom: 50 }), click() { this.clicks++; },
});

test('the voice key names and the hold time are pinned', () => {
    assert.deepEqual(VOICE_KEYS, ['SpeechInputToggle', 'LaunchAssistant', 'MicrophoneToggle', 'VoiceDial']);
    assert.equal(HOLD_MS, 800);
    assert.equal(VOICE_EVENT, 'cga:assistant-listen');
    for (const key of VOICE_KEYS) assert.equal(isVoiceKey({ key }), true, key);
    assert.equal(isVoiceKey({ key: 'Enter' }), false);
    assert.equal(isVoiceKey({ key: 'LaunchAssistant', isTrusted: false }), false, 'a key a script made is not a remote');
    assert.equal(isVoiceKey({ key: 'LaunchAssistant', repeat: true }), false, 'a held voice key asks once');
    assert.equal(isVoiceKey({ key: 'LaunchAssistant', ctrlKey: true }), false);
    assert.equal(isVoiceKey(null), false);
});

test('a voice or assistant key of the remote opens the drawer listening', () => {
    for (const key of VOICE_KEYS) {
        resetEnterHold();
        const page = tv();
        const out = page.down(key);
        assert.equal(out.did, 'voice', key);
        assert.equal(out.taken, 1, 'the key is taken');
        assert.deepEqual(page.asked, [VOICE_EVENT]);
    }
    // With no drawer on the page the key is left alone.
    const bare = tv({ drawer: false });
    assert.deepEqual(bare.down('LaunchAssistant'), { did: null, taken: 0 });
    // The key means this on a television only.
    for (const mode of DEVICE_MODES.filter(m => m !== 'tv')) {
        const page = tv();
        assert.equal(tvKeydown({ key: 'LaunchAssistant', isTrusted: true, preventDefault() {} }, { mode, doc: page.doc, win: page.win }), null, mode);
        assert.deepEqual(page.asked, []);
    }
});

test('a long press of Enter opens the drawer listening and presses nothing', () => {
    resetEnterHold();
    const ok = button();
    const page = tv({ focused: ok });
    assert.deepEqual(page.down('Enter'), { did: 'hold', taken: 1 });
    assert.equal(page.timers[0].ms, HOLD_MS);
    // The remote repeats the key while it is held. Each repeat is taken and does nothing.
    assert.deepEqual(page.down('Enter', { repeat: true }), { did: 'hold', taken: 1 });
    assert.deepEqual(page.asked, []);
    page.wait();
    assert.deepEqual(page.asked, [VOICE_EVENT], 'the hold time passed: the drawer is asked to listen');
    assert.deepEqual(page.down('Enter', { repeat: true }), { did: 'hold', taken: 1 });
    page.up();
    assert.equal(ok.clicks, 0, 'a long press does not press the control');
    assert.equal(page.listening(), false);
    assert.deepEqual(page.asked, [VOICE_EVENT], 'the drawer is asked once');
});

test('a short press of Enter presses the control once and does not open the drawer', () => {
    resetEnterHold();
    const ok = button();
    const page = tv({ focused: ok });
    assert.deepEqual(page.down('Enter'), { did: 'hold', taken: 1 });
    page.up();
    assert.equal(ok.clicks, 1);
    page.wait();
    assert.deepEqual(page.asked, [], 'the timer of a short press was cleared');
    // The next press works the same way.
    page.down('Enter');
    page.up();
    assert.equal(ok.clicks, 2);
    // A key-up of another key does not end the press.
    page.down('Enter');
    page.up('ArrowDown');
    assert.equal(ok.clicks, 2);
    page.up();
    assert.equal(ok.clicks, 3);
});

test('a long press of Enter with nothing in focus opens the drawer listening', () => {
    resetEnterHold();
    const page = tv();
    assert.equal(page.down('Enter').did, 'hold');
    page.wait();
    assert.deepEqual(page.asked, [VOICE_EVENT]);
    page.up();
});

test('a device that sends no key-up message keeps its own Enter', () => {
    resetEnterHold();
    const ok = button();
    const page = tv({ focused: ok });
    assert.equal(page.down('Enter').did, 'hold');
    // No key-up came. The second press shows it: Enter is left to the browser from now on.
    assert.deepEqual(page.down('Enter'), { did: null, taken: 0 });
    assert.deepEqual(page.down('Enter'), { did: null, taken: 0 });
    page.wait();
    assert.deepEqual(page.asked, [], 'the timer of the first press was cleared');
    resetEnterHold();
});

test('Enter on a text field, and a key a script made, are not held', () => {
    resetEnterHold();
    const field = { tagName: 'INPUT', type: 'text', disabled: false, readOnly: false, dataset: {}, getAttribute: () => null, closest: () => null, matches: () => false };
    const page = tv({ focused: field });
    assert.deepEqual(page.down('Enter'), { did: null, taken: 0 }, 'no on-screen keyboard: the page keeps its own Enter');
    assert.equal(page.timers.length, 0);
    const other = tv({ focused: button() });
    assert.deepEqual(other.down('Enter', { isTrusted: false }), { did: null, taken: 0 });
    assert.equal(other.timers.length, 0);
});

test('the drawer opens, listens and sends what it heard', async () => {
    assert.equal(voiceKeyStart({ listening: false, supported: true }), 'listen');
    assert.equal(voiceKeyStart({ listening: true, supported: true }), 'keep');
    assert.equal(voiceKeyStart({ listening: false, supported: false }), 'type');
    // askVoice says whether a drawer took the message.
    const win = heard => ({ CustomEvent: class { constructor(type) { this.type = type; } }, dispatchEvent: () => !heard });
    assert.equal(askVoice(win(true)), true);
    assert.equal(askVoice(win(false)), false);
    assert.equal(askVoice(null), false);

    const drawer = await read('resources/js/Components/Node/AssistantDrawer.vue');
    assert.match(drawer, /window\.addEventListener\(VOICE_EVENT, onVoiceKey\)/);
    assert.match(drawer, /window\.removeEventListener\(VOICE_EVENT, onVoiceKey\)/);
    const body = drawer.slice(drawer.indexOf('function onVoiceKey'), drawer.indexOf('onMounted(() => window.addEventListener(VOICE_EVENT'));
    assert.match(body, /e\.preventDefault\(\)/);
    assert.match(body, /open\(\);/);
    assert.match(body, /if \(how === 'listen'\) \{ voiceTurn\.value = true; startListening\(/);
    assert.match(body, /if \(draft\.value\.trim\(\)\) submit\(\)/, 'what was heard is sent when the person stops speaking');
    // The one owner of the remote keys asks: every screen that binds the TV input layer gets the voice key.
    const lib = await read('resources/js/lib/tvInput.js');
    assert.match(lib, /if \(ctx\.mode === 'tv' && isVoiceKey\(e\)\)/);
    assert.match(lib, /askVoice\(win\)/);
});

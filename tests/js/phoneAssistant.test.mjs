// node --experimental-vm-modules --test tests/js/phoneAssistant.test.mjs
//
// W-0622: the phone assistant of a number, a part of Phone numbers on the page People outside the
// mesh. The owner opens it, saves it, adds the rule that sends callers to it, and reads the summary
// and the words of a call it answered. Every request goes to a stand-in.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const assistant = (extra = {}) => ({ enabled: false, owner_type: 'person', owner_name: 'Ann', greeting: '', instructions: '',
    acts: { unknown: ['message'], known: ['message'], vip: ['message'] }, transfer_target: '', days: [], starts: null, ends: null,
    languages: ['en'], speech: 'turns', brain: 'main', keep_words: true, max_minutes: 5, minute_price: null, cost_limit: null,
    stream_ready: false, language_choices: ['en', 'es', 'fr', 'de', 'it'], route: false, ...extra });
const number = (extra = {}) => ({ id: 'n1', label: 'Home line', number: '+15005550006', ready: true, enabled: true, reachable: true,
    credential: 'Phone key', account: 'AC…0001', ring: [], rules: [{ action: 'voicemail', target: null, days: [], starts: null, ends: null, ring_seconds: 20, voicemail_after: true, enabled: true }],
    greeting: '', hooks: null, assistant: assistant(), ...extra });

async function page(n, calls = [], answers = {}) {
    const asked = [];
    const csrfFetch = async (url, options) => {
        asked.push([options.method, url, options.body ? JSON.parse(options.body) : null]);
        return { ok: true, json: async () => answers[url] || { numbers: [n] } };
    };
    const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch } } });
    const view = mount(await loader.load('resources/js/Components/Outside/PhoneNumbers.vue'), { phone: { numbers: [n], calls, credentials: [], actions: ['devices', 'voicemail', 'attendant'] } });
    await settle();
    const holds = (el, words) => el.children.some(function has(c) { return c.text?.trim() === words || (c.children || []).some(has); });
    const button = (words) => view.find((el) => el.tag === 'button' && holds(el, words))[0];
    return { view, asked, button };
}

test('the owner opens the phone assistant, sees who it answers for, and saves what a caller may ask for', async () => {
    const { view, asked, button } = await page(number());
    assert.doesNotMatch(view.text(), /Phone assistant of/);
    button('Phone assistant').props.onClick();
    await settle();
    assert.match(view.text(), /Phone assistant of \+15005550006/);
    assert.match(view.text(), /It answers as your assistant\./);
    assert.match(view.text(), /A caller is a stranger\./);
    assert.match(view.text(), /No rule sends callers to the phone assistant yet\./);
    assert.match(view.text(), /so the telephone provider hears and speaks/, 'a box with no stream address says so');

    // The stream choice is off while the box has no address for the sound of a call.
    const stream = view.find((el) => el.tag === 'input' && el.props.type === 'radio' && el.props.value === 'stream')[0];
    assert.equal(stream.props.disabled, true);

    const form = view.find((el) => el.tag === 'form' && view.find((b) => b.tag === 'button' && holds(b, 'Save the phone assistant')).length)[0];
    function holds(el, words) { return el.children.some(function has(c) { return c.text?.trim() === words || (c.children || []).some(has); }); }
    form.props.onSubmit({ preventDefault() {} });
    await settle();
    const sent = asked.find(([m, url]) => m === 'POST' && url === '/outside/phone/numbers/n1/assistant');
    assert.ok(sent, 'the settings go to the address of this number');
    assert.deepEqual(sent[2].acts, { unknown: ['message'], known: ['message'], vip: ['message'] });
    assert.equal(sent[2].speech, 'turns');
    assert.equal(sent[2].keep_words, true);
    assert.deepEqual(view.errors, []);
    assert.doesNotMatch(view.text(), /c_personal\./, 'no raw key');
});

test('"Add the rule" puts the phone assistant before the other rules of the number', async () => {
    const { asked, button } = await page(number());
    button('Phone assistant').props.onClick();
    await settle();
    button('Add the rule').props.onClick();
    await settle();
    const sent = asked.find(([m, url]) => m === 'POST' && url === '/outside/phone/numbers/n1/routes');
    assert.deepEqual(sent[2].rules.map((r) => r.action), ['attendant', 'voicemail']);
});

test('"Add the rule" keeps the rule for the own call of the owner first, drops no rule, and keeps what the owner typed', async () => {
    const rule = (action, target = null) => ({ action, target, days: [], starts: null, ends: null, ring_seconds: 20, voicemail_after: true, enabled: true });
    const rules = [rule('devices'), rule('assistant', '+15550100009'), ...Array.from({ length: 8 }, () => rule('voicemail'))];
    const before = number({ rules });
    const after = number({ rules: [], assistant: assistant({ route: true }) });
    const { view, asked, button } = await page(before, [], { '/outside/phone/numbers/n1/routes': { numbers: [after] } });
    button('Phone assistant').props.onClick();
    await settle();
    const box = () => view.find((el) => el.tag === 'textarea')[1];
    box().props['onUpdate:modelValue']('Speak warmly.');
    await settle();
    button('Add the rule').props.onClick();
    await settle();
    const sent = asked.find(([m, url]) => m === 'POST' && url === '/outside/phone/numbers/n1/routes');
    assert.deepEqual(sent[2].rules.slice(0, 3).map((r) => r.action), ['assistant', 'attendant', 'devices']);
    assert.equal(sent[2].rules.length, 11, 'the box answers that a number holds ten rules; the page drops none');
    view.find((el) => el.tag === 'form').forEach((f) => { if (f.children.some(function has(c) { return c.tag === 'textarea' || (c.children || []).some(has); })) f.props.onSubmit({ preventDefault() {} }); });
    await settle();
    const saved = asked.find(([m, url]) => m === 'POST' && url === '/outside/phone/numbers/n1/assistant');
    assert.equal(saved[2].instructions, 'Speak warmly.', 'the words typed before the rule was added are saved');
});

test('the number of an organization says that it answers as the receptionist', async () => {
    const { view, button } = await page(number({ assistant: assistant({ owner_type: 'organization', owner_name: 'Corner Shop', enabled: true, route: true }) }));
    assert.match(view.text(), /The phone assistant answers callers\./);
    button('Phone assistant').props.onClick();
    await settle();
    assert.match(view.text(), /It answers as the receptionist of Corner Shop\./);
    assert.doesNotMatch(view.text(), /No rule sends callers/);
});

test('a call the phone assistant answered shows its summary, and the owner reads its words', async () => {
    const call = { id: 'c1', number_id: 'n1', thread_id: 't1', remote: '+15550100777', name: null, route: 'attendant', status: 'answered', duration: 40, voicemail: false, at: '2027-02-03T10:00:00Z',
        assistant: { call_id: 'c1', kind: 'unknown', language: 'en', outcome: 'message', summary: 'Carl asked for a call back.', message: 'Call Carl back.', seconds: 40, cost: '0.02', has_words: true } };
    const { view, asked, button } = await page(number(), [call], { '/outside/phone/calls/c1/words': { lines: [{ who: 'assistant', text: 'How can I help you?' }, { who: 'caller', text: 'Call Carl back.' }] } });
    assert.match(view.text(), /A message was left/);
    assert.match(view.text(), /Carl asked for a call back\./);
    assert.match(view.text(), /About 0\.02 by your price/);
    assert.doesNotMatch(view.text(), /How can I help you\?/, 'the words are not on the page until the owner asks');
    button('Read the words of the call').props.onClick();
    await settle();
    assert.deepEqual(asked.at(-1).slice(0, 2), ['GET', '/outside/phone/calls/c1/words']);
    assert.match(view.text(), /Caller: Call Carl back\./);
    assert.match(view.text(), /Phone assistant: How can I help you\?/);
    assert.deepEqual(view.errors, []);
});

test('the part holds no key field, no fixed English and only logical spacing', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Outside/PhoneAssistant.vue', import.meta.url), 'utf8');
    assert.doesNotMatch(src, /type="password"/);
    assert.doesNotMatch(src, /(margin|padding)-(left|right|top|bottom)|text-align:\s*(left|right)/);
    for (const m of src.matchAll(/t\(['`]c_personal\.([a-z0-9_]+)['`]/g)) {
        const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
        assert.ok(m[1] in en, `c_personal.${m[1]} has English words`);
    }
});

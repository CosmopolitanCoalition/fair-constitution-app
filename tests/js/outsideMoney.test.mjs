/* W-1117: the words of the Outside money page (lib/outsideMoney.js) and the page that draws it. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { banksLike, countryList, nextStep, readEnded } from '../../resources/js/lib/outsideMoney.js';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { formatCodeMoney } = await import('../../resources/js/lib/money.js');

test('an amount keeps every digit and says its currency', () => {
    assert.equal(formatCodeMoney('-1234.50', 'USD'), '-1,234.50 USD');
    assert.equal(formatCodeMoney('0.00012345', 'BTC'), '0.00012345 BTC');
    assert.equal(formatCodeMoney('12', 'POINTS'), '12 POINTS');
    assert.equal(formatCodeMoney('12345678901234567890.12', 'EUR'), '12,345,678,901,234,567,890.12 EUR', 'a long number is not rounded');
});

test('countries stand by name, and a bank is found by a part of its name', () => {
    assert.deepEqual(countryList(['SE', 'FI'], 'en'), [{ code: 'FI', name: 'Finland' }, { code: 'SE', name: 'Sweden' }]);
    assert.deepEqual(banksLike(['Nordbank', 'Aalto Bank'], ' nord'), ['Nordbank']);
    assert.equal(banksLike(['A', 'B'], '').length, 2);
});

test('each problem has a next step, and a read ends when its time changes', () => {
    assert.deepEqual(['approve', 'ended', 'refused', 'strong', 'pay', 'bank', 'limit', 'no_answer'].map(nextStep), ['bank', 'bank', 'guide', 'guide', 'provider', 'provider', 'wait', 'wait']);
    assert.equal(readEnded({ reading: false, tried_at: 'b' }, 'a'), true);
    assert.equal(readEnded({ reading: false, tried_at: 'a' }, 'a'), false);
    assert.equal(readEnded({ reading: true, tried_at: 'b' }, 'a'), false);
});

const deep = (n) => (n.children || []).map((c) => (typeof c === 'string' ? c : c.text ?? deep(c))).join('');
const VIEW = {
    ready: true, holder: { type: 'user', id: 'u1', label: 'Ann' }, show: 100, more: true, only: null, left: [{ provider: 'simplefin', name: 'SimpleFIN', accounts: 1 }],
    offers: [{ id: 'simplefin', name: 'SimpleFIN', does: 'Reads.', href: '/connections/payments/simplefin/setup' }],
    connections: [{ id: 'c1', provider: 'enablebanking', name: 'Enable Banking', href: '/g', key_set: true, read_at: '2027-02-09T09:00:00Z', tried_at: 'a', next_at: null, reading: false, problem: 'ended', note: 'Nordbank', ends_there: false, console: 'https://bank.example.test/', countries: ['FI', 'SE'], approvals: [{ bank: 'Nordbank', country: 'FI', ends_at: '2027-02-08T00:00:00Z', state: 'over' }] }],
    accounts: [{ id: 'a1', provider: 'enablebanking', provider_name: 'Enable Banking', name: 'Everyday', place: 'Nordbank', amount: '100.10', currency: 'EUR', at: '2027-02-09T12:00:00Z', read_at: '2027-02-09T12:00:00Z', connected: true }],
    transactions: [{ id: 't1', account: 'Everyday', amount: '-9.90', currency: 'EUR', at: '2027-02-08T12:00:00Z', text: 'Book shop', pending: true }],
};
async function page(props, calls = [], answer = VIEW) {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const slots = (tag) => ({ default: { setup: (p, { slots: s }) => () => h(tag, [s.intro?.(), s.default?.()]) } });
    const went = [];
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Head: () => null, Link: { props: ['href'], setup: (p, { slots: s }) => () => h('a', { href: p.href }, s.default?.()) }, usePage: () => ({ props: {} }) },
            '@/lib/csrf': { csrfFetch: async (url, o) => { calls.push([o.method, url, o.body ? JSON.parse(o.body) : null]); return { ok: true, status: 200, json: async () => (url.endsWith('/approve') ? { url: 'https://bank.example.test/start' } : answer) }; } },
            '@/Components/Me/MePage.vue': slots('main'),
        },
        globals: { window: { location: { search: '', assign: (u) => went.push(u) }, confirm: () => true }, URLSearchParams, setTimeout, clearTimeout, navigator: {} },
    });
    const m = mount(await loader.load('resources/js/Pages/Personal/OutsideMoney.vue'), props);
    await settle();
    return { m, settle, went, button: (words) => m.find((n) => n.tag === 'button' && deep(n).includes(words))[0] };
}

test('the page shows the balance, the transactions, the problem with its next step and the end of the approval', async () => {
    const { m } = await page({ holders: [VIEW.holder], view: VIEW, back: { ok: false, message: 'The bank gave no approval.' } });
    assert.deepEqual(m.errors, []);
    const text = m.text();
    for (const words of [/100\.10 EUR/, /-9\.90 EUR/, /Book shop/, /Not booked yet/, /An approval at a bank ended\./, /This is about Nordbank/, /Choose your bank and approve the reading there/, /The approval ended on/, /The bank gave no approval/, /Connect SimpleFIN/, /It never moves money/, /Show older ones/]) assert.match(text, words);
    assert.doesNotMatch(text, /c_outsidemoney/, 'no word is missing');
});

test('approve again opens the bank, and a disconnect waits for the answer about the copies', async () => {
    const calls = [];
    const { m, settle, went, button } = await page({ holders: [VIEW.holder], view: VIEW, back: null }, calls);
    button('Approve again').props.onClick();
    await settle();
    assert.deepEqual(calls[0], ['POST', '/connections/outside-money/c1/approve', { country: 'FI', bank: 'Nordbank' }]);
    assert.deepEqual(went, ['https://bank.example.test/start']);
    button('Disconnect').props.onClick();
    await settle();
    assert.match(m.text(), /Disconnect Enable Banking\?.*The key is deleted from this box.*Also end the access of this box at Enable Banking.*Delete them.*Keep them on this box/);
    const ends = m.find((n) => n.tag === 'button' && n.props.type === 'submit' && deep(n).includes('Disconnect'))[0];
    assert.equal(!!ends.props.disabled, true, 'the person says first what happens with the copies');
    assert.equal(calls.length, 1);
    assert.deepEqual(m.errors, []);
});

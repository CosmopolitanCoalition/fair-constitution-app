/* W-1120: the page Open accounts of an organization. A visitor reads sums, receipts and costs and finds the
   donation button; closed accounts show nothing; and only a person who manages sees the forms, which send the act. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

globalThis.document ??= { activeElement: null };
const line = (over = {}) => ({ id: 'e1', day: '2027-01-31', title: 'Google Cloud', note: null, amount: '30.00 USD', source: 'hand', taken_back: false, ...over });
const books = (over = {}) => ({ organization: { id: 'o1', name: 'Garden Club', is_cgc: false, purpose: null }, open: true, can_manage: false, year: 2027, years: [2027, 2026], intro: 'Every cent.', today: '2027-02-10',
    sums: [{ currency: 'USD', received: '24.00 USD', paid: '30.00 USD', left: '-6.00 USD', short: true }], by_service: [{ title: 'Google Cloud', amount: '30.00 USD' }],
    receipts: { page: 1, more: true, lines: [line({ id: 'r1', title: 'A donation', amount: '20.00 USD', source: 'box' })] }, costs: { page: 1, more: false, lines: [line(), line({ id: 'e2', title: 'Wrong', taken_back: true })] },
    log: [{ title: 'Release 12', summary: 'The map is faster.', day: '2027-02-01', href: '/articles/release-12' }], donate: { name: 'Give now', href: '/pay/b1' }, settings: null, ...over });
const settings = { button_id: null, buttons: [], currencies: ['USD', 'EUR'], accounts: [{ id: 'a1', name: 'Our Twilio', service: 'Twilio costs', read_at: '2027-02-10T05:10:00Z', ok: false }], connect: [{ name: 'Twilio costs', href: '/connections/services/twilio_costs/setup' }] };
const textOf = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textOf).join(''));

async function mounted(view, answer = () => [true, {}]) {
    const calls = [], visits = [];
    const loader = createLoader({ stubs: {
        '@/lib/csrf': { csrfFetch: async (url, o = {}) => { const c = [o.method, url, o.body ? JSON.parse(o.body) : null]; calls.push(c); const [ok, body] = answer(c); return { ok, json: async () => body }; } },
        '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) }, router: { get: (url, data) => visits.push([url, { ...data }]) } },
        '@/Components/Organizations/OrganizationNav.vue': { default: { props: ['organization', 'current', 'intro'], setup: (p) => () => h('h1', p.organization.name) } },
    }, globals: { Intl, Date, document: globalThis.document } });
    const m = mount(await loader.load('resources/js/Pages/Organizations/OpenAccounts.vue'), { books: view });
    await settle();
    const buttons = (words) => m.find((n) => n.tag === 'button' && textOf(n).includes(words));
    return { m, calls, visits, buttons };
}

test('a visitor reads the accounts and the donation button beside them, and sees no form', async () => {
    const { m, visits, buttons } = await mounted(books());
    assert.deepEqual(m.errors, []);
    const text = m.text();
    for (const w of ['Garden Club', 'Every cent.', '24.00 USD', '30.00 USD', 'Paid more than received', 'A donation', 'Google Cloud', 'Taken back. It does not count.', 'No person who gave']) assert.ok(text.includes(w), w);
    assert.deepEqual(m.find((n) => n.tag === 'a' && textOf(n).includes('Give now')).map((a) => a.props.href), ['/pay/b1']);
    assert.equal(m.find((n) => n.tag === 'a' && textOf(n) === 'Release 12')[0].props.href, '/articles/release-12');
    assert.equal(m.find((n) => n.tag === 'a' && n.props.href === '/settings/articles').length, 0);
    assert.equal(m.find((n) => n.tag === 'form').length, 0);
    assert.equal(buttons('Take back').length, 0);
    await buttons('Older lines')[0].props.onClick({});
    assert.deepEqual(visits, [['/organizations/o1/open-accounts', { year: 2027, receipts: 2, costs: 1 }]]);
});

test('closed accounts show a sentence and no figure', async () => {
    const { m } = await mounted(books({ open: false, sums: [], by_service: [], receipts: null, costs: null, donate: null, years: [] }));
    assert.deepEqual(m.errors, []);
    assert.ok(m.text().includes('This organization does not show its accounts'));
    assert.ok(!m.text().includes('USD'));
});

test('a person who manages takes a line back, reads the costs and sees what failed', async () => {
    const view = books({ can_manage: true, open: false, settings });
    const { m, calls, buttons } = await mounted(view, ([method]) => method === 'DELETE' ? [true, { books: { ...view, costs: { page: 1, more: false, lines: [] } } }] : [true, { books: view, said: [{ ok: false, message: 'Twilio did not answer.' }] }]);
    assert.deepEqual(m.errors, []);
    assert.ok(m.text().includes('Only the people who manage'));
    assert.ok(m.text().includes('The last reading failed'));
    assert.equal(m.find((n) => n.tag === 'form').length, 2);
    const back = buttons('Take back');
    assert.equal(back.length, 1, 'a line taken back has no button');
    assert.ok(back[0].props['aria-label'].includes('Google Cloud'));
    await back[0].props.onClick({}); await settle();
    assert.ok(m.text().includes('No cost in this year.'));
    await buttons('Read the costs now')[0].props.onClick({}); await settle();
    assert.ok(m.find((n) => n.props?.role === 'alert').some((n) => textOf(n).includes('Twilio did not answer.')));
    assert.deepEqual(calls.map((c) => c.slice(0, 2)), [['DELETE', '/organizations/o1/open-accounts/lines/e1?year=2027'], ['POST', '/organizations/o1/open-accounts/read?year=2027']]);
});

test('the page of a donation button shows the costs of the organization while its accounts are open', async () => {
    const page = async (more) => {
        const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch: async () => ({ ok: true, json: async () => ({}) }) },
            '@/Components/Surface/PageScaffold.vue': { default: { setup: (p, { slots }) => () => h('main', [slots.intro?.(), slots.default?.()]) } } }, globals: { document: globalThis.document } });
        const m = mount(await loader.load('resources/js/Pages/Pay/Button.vue'), { button: { id: 'b1', name: 'Give', owner: 'Garden Club', provider: 'stripe', amount: null, currency: 'USD', interval: 'once', suggested: [], kind: 'gift' }, ...more });
        await settle();
        assert.deepEqual(m.errors, []);
        return m;
    };
    const m = await page({ books: { href: '/organizations/o1/open-accounts', says: 'Paid out this year: 30.00 USD.', open: 'See every receipt and every cost' } });
    assert.ok(m.text().includes('Paid out this year: 30.00 USD.'));
    assert.equal(m.find((n) => n.tag === 'a' && textOf(n) === 'See every receipt and every cost')[0].props.href, '/organizations/o1/open-accounts');
    assert.ok(!(await page({})).text().includes('Paid out'));
});

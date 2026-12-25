/* The faults that the user test of the social and money rows found on a box (2026-12-25): a price form that
   could not be saved, an empty answer about dues, a notice that stayed, one word for two kinds of key, and
   field patterns that the browser does not read. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const root = new URL('../../', import.meta.url);
const read = (p) => readFileSync(new URL(p, root), 'utf8');
const textOf = (n) => (n.children || []).map((c) => (c.type === 'text' ? c.text : textOf(c))).join('').trim();

/* answers: 'METHOD path' -> the answer, or a function of the body; { fails } is a refusal. */
async function show(file, props, answers, globals = {}) {
    const calls = [];
    const csrfFetch = async (url, o = {}) => {
        const body = o.body ? JSON.parse(o.body) : null, method = o.method || 'GET';
        calls.push([method, url, body]);
        const hit = answers[`${method} ${url}`];
        assert.ok(hit, `no answer for ${method} ${url}`);
        const out = typeof hit === 'function' ? hit(body) : hit;
        return { ok: !out.fails, status: out.fails || 200, json: async () => out };
    };
    const loader = createLoader({ stubs: { '@/lib/levelPrice': { levelPrice: () => '' }, '@/lib/csrf': { csrfFetch }, '@/lib/csrf.js': { csrfFetch }, './csrf.js': { csrfFetch } }, globals: { URLSearchParams, Intl, window: { location: {} }, document: { activeElement: null }, ...globals } });
    const m = mount(await loader.load(`resources/js/Components/${file}.vue`), props);
    await settle(16);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    return { m, calls };
}

const PRICES = { prices: {}, problems: [], currencies: ['USD'], intervals: ['once', 'month', 'year'],
    providers: [{ id: 'mollie', name: 'Mollie', recurring: false }, { id: 'stripe', name: 'Stripe', recurring: true }] };

test('a new price starts with an interval that its provider offers', async () => {
    const { m, calls } = await show('Organizations/LevelPrices', { organizationId: 'o1' }, {
        'GET /organizations/o1/level-prices': PRICES,
        'GET /organizations/o1/join-levels': { levels: [{ id: 'l1', name: 'Friend' }] },
        'PUT /organizations/o1/levels/l1/price': { prices: {} },
    });
    const save = () => m.find((n) => n.tag === 'button' && textOf(n) === 'Save the price')[0].props.onClick({});
    assert.ok(m.find((n) => n.tag === 'button').length);
    await save(); await settle();
    assert.equal(calls.at(-1)[2].provider, 'mollie');
    assert.equal(calls.at(-1)[2].interval, 'once');
});

test('a provider with repeat payments keeps the yearly price as the first choice', async () => {
    const { m, calls } = await show('Organizations/LevelPrices', { organizationId: 'o1' }, {
        'GET /organizations/o1/level-prices': { ...PRICES, providers: [PRICES.providers[1]] },
        'GET /organizations/o1/join-levels': { levels: [{ id: 'l1', name: 'Friend' }] },
        'PUT /organizations/o1/levels/l1/price': { prices: {} },
    });
    m.find((n) => n.tag === 'button' && textOf(n) === 'Save the price')[0].props.onClick({}); await settle();
    assert.equal(calls.at(-1)[2].interval, 'year');
    assert.match(read('resources/js/Components/Organizations/LevelPrices.vue'), /@change="row\.interval = fitting\(row\.interval, row\.provider\)"/);
});

test('an officer who is not a member reads that there is nothing to pay, and a failed read says so', async () => {
    const levels = { 'GET /organizations/o1/join-levels': { levels: [] } };
    const officer = await show('Organizations/LevelDues', { organizationId: 'o1' }, { ...levels, 'GET /organizations/o1/level-dues': { prices: {}, mine: null } });
    assert.equal(officer.m.text(), 'There is nothing to pay here.');
    const failed = await show('Organizations/LevelDues', { organizationId: 'o1' }, { ...levels, 'GET /organizations/o1/level-dues': { fails: 500 } });
    assert.doesNotMatch(failed.m.text(), /nothing to pay/);
    assert.equal(failed.m.find((n) => n.props.role === 'alert').length, 1);
});

test('the notice that the box reads a file goes away when the box has read it', async () => {
    const source = read('resources/js/Components/Social/ArchiveUpload.vue');
    const row = (state) => ({ id: 'u1', name: 'a.zip', platform: 'x', state, total_bytes: 3, received_bytes: 3, piece_bytes: 9, counts: { new: 1, known: 0 }, problems: [], reason: null });
    let state = 'waiting', tick = null;
    const { m } = await show('Social/ArchiveUpload', { owner: 'me' }, {
        'GET /posts/archive/uploads?owner=me': () => ({ data: state === 'none' ? [] : [row(state)] }),
        'POST /posts/archive/uploads': () => row('waiting'),
    }, { setTimeout: (f) => { tick = f; return 1; }, clearTimeout: () => {} });
    m.find((n) => n.props.type === 'file')[0].props.onChange({ target: { files: [{ name: 'a.zip', size: 3 }] } }); await settle();
    m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} }); await settle(16);
    assert.match(m.text(), /The file is here/);
    state = 'done'; await tick(); await settle();
    assert.doesNotMatch(m.text(), /The file is here/);
    assert.match(source, /notice\.value = ''; emit\('changed'\)/);
});

test('a provider with one key is not said to have both values, and each button names its provider', () => {
    const page = read('resources/js/Pages/Personal/Payments.vue');
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_boxspace.json'));
    assert.equal(words.pay_state_key, 'The key is saved');
    assert.match(page, /payState\(p\) === 'ok' && p\.signing === false \? 'c_boxspace\.pay_state_key'/);
    for (const key of ['c_personal.pay_payer_names', 'c_personal.pay_check', 'c_boxspace.wz_disconnect']) {
        assert.ok(page.includes(`{{ t('${key}') }}<span class="visually-hidden"> {{ p.name }}</span>`), key);
    }
});

test('the browser can read the pattern of every field', () => {
    const files = readdirSync(new URL('resources/js/', root), { recursive: true }).map(String).filter((f) => f.endsWith('.vue')).map((f) => 'resources/js/' + f.replaceAll('\\', '/'));
    let seen = 0;
    for (const f of files) for (const [, p] of read(f).matchAll(/\spattern="([^"]*)"/g)) { seen++; assert.doesNotThrow(() => new RegExp(`^(?:${p})$`, 'v'), `${f}: ${p}`); }
    assert.ok(seen > 10);
    const short = read('resources/js/Pages/Personal/Sites.vue').match(/\spattern="([^"]*)"/)[1];
    const name = new RegExp(`^(?:${short})$`, 'v');
    assert.ok(name.test('test-garden-site')); assert.ok(!name.test('-bad-')); assert.ok(!name.test('Bad Name'));
});

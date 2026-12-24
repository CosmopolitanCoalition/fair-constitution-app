/* Lane follower-counts: "Our reach" shows a row per account and a total, says what a count needs, and an officer
   can read a number now, name what to count, and follow a public name. A member gets the numbers only. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const words = JSON.parse(read('resources/js/i18n/locales/en/c_followers.json'));
const row = (over = {}) => ({ id: 'a1', service: 'instagram', service_name: 'Instagram', name: 'Main', noun: 'followers', count: 5210, day: '2026-12-24', change: 12, note: null, public: false, on_site: false, connected: true, allowed: true, status: null, message: null, can_read: false, target: null, permission: null, ...over });

async function mounted(body, props = { organizationId: 'o1' }) {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const calls = [];
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch: async (url, o) => { calls.push([o.method, url, o.body ? JSON.parse(o.body) : null]); return { ok: true, status: 200, json: async () => body }; } },
            '@/Components/Frame/FrameCard.vue': { default: { props: ['title'], setup: (p, { slots }) => () => h('section', [h('h2', p.title), slots.default?.()]) } },
        },
        globals: { window: { confirm: () => true } },
    });
    const m = mount(await loader.load('resources/js/Components/Followers/ReachSection.vue'), props);
    await settle();
    return { m, calls, settle };
}

test('every text key of the numbers is in the English file', () => {
    const used = new Set();
    for (const f of ['Followers/ReachSection.vue', 'Followers/FollowerLine.vue', 'Sites/BlockForm.vue']) {
        for (const [, k] of read(`resources/js/Components/${f}`).matchAll(/'c_followers\.([a-z_]+)'/g)) used.add(k);
    }
    for (const n of ['followers', 'members', 'subscribers']) used.add(`${n}_n`);
    assert.deepEqual([...used].filter((k) => !(k in words)), []);
    assert.deepEqual(Object.keys(words).filter((k) => !used.has(k)), []);
    assert.ok(!JSON.stringify(words).includes('—'));
});

test('the officer sees the numbers, the total and what a count needs', async () => {
    const view = {
        can_manage: true, counted: 2, waiting: 2, total: 5510, change: null, public_services: [{ id: 'bluesky', name: 'Bluesky', label: 'Handle on Bluesky', where: 'Example' }],
        rows: [row(), row({ id: 'a2', service_name: 'YouTube', noun: 'subscribers', count: 300, change: null, note: 'YouTube rounds this number down to three figures.' }),
            row({ id: 'a3', service_name: 'TikTok', count: null, day: null, change: null, status: 'permission', message: 'This count needs one more permission: user.info.stats.', can_read: true, permission: { how: 'Open your app at TikTok.', link: 'https://developers.tiktok.com/apps/', sign_in: '/organizations/o1/accounts/a3/connect?more=followers' } }),
            row({ id: 'a4', service_name: 'Reddit', noun: 'members', count: null, day: null, change: null, status: 'target', message: 'Say what to count.', can_read: true, target: { value: '', label: 'Reddit community to count', where: 'The name after r/.' } })],
    };
    const { m, calls, settle } = await mounted(view);
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Our reach.*Followers: 5,?210.*\+12.*Subscribers: 300.*Not known yet.*Total.*5,?510.*Accounts with no number yet: 2/s);
    assert.match(m.text(), /YouTube, Main: YouTube rounds/);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === view.rows[2].permission.sign_in).length);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === 'https://developers.tiktok.com/apps/' && n.props.target === '_blank').length);
    await m.find((n) => n.tag === 'button' && n.props['aria-label'] === 'Read the number of TikTok, Main now')[0].props.onClick();
    await settle();
    assert.deepEqual(calls.at(-1).slice(0, 2), ['POST', '/organizations/o1/reach/a3/read']);
    assert.deepEqual(m.errors, []);
});

test('a wrong name has its field at the open point, and an empty setting opens the guide', async () => {
    const { m } = await mounted({ can_manage: true, counted: 0, waiting: 2, total: null, change: null, public_services: [], rows: [
        row({ id: 'd1', service_name: 'Discord', count: null, day: null, change: null, status: 'target', message: 'This account does not see "Wrong".', can_read: true, target: { value: 'Wrong', label: 'Discord server to count', where: 'The name.' } }),
        row({ id: 'f1', service_name: 'Facebook', count: null, day: null, change: null, status: 'setting', message: 'A setting is empty.', can_read: true, guide: '/connections/services/facebook/setup?at=choose' })] });
    assert.deepEqual(m.errors, []);
    assert.equal(m.find((n) => n.tag === 'input' && n.props.maxlength === '200').length, 1);
    assert.equal(m.find((n) => n.tag === 'a' && n.props.href === '/connections/services/facebook/setup?at=choose').length, 1);
});

test('a member sees the numbers with no settings, and a person sees the own reach', async () => {
    const { m } = await mounted({ can_manage: false, counted: 1, waiting: 0, total: 5210, change: 12, public_services: [], rows: [row()] });
    assert.deepEqual([m.errors, m.find((n) => n.tag === 'button').length, m.find((n) => n.tag === 'details').length], [[], 0, 0]);
    const own = await mounted({ can_manage: true, counted: 0, waiting: 0, total: null, change: null, public_services: [], rows: [] }, {});
    assert.match(own.m.text(), /My reach.*No account that counts followers is connected yet/s);
    assert.deepEqual([own.m.errors, own.calls[0][1]], [[], '/connections/reach']);
});

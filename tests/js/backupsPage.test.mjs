// node --experimental-vm-modules --test tests/js/backupsPage.test.mjs
//
// Rows W-0511, W-0513: the Backups page mounted with its real plan cards and drive list. The network
// is a stub. The owner sets a plan, picks an attached drive, starts a copy and a restore test, and lets
// the drive go. Every state of the drive has its own words, and a person who is not the owner has no
// button. No raw key and no unfilled {name} shows.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { localeFormat } from '../../resources/js/composables/useLocaleFormat.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const noop = () => {};
const textIn = (n) => (n.text ?? '') + (n.children || []).map(textIn).join('');
const plan = (kind, more = {}) => ({ kind, enabled: true, every: 'hourly', hour: 3, weekday: 0, timezone: 'UTC', keep: null, keep_days: 0, next: '2027-02-10T13:00:00Z', has_backup: true, run: null, test: null, test_waits: false, ...more });
const DRIVE = { uuid: '1234-ABCD', label: 'Big', format: 'exfat', bytes: 7e12 };
const summary = (more = {}) => ({
    ready: true, can_manage: true, target_set: false, target: null, database: null, make: { last: null, last_good: null },
    kinds: [{ kind: 'people', last_backup: { made_at: '2027-02-10T12:00:00Z', bytes: 4096 }, last_check: null, last_delivery: null, last_good_delivery: null }],
    plans: { ready: true, kinds: [plan('people'), plan('matrix'), plan('files', { every: 'daily', test: { status: 'done', at: '2027-02-02T03:00:00Z', detail: null } }),
        plan('database', { enabled: false, every: 'weekly', next: null, has_backup: false, run: { status: 'running', at: '2027-02-10T11:00:00Z', detail: null, progress: { done: 3, total: 40 } } })] },
    drive: { helper: 'running', drives: [DRIVE], chosen: null, resting: false }, ...more,
});
const onDrive = (state, more = {}) => summary({ target_set: true, target: { kind: 'drive', destination: DRIVE.uuid, label: 'Big', folder: 'statecraft-backups-0a1b2c3d', has_secret: false },
    drive: { helper: 'running', drives: [DRIVE], chosen: { uuid: DRIVE.uuid, folder: 'statecraft-backups-0a1b2c3d', state, free: 5e12, bytes: 7e12 }, resting: false, ...more } });

async function show(props) {
    const calls = [];
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: async (url, o) => { calls.push([o.method, url, o.body ? JSON.parse(o.body) : null]); return { ok: true, json: async () => props }; } },
            '@/lib/csrf': { csrfFetch: async (url, o) => { calls.push([o.method, url, o.body ? JSON.parse(o.body) : null]); return { ok: true, json: async () => props }; } },
            '@/composables/useLocaleFormat': { localeFormat },
            '../composables/useLocaleFormat.js': { localeFormat },
            '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) }, usePage: () => ({ props: {} }), router: {} },
            '@/Components/Node/NodeFrame.vue': { default: { setup: (_, { slots }) => () => h('main', null, slots.default?.()) } },
            '@/Components/Flows/FlowLaunchCards.vue': { default: { setup: () => () => null } },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: false }), location: { pathname: '/node/backups' } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {}, lang: 'en' }, getElementById: () => null },
            localStorage: { getItem: () => null, setItem: noop }, navigator: { clipboard: { writeText: async () => {} } }, setInterval: () => 0, clearInterval: noop,
        },
    });
    const m = mount(await loader.load('resources/js/Pages/Node/Backups.vue'), props);
    await settle(6);
    const press = async (words, at = 0) => {
        const b = m.find((n) => n.tag === 'button' && textIn(n).includes(words));
        assert.ok(b[at], 'button: ' + words);
        await (b[at].props.onClick)({ preventDefault: noop });
        await settle(6);
    };
    return { m, calls, press };
}
const raw = (text) => [...text.matchAll(/\bc_[a-z]+\.[a-z0-9_]+|\{[a-z_]+\}/g)].map((x) => x[0]);

test('the plan cards say when each kind runs, and the owner starts a copy and a restore test', async () => {
    const { m, calls, press } = await show(summary());
    const text = m.text();
    assert.deepEqual(m.errors, []);
    assert.deepEqual(raw(text), []);
    for (const words of ['Runs every hour.', 'Runs every day at', 'Does not run by itself.', '3 of 40 tables', 'Passed', 'Next backup']) assert.ok(text.includes(words), words);
    await press('Test a restore');
    assert.deepEqual(calls.at(-1), ['POST', '/node/backups/test', { kind: 'people' }]);
    await press('Back up now', 1);
    assert.deepEqual(calls.at(-1), ['POST', '/node/backups/make', { kind: 'matrix' }]);
    // The form of the whole database: it opens as "never by itself" and saves what the owner picks.
    await press('Change the plan', 3);
    assert.ok(m.text().includes('Never by itself') && m.text().includes('Copies to keep on this box'));
    const form = m.find((n) => n.tag === 'form')[0];
    await form.props.onSubmit({ preventDefault: noop });
    await settle(4);
    // No second place is set, so the days there are not sent: a drive chosen later starts with its own number of days.
    assert.deepEqual(calls.at(-1), ['POST', '/node/backups/plan', { kind: 'database', enabled: false, hour: 3, weekday: 0, keep: null }]);
});

test('the drive is picked from the list, and a box with no drive program shows the one command', async () => {
    const { m, calls, press } = await show(summary());
    await press('Set a second place');
    assert.ok(m.text().includes('Big') && m.text().includes('format exfat') && m.text().includes('It never lists, opens or changes anything else there.'));
    await press('Big');
    await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
    await settle(4);
    assert.deepEqual([calls.at(-1)[1], calls.at(-1)[2].kind, calls.at(-1)[2].destination], ['/node/backups/target', 'drive', DRIVE.uuid]);
    const none = await show(summary({ drive: { helper: 'missing', drives: [], chosen: null, resting: false } }));
    await none.press('Set a second place');
    assert.ok(none.m.text().includes('sudo python3 scripts/ops/backup_drive.py install'));
});

test('every state of the drive has words, and the owner lets it go before unplugging it', async () => {
    for (const state of ['none', 'ready', 'absent', 'resting', 'letting_go', 'folder_taken', 'mount_failed', 'read_only']) {
        const { m } = await show(onDrive(state, { resting: state === 'resting' }));
        assert.deepEqual(m.errors, [], state);
        assert.deepEqual(raw(m.text()), [], state);
    }
    for (const helper of ['missing', 'stopped']) assert.deepEqual(raw((await show(onDrive('ready', { helper }))).m.text()), [], helper);
    const { m, calls, press } = await show(onDrive('ready'));
    assert.ok(m.text().includes('statecraft-backups-0a1b2c3d') && m.text().includes('Free room'));
    await press('Get ready to unplug');
    assert.deepEqual(calls.at(-1), ['POST', '/node/backups/drive/rest', { rest: true }]);
    // With a drive the days at the second place show in the form and are sent.
    await press('Change the plan', 2);
    assert.ok(m.text().includes('Days to keep'));
    await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
    await settle(4);
    assert.equal(calls.at(-1)[1], '/node/backups/plan');
    assert.equal(calls.at(-1)[2].keep_days, 0);
});

test('a person who is not the owner reads the plan and has no button', async () => {
    const { m } = await show({ ...summary(), can_manage: false, drive: null });
    assert.ok(m.text().includes('Runs every hour.'));
    assert.equal(m.find((n) => n.tag === 'button').length, 0);
});

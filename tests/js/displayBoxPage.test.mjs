// node --experimental-vm-modules --test tests/js/displayBoxPage.test.mjs
//
// Lane display (W-0741, W-0730): the Display box page and the notice for a USB drive, mounted with
// the answers of a fake box: a drive that is plugged in, a locked drive, a box with no Bluetooth, a
// pairing asked for in words, and a speaker that takes the sound.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const noop = () => {};
const slot = { default: { props: ['title', 'intro'], setup: (p, { slots }) => () => h('section', [p.title, slots.default?.()]) } };

function box(answers, { url = '/display/box' } = {}) {
    const log = [], focused = [], ticks = [];
    const fetch = async (path, opts = {}) => {
        const u = String(path).split('?')[0], method = opts.method || 'GET';
        log.push(`${method} ${u}${opts.body && opts.body !== '{}' ? ' ' + opts.body : ''}`);
        const a = answers[`${method} ${u}`];
        const body = typeof a === 'function' ? a(opts.body ? JSON.parse(opts.body) : {}) : a;
        return { ok: body !== undefined, status: body === undefined ? 404 : 200, json: async () => body ?? {} };
    };
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { usePage: () => ({ url, props: {} }) },
            '@/lib/csrf': { csrfFetch: fetch },
            '@/Components/Frame/SpaceHead.vue': slot, '@/Components/Frame/FrameCard.vue': slot, '@/Components/Frame/EmptyState.vue': slot,
            '@/Components/Flows/FlowLaunchCards.vue': { default: { props: ['surface'], setup: (p) => () => h('i', { 'data-surface': p.surface }) } },
            '@/Components/Display/BoxDriveBrowser.vue': { default: { props: ['drive'], setup: (p) => () => h('b', 'files of ' + p.drive.label) } },
        },
        globals: {
            fetch, URLSearchParams, clearInterval: noop, setInterval: (fn, ms) => { ticks.push({ fn, ms }); return 1; },
            document: { getElementById: (id) => ({ focus: () => focused.push(id) }) },
            sessionStorage: { getItem: () => null, setItem: noop },
        },
    });
    return { loader, log, focused, ticks };
}
const STICK = { id: 'sdb1', disk: 'sdb', label: 'STICK', size: 8e9, mounted: false, read_only: false, locked: false };
const SPEAKER = { address: 'AA:BB:CC:DD:EE:01', name: 'Kitchen speaker', kind: 'speaker', paired: true, connected: false };
const HEADSET = { address: 'AA:BB:CC:DD:EE:02', name: 'Blue headset', kind: 'headset', paired: false, connected: false };
const ON = { present: true, powered: true };
const PROPS = { level: 'manager', available: true, guest_pair: false };

const textOf = (n) => (n.type === 'text' ? n.text : n.type === 'comment' ? '' : n.children.map(textOf).join('')).trim();

async function page(answers, props = {}, opts = {}) {
    const b = box({ 'GET /display/box/drives': { drives: [] }, 'GET /display/box/bluetooth': { devices: [], adapter: ON }, ...answers }, opts);
    const m = mount(await b.loader.load('resources/js/Pages/Personal/DisplayBox.vue'), { ...PROPS, ...props });
    await settle();
    assert.deepEqual(m.errors, []);
    return { ...b, m, button: (words) => m.find((n) => n.tag === 'button' && textOf(n) === words) };
}

test('a drive opens read only from the notice, and a drive with a password has no Open button', async () => {
    const answers = { 'GET /display/box/drives': { drives: [STICK] }, 'POST /display/box/drives/mount': { id: 'sdb1', mounted: true, read_only: true } };
    const p = await page(answers, {}, { url: '/display/box?open=sdb1' });
    assert.ok(p.log.includes('POST /display/box/drives/mount {"id":"sdb1","write":false}'), p.log.join('\n'));
    assert.match(p.m.text(), /files of STICK/);
    assert.match(p.m.text(), /Nothing on a drive runs/);
    const locked = await page({ 'GET /display/box/drives': { drives: [{ ...STICK, locked: true }] } });
    assert.match(locked.m.text(), /locked with a password/);
    assert.deepEqual([p.button('Open').length, locked.button('Open').length, locked.button('Eject').length], [1, 0, 1]);
});

test('a drive that another program opened goes through the box again before its files show', async () => {
    const p = await page({ 'GET /display/box/drives': { drives: [{ ...STICK, mounted: true }] }, 'POST /display/box/drives/mount': { id: 'sdb1', mounted: true, read_only: true } });
    p.button('Open')[0].props.onClick();
    await settle();
    assert.ok(p.log.includes('POST /display/box/drives/mount {"id":"sdb1","write":false}'), p.log.join('\n'));
    assert.match(p.m.text(), /files of STICK/);
    const busy = await page({ 'GET /display/box/drives': { drives: [{ ...STICK, mounted: true }] } }); // the box refuses
    busy.button('Open')[0].props.onClick();
    await settle();
    assert.doesNotMatch(busy.m.text(), /files of STICK/);
});

test('a box with no Bluetooth says so', async () => {
    const p = await page({ 'GET /display/box/bluetooth': { devices: [], adapter: { present: false, powered: false } } });
    assert.match(p.m.text(), /This box has no Bluetooth/);
    assert.equal(p.m.find((n) => n.props['data-surface'] === 'display.box.bluetooth').length, 1, 'the guide');
});

test('a pairing asked for in words looks for the device and leaves the press to the person', async () => {
    const p = await page({ 'POST /display/box/bluetooth/scan': { devices: [SPEAKER, HEADSET], adapter: ON } }, { look_for: { name: '', kind: 'headset' } });
    assert.match(p.m.text(), /Found Blue headset\. Press Pair to go on\./);
    assert.deepEqual(p.focused, ['dbx-pair-AA:BB:CC:DD:EE:02']);
    assert.ok(!p.log.some((l) => l.includes('/pin') || l.includes('/act')), 'words alone pair nothing');
    const none = await page({ 'POST /display/box/bluetooth/scan': { devices: [SPEAKER], adapter: ON } }, { look_for: { name: '', kind: 'headset' } });
    assert.match(none.m.text(), /did not find that device/);
});

test('a connected speaker takes the sound, and the page says so', async () => {
    const p = await page({ 'GET /display/box/bluetooth': { devices: [SPEAKER], adapter: ON }, 'POST /display/box/bluetooth/act': { ...SPEAKER, connected: true, sound: true } });
    const connect = p.button('Connect')[0];
    await connect.props.onClick();
    await settle();
    assert.match(p.m.text(), /Kitchen speaker is connected\. The sound of this display plays on it\./);
});

test('the notice shows when a drive is plugged in, not for one that was there before', async () => {
    let drives = [STICK];
    const b = box({ 'GET /display/box/touch': { drive_poll_seconds: 5 }, 'GET /display/box/drives': () => ({ drives }), 'POST /display/box/drives/eject': { ejected: true } });
    const m = mount(await b.loader.load('resources/js/Components/Display/DriveNotice.vue'));
    await settle();
    assert.equal(b.ticks[0].ms, 5000);
    assert.equal(m.find((n) => n.props.role === 'status').length, 0);
    drives = [STICK, { ...STICK, id: 'sdc1', label: 'PHOTOS' }];
    await b.ticks[0].fn();
    await settle();
    assert.match(m.text(), /A USB drive was plugged in: PHOTOS\./);
    assert.equal(m.find((n) => n.tag === 'a')[0].props.href, '/display/box?open=sdc1');
    drives = [STICK];
    await b.ticks[0].fn();
    await settle();
    assert.equal(m.find((n) => n.props.role === 'status').length, 0, 'the notice goes when the drive goes');
    const asked = () => b.log.filter((l) => l === 'GET /display/box/drives').length, before = asked();
    await Promise.all([b.ticks[0].fn(), b.ticks[0].fn(), b.ticks[0].fn()]);
    assert.equal(asked(), before + 1, 'a slow box gets one question at a time');
});

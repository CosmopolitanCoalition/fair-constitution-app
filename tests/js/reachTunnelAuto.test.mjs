// node --experimental-vm-modules --test tests/js/reachTunnelAuto.test.mjs
//
// W-0616 - the open point of the guide for a new node owner: the page "Reach from outside"
// (Pages/Node/Reach.vue). Step 3 is no terminal step any more. The box starts the tunnel by itself
// after Save; the page shows where that stands and lets the operator ask again. The commands stay
// under a closed part for a box installed without its helper service, and that part opens by
// itself when the helper did not answer.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { OWNER_GUIDE_STEPS } from '../../resources/js/lib/ownerGuide.js';

const CAT = englishCatalogue();
const en = (key) => CAT['c_personal.' + key];
const COMMANDS = { write: 'docker compose exec app php artisan node:tunnel-token', start: 'docker compose --profile tunnel up -d tunnel', logs: 'docker compose --profile tunnel logs --tail 40 tunnel', stop: 'docker compose --profile tunnel stop tunnel', remove: 'docker compose exec app php artisan node:tunnel-token --remove' };
const base = (tunnel, over = {}) => ({ ready: true, can_manage: true, method: 'tunnel', host: 'home.example.org', token_stored: true, last_check: null,
    service_url: 'http://nginx:80', check_path: '/reach-check', token_file: 'storage/app/tunnel/token', commands: COMMANDS, tunnel, stated_address: null, network_check: null, ...over });

async function page(props, answer = null) {
    const calls = [];
    const loader = createLoader({
        stubs: {
            '@/composables/useSetupSubmit': { useSetupSubmit: () => ({ busy: { value: false }, error: { value: '' }, errors: { value: {} }, send: () => {} }) },
            '@/Components/Ui/RadioGroup.vue': { default: { render: () => null } },
            '@/Components/Node/NodeFrame.vue': { default: { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.default?.()]) } },
            '@/Components/Ui/Btn.vue': { default: { inheritAttrs: false, props: ['variant', 'disabled', 'type'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, disabled: p.disabled }, slots.default?.()) } },
            '@/Components/Ui/Field.vue': { default: { props: ['label'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f' })]) } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '@/Components/Reach/ReachCheckStep.vue': { default: { render: () => null } },
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value', 'hint'], setup: (p) => () => h('div', { 'data-copy': p.value }, [p.label, ' ', p.value]) } },
            '@/Components/Wizard/SecretInput.vue': { default: { render: () => null } },
            '@/lib/csrf': { csrfFetch: async (path, init) => { calls.push([path, init.method, JSON.parse(init.body || 'null')]); return { ok: true, json: async () => answer ?? props }; } },
        },
        globals: { fetch: async (path) => { calls.push([path, 'GET', null]); return { ok: true, json: async () => answer ?? props }; } },
    });
    const Page = await loader.load('resources/js/Pages/Node/Reach.vue');
    const m = mount(Page, props);
    await settle(4);
    return { m, calls };
}
const textIn = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const button = (m, words) => m.find((n) => n.tag === 'button' && textIn(n).includes(words))[0];
const byHand = (m) => m.find((n) => n.tag === 'details' && n.props['data-tunnel-by-hand'] !== undefined)[0];
const tunnelMark = (m) => m.find((n) => n.props && n.props['data-tunnel'] !== undefined)[0].props['data-tunnel'];

test('after Save the page says the box is starting the tunnel, and the commands stay closed', async () => {
    const { m, calls } = await page(base({ state: 'unknown', waiting: 'start', silent: false, lines: ['A request to start it waits for the host step. The host step runs on the box itself.'], reported_at: null }),
        base({ state: 'running', waiting: null, silent: false, lines: ['The host reports it running.'], reported_at: '2026-12-22T10:00:00Z' }));
    assert.deepEqual(m.errors, []);
    const text = m.text();
    assert.ok(text.includes(en('tun_auto_title')) && text.includes(en('tun_auto_note')), text);
    assert.equal(tunnelMark(m), 'starting');
    assert.ok(text.includes(en('tun_auto_starting')));
    assert.ok(!byHand(m).props.open, 'the commands are a closed part');
    // The old words of the terminal step are not the step any more.
    assert.ok(!text.includes('This page cannot start the tunnel for you.'));

    // Read the state again: the page asks the box and shows that the tunnel runs.
    button(m, en('tun_auto_reread')).props.onClick();
    await settle(4);
    assert.equal(JSON.stringify(calls.at(-1)), JSON.stringify(['/node/reach/data', 'GET', null]));
    assert.equal(tunnelMark(m), 'running');
    assert.ok(m.text().includes(en('tun_auto_running')) && m.text().includes('The host reports it running.'));
    // The operator can ask again, or stop it, from the page.
    button(m, en('tun_auto_stop')).props.onClick();
    await settle(3);
    assert.equal(JSON.stringify(calls.at(-1)), JSON.stringify(['/node/reach/tunnel', 'POST', { action: 'stop' }]));
    button(m, en('tun_auto_start')).props.onClick();
    await settle(3);
    assert.equal(JSON.stringify(calls.at(-1)), JSON.stringify(['/node/reach/tunnel', 'POST', { action: 'start' }]));
    m.unmount();
});

test('a helper service that did not answer opens the commands to run by hand', async () => {
    const { m } = await page(base({ state: 'unknown', waiting: 'start', silent: true, lines: [], reported_at: null }));
    assert.equal(tunnelMark(m), 'silent');
    assert.ok(m.text().includes(en('tun_auto_silent')));
    const part = byHand(m);
    assert.equal(part.props.open, true);
    const shown = m.find((n) => n.props && n.props['data-copy']).map((n) => n.props['data-copy']);
    for (const c of Object.values(COMMANDS)) assert.ok(shown.includes(c), c);
    m.unmount();
});

test('a person who is not the operator reads the state and has no control; every state has words', async () => {
    const { m } = await page(base({ state: 'stopped', waiting: null, silent: false, lines: [], reported_at: null }, { can_manage: false }));
    // The steps are the operator's. A reader sees the address card only.
    assert.equal(button(m, en('tun_auto_start')), undefined);
    for (const k of ['unknown', 'starting', 'stopping', 'running', 'stopped', 'unhealthy', 'silent']) assert.equal(typeof en('tun_auto_' + k), 'string', k);
    m.unmount();
});

test('the guide step about outside access names the reach page and no terminal', () => {
    const step = OWNER_GUIDE_STEPS.find((s) => s.id === 'outside');
    assert.deepEqual(step.pages, ['node-reach']);
    for (let i = 1; i <= step.lines; i++) assert.doesNotMatch(en(`ogd_outside_${i}`), /terminal|command/i, `ogd_outside_${i}`);
    assert.equal(en('ogd_outside_4'), 'Paste the address and the token on the page and press Save. The box starts the tunnel by itself.');
    assert.match(en('tun_auto_note'), /starts the tunnel by itself/);
    // The lesson of the page says the same.
    assert.match(en('lrn_node_reach_s2_detail'), /starts the tunnel by itself/);
    assert.doesNotMatch(en('lrn_node_reach_not'), /cannot start the tunnel/);
    const learn = readFileSync(new URL('../../resources/js/registry/pageLearn.js', import.meta.url), 'utf8');
    assert.match(learn, /'node-reach': \{ controls: \['c_personal\.tun_save', 'c_personal\.tun_auto_title', 'c_personal\.tun_check_now'\]/);
});

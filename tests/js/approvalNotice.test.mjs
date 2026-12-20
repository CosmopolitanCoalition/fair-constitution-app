// node --experimental-vm-modules --test tests/js/approvalNotice.test.mjs
//
// Work row W-0916: the phone notice of a new approval card opens the assistant drawer on that card.
// The node pins the signal and its address (tests/Feature/ApprovalSignalTest.php). Here: the address
// names the card, the drawer opens on it at a phone width, reads it from the node, and decides it with
// the same call as every card. The background worker keeps the address on this node (sw-rules safePath).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import 'vue'; // loaded before the fake document below, as in the browser

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const ID = '0b8f6c1e-2d3a-4b5c-8d9e-0f1a2b3c4d5e';
const ORIGIN = 'https://box.example.test';

const gets = [];
const posts = [];
let card = { id: ID, title: 'Run: Scheduling', detail: 'Lunch with Sam', risk: 'normal', expires_at: 'x' };
globalThis.window = {
    location: { pathname: '/workspace' },
    localStorage: { getItem: () => null, setItem: () => {} },
    axios: {
        get: async (url) => {
            // The drawer reads its conversation while it is open. This node holds none.
            if (url === '/assistant-conversation') return { data: { id: null, rev: null, changed: false, turns: [] } };
            gets.push(url);
            if (!card) throw Object.assign(new Error('gone'), { response: { status: 404 } }); return { data: card }; },
        post: async (url, body) => { posts.push({ url, body }); return { data: { ran: 'Booked: Lunch with Sam' } }; },
    },
};
globalThis.document = { documentElement: { lang: 'en', dataset: { device: 'phone' } }, addEventListener: () => {}, querySelectorAll: () => [], querySelector: () => null, title: 'Today' };
const { cardFromAddress, useAssistant } = await import('../../resources/js/composables/useAssistant.js');

test('the address of the notice names one card, and nothing else does', () => {
    assert.equal(cardFromAddress('/workspace?assistant_card=' + ID), ID);
    assert.equal(cardFromAddress(ORIGIN + '/workspace?x=1&assistant_card=' + ID.toUpperCase()), ID);
    for (const bad of ['/workspace', '/workspace?assistant_card=1', '/workspace?assistant_card=' + ID + 'x', null, '']) assert.equal(cardFromAddress(bad), null, String(bad));
});

test('the drawer opens on the card, reads it from the node, and decides it with the one call', async () => {
    const api = useAssistant();
    assert.equal(api.isOpen.value, false);
    assert.equal(await api.openOnCard(cardFromAddress('/workspace?assistant_card=' + ID)), true);
    assert.equal(api.isOpen.value, true, 'the drawer is open');
    assert.deepEqual(gets, ['/workspace/overlay/card/' + ID]);
    assert.equal(api.cardInFront.value.approval.title, 'Run: Scheduling', 'the card is in front');
    await api.decide(api.cardInFront.value, true);
    assert.deepEqual(posts[0], { url: '/workspace/overlay/decide', body: { id: ID, approve: true } });
    assert.equal(api.cardInFront.value.decision, 'approved');
    // A card that is decided elsewhere or past its time says so.
    card = null;
    const other = '1b8f6c1e-2d3a-4b5c-8d9e-0f1a2b3c4d5e';
    assert.equal(await api.openOnCard(other), false);
    assert.equal(api.cardInFront.value.decision, 'gone');
    api.close(); // the poll of the open drawer stops
});

test('the drawer watches the address of the page and shows the card above the thread', () => {
    const drawer = read('resources/js/Components/Node/AssistantDrawer.vue');
    assert.match(drawer, /watch\(\(\) => page\.url, url => \{ const id = cardFromAddress\(url\); if \(id\) openOnCard\(id\); \}, \{ immediate: true \}\)/);
    assert.match(drawer, /<section v-if="cardInFront"[^>]*data-card-in-front/);
    assert.match(drawer, /@click="decide\(cardInFront, true\)"/);
    assert.match(read('app/Services/Assistant/Approvals.php'), /return '\/workspace\?assistant_card='\.\$id;/, 'the node makes the same address');
});

test('the background worker keeps the address of the card on this node', () => {
    const context = vm.createContext({ URL });
    vm.runInContext(read('public/sw-rules.js'), context);
    const { safePath } = context.swRules;
    assert.equal(safePath('/workspace?assistant_card=' + ID, ORIGIN), ORIGIN + '/workspace?assistant_card=' + ID);
    assert.equal(safePath('https://other.example.test/workspace?assistant_card=' + ID, ORIGIN), ORIGIN + '/system/app');
});

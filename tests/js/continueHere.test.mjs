// node --test tests/js/continueHere.test.mjs
//
// Pin: Continue here (W-0589). What the browser may send as "where I was", when the
// Continue card shows, and how often the writer writes.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    EXCLUDED, WRITE_GAP_MS, admitAddress, cardFor, createContinueWriter, isExcluded, pageFor, safeItem, safeQuery,
} from '../../resources/js/lib/continueHere.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const NOW = Date.parse('2026-12-22T12:00:00Z');
const record = (over = {}) => ({
    id: 'r1', path: '/workspace/notes', href: '/workspace/notes', item: null,
    device: 'device-aaaa', device_kind: 'phone', seen_at: '2026-12-22T11:00:00Z', ...over,
});
const here = (over = {}) => ({ device: 'device-bbbb', address: '/workspace/tasks', now: NOW, ...over });

test('only an address of the page registry, or one under a registry page, is sent', () => {
    assert.equal(admitAddress('/workspace/notes'), '/workspace/notes');
    assert.equal(admitAddress('/workspace/notes/12'), '/workspace/notes/12');
    assert.equal(pageFor('/workspace/notes/12').id, 'workspace-notes');
    assert.equal(pageFor('/civic/record?tab=settings').id, 'profile-settings');
    assert.equal(admitAddress('/no-such-page'), null);
    assert.equal(admitAddress('https://example.test/workspace/notes'), null);
    assert.equal(admitAddress('//example.test/workspace/notes'), null);
});

test('sign-in pages, ballot pages, pages that show a secret and operator pages are never sent', () => {
    for (const address of ['/login', '/login/verify', '/register', '/pair', '/operator', '/operator/dns', '/node', '/node/health',
        '/setup/operator', '/assistant-keys', '/connections', '/connections/security', '/settings/domains', '/settings/interfaces',
        '/elections/open-ballot', '/elections/ranked-ballot', '/elections/0b6f7d0e-1111-4222-8333-444455556666/ranked-ballot', '/display/home']) {
        assert.equal(admitAddress(address), null, address);
        assert.equal(isExcluded(address), true, address);
    }
});

test('a query string value that looks secret is dropped', () => {
    assert.equal(safeQuery('tab=settings'), 'tab=settings');
    assert.equal(safeQuery('tab=settings&token=abc123'), 'tab=settings');
    assert.equal(safeQuery('code=123456&signature=abcdef'), null);
    assert.equal(safeQuery('next=AbCdEfGhIjKlMnOpQrStUvWxYz012345'), null);
    assert.equal(safeQuery('who=0b6f7d0e-1111-4222-8333-444455556666'), 'who=0b6f7d0e-1111-4222-8333-444455556666');
    assert.equal(admitAddress('/workspace/notes?view=list&api_key=sk-live-1'), '/workspace/notes?view=list');
});

test('a ballot, a secret or an item marked secret is never the item in front', () => {
    assert.deepEqual(safeItem({ kind: 'note', id: 12, title: ' Shopping ' }), { kind: 'note', id: '12', title: 'Shopping' });
    assert.equal(safeItem({ kind: 'ballot', id: '1', title: 'x' }), null);
    assert.equal(safeItem({ kind: 'ranking', id: '1' }), null);
    assert.equal(safeItem({ kind: 'password', id: '1' }), null);
    assert.equal(safeItem({ kind: 'api_key', id: '1' }), null);
    assert.equal(safeItem({ kind: 'note', id: '1', secret: true }), null);
    assert.equal(safeItem(null), null);
});

test('the card shows a record of another device', () => {
    const card = cardFor(record({ item: { kind: 'note', id: '12', title: 'Shopping' } }), here());
    assert.equal(card.href, '/workspace/notes');
    assert.equal(card.pageLabel, 'Notes');
    assert.equal(card.itemTitle, 'Shopping');
    assert.equal(card.deviceKind, 'phone');
});

test('W-0589: the card names the open draft of the item in front, and only that item', () => {
    const card = cardFor(record({ item: { kind: 'note', id: '12', title: 'Shopping' }, draft: { key: 'note:12', at: '2026-12-20T10:00:00Z' } }), here());
    assert.deepEqual(card.item, { kind: 'note', id: '12', title: 'Shopping' });
    assert.deepEqual(card.draft, { key: 'note:12', at: '2026-12-20T10:00:00Z' });
    assert.equal(JSON.stringify(card).includes('text'), false, 'the card never carries draft text');
    // A draft key of another item, or a draft with no item, is not offered.
    assert.equal(cardFor(record({ item: { kind: 'note', id: '12' }, draft: { key: 'note:13', at: null } }), here()).draft, null);
    assert.equal(cardFor(record({ draft: { key: 'note:12', at: null } }), here()).draft, null);
});

test('the card does not show for a record of this device', () => {
    assert.equal(cardFor(record(), here({ device: 'device-aaaa' })), null);
});

test('the card does not show on the page it offers', () => {
    assert.equal(cardFor(record(), here({ address: '/workspace/notes' })), null);
    assert.equal(cardFor(record(), here({ address: '/workspace/notes?token=zzz' })), null);
    const withItem = record({ item: { kind: 'note', id: '12', title: 'Shopping' } });
    // Same page and the same item in front: nothing to continue.
    assert.equal(cardFor(withItem, here({ address: '/workspace/notes', item: { kind: 'note', id: 12 } })), null);
    // Same page, but the item of the other device is not in front here.
    assert.equal(cardFor(withItem, here({ address: '/workspace/notes' })).itemTitle, 'Shopping');
});

test('the card does not show when there is no record, when it is old, dismissed or not to be recorded', () => {
    assert.equal(cardFor(null, here()), null);
    assert.equal(cardFor(record({ seen_at: '2026-12-21T23:00:00Z' }), here()), null);
    assert.equal(cardFor(record(), here({ dismissed: ['r1'] })), null);
    assert.equal(cardFor(record({ path: '/login', href: '/login' }), here()), null);
    assert.equal(cardFor(record({ path: '/no-such-page', href: '/no-such-page' }), here()), null);
});

test('the writer sends the last visit, at most once per 20 seconds', () => {
    let clock = 0;
    let due = null;
    const sent = [];
    const writer = createContinueWriter({
        send: (visit) => sent.push(visit.address),
        now: () => clock,
        setTimer: (fn, ms) => { due = { fn, at: clock + ms }; return due; },
        clearTimer: () => { due = null; },
    });
    const advance = (ms) => { clock += ms; if (due && due.at <= clock) { const { fn } = due; due = null; fn(); } };

    writer.visit({ address: '/a', item: null });
    writer.visit({ address: '/b', item: null });
    assert.deepEqual(sent, []);
    advance(1500);
    assert.deepEqual(sent, ['/b']);

    writer.visit({ address: '/c', item: null });
    advance(5000);
    writer.visit({ address: '/d', item: null });
    advance(WRITE_GAP_MS - 5001);
    assert.deepEqual(sent, ['/b'], 'nothing more inside 20 seconds');
    advance(1);
    assert.deepEqual(sent, ['/b', '/d']);

    // The same visit is not sent twice. A cancelled visit is not sent.
    writer.visit({ address: '/d', item: null });
    advance(WRITE_GAP_MS);
    writer.visit({ address: '/e', item: null });
    writer.cancel();
    advance(WRITE_GAP_MS);
    assert.deepEqual(sent, ['/b', '/d']);
});

test('the browser and the server hold the same list of pages that are never recorded', () => {
    const php = readFileSync(path.join(root, 'app/Services/Continuity/ContinueHere.php'), 'utf8');
    const block = php.match(/public const EXCLUDED = \[([\s\S]*?)\];/)[1].replace(/^\s*\/\/.*$/gm, '');
    const server = [...block.matchAll(/'([^']+)'/g)].map((m) => m[1]);
    assert.deepEqual([...server].sort(), [...EXCLUDED].sort());
});

test('the card and the composable keep to their own files and use the shared rules', () => {
    const card = readFileSync(path.join(root, 'resources/js/Components/Continue/ContinueCard.vue'), 'utf8');
    assert.match(card, /useContinue/);
    assert.match(card, /c_personal\.cth_open/);
    assert.match(card, /c_personal\.cth_dismiss/);
    const composable = readFileSync(path.join(root, 'resources/js/composables/useContinue.js'), 'utf8');
    assert.match(composable, /nextPollDelay/);
    assert.match(composable, /AbortController/);
    const words = JSON.parse(readFileSync(path.join(root, 'resources/js/i18n/locales/en/c_personal.json'), 'utf8'));
    for (const key of ['cth_region', 'cth_line_item', 'cth_line_page', 'cth_from_phone', 'cth_from_tablet', 'cth_from_desktop', 'cth_from_tv', 'cth_from_car', 'cth_open', 'cth_dismiss']) {
        assert.ok(words[key], key);
        assert.ok(!words[key].includes('—'), key);
    }
});

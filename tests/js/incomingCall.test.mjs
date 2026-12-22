/* W-0548 - a phone receives a call in the app: the page rings while the call is new, and the notice
   of the call opens the page with the call. A phone with no push address is told so in plain words. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { incomingCall, FROM_NOTICE_MS, RING_MS } from '../../resources/js/lib/incomingCall.js';

const T = Date.parse('2026-12-22T12:00:00Z');
const ago = ms => new Date(T - ms).toISOString();
const ring = (messages, options = {}) => incomingCall(messages, { now: T, ...options })?.id ?? null;
const call = { id: 'c', kind: 'call', mine: false, at: ago(5000) };

test('a new call of the other person rings, also after a text', () => {
    assert.equal(ring([{ id: 'a', kind: 'text', at: ago(9000) }, call, { id: 'b', kind: 'text', at: ago(1000) }]), 'c');
});

test('my own call, an old call, a declined call and the call I am in do not ring', () => {
    assert.equal(ring([{ ...call, mine: true }]), null);
    assert.equal(ring([{ ...call, at: ago(RING_MS) }]), null);
    assert.equal(ring([call], { declined: ['c'] }), null);
    assert.equal(ring([call], { inCall: true }), null);
    assert.equal(ring([call, { ...call, id: 'd', mine: true, at: ago(100) }]), null, 'I called back');
    assert.equal(ring([{ ...call, at: 'no time' }]), null);
    assert.equal(ring(null), null);
});

test('a person who comes from the notice has more time', () => {
    assert.equal(ring([{ ...call, at: ago(RING_MS + 1000) }], { fromNotice: true }), 'c');
    assert.equal(ring([{ ...call, at: ago(FROM_NOTICE_MS) }], { fromNotice: true }), null);
});

test('the page shows Answer and Not now, and a refused push address has its own words', () => {
    const page = readFileSync(new URL('../../resources/js/Pages/Personal/Messages.vue', import.meta.url), 'utf8');
    assert.match(page, /v-if="ringing" class="dmx-ringing" role="alert"/);
    assert.match(page, /@click="startCall\(false\)">\{\{ t\('c_personal\.dmx_answer'\) \}\}/);
    const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
    for (const k of ['dmx_ringing', 'dmx_answer', 'dmx_not_now', 'phn_here_refused']) assert.ok(en[k], k);
    assert.match(readFileSync(new URL('../../resources/js/lib/phoneApp.js', import.meta.url), 'utf8'), /catch \{ return 'refused'; \}/);
    assert.match(readFileSync(new URL('../../resources/js/Pages/Personal/Notifications.vue', import.meta.url), 'utf8'), /result === 'refused'/);
});

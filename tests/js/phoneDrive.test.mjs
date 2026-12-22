/* The desk's phone (scripts/ops/fleet/phone_drive.mjs), W-0548: a text goes into the field that was
   touched, or the run stops. Two quick touches on one place are a double touch, which presses nothing. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Phone, PHONES } from '../../scripts/ops/fleet/phone_drive.mjs';

function phone(focused) {
    const sent = [], waits = [];
    const session = {
        call: async () => ({ x: 10, y: 20, disabled: false, covered: false }),
        eval: async e => (e.startsWith('Boolean(') ? focused : undefined),
        send: async (method, params) => { sent.push([method, params]); return {}; },
    };
    return { p: new Phone(session, { base: 'http://box.test', size: PHONES.usual, sleep: async ms => { waits.push(ms); } }), sent, waits };
}

test('a text is typed only into a field that has the focus', async () => {
    const good = phone(true);
    await good.p.fill('Minutes between checks', '1');
    assert.deepEqual(good.sent.at(-1), ['Input.insertText', { text: '1' }]);
    const bad = phone(false);
    await assert.rejects(bad.p.fill('Minutes between checks', '1'), /opened no text field: Minutes between checks/);
    assert.ok(!bad.sent.some(([m]) => m === 'Input.insertText'));
});

test('a touch is followed by a pause longer than a double touch', async () => {
    const { p, waits } = phone(true);
    await p.tap('Save');
    assert.ok(waits.at(-1) > 300);
});

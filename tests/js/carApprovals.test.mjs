// node --test tests/js/carApprovals.test.mjs
//
// Work row W-0917: approvals in the car layout. The node pins the window and the phone
// (tests/Feature/CarApprovalsTest.php). Here: the car reads how a card is answered from the reply,
// listens once more for a spoken yes after a card of normal risk, and never listens for a yes after a
// high-risk card, which says "Approve it on your phone".
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { carApproval } from '../../resources/js/lib/carReply.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

test('the car answers a card of normal risk by voice and a high-risk card on the phone', () => {
    const asked = (car, extra = {}) => [{ role: 'user', text: 'send it' }, { role: 'assistant', text: 'Say yes to approve it, or no.', car, ...extra }];
    assert.equal(carApproval(asked({ approve: 'voice', seconds: 8 })), 'voice');
    assert.equal(carApproval(asked({ approve: 'phone' })), 'phone');
    assert.equal(carApproval(asked(undefined)), null, 'a reply with no card');
    assert.equal(carApproval(asked({ approve: 'voice' }, { pending: true })), null, 'a reply still on its way');
    assert.equal(carApproval(asked({ approve: 'voice' }, { decision: 'approved' })), null, 'a decided card');
    assert.equal(carApproval([]), null);
});

test('the car keeps the field of the node and listens again only for a card of normal risk', () => {
    const composable = read('resources/js/composables/useAssistant.js');
    assert.match(composable, /if \(data\.car && typeof data\.car === 'object'\) slot\.car = \{ approve: data\.car\.approve === 'voice' \? 'voice' : 'phone'/);
    const voice = read('resources/js/Layouts/carVoice.js');
    assert.match(voice, /await confirmCarReply\(thread\.value, readAloud\);\s*\/\/[^\n]*\n\s*if \(carApproval\(thread\.value\) === 'voice' && speechSupported\.value\) listenForAnswer\(\);/);
    assert.doesNotMatch(voice, /carApproval\(thread\.value\) === 'phone'[^\n]*listen/, 'a high-risk card is never answered in the car');
    assert.match(read('app/Http/Controllers/Node/AssistantChatController.php'), /\$car->after\(\$uid, \$device, \$out\)/, 'every answer of a car turn passes the car rule');
});

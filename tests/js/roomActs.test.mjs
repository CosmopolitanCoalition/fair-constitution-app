// node --test tests/js/roomActs.test.mjs
//
// Work row W-0914: "raise my hand", "lower my hand", "join the hearing", "leave the room" and "mute me"
// act in a live civic room. The node names the act (app/Services/Assistant/Voice/RoomVoice.php, pinned in
// tests/Feature/RoomVoiceTest.php). This file pins the page side: the act reaches the room page from the
// room voice loop and from the drawer, and the page does it with its own hand and call controls.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { ROOM_ACT, ROOM_ACTS, callStep, captionStep, giveRoomAct, handStep, replyRoomAct } from '../../resources/js/lib/roomActs.js';

const src = async (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');

test('an answer of the drawer carries a room act only when it is one of the six and not refused', () => {
    assert.deepEqual(ROOM_ACTS, ['raise', 'lower', 'join', 'leave', 'mute', 'unmute', 'captions_on', 'captions_off']);
    for (const act of ROOM_ACTS) assert.equal(replyRoomAct({ text: 'x', room_act: act, denied: null }), act);
    assert.equal(replyRoomAct({ room_act: 'raise', denied: 'no' }), null);
    assert.equal(replyRoomAct({ room_act: 'vote yes' }), null);
    assert.equal(replyRoomAct({ text: 'x' }), null);
    assert.equal(replyRoomAct(null), null);
});

test('a room act goes to the page in front as the spoken act "room"', () => {
    const said = [];
    assert.equal(giveRoomAct('mute', (act, arg) => said.push([act, arg])), true);
    assert.equal(giveRoomAct('dance', (act, arg) => said.push([act, arg])), false);
    assert.deepEqual(said, [[ROOM_ACT, 'mute']]);
    assert.equal(ROOM_ACT, 'room');
});

test('raise my hand and lower my hand press the hand control only where the page offers it', () => {
    assert.equal(handStep('raise', { canRaise: true, raised: false }), 'raise');
    assert.equal(handStep('raise', { canRaise: true, raised: true }), null, 'a raised hand stays raised once');
    assert.equal(handStep('lower', { canRaise: true, raised: true }), 'lower');
    assert.equal(handStep('lower', { canRaise: true, raised: false }), null);
    assert.equal(handStep('raise', { canRaise: false, raised: false }), null, 'no hand control, no hand');
    assert.equal(handStep('mute', { canRaise: true }), null);
});

test('join the hearing, leave the room and mute me do what the call controls do', () => {
    assert.equal(callStep('join', { inCall: false }), 'join');
    assert.equal(callStep('join', { inCall: true }), null);
    assert.equal(callStep('leave', { inCall: true }), 'leave');
    assert.equal(callStep('leave', { inCall: false }), null);
    assert.equal(callStep('mute', { inCall: true, micOn: true }), 'toggleMic');
    assert.equal(callStep('mute', { inCall: true, micOn: false }), null, 'a closed microphone stays closed');
    assert.equal(callStep('mute', { inCall: false, micOn: true }), null);
    assert.equal(callStep('unmute', { inCall: true, micOn: false }), 'toggleMic');
    assert.equal(callStep('unmute', { inCall: true, micOn: true }), null);
    assert.equal(callStep('raise', { inCall: true }), null);
});

test('the overlay, the drawer, the hand panel and the call listen for the act', async () => {
    const overlay = await src('resources/js/Components/Jarvis/JarvisOverlay.vue');
    assert.match(overlay, /a\.act === ROOM_ACT\) sayToPage\(ROOM_ACT, a\.arg\)/);
    const drawer = await src('resources/js/composables/useAssistant.js');
    assert.match(drawer, /typeof data\.room_act === 'string' && !data\.denied[\s\S]*?new CustomEvent\('jarvis:act', \{ detail: \{ act: 'room', arg: data\.room_act \} \}\)/);
    const room = await src('resources/js/Pages/Legislature/LiveCivicRoom.vue');
    assert.match(room, /useSpoken\(ROOM_ACT,[\s\S]*?handStep\(act, \{ canRaise: !!props\.can\?\.raiseHand, raised: myHandRaised\.value \}\)[\s\S]*?floorAction\('raiseHand', \{ action: step \}\)/);
    const call = await src('resources/js/Components/Civic/Room/LiveRoom.vue');
    assert.match(call, /useSpoken\(ROOM_ACT,[\s\S]*?callStep\(act, \{ inCall: mine\.value, micOn: micEnabled\.value \}\)[\s\S]*?onJoin\(\)[\s\S]*?leave\(\)[\s\S]*?toggleMic\(\)/);
});

test('W-0935: the caption words press the caption button only when it changes something', () => {
    assert.equal(captionStep('captions_on', { on: false }), true);
    assert.equal(captionStep('captions_on', { on: true }), null);
    assert.equal(captionStep('captions_off', { on: true }), false);
    assert.equal(captionStep('captions_off', { on: false }), null);
    assert.equal(captionStep('captions_on', { on: false, can: false }), null, 'a person who may not have captions');
    assert.equal(captionStep('mute', { on: false }), null);
    for (const act of ['captions_on', 'captions_off']) {
        assert.equal(callStep(act, { inCall: true, micOn: true }), null, 'the call does nothing for ' + act);
        assert.equal(handStep(act, { canRaise: true, raised: false }), null);
    }
});

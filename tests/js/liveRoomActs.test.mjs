// node --experimental-vm-modules --test tests/js/liveRoomActs.test.mjs
//
// Work row W-0545: a person's own room by voice. The node names the act
// (app/Services/Assistant/Voice/PersonalRoomVoice.php, pinned in tests/Feature/PersonalRoomVoiceTest.php).
// This file pins the page side: the display opens the room and starts its call with the camera and the
// microphone on, the call, the broadcast panel and the guest panel each do their part with their own controls.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    LIVE_ACT, LIVE_ACTS, LIVE_BOX, LIVE_PART, PERSONAL_ROOM_ACT, followLiveAct, liveBroadcastChoice, liveBroadcastStep, liveCallStep, liveGuestStep, liveHostStep, pullLine, readLiveAct, roomPath,
} from '../../resources/js/lib/liveRoomActs.js';

const src = async (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');
const ROOM = '/civic/rooms/ab12cd34ef';

function display(currentPath) {
    const log = [];
    const io = { currentPath, visit: (p) => log.push(['visit', p]), say: (a, b) => log.push(['say', a, b]), hold: (a, b) => log.push(['hold', a, b]) };
    return { log, io };
}

test('the acts and their names match the node', async () => {
    const php = await src('app/Services/Assistant/Voice/PersonalRoomVoice.php');
    assert.match(php, new RegExp(`OPEN_ACT = '${PERSONAL_ROOM_ACT}'`));
    assert.match(php, new RegExp(`ROOM_ACT = '${LIVE_ACT}'`));
    for (const act of LIVE_ACTS) assert.match(php, new RegExp(`'${act}' => \\[`), act);
});

test('"start my personal room": the display opens the room page and the page gets "start"', () => {
    const away = display('/workspace');
    assert.equal(followLiveAct({ act: PERSONAL_ROOM_ACT, arg: ROOM }, away.io), true);
    assert.deepEqual(away.log, [['hold', LIVE_ACT, 'start'], ['visit', ROOM]]);

    const there = display(ROOM + '?guests=1');
    assert.equal(followLiveAct({ act: PERSONAL_ROOM_ACT, arg: ROOM }, there.io), true);
    assert.deepEqual(there.log, [['say', LIVE_ACT, 'start']]);
});

test('the display opens a room page only: no other address, no other site', () => {
    for (const bad of ['https://example.org/civic/rooms/ab12cd34ef', '/workspace', '/civic/rooms/new', '/civic/rooms/ab12cd34ef/post', '//example.org', null, 7]) {
        assert.equal(roomPath(bad), null, String(bad));
        const d = display('/workspace');
        assert.equal(followLiveAct({ act: PERSONAL_ROOM_ACT, arg: bad }, d.io), true);
        assert.deepEqual(d.log, [], String(bad));
    }
    assert.equal(roomPath('/civic/rooms/0b7c3d2e-1111-4a2b-9c3d-123456789abc'), '/civic/rooms/0b7c3d2e-1111-4a2b-9c3d-123456789abc');
});

test('an act of the room in front goes to the page; an unknown act and another act do not', () => {
    const d = display(ROOM);
    assert.equal(followLiveAct({ act: LIVE_ACT, arg: 'go_live' }, d.io), true);
    assert.equal(followLiveAct({ act: LIVE_ACT, arg: 'delete everything' }, d.io), true);
    assert.equal(followLiveAct({ act: LIVE_ACT, arg: 'delete:box' }, d.io), true);
    assert.equal(followLiveAct({ act: 'nav', arg: '/workspace' }, d.io), false);
    assert.equal(followLiveAct(null, d.io), false);
    assert.deepEqual(d.log, [['say', LIVE_ACT, 'go_live']]);
});

test('out of the call, "start", "go live" and "turn on my camera" join with the camera and the microphone on', () => {
    for (const act of ['start', 'go_live', 'camera_on']) {
        assert.deepEqual(liveCallStep(act, { inCall: false }), { join: true, leave: false, mic: 'on', camera: 'on' }, act);
    }
    for (const act of ['leave', 'mute', 'unmute', 'camera_off', 'stop_live', 'invite', 'admit', 'dance']) {
        assert.deepEqual(liveCallStep(act, { inCall: false }), { join: false, leave: false, mic: null, camera: null }, act);
    }
});

test('in the call each word changes only what is not already so', () => {
    const none = { join: false, leave: false, mic: null, camera: null };
    assert.deepEqual(liveCallStep('start', { inCall: true, micOn: false, cameraOn: false }), { ...none, mic: 'on', camera: 'on' });
    assert.deepEqual(liveCallStep('start', { inCall: true, micOn: true, cameraOn: true }), none);
    assert.deepEqual(liveCallStep('mute', { inCall: true, micOn: true }), { ...none, mic: 'off' });
    assert.deepEqual(liveCallStep('mute', { inCall: true, micOn: false }), none);
    assert.deepEqual(liveCallStep('unmute', { inCall: true, micOn: false }), { ...none, mic: 'on' });
    assert.deepEqual(liveCallStep('camera_on', { inCall: true, cameraOn: false }), { ...none, camera: 'on' });
    assert.deepEqual(liveCallStep('camera_off', { inCall: true, cameraOn: true }), { ...none, camera: 'off' });
    assert.deepEqual(liveCallStep('camera_off', { inCall: true, cameraOn: false }), none);
    assert.deepEqual(liveCallStep('leave', { inCall: true }), { ...none, leave: true });
    assert.deepEqual(liveCallStep('go_live', { inCall: true }), none);
});

test('"go live" starts the broadcast in the call, waits for the join out of it, and never starts a second one', () => {
    assert.equal(liveBroadcastStep('go_live', { inCall: true, phase: 'idle', ready: true }), 'start');
    assert.equal(liveBroadcastStep('go_live', { inCall: false, phase: 'idle', ready: true }), 'wait');
    assert.equal(liveBroadcastStep('go_live', { inCall: true, phase: 'live', ready: true }), null);
    assert.equal(liveBroadcastStep('go_live', { inCall: true, phase: 'idle', ready: false }), null);
    assert.equal(liveBroadcastStep('stop_live', { phase: 'live', mine: true }), 'stop');
    assert.equal(liveBroadcastStep('stop_live', { phase: 'starting', mine: true }), 'stop');
    assert.equal(liveBroadcastStep('stop_live', { phase: 'live', mine: false }), null);
    assert.equal(liveBroadcastStep('stop_live', { phase: 'idle', mine: true }), null);
    assert.equal(liveBroadcastStep('mute', { inCall: true, phase: 'idle', ready: true }), null);
});

test('a broadcast started by voice goes to the confirmed places only, and with none it does not start', async () => {
    assert.deepEqual(readLiveAct('go_live:box,youtube_key'), { act: 'go_live', places: ['box', 'youtube_key'] });
    assert.deepEqual(readLiveAct('mute'), { act: 'mute', places: [] });
    assert.deepEqual(readLiveAct('go_live:box,<script>'), { act: 'go_live', places: ['box'] });
    for (const bad of ['dance', 'dance:box', '', null, 7]) assert.equal(readLiveAct(bad), null, String(bad));

    const accounts = [{ key: 'youtube_key', name: 'My channel' }, { key: 'rtmp', name: 'Test receiver' }];
    assert.deepEqual(liveBroadcastChoice(['box', 'youtube_key', 'rtmp'], accounts), { onNode: true, accounts: ['youtube_key', 'rtmp'] });
    assert.deepEqual(liveBroadcastChoice(['youtube_key'], accounts), { onNode: false, accounts: ['youtube_key'] });
    assert.deepEqual(liveBroadcastChoice(['box'], accounts), { onNode: true, accounts: [] });
    // "Go live" with no confirmed place, and an account that is gone: nothing starts.
    assert.equal(liveBroadcastChoice([], accounts), null);
    assert.equal(liveBroadcastChoice(['twitch'], accounts), null);
    assert.equal(liveBroadcastChoice(), null);
    assert.match(await src('app/Services/Assistant/Voice/PersonalRoomVoice.php'), new RegExp(`BOX = '${LIVE_BOX}'`));
});

test('the address for other tools shows on request only, and never while this display shares its screen', async () => {
    const url = 'rtmp://192.0.2.7:1935/out/fixture';
    assert.equal(pullLine({ url }), 'button');
    assert.equal(pullLine({ url, asked: true }), 'line');
    assert.equal(pullLine({ url, asked: true, sharing: true }), 'hidden');
    assert.equal(pullLine({ url, sharing: true }), 'hidden');
    assert.equal(pullLine({ asked: true }), 'hidden');

    const panel = await src('resources/js/Components/Civic/Room/BroadcastPanel.vue');
    // One place prints the address, inside the asked-for line. A share that starts takes the request back.
    assert.equal(panel.match(/\{\{ broadcast\.info\.pull_url \}\}/g).length, 1);
    assert.match(panel, /<p v-if="pull === 'line'"[^>]*>.*broadcast\.info\.pull_url/);
    assert.match(panel, /watch\(\(\) => \[props\.sharingScreen, broadcast\.info\?\.id\], \(\) => \{ pullAsked\.value = false; \}, \{ flush: 'sync' \}\)/);
    // The room says when the display shares, and already when the person is choosing the screen.
    assert.match(await src('resources/js/Components/Civic/Room/LiveRoom.vue'), /:sharing-screen="v\.screenShareEnabled\.value \|\| v\.mediaPending\.value\.screen"/);
});

test('"invite a guest" makes a link where the person may; "let them in" admits only guests that wait', () => {
    assert.equal(liveGuestStep('invite', { canInvite: true }), 'link');
    assert.equal(liveGuestStep('invite', { canInvite: false }), 'open');
    assert.equal(liveGuestStep('admit', { canManage: true, waiting: 2 }), 'admit');
    assert.equal(liveGuestStep('admit', { canManage: true, waiting: 0 }), null);
    assert.equal(liveGuestStep('admit', { canManage: false, waiting: 2 }), null);
    assert.equal(liveGuestStep('go_live', { canInvite: true, canManage: true, waiting: 1 }), null);
});

test('the display, the call, the broadcast panel and the guest panel are wired to these acts', async () => {
    const overlay = await src('resources/js/Components/Jarvis/JarvisOverlay.vue');
    assert.match(overlay, /followLiveAct\(a, \{ currentPath: page\.url, visit: \(path\) => router\.visit\(path\) \}\)/);

    const room = await src('resources/js/Components/Civic/Room/LiveRoom.vue');
    // One taker of the act: the call. It passes the act on to the panels.
    assert.match(room, /useSpoken\(LIVE_ACT,/);
    assert.match(room, /liveCallStep\(readLiveAct\(said\)\?\.act,/);
    assert.match(room, /sayToPage\(LIVE_PART, said\)/);
    // Only a private room, and a room on another box whose host allowed the person, take these acts.
    assert.match(room, /if \(!\['private', 'cohost'\]\.includes\(props\.callMode\)\) return;/);

    const panel = await src('resources/js/Components/Civic/Room/BroadcastPanel.vue');
    assert.match(panel, /useSpoken\(LIVE_PART, spokenLive\)/);
    assert.match(panel, /liveBroadcastStep\(act,/);
    assert.match(panel, /liveBroadcastChoice\(places, accounts\.value\)/);
    assert.doesNotMatch(panel, /useSpoken\(LIVE_ACT/);

    const guests = await src('resources/js/Components/Civic/Room/GuestHostPanel.vue');
    assert.match(guests, /useSpoken\(LIVE_PART,/);
    assert.match(guests, /liveGuestStep\(said,/);
    assert.doesNotMatch(guests, /useSpoken\(LIVE_ACT/);
    assert.equal(LIVE_PART, 'live_room_part');
});

test('the page that takes a stream key uses the plain key field, never a password field', async () => {
    // /connections/services (Personal/Services.vue): the key of each stream account goes in SecretInput.
    const page = await src('resources/js/Pages/Personal/Services.vue');
    assert.match(page, /<SecretInput v-model="form\(p\)\.secret_value"/);
    assert.doesNotMatch(page, /type="password"/);
    assert.doesNotMatch(await src('resources/js/Components/Wizard/SecretInput.vue'), /type="password"/);
    // Each stream service the code supports has a template with a key or a sign-in and a stream part.
    for (const key of ['youtube_key', 'facebook_key', 'twitch_key', 'rtmp', 'youtube', 'facebook', 'twitch', 'restream']) {
        const tpl = JSON.parse(await src(`resources/connectors/${key}.json`));
        assert.ok(tpl.stream?.resolve, key);
        assert.ok(typeof tpl.secret === 'string' && tpl.secret !== '', key);
    }
});

test('the host ends the other broadcasts and allows them again, with only what the server lets this person do', () => {
    const others = [{ id: 'b1', can_end: true }, { id: 'b2', can_end: false }];
    const refusals = [{ id: 'r1', name: 'Ann' }];
    assert.deepEqual(liveHostStep('refuse_live', { others, refusals }), { end: ['b1'], allow: [] });
    assert.deepEqual(liveHostStep('allow_live', { others, refusals }), { end: [], allow: ['r1'] });
    for (const act of LIVE_ACTS.filter((a) => !['refuse_live', 'allow_live'].includes(a))) assert.deepEqual(liveHostStep(act, { others, refusals }), { end: [], allow: [] }, act);
    // A person who is not the host gets neither list from the server.
    assert.deepEqual(liveHostStep('refuse_live', { others: [others[1]] }), { end: [], allow: [] });
    // The call and the own broadcast are left alone by both acts.
    for (const act of ['refuse_live', 'allow_live']) {
        assert.deepEqual(liveCallStep(act, { inCall: true, micOn: true }), { join: false, leave: false, mic: null, camera: null });
        assert.equal(liveBroadcastStep(act, { inCall: true, ready: true, mine: true, phase: 'live' }), null);
    }
});

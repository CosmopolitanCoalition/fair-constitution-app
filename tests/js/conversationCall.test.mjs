/* W-0548 - a call placed from a phone. The call stands inside its conversation: who is in it, the
   microphone, the camera and Leave. The floating window does not cover it, and takes over elsewhere. */
import { peopleOf } from '../../resources/js/Components/Civic/Room/roomPresentation.js';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { ref } from 'vue';
import { mountCivic } from './lib/civicMount.mjs';

const read = p => readFileSync(new URL('../../' + p, import.meta.url), 'utf8').replace(/\r\n/g, '\n');
function fake(over = {}) {
    const did = [];
    const voice = {
        connectionState: ref('connected'), participants: ref([{ identity: 'a', isLocal: true }, { identity: 'b' }, { identity: '@stream-' + '0a'.repeat(16) + ':stream.invalid' }]), micEnabled: ref(true),
        cameraEnabled: ref(false), audioBlocked: ref(false), mediaPending: ref({ mic: false, camera: false }),
        toggleMic: () => did.push('mic'), toggleCamera: () => did.push('camera'), startAudio: () => did.push('audio'),
    };
    return { did, call: { voice, session: ref({ room: 'dm-1' }), phase: ref('live'), recovering: ref(false), shownHere: ref(null), endCall: () => did.push('leave'), startCall: () => did.push('again'), ...over } };
}
const draw = call => mountCivic('resources/js/Components/Messages/ConversationCall.vue', { room: 'dm-1' }, {
    stubs: { '@/lib/callSession.js': { useCall: () => call }, '@/Components/Civic/Room/ParticipantTile.vue': { default: { render: () => null } }, '@/Components/Civic/Room/roomPresentation.js': { personLabel: p => p.identity, peopleOf } },
});

test('the call shows its state and named buttons, and each button does its work', async () => {
    const { did, call } = fake();
    const page = await draw(call);
    assert.deepEqual(page.unnamed(), []);
    for (const name of ['Mute microphone', 'Turn camera on', 'Leave call']) await page.press(name);
    assert.deepEqual(did, ['mic', 'camera', 'leave']);
    assert.equal(call.shownHere.value, 'dm-1', 'the floating window stays away');
    page.m.unmount();
    assert.equal(call.shownHere.value, null, 'the floating window takes over on another page');
});

test('a lost call offers Rejoin and Leave', async () => {
    const { did, call } = fake({ phase: ref('lost') });
    const page = await draw(call);
    assert.deepEqual(page.controls().map(c => c.name), ['Rejoin', 'Leave call']);
    await page.press('Rejoin');
    assert.deepEqual(did, ['again']);
});

test('the messages page draws the call in its conversation and gives a phone one part at a time', () => {
    const vue = read('resources/js/Pages/Personal/Messages.vue');
    assert.match(vue, /<ConversationCall v-if="call\.isFor\(`dm-\$\{current\.id\}`\)"/);
    assert.match(vue, /inPage: true/);
    assert.match(vue, /@media \(max-width: 63\.99rem\) \{\n    \.dmx-layout--open > \.dmx-side \{ display: none; \}/);
    assert.match(vue, /class="dmx-back" @click="toList"/);
    assert.match(read('resources/js/Components/Shell/DockWindow.vue'), /if \(session\.value\?\.inPage\) return call\.shownHere\.value === session\.value\.room;/);
});

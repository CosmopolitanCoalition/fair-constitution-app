<script setup>
/**
 * Mounted once in the app shell for a signed-in person. Hosts the one floating window (the live call and
 * its chat) and the call's audio, and on first load asks the call session to rejoin a call that was left
 * running when the window closed or the connection dropped. It renders into <body> so no page's stacking
 * context (a map, a sticky header) can cover it. The shell stays mounted across page visits, so call and
 * chat keep their state while the person navigates.
 *
 * Lane F2 (the one frame): with `headerLaunch` the Messages button is in the frame's header, so no
 * launcher floats over the page. The window opens under the header at the end side and ends above
 * the touch bar. A running call keeps its small pill (mic and Leave) there.
 *
 * Work row W-1119: what must go on when a page changes also starts here: the sender of the person's
 * words (lib/callSpeech.js), the broadcast and the recording of the room (lib/callBroadcast.js,
 * lib/callRecording.js), the notice of a recording (RecordingNotice.vue), the small window on
 * top (TopWindow.vue), the choice of what to share (ShareChoice.vue) and the stream the person
 * watches (StreamWindow.vue, for people with no account too).
 */
import { computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CallAudio from '@/Components/Shell/CallAudio.vue';
import DockWindow from '@/Components/Shell/DockWindow.vue';
import RecordingNotice from '@/Components/Shell/RecordingNotice.vue';
import ShareChoice from '@/Components/Shell/ShareChoice.vue';
import StreamWindow from '@/Components/Shell/StreamWindow.vue';
import TopWindow from '@/Components/Shell/TopWindow.vue';
import { personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import { startCallBroadcast } from '@/lib/callBroadcast.js';
import { startCallRecording } from '@/lib/callRecording.js';
import { useCall } from '@/lib/callSession.js';
import { startCallSpeech } from '@/lib/callSpeech.js';
import { CALL_WINDOW_ACT, callWindowStep, liveNow, tellLive } from '@/lib/callWindowActs.js';
import { meetingAct, useMeeting } from '@/lib/meetingState.js';
import { closeTop, openTop, top, wantTop } from '@/lib/keepOnTop.js';
import { askShare, shareChoice } from '@/lib/screenShare.js';
import { useSpoken } from '@/lib/spokenAct.js';
import { closeStream, stream, streamVideo } from '@/lib/streamPlayer.js';

const props = defineProps({
    /** The frame's header holds the Messages button: no floating launcher. */
    headerLaunch: { type: Boolean, default: false },
});
const { t } = useI18n();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const call = useCall();
const v = call.voice;
tellLive({ call: () => !!call.session.value, stream: () => !!stream.item });
if (typeof window !== 'undefined') window.__cgaLive = liveNow; // the drawer reads it (useAssistant.js)
onMounted(() => {
    if (!signedIn.value) return;
    startCallSpeech();
    startCallBroadcast();
    startCallRecording({ nameOf: (id, p) => personLabel(p) || id, screenWord: () => t('c_zq_connect.br_screen') });
    void call.recover();
});

// Work row W-1119: while a call runs, the shell reads what runs in its room, on every page and also while the app is out
// of sight. So the call learns the record of its room everywhere, and a word said on any page finds the state.
useMeeting(() => (signedIn.value ? call.session.value : null));

const how = (kind) => (kind === 'stream' ? { width: 480, height: 330, video: streamVideo() } : { video: document.getElementById('call-top-video') });
const STEPS = {
    openShare: () => askShare(),
    stopShare: () => v.toggleScreenShare(),
    topCall: () => wantTop('call', how('call')),
    topStream: () => wantTop('stream', how('stream')),
    closeTop: () => closeTop(),
    closeStream: () => closeStream(),
    toggleMic: () => v.toggleMic(),
    toggleCamera: () => v.toggleCamera(),
    leave: () => call.endCall(),
    meeting: (act) => meetingAct(call.session.value, act),
};
useSpoken(CALL_WINDOW_ACT, (act) => {
    const step = callWindowStep(act, {
        inCall: !!call.session.value, connected: !!call.session.value && v.connectionState.value === 'connected',
        micOn: v.micEnabled.value, cameraOn: v.cameraEnabled.value, sharing: v.screenShareEnabled.value,
        top: top.kind, streaming: !!stream.item,
    });
    if (step) void STEPS[step](act);
});
</script>

<template>
    <Teleport to="body">
        <aside v-if="signedIn || stream.item" class="dock-host" :class="{ 'dock-host--head': props.headerLaunch }" :aria-label="t('c_dock.region', 'Messages and calls')">
            <!-- Asked for by voice: a browser opens the window on top only after a press. -->
            <div v-if="top.wanted" class="dock-host__ask" role="alert">
                <span>{{ t('c_dock.top_press') }}</span>
                <button type="button" class="btn btn--primary btn--sm" @click="openTop(top.wanted, how(top.wanted))">{{ top.wanted === 'stream' ? t('c_dock.top_keep_stream') : t('c_dock.top_keep') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" @click="top.wanted = null">{{ t('c_dock.dismiss') }}</button>
            </div>
            <template v-if="signedIn">
                <CallAudio />
                <RecordingNotice />
                <!-- The choice stands in the window on top when the call is there. -->
                <ShareChoice v-if="shareChoice.open && !(top.kind === 'call' && top.means === 'window')" />
                <DockWindow :launcher="!props.headerLaunch" />
            </template>
            <StreamWindow />
        </aside>
    </Teleport>
    <TopWindow />
</template>

<style scoped>
.dock-host { position: fixed; inset-inline-end: 0.75rem; inset-block-end: calc(var(--frame-foot-h, 0rem) + 1.25rem); z-index: 5000; display: flex; flex-direction: column; align-items: flex-end; gap: 0.5rem; pointer-events: none; max-inline-size: calc(100vw - 1rem); }
.dock-host > * { pointer-events: auto; }
.dock-host__ask { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border);
    border-radius: 0.75rem; box-shadow: var(--shadow-lg); padding: 0.6rem 0.75rem; max-inline-size: min(24rem, calc(100vw - 1.5rem)); }
@media (max-width: 40rem) { .dock-host { inset-inline: 0.5rem; align-items: stretch; } }
/* Under the frame's header, above the touch bar (cga/frame.css sets --frame-head-h and --frame-foot-h). */
.dock-host--head { inset-block-start: calc(var(--frame-head-h, 4rem) + 0.5rem); inset-block-end: auto; max-block-size: calc(100dvh - var(--frame-head-h, 4rem) - var(--frame-foot-h, 0rem) - 1rem); }
.dock-host--head :deep(.dock-win__window) { max-block-size: calc(100dvh - var(--frame-head-h, 4rem) - var(--frame-foot-h, 0rem) - 1rem); }
</style>

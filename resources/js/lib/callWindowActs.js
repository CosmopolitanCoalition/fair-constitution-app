/* Work row W-1119: the spoken and typed acts of the running call and of a stream, from any page.

   The node reads the words (app/Services/Assistant/Voice/CallWindowVoice.php) and names one act.
   It comes to the app by the overlay poll of a display (JarvisOverlay.vue) or with the answer of the
   drawer (call_act, useAssistant.js), as the spoken act CALL_WINDOW_ACT. The shell takes it
   (Components/Shell/DockHost.vue), so it works on every page.

   A browser opens its share picker and a window on top only after a press. So "share my screen"
   opens the choice, and "keep the call on top" shows a button when the window did not open. */
export const CALL_WINDOW_ACT = 'call_window';
export const CALL_WINDOW_ACTS = ['share', 'share_stop', 'top', 'top_off', 'stream_top', 'stream_close', 'mute', 'unmute', 'camera_on', 'camera_off', 'leave',
    'transcript_on', 'transcript_off', 'speakers_on', 'speakers_off', 'recording_on', 'recording_off', 'captions_on', 'captions_off', 'broadcast_on', 'broadcast_off',
    'streams_on', 'streams_off', 'streams_mute', 'streams_unmute', 'meeting_state'];
/** The acts on the running parts of the meeting (lib/meetingState.js does them). */
export const MEETING_ACTS = CALL_WINDOW_ACTS.slice(-15);

/**
 * What runs in this browser: 'call', 'stream' or both. The shell keeps the answer up to date. The display and the drawer
 * send it with their page, so the node takes these words only where they can act.
 */
const running = { call: () => false, stream: () => false };
export function tellLive(read) { Object.assign(running, read); }
export const liveNow = () => ['call', 'stream'].filter((name) => running[name]());

/** The act an answer of the assistant carries, or null. */
export function replyCallAct(data) {
    const act = data && !data.denied ? data.call_act : null;
    return CALL_WINDOW_ACTS.includes(act) ? act : null;
}

/** What the shell does for an act, or null when it changes nothing. A repeated word changes nothing. */
export function callWindowStep(act, { inCall = false, connected = false, micOn = false, cameraOn = false, sharing = false, top = null, streaming = false } = {}) {
    if (act === 'share') return connected ? 'openShare' : null;
    if (act === 'share_stop') return connected && sharing ? 'stopShare' : null;
    if (act === 'top') return inCall && top !== 'call' ? 'topCall' : null;
    if (act === 'top_off') return top ? 'closeTop' : null;
    if (act === 'stream_top') return streaming && top !== 'stream' ? 'topStream' : null;
    if (act === 'stream_close') return streaming ? 'closeStream' : null;
    if (act === 'mute') return connected && micOn ? 'toggleMic' : null;
    if (act === 'unmute') return connected && !micOn ? 'toggleMic' : null;
    if (act === 'camera_on') return connected && !cameraOn ? 'toggleCamera' : null;
    if (act === 'camera_off') return connected && cameraOn ? 'toggleCamera' : null;
    if (act === 'leave') return inCall ? 'leave' : null;
    if (MEETING_ACTS.includes(act)) return inCall ? 'meeting' : null;
    return null;
}

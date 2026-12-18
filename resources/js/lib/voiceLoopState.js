/* W-0551 - what the display says about the room voice loop and its microphone.
   The node sends the true state (VoiceLoopState.php). This picks the one line to show.
   The microphone is shown open only while it records a request. */
export const FAULTS = ['no_mic', 'stt_down', 'tts_down', 'node_down', 'model_down', 'tool_refused', 'no_permission', 'key_refused', 'server_error'];

/**
 * @param {{state?: string, mic?: string, fault?: ?string, left?: number}|null|undefined} v
 * @returns {{key: string, open: boolean, fault: ?string, left: number}|null} null when no voice loop reports for this person
 */
export function micView(v) {
    if (!v || !v.state || v.state === 'none') return null;
    const fault = FAULTS.includes(v.fault) ? v.fault : null;
    if (v.state === 'offline') return { key: 'offline', open: false, fault: null, left: 0 };
    if (v.mic === 'none') return { key: 'none', open: false, fault: fault ?? 'no_mic', left: 0 };
    if (v.state === 'waiting') {
        const left = Math.max(0, Math.round(Number(v.left) || 0));
        return left > 0 ? { key: 'waiting', open: true, fault, left } : { key: 'closed', open: false, fault, left: 0 };
    }
    if (v.state === 'listening' || v.state === 'dictating') return { key: v.state, open: true, fault, left: 0 };
    // Lane wi-voice-state-card: transcribing is the time after the microphone closed and before the words are written down.
    if (v.state === 'transcribing' || v.state === 'thinking' || v.state === 'speaking') return { key: v.state, open: false, fault, left: 0 };
    return { key: fault ? 'error' : 'closed', open: false, fault, left: 0 };
}

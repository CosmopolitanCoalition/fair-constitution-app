/* ============================================================================
   CGA — lib/voiceKey.js
   The voice key of a remote starts the assistant (work row W-0924).

   A remote with a voice or assistant key sends one of the key names below. A
   remote with no such key uses a long press of Enter (OK): the TV input layer
   (lib/tvInput.js) holds the press and calls askVoice when it lasted HOLD_MS.

   askVoice sends the message VOICE_EVENT on the window. The assistant drawer
   hears it, opens, and listens (Components/Node/AssistantDrawer.vue).
   ============================================================================ */

/** The key names a remote or a keyboard sends for its voice or assistant key. */
export const VOICE_KEYS = ['SpeechInputToggle', 'LaunchAssistant', 'MicrophoneToggle', 'VoiceDial'];

/** The message the assistant drawer listens for. */
export const VOICE_EVENT = 'cga:assistant-listen';

/** How long Enter is held before the press counts as the voice key, in milliseconds. */
export const HOLD_MS = 800;

/** True for a real press of a voice or assistant key. A key a script made and a repeat of a held key are not one. */
export function isVoiceKey(e) {
    if (!e || e.isTrusted === false || e.repeat || e.defaultPrevented) return false;
    if (e.ctrlKey || e.altKey || e.metaKey) return false;
    return VOICE_KEYS.includes(e.key);
}

/**
 * Asks the assistant drawer to open and listen. Returns true when a drawer heard the message.
 * With no drawer on the page it returns false and nothing changes.
 */
export function askVoice(win = globalThis.window) {
    if (!win?.dispatchEvent || typeof win.CustomEvent !== 'function') return false;
    return !win.dispatchEvent(new win.CustomEvent(VOICE_EVENT, { cancelable: true }));
}

/**
 * What the drawer does when the voice key arrives: 'listen' starts the microphone, 'keep' leaves a
 * microphone that already listens alone, 'type' puts the focus in the message box of a browser
 * with no speech input.
 */
export function voiceKeyStart({ listening = false, supported = false } = {}) {
    if (!supported) return 'type';
    return listening ? 'keep' : 'listen';
}

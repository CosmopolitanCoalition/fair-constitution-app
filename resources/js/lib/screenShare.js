/**
 * Work row W-1119: what a person shares in a call, and the short choice before it.
 *
 * The person picks "this app" or "another screen or window", with the sound of the computer as an
 * option, and the picker of the browser opens. During a share the same choice changes the source;
 * the share does not stop. One choice for the whole app (Components/Shell/ShareChoice.vue).
 */
import { reactive } from 'vue';

export const shareChoice = reactive({ open: false, source: 'other', sound: false });

/** The share must start from a press, so every button opens the choice and the choice starts the share. */
export function askShare() { shareChoice.open = true; }
export function closeShare() { shareChoice.open = false; }

/** False on a device that cannot share a screen (most phones, and an address with no https). */
export function canShareScreen(nav = globalThis.navigator) {
    return typeof nav?.mediaDevices?.getDisplayMedia === 'function';
}

/**
 * The options of a share. This app carries no sound: every person in the call hears the call
 * already, and its sound again would be an echo. For the same reason the sound of the computer
 * leaves the sound of this app out where the browser can do that.
 */
export function shareOptions({ source = 'other', sound = false } = {}) {
    if (source === 'app') return { audio: false, preferCurrentTab: true, selfBrowserSurface: 'include', surfaceSwitching: 'include' };
    return {
        // The sound of a whole screen is the one most browsers give, so its list opens first when sound is wanted.
        audio: sound ? { echoCancellation: false, noiseSuppression: false, autoGainControl: false, restrictOwnAudio: true } : false,
        video: { displaySurface: sound ? 'monitor' : 'window' },
        selfBrowserSurface: 'exclude', surfaceSwitching: 'include', systemAudio: sound ? 'include' : 'exclude',
    };
}

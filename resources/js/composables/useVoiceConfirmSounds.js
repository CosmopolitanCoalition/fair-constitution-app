/**
 * Lane voice-sounds (W-0731) - plays the confirmation sound of a spoken turn on this screen.
 *
 * Only a reply this screen waited for plays: a line that was seen waiting and then got its reply with
 * a "confirm" field. A thread read back from the node or from this browser's storage plays nothing.
 * The sentence is read by the page that reads replies aloud (lib/voiceSounds.js, confirmPlan).
 */
import { watch } from 'vue';
import { confirmPlan, playSound } from '../lib/voiceSounds.js';

export function useVoiceConfirmSounds(thread, play = playSound) {
    const waiting = new WeakSet();
    watch(thread, (lines) => {
        for (const m of lines || []) {
            if (!m || m.role !== 'assistant') continue;
            if (m.pending) { waiting.add(m); continue; }
            if (!waiting.has(m)) continue;
            waiting.delete(m);
            const { sound } = confirmPlan(m);
            if (sound) play(sound);
        }
    }, { deep: true, immediate: true });
}

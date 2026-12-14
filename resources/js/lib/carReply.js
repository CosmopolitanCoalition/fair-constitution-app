/**
 * Lane voice-join - how the car bar and the lean bar confirm a spoken reply.
 *
 * The assistant drawer is not mounted in the car layout, so the voice button confirms its own
 * reply. It follows the node: a device, media or screen action that worked plays the done sound
 * and says nothing; an answer with information is said; a failure plays the error sound and then
 * one sentence (lib/voiceSounds.js, confirmPlan). A reply without the node's field is said as before.
 */
import { deliverConfirm, playSound } from './voiceSounds.js';

/** The newest assistant line of a thread, or null. */
export function lastAssistant(thread) {
    const list = Array.isArray(thread) ? thread : [];
    for (let i = list.length - 1; i >= 0; i--) {
        if (list[i] && list[i].role === 'assistant') return list[i];
    }
    return null;
}

/**
 * Confirms the newest reply of the thread: the sound first, then the sentence when the node says so.
 * @param {Array<object>} thread  the assistant thread after the reply came
 * @param {(text: string) => void} readAloud  the page's own reader
 * @returns {Promise<{ sound: string|null, text: string }>}
 */
export function confirmCarReply(thread, readAloud, play = playSound) {
    const m = lastAssistant(thread);
    if (!m || m.pending) return Promise.resolve({ sound: null, text: '' });
    return deliverConfirm(m, readAloud, play);
}

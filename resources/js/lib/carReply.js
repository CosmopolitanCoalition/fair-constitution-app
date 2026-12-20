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
 * Work row W-0917: how the car answers the card the newest reply made. 'voice': a card of normal risk;
 * the car listens once more for a spoken yes or no inside the window the node opened. 'phone': a
 * high-risk card; the reply said "Approve it on your phone" and the car does not listen for a yes.
 * null: the reply made no card.
 * @param {Array<object>} thread
 * @returns {'voice'|'phone'|null}
 */
export function carApproval(thread) {
    const m = lastAssistant(thread);
    if (!m || m.pending || !m.car || m.decision) return null;
    return m.car.approve === 'voice' ? 'voice' : 'phone';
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

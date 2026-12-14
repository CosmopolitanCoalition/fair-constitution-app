/**
 * Lane voice-sounds (W-0731) - the short sounds of the voice assistant in the browser of a display.
 *
 * The node adds a "confirm" field to the reply of a spoken turn:
 *   { sound: 'done' | 'error' | ... | null, say: bool, text: string, sounds: bool, speak_confirmations: bool }
 * A device, media or screen action that worked plays the done sound and says nothing. An answer that
 * carries information is said. A failure plays the error sound and then one sentence. The room box
 * plays the same files (voice-assistant/sounds); the node serves them at /voice-sounds/<name>.wav.
 */
export const SOUNDS = ['wake', 'acknowledge', 'done', 'error', 'notice', 'dictation_start', 'dictation_end'];

export function soundUrl(name) {
    return SOUNDS.includes(name) ? `/voice-sounds/${name}.wav` : null;
}

/**
 * What to play and what to say for one reply. A reply without the field (a typed turn, an older
 * node) is said as before.
 * @param {{ text?: string, confirm?: object }} reply
 * @returns {{ sound: string|null, text: string }}
 */
export function confirmPlan(reply) {
    const text = String(reply?.text ?? '').trim();
    const c = reply?.confirm;
    if (!c || typeof c !== 'object') return { sound: null, text };
    const sound = SOUNDS.includes(c.sound) ? c.sound : null;
    return { sound, text: c.say ? String(c.text || text).trim() : '' };
}

/** Plays one sound and resolves when it ends. A browser that cannot play it resolves at once. */
export function playSound(name, AudioCtor = globalThis.Audio) {
    const url = soundUrl(name);
    if (!url || typeof AudioCtor !== 'function') return Promise.resolve(false);
    return new Promise((resolve) => {
        try {
            const a = new AudioCtor(url);
            const done = (ok) => () => resolve(ok);
            a.onended = done(true);
            a.onerror = done(false);
            const p = a.play();
            if (p && typeof p.catch === 'function') p.catch(() => resolve(false));
        } catch {
            resolve(false);
        }
    });
}

/**
 * Confirms one reply: the sound first, then the sentence. readAloud(text) is the page's own reader.
 * @returns {Promise<{ sound: string|null, text: string }>}
 */
export async function deliverConfirm(reply, readAloud, play = playSound) {
    const plan = confirmPlan(reply);
    if (plan.sound) await play(plan.sound);
    if (plan.text && typeof readAloud === 'function') readAloud(plan.text);
    return plan;
}

/* ============================================================================
   CGA — lib/readAloud.js
   W-0524: the assistant drawer reads one reply aloud when the person asks.

   The box's own voice reads first: POST /node/assistant/speak answers a WAV in
   the voice of the language of the screens. A box with no speech service, or a
   language the box has no voice for, falls back to the browser's own voice
   (firstStart/sound.js does both). Nothing reads before the person presses the
   button. A second press stops the reading.
   ============================================================================ */
import { hush, speak, watchSpeech } from '../firstStart/sound.js';

/** The speak address of the drawer. */
export const SPEAK_URL = '/node/assistant/speak';

/** The most characters one reading sends. The same number as AssistantChatController::SPEAK_MAX. */
export const SPEAK_MAX = 2000;

/**
 * The text to read: the spaces made plain, and a long reply cut at the last sentence end
 * before the limit, so the voice never stops in the middle of a word.
 *
 * @param {string} text
 * @param {number} max
 * @returns {string}
 */
export function speakableText(text, max = SPEAK_MAX) {
    const plain = String(text ?? '').replace(/\s+/g, ' ').trim();
    if (plain.length <= max) return plain;
    const cut = plain.slice(0, max);
    const end = Math.max(cut.lastIndexOf('. '), cut.lastIndexOf('? '), cut.lastIndexOf('! '));
    if (end > max / 2) return cut.slice(0, end + 1);
    const space = cut.lastIndexOf(' ');

    return (space > 0 ? cut.slice(0, space) : cut).trim();
}

/**
 * Reads one reply. onState gets 'speaking' and 'idle'. Never throws.
 *
 * @param {string} text
 * @param {{lang?: string, onState?: (s: string) => void}} opts
 */
export async function readAloud(text, { lang = 'en', onState = () => {} } = {}) {
    const said = speakableText(text);
    if (!said) return;
    watchSpeech(onState);
    await speak(said, { url: SPEAK_URL, lang });
}

/** Stops the reading now. */
export function stopReading() {
    hush();
}

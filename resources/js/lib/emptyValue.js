/**
 * lib/emptyValue — the one word for an empty value (polish lane three).
 *
 * A value that is not there reads as a plain word, never as a lone long dash. The word comes from
 * the catalogue (c_plainwords.none, "None" in English), so every language reads its own word, and
 * a language that waits for its translation reads the English word, never the raw key.
 *
 *   noneWord()        the word itself
 *   orNone(value)     the value, or the word when the value is null, undefined or ''
 */
import { i18n } from '@/i18n/index.js';

export const NONE_KEY = 'c_plainwords.none';
export const NONE_ENGLISH = 'None';

export function noneWord() {
    const t = i18n?.global?.t;
    if (typeof t !== 'function') return NONE_ENGLISH;
    const word = t(NONE_KEY);
    return word && word !== NONE_KEY ? word : NONE_ENGLISH;
}

export function orNone(value) {
    return value === null || value === undefined || value === '' ? noneWord() : value;
}

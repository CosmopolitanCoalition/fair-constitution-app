/* W-1117: the words and numbers of the Outside money page (Pages/Personal/OutsideMoney.vue). */
import { normalizeLocale } from '../composables/useLocaleFormat.js';

/** The name of a country in the language of the reader. */
export function countryName(code, locale) {
    try { return new Intl.DisplayNames([normalizeLocale(locale) || 'en'], { type: 'region' }).of(code) || code; } catch { return code; }
}

/** The countries by name. */
export const countryList = (codes, locale) => (codes || []).map((code) => ({ code, name: countryName(code, locale) })).sort((a, b) => a.name.localeCompare(b.name, normalizeLocale(locale)));

/** The banks whose name holds the words. */
export function banksLike(banks, words) {
    const w = String(words || '').trim().toLocaleLowerCase();
    return w === '' ? banks : banks.filter((b) => b.toLocaleLowerCase().includes(w));
}

/**
 * The next step for a problem: go to the guide for a new key, choose the bank, open the page of the
 * provider, or nothing to do because the box tries again by itself.
 */
export const nextStep = (problem) => ({ refused: 'guide', strong: 'guide', approve: 'bank', ended: 'bank', pay: 'provider', bank: 'provider' })[problem] || 'wait';

/** Did a read end since `before`? The page asks until it did. */
export const readEnded = (connection, before) => !!connection && !connection.reading && connection.tried_at !== null && connection.tried_at !== before;

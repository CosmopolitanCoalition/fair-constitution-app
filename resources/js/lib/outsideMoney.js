/* W-1117: the words and numbers of the Outside money page (Pages/Personal/OutsideMoney.vue). */
import { normalizeLocale } from '../composables/useLocaleFormat.js';

/**
 * An amount for a reader. The server gives decimal text ("-1234.50"), so no digit is lost on the way.
 * A currency with three letters gets the form of the language. Another code stands after the number. A number
 * with more digits than a browser keeps is shown as it came.
 */
export function moneyText(amount, currency, locale) {
    const text = String(amount ?? '');
    const plain = `${text} ${currency}`;
    if (!/^-?\d+(\.\d+)?$/.test(text) || text.replace(/[-.]/g, '').replace(/^0+/, '').length > 15) return plain;
    const digits = Math.min(20, (text.split('.')[1] || '').length);
    const part = { minimumFractionDigits: Math.min(2, digits), maximumFractionDigits: digits };
    try {
        if (/^[A-Z]{3}$/.test(currency)) return new Intl.NumberFormat(normalizeLocale(locale), { style: 'currency', currency, ...part }).format(Number(text));
        return `${new Intl.NumberFormat(normalizeLocale(locale), part).format(Number(text))} ${currency}`;
    } catch { return plain; }
}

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

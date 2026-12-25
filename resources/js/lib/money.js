import { localeFormat } from '@/composables/useLocaleFormat';
import { noneWord } from '@/lib/emptyValue.js';
import { activeLocale } from '@/lib/listText.js';
import { formatMoneyText, formatNumberText } from '@/lib/textFormats.js';
/**
 * Money formatting for the economy surfaces.
 *
 * TWO RULES FROM THE PROP CONTRACT (docs/archive/2026-09/plans/economy/ECONOMY_PROP_CONTRACT.md),
 * and both are load-bearing here:
 *
 *   1. MONEY IS A STRING. The ledger stores numeric(24,6); putting that through
 *      a JS number silently loses precision, and a page that does arithmetic on
 *      a balance is wrong anyway. Everything below is STRING work — no
 *      parseFloat, no Number(), no toFixed. Format it, never compute it.
 *
 *   2. NOTHING IS ABSENT — but formatters still must not throw. The v3 mapper
 *      froze on exactly this: a panel read a key the backend never shipped,
 *      `formatPop(undefined).toLocaleString()` threw INSIDE render, the Vue
 *      patch aborted, and the DOM sat frozen at the last paint. It presented as
 *      a hang, not a type error. So every function here takes undefined/null
 *      without complaint and returns something printable.
 *
 * Trailing zeros are trimmed only down to the currency's own precision, never
 * past a significant digit: "45.000000" at precision 2 reads "45.00", but
 * "45.123456" keeps all six. Money is never quietly rounded away on screen.
 */

/**
 * Format a money string for display, in the order and with the separators of the language of the page.
 *
 * @param {string|null|undefined} amount  e.g. "45.000000"
 * @param {object|null|undefined} currency  { symbol, precision } or { code, precision } — may be null
 * @returns {string} always printable, never throws
 */
export function formatMoney(amount, currency = null) {
    return formatMoneyText(amount, currency, activeLocale());
}

/** The digits after the point that the server sent: "12.50" has two, "1200" of a currency with no smaller unit has none. */
const digitsOf = (amount) => (String(amount ?? '').split('.')[1] ?? '').length;

/** An amount alone, for a sentence that holds the currency beside it. */
export const formatAmount = (amount) => formatNumberText(amount ?? '', activeLocale(), digitsOf(amount)) ?? String(amount ?? '');

/** An amount in a currency of the world: "12.50 USD" in English, "12,50 USD" in German. */
export function formatCodeMoney(amount, code) {
    return formatMoney(amount, { code, precision: digitsOf(amount) });
}

/** True when a money string is exactly zero, whatever its trailing zeros. */
export function isZeroMoney(amount) {
    if (amount === null || amount === undefined) return false;
    return /^-?0(\.0+)?$/.test(String(amount).trim());
}

/**
 * A quantity, not a price. The ledger stores these at the same numeric(24,6)
 * as money, so "one compass" arrives as "1.000000" — which is true and reads
 * as a machine talking. Trailing zeros go entirely here (unlike money, where
 * they trim only to the currency's precision): a quantity of one is "1".
 */
export function formatQuantity(q) {
    if (q === null || q === undefined || q === '') return noneWord();
    return formatNumberText(q, activeLocale()) ?? String(q).trim();
}

/** Plain integer counts: 1234 → "1,234". Null-safe. */
export function formatCount(n) {
    if (n === null || n === undefined || n === '') return noneWord();
    const raw = String(n).trim();
    return /^-?\d+$/.test(raw) ? formatNumberText(raw, activeLocale()) : raw;
}

/**
 * An ISO timestamp as a readable local date-time. Null-safe, and never throws
 * on a malformed string — an unparseable date returns the raw value, because
 * showing something odd beats blanking a whole row.
 */
export function formatWhen(iso, locale) {
    if (!iso) return noneWord();
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(iso);
    return localeFormat(locale).dateTime(d, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/** Shorten a uuid for display without pretending it is a name. */
export function shortId(id) {
    if (!id) return noneWord();
    const s = String(id);
    return s.length <= 12 ? s : `${s.slice(0, 8)}…`;
}

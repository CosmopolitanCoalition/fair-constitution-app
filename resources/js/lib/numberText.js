/**
 * lib/numberText — a computed number in the language of the page, for plain modules and templates.
 *
 *   fixedText(12.34, 1)        12.3          German: 12,3
 *   percentText(12.34, 1)      12.3%         French: 12,3 %   Turkish: %12,3
 *   compactText(2500000, 1)    2.5M          German: 2,5 Mio.  Japanese: 250万
 *
 * Never use it for a number that a program reads: a style, a drawing, a field or a request keeps toFixed().
 */
import { activeLocale } from '@/lib/listText.js';
import { formatNumberText } from '@/lib/textFormats.js';

const show = (n, digits, more) => Number(n).toLocaleString(activeLocale(), { minimumFractionDigits: digits, maximumFractionDigits: digits, ...more });

export const fixedText = (n, digits = 0) => show(n, digits);

/** n is the number of percent: 12.3 for 12.3%. With no digits given, it keeps the digits that n has. */
export function percentText(n, digits = null) {
    if (!Number.isFinite(Number(n))) return `${n}%`;
    return show(Number(n) / 100, digits ?? Math.min((String(n).split('.')[1] ?? '').length, 6), { style: 'percent' });
}

/** A number the server wrote ("5.00"), with its own digits, for a text that holds the percent sign or the unit. */
export const writtenText = (v) => formatNumberText(v ?? '', activeLocale(), (String(v ?? '').split('.')[1] ?? '').length) ?? String(v ?? '');
export const compactText = (n, digits = 0) => show(n, digits, { notation: 'compact' });

/**
 * lib/listText — a list of words in the language of the page. One owner for "a, b, c".
 *
 *   listText(names)   a, b, c        Japanese: a、b、c   Arabic: a وb وc
 *   andText(names)    a, b, and c    German: a, b und c
 *   orText(names)     a, b, or c     Spanish: a, b o c
 *
 * Never use it for text that a program reads back, such as a field that the page splits at the comma.
 */
import { i18n } from '@/i18n/index.js';
import { formatList, listJoint, normalizeLocale } from '@/lib/textFormats.js';

/** The language of the page. Read inside a render, it follows a change of the language. */
export const activeLocale = () => normalizeLocale(i18n?.global?.locale?.value ?? 'en');

export const listText = (items) => formatList(items, activeLocale(), 'list');
/** What stands before part i of n, when each part is a link: {{ jointText(i, n) }}. */
export const jointText = (i, n) => listJoint(i, n, activeLocale());
export const andText = (items) => formatList(items, activeLocale(), 'and');
export const orText = (items) => formatList(items, activeLocale(), 'or');

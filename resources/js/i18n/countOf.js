/**
 * i18n/countOf: which number a plural of the catalogue follows.
 *
 * A counted text holds its forms: 'one seat | {seats} seats'. vue-i18n picks the form from a call
 * with a count, or from a NUMBER under the name n or count. A page mostly gives another name, or a
 * number that is already written for the reader ("1,234", "۱۲"). Then vue-i18n shows the first form.
 * So the app's t() asks here:
 *
 *   countOf({ seats: 5 })              5      the only number among the values
 *   countOf({ n: '1,234', name: 'A' }) 1234   n and count come first
 *   countOf({ n: 'unknown' })          100    no number under n: the general form
 *   countOf({ done: 3, total: 9 })     9      a part of a whole: the word belongs to the whole
 *   countOf({ a: 2, b: 3 })            null   two other numbers: the call gives its count
 *
 * The server has the same rule for the words of the guided flows (App\Support\PagePlural).
 */
const NUMBER = /^[-−+]?\p{Nd}[\p{Nd}\s.,'’٫٬\u00a0\u202f]*$/u;
const GENERAL = 100;
/** The names of a whole, in their order: '{done} of {total} steps'. App\Support\PagePlural holds the same list. */
export const WHOLES = ['total', 'threshold', 'window', 'serving', 'size', 'max', 'limit'];

/** The value of one decimal digit of any script: the ten digits of a script stand in order. */
function digit(ch) {
    const code = ch.codePointAt(0);
    const row = code & ~15;
    return code - (/\p{Nd}/u.test(String.fromCodePoint(row)) ? row : row + 6);
}

/** The number of a value, also of a written one. The last group of a number with a separator has three digits, or it is the fraction. */
export function numberOf(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? Math.abs(value) : null;
    if (typeof value !== 'string') return null;
    const text = value.replace(/[\u200e\u200f\u061c]/g, '').trim();
    if (!NUMBER.test(text)) return null;
    const groups = text.replace(/\p{Nd}/gu, (c) => digit(c)).split(/[^0-9]+/).filter(Boolean);
    const fraction = groups.length > 1 && groups.at(-1).length !== 3 ? groups.pop() : '0';
    return Number(`${groups.join('')}.${fraction}`);
}

export function countOf(values) {
    if (!values || typeof values !== 'object' || Array.isArray(values)) return null;
    for (const name of ['count', 'n']) if (name in values) return numberOf(values[name]) ?? GENERAL;
    if (Object.values(values).filter((v) => numberOf(v) !== null).length > 1) {
        for (const name of WHOLES) if (name in values) return numberOf(values[name]) ?? GENERAL;
    }
    const numbers = Object.values(values).map(numberOf).filter((v) => v !== null);
    return numbers.length === 1 ? numbers[0] : null;
}

/** The arguments of t() with the count of their plural. A call that gives a count stays as it is. */
export function withCount(args) {
    const [key, a, b, ...rest] = args;
    const isMap = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
    if (typeof a === 'number' || typeof b === 'number') return args;
    const options = typeof a === 'string' && isMap(b) ? b : isMap(a) && isMap(b) ? b : null;
    if (typeof options?.plural === 'number') return args;
    const values = isMap(a) ? a : options?.named;
    const count = countOf(values);
    if (count === null) return args;
    // vue-i18n writes the count into the values it gets, so it gets a copy.
    if (isMap(a)) {
        if (b === undefined) return [key, { ...a }, count, ...rest];
        return [key, typeof b === 'string' ? b : '', { ...(options ?? {}), named: { ...a }, plural: count }, ...rest];
    }
    return [key, a, { ...options, named: { ...values }, plural: count }, ...rest];
}

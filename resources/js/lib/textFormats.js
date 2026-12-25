/**
 * lib/textFormats — money, numbers kept as text, lists and names, by the rules of one language.
 *
 * Pure functions with the language as an argument. A page calls useLocaleFormat(); a plain module calls
 * lib/listText.js, lib/money.js or lib/personName.js, which give the active language. The server twins
 * are ReaderLanguage::list(), ::money(), ::numberText() and App\Support\PersonName.
 *
 * English keeps the text it had: "$1,234.50", "12.50 USD", "a, b, c". Every other language takes the
 * order, the separators, the digits and the words of its own rules from Intl.
 */

/** The language tag for Intl. en-XA is the pseudo-locale of the tests. Undefined: the browser default. */
export function normalizeLocale(locale) {
    if (locale == null || locale === '') return undefined;
    return locale === 'en-XA' ? 'en' : locale;
}

/** The language of the page as the document states it, for a module that a test loads with no catalogue. */
export function pageLanguage() {
    return normalizeLocale(typeof document === 'undefined' ? '' : document.documentElement?.lang);
}

const isEnglish = (loc) => loc === undefined || /^en\b/i.test(loc);

const cache = new Map();
/** One formatter per language and kind. Null when the browser does not have it. */
function made(kind, loc, build) {
    const key = `${kind}|${loc ?? ''}`;
    if (!cache.has(key)) {
        let f = null;
        try { f = build(); } catch { f = null; }
        cache.set(key, f);
    }
    return cache.get(key);
}

/* ── Lists ─────────────────────────────────────────────────────────────────────────────────── */

const LISTS = {
    list: { type: 'conjunction', style: 'narrow' }, // a, b, c
    and: { type: 'conjunction', style: 'long' }, // a, b, and c
    or: { type: 'disjunction', style: 'long' }, // a, b, or c
};

/** A list in the words of a language. Empty parts are left out. kind: 'list', 'and' or 'or'. */
export function formatList(items, loc, kind = 'list') {
    const parts = Array.from(items ?? []).filter((x) => x !== null && x !== undefined && x !== '').map(String);
    if (parts.length < 2) return parts[0] ?? '';
    const f = made(`list-${kind}`, loc, () => {
        const made = new Intl.ListFormat(isEnglish(loc) ? 'en' : loc, LISTS[kind]);
        // A rule with text after the last part (Mongolian) does not fit into a sentence.
        return made.formatToParts(['a', 'b', 'c']).at(-1).type === 'element' ? made : null;
    });
    return f ? f.format(parts) : parts.join(', ');
}

/** The text that stands before part i of a list of n parts, for a list whose parts are links. */
export function listJoint(i, n, loc, kind = 'list') {
    if (i < 1 || i >= n) return '';
    const text = formatList(Array.from({ length: n }, () => '\u{1}'), loc, kind);
    return text.split('\u{1}')[i] ?? '';
}

/* ── Numbers that stay text ────────────────────────────────────────────────────────────────── */

const AMOUNT = /^-?\d+(\.\d+)?$/;

/** The digits, the group rule and the decimal mark of a language. */
function numberRules(loc) {
    return made('rules', loc, () => {
        const tag = isEnglish(loc) ? 'en' : loc;
        const whole = new Intl.NumberFormat(tag, { maximumFractionDigits: 0 });
        const mark = new Intl.NumberFormat(tag, { minimumFractionDigits: 1 }).formatToParts(1.1).find((p) => p.type === 'decimal')?.value ?? '.';
        const one = new Intl.NumberFormat(tag, { useGrouping: false });
        return { whole, mark, digits: Array.from({ length: 10 }, (_, d) => one.format(d)) };
    });
}

/**
 * A number held as text ("1234567.250000"), written by the rules of a language. String work and BigInt
 * only, so no digit is lost. `least` is the fewest digits after the mark; zeros past it are left out.
 * Null when the text is not a number.
 */
export function formatNumberText(value, loc, least = 0) {
    const raw = String(value).trim();
    if (!AMOUNT.test(raw)) return null;
    const negative = raw.startsWith('-');
    const [whole, tail = ''] = raw.replace('-', '').split('.');
    const fraction = tail.replace(/0+$/, '').padEnd(least, '0');
    const r = numberRules(loc);
    const text = (r ? r.whole.format(BigInt(whole)) : whole.replace(/\B(?=(\d{3})+(?!\d))/g, ','))
        + (fraction ? (r?.mark ?? '.') + (r ? fraction.replace(/\d/g, (d) => r.digits[Number(d)]) : fraction) : '');
    return negative ? `-${text}` : text;
}

/* ── Money ─────────────────────────────────────────────────────────────────────────────────── */

const WORD = /^\p{L}{2,}$/u; // USD, SC: a word keeps a space beside the number

/**
 * An amount held as text, with its currency.
 * currency: { symbol, code, precision }. A symbol wins over a code. No currency gives the number alone.
 */
export function formatMoneyText(amount, currency, loc) {
    const symbol = currency?.symbol || '';
    const mark = symbol || String(currency?.code ?? '').toUpperCase();
    const precision = Number.isInteger(currency?.precision) ? currency.precision : 2;
    if (amount === null || amount === undefined || amount === '') return `${mark}—`;
    const number = formatNumberText(amount, loc, precision) ?? String(amount).trim();
    if (!mark) return number;
    if (isEnglish(loc)) {
        if (!symbol) return `${number} ${mark}`;
        return number.startsWith('-') ? `-${symbol}${number.slice(1)}` : `${symbol}${number}`;
    }
    const negative = number.startsWith('-') && number.length > 1;
    const display = WORD.test(mark) ? 'code' : 'narrowSymbol';
    const f = made(`money-${display}`, loc, () => new Intl.NumberFormat(loc, { style: 'currency', currency: 'USD', currencyDisplay: display, maximumFractionDigits: 0, minimumFractionDigits: 0 }));
    if (!f) return `${number} ${mark}`;
    let seen = false;
    return f.formatToParts(negative ? -1 : 1).map((p) => {
        if (p.type === 'currency') return mark;
        if (p.type !== 'integer') return p.value;
        if (seen) return '';
        seen = true;
        return negative ? number.slice(1) : number;
    }).join('');
}

/* ── Names of persons ──────────────────────────────────────────────────────────────────────── */

/** Languages that write the family name first. App\Support\PersonName holds the same list. */
export const FAMILY_FIRST = ['hu', 'ja', 'km', 'ko', 'vi', 'zh'];
const EAST_ASIAN = /^[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Hangul}\s・·]+$/u;

/** A full name from its parts, in the order of the name: by its script, else by the language. */
export function joinPersonName({ given = '', family = '' } = {}, loc) {
    const g = String(given ?? '').trim();
    const f = String(family ?? '').trim();
    if (!g || !f) return g || f;
    if (EAST_ASIAN.test(g + f)) return f + g;
    return FAMILY_FIRST.includes(String(loc ?? 'en').split('-')[0]) ? `${f} ${g}` : `${g} ${f}`;
}

/** The first letter of a word as a person sees it: an accent or a vowel sign stays with its letter. */
function firstLetter(word, loc) {
    const cut = made('letters', loc, () => new Intl.Segmenter(loc, { granularity: 'grapheme' }));
    return cut ? [...cut.segment(word)][0]?.segment ?? '' : Array.from(word)[0] ?? '';
}

/** Up to two letters for the picture of a person or a room. Never a role, never a rank. */
export function personInitials(name, loc) {
    const words = String(name ?? '').trim().replace(/^@/, '').split(/\s+/u).filter(Boolean);
    return words.slice(0, 2).map((w) => firstLetter(w, loc).toLocaleUpperCase(loc)).join('');
}

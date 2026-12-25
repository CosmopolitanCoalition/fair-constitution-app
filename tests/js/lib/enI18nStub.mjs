/* A vue-i18n stand-in for compiled-page tests: t() reads the real English catalogue
   (resources/js/i18n/locales/en/<ns>.json), fills {named} values and falls back to the
   inline default, so a page that moved its words into the catalogue still renders English.
   Also stands in for the small modules a page imports that the bare vm cannot load. */
import { readdirSync, readFileSync } from 'node:fs';
import { h } from 'vue';
import { countOf } from '../../../resources/js/i18n/countOf.js';

let cache = null;
export function englishCatalogue() {
    if (cache) return cache;
    const dir = new URL('../../../resources/js/i18n/locales/en/', import.meta.url);
    const out = {};
    for (const file of readdirSync(dir).filter((f) => f.endsWith('.json'))) {
        const ns = file.replace(/\.json$/, '');
        const flat = (obj, prefix) => {
            for (const [k, v] of Object.entries(obj)) {
                if (v && typeof v === 'object') flat(v, prefix + k + '.');
                else out[prefix + k] = v;
            }
        };
        flat(JSON.parse(readFileSync(new URL(file, dir), 'utf8')), ns + '.');
    }
    cache = out;
    return out;
}

const fill = (text, named) => String(text).replace(/\{(\w+)\}/g, (m, k) => (named && k in named ? String(named[k]) : m));

export function useI18nStub() {
    const cat = englishCatalogue();
    const t = (key, a, b) => {
        const named = (a && typeof a === 'object' ? (a.named ?? a) : null) || (b && typeof b === 'object' ? (b.named ?? b) : null);
        const fallback = typeof a === 'string' ? a : typeof b === 'string' ? b : key;
        const text = key in cat ? cat[key] : fallback;
        // t(key, values, count) picks one form of 'one | many', as vue-i18n does for English.
        const given = [a, b, a?.plural, b?.plural].find((v) => typeof v === 'number');
        const count = given ?? countOf(named);
        const forms = count === null ? [text] : String(text).split(' | ');
        return fill(forms[count === 1 ? 0 : forms.length - 1], named ?? (count === null ? null : { n: count, count }));
    };
    return { t, te: (key) => key in cat, n: (v) => String(v), d: (v) => String(v), locale: { value: 'en' } };
}

/* Pure page helpers (no imports of their own) load as themselves. */
const tradeStates = await import(new URL('../../../resources/js/lib/tradeStates.js', import.meta.url));
const PURE = {};
for (const file of ['Components/Community/civicWords.js', 'Components/Community/legWords.js', 'lib/referenceLabels.js', 'lib/tableSort.js', 'lib/say.js', 'lib/fileSize.js', 'lib/messageLanguage.js', 'lib/joinText.js']) {
    PURE[file.replace(/\.js$/, '')] = await import(new URL('../../../resources/js/' + file, import.meta.url));
}

const formats = await import(new URL('../../../resources/js/lib/textFormats.js', import.meta.url));
const lists = {
    activeLocale: () => 'en',
    listText: (items) => formats.formatList(items, 'en', 'list'),
    jointText: (i, n) => formats.listJoint(i, n, 'en'),
    andText: (items) => formats.formatList(items, 'en', 'and'),
    orText: (items) => formats.formatList(items, 'en', 'or'),
};
const shownNumber = (n, digits, more) => Number(n).toLocaleString('en', { minimumFractionDigits: digits, maximumFractionDigits: digits, ...more });
const numbers = {
    fixedText: (n, digits = 0) => shownNumber(n, digits),
    percentText: (n, digits = null) => (Number.isFinite(Number(n)) ? shownNumber(Number(n) / 100, digits ?? (String(n).split('.')[1] ?? '').length, { style: 'percent' }) : `${n}%`),
    writtenText: (v) => String(v ?? ''),
    compactText: (n, digits = 0) => shownNumber(n, digits, { notation: 'compact' }),
};
const money = {
    formatMoney: (amount, currency = null) => formats.formatMoneyText(amount, currency, 'en'),
    formatAmount: (amount) => formats.formatMoneyText(amount, null, 'en'),
    formatCodeMoney: (amount, code) => formats.formatMoneyText(amount, { code }, 'en'),
    formatCount: (v) => String(v),
    formatQuantity: (v) => String(v),
    formatWhen: (v) => String(v ?? ''),
    shortId: (v) => String(v ?? ''),
};

/** Stubs by module name for the vm loader, or null when the name is not one of them. */
export function stubFor(name) {
    if (name.endsWith('/lib/tradeStates.js')) return { ...tradeStates };
    for (const [file, mod] of Object.entries(PURE)) if (name.replace(/\.js$/, '').endsWith('/' + file)) return { ...mod };
    if (name.replace(/\.js$/, '').endsWith('/lib/listText')) return { ...lists };
    if (name.replace(/\.js$/, '').endsWith('/lib/numberText')) return { ...numbers };
    if (name.replace(/\.js$/, '').endsWith('/lib/money')) return { ...money };
    if (name.replace(/\.js$/, '').endsWith('/lib/textFormats')) return { ...formats };
    if (name === 'vue-i18n') return { useI18n: useI18nStub };
    // The icon set is a package of drawings: an icon is an empty mark here.
    if (name.endsWith('/Ui/Icon.vue')) return { default: { props: ['name', 'size'], setup: () => () => h('i') } };
    // The sort parts of a table a page writes by hand (W-1018): the rows in their first order and a plain head cell.
    // tests/js/tableSort.test.mjs mounts the real parts.
    if (name.endsWith('/Ui/SortedRows.vue')) {
        return { default: { props: ['rows'], setup: (p, { slots }) => () => slots.default?.({
            rows: Array.isArray(p.rows) ? p.rows : Object.values(p.rows ?? {}),
            sort: { register() {}, forget() {}, press() {}, dir: () => 'none', aria: () => 'none', place: () => 0 },
        }) } };
    }
    if (name.endsWith('/Ui/SortTh.vue')) return { default: { props: ['sort', 'col', 'value', 'label'], setup: (_, { slots }) => () => h('th', { scope: 'col' }, slots.default?.()) } };
    if (name.replace(/\.js$/, '').endsWith('/lib/emptyValue')) return emptyValueStub();
    if (name.endsWith('/lib/csrf') || name === '@/lib/csrf') return { csrfFetch: async () => ({ ok: true, json: async () => ({}) }) };
    if (name.endsWith('useLocaleFormat')) {
        const localeFormat = () => ({ date: (d) => String(d), day: (d) => String(d ?? '').slice(0, 10), dateTime: (d) => String(d), number: (v) => String(v), time: (d) => String(d) });
        return { localeFormat, useLocaleFormat: localeFormat };
    }
    return null;
}

/** lib/emptyValue.js with the English catalogue word (the real module reads the app's i18n instance). */
export function emptyValueStub() {
    const noneWord = () => englishCatalogue()['c_plainwords.none'] ?? 'None';
    return { NONE_KEY: 'c_plainwords.none', NONE_ENGLISH: 'None', noneWord, orNone: (v) => (v === null || v === undefined || v === '' ? noneWord() : v) };
}

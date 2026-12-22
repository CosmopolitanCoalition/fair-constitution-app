/* The display shell (W-0555): the on-screen keyboard, tab groups and the alert queue.
   No imports: plain functions, so they run the same in the browser and in a test. */

/* ---------------------------------------------------------------- keyboard */

/* The number row and the symbol page are the same for every language. */
const DIGITS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'];
export const SYMBOL_ROWS = [
    DIGITS,
    ['@', '#', '&', '%', '+', '-', '=', '/', '*', '_'],
    ['.', ',', '?', '!', ':', ';', '\'', '"', '(', ')'],
];

/* Letter rows by language. "default" is the plain layout for a language with no layout of its own. */
export const KEYBOARDS = {
    default: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l'], ['z', 'x', 'c', 'v', 'b', 'n', 'm']],
    de: [['q', 'w', 'e', 'r', 't', 'z', 'u', 'i', 'o', 'p', 'ü'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ö', 'ä'], ['y', 'x', 'c', 'v', 'b', 'n', 'm', 'ß']],
    fr: [['a', 'z', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['q', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'm'], ['w', 'x', 'c', 'v', 'b', 'n', 'é', 'è', 'à', 'ç']],
    es: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ñ'], ['z', 'x', 'c', 'v', 'b', 'n', 'm', 'á', 'é', 'í', 'ó', 'ú']],
    pt: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ç'], ['z', 'x', 'c', 'v', 'b', 'n', 'm', 'ã', 'õ', 'á', 'é']],
    it: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l'], ['z', 'x', 'c', 'v', 'b', 'n', 'm', 'à', 'è', 'ì', 'ò', 'ù']],
    pl: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ł'], ['z', 'x', 'c', 'v', 'b', 'n', 'm', 'ą', 'ę', 'ó', 'ś', 'ż']],
    sv: [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p', 'å'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'ö', 'ä'], ['z', 'x', 'c', 'v', 'b', 'n', 'm']],
    ru: [['й', 'ц', 'у', 'к', 'е', 'н', 'г', 'ш', 'щ', 'з', 'х'], ['ф', 'ы', 'в', 'а', 'п', 'р', 'о', 'л', 'д', 'ж', 'э'], ['я', 'ч', 'с', 'м', 'и', 'т', 'ь', 'б', 'ю', 'ъ', 'ё']],
    uk: [['й', 'ц', 'у', 'к', 'е', 'н', 'г', 'ш', 'щ', 'з', 'х', 'ї'], ['ф', 'і', 'в', 'а', 'п', 'р', 'о', 'л', 'д', 'ж', 'є'], ['я', 'ч', 'с', 'м', 'и', 'т', 'ь', 'б', 'ю', 'ґ']],
    el: [['ς', 'ε', 'ρ', 'τ', 'υ', 'θ', 'ι', 'ο', 'π'], ['α', 'σ', 'δ', 'φ', 'γ', 'η', 'ξ', 'κ', 'λ'], ['ζ', 'χ', 'ψ', 'ω', 'β', 'ν', 'μ']],
};

/* The field types a person types text into. A checkbox, a slider or a date field needs no keyboard. */
const TEXT_TYPES = ['text', 'search', 'email', 'url', 'tel', 'number', 'password', ''];

/**
 * The name of the keyboard layout for a language. A language with a layout of its own gets it,
 * when the node has that language enabled. Every other language gets the plain default.
 * `enabled` is the list of enabled language codes. With no list, every layout may be used.
 */
export function keyboardFor(locale, enabled = null) {
    const code = String(locale || '').toLowerCase();
    const base = code.split(/[-_]/)[0];
    const allowed = !Array.isArray(enabled) || enabled.some(e => String(e).toLowerCase() === code || String(e).toLowerCase().split(/[-_]/)[0] === base);
    return base !== 'default' && allowed && Object.prototype.hasOwnProperty.call(KEYBOARDS, base) ? base : 'default';
}

/**
 * Should the on-screen keyboard show for this field? Only on a TV kiosk display, and only on a
 * field a person types text into. A field can opt out with data-osk="off" or inputmode="none".
 * Outside kiosk mode the answer is always no: a phone or a laptop has its own keyboard.
 */
export function keyboardWanted(kiosk, el) {
    if (!kiosk || !el) return false;
    const tag = String(el.tagName || '').toUpperCase();
    if (tag !== 'INPUT' && tag !== 'TEXTAREA') return false;
    if (el.disabled || el.readOnly) return false;
    if (el.dataset?.osk === 'off' || String(el.inputMode || el.getAttribute?.('inputmode') || '') === 'none') return false;
    return tag === 'TEXTAREA' || TEXT_TYPES.includes(String(el.type || '').toLowerCase());
}

/**
 * Move the page so that the field `el` stands in the part of the screen above an open on-screen
 * keyboard of `keyboardHeight` pixels. Every box around the field that scrolls is moved, the
 * nearest first. When they have too little room, the nearest one gets `keyboardHeight` more room
 * at its lower end for as long as the keyboard is open. A field that already stands above the
 * keyboard is left where it is. Returns the function that takes the extra room away again.
 */
export function liftAboveKeyboard(el, keyboardHeight, win) {
    const none = () => {};
    const doc = win?.document;
    const h = Number(keyboardHeight) || 0;
    if (!el?.getBoundingClientRect || !doc || !(h > 0)) return none;
    const free = win.innerHeight - h;
    const MARGIN = 12;
    const box = el.getBoundingClientRect();
    if (box.top >= MARGIN && box.bottom <= free - MARGIN) return none;
    const root = doc.scrollingElement || doc.documentElement;
    const scrollers = [];
    for (let node = el.parentElement; node && node !== doc.body && node !== doc.documentElement; node = node.parentElement) {
        let over = '';
        try { over = String(win.getComputedStyle(node).overflowY || ''); } catch { over = ''; }
        if (/(auto|scroll)/.test(over)) scrollers.push(node);
    }
    if (root) scrollers.push(root);
    if (!scrollers.length) return none;
    // The field goes to the middle of the free part, or to its top when the field is taller than that part.
    const height = box.bottom - box.top;
    const wantTop = Math.max(MARGIN, (free - height) / 2);
    let need = box.top - wantTop;
    const move = () => {
        for (const s of scrollers) {
            if (Math.abs(need) < 1) break;
            const max = Math.max(0, s.scrollHeight - s.clientHeight);
            const before = s.scrollTop;
            s.scrollTop = Math.max(0, Math.min(max, before + need));
            need -= s.scrollTop - before;
        }
    };
    move();
    if (need < 1) return none;
    // Too little room below: the nearest scrolling box gets the height of the keyboard more.
    const pad = scrollers[0];
    const kept = pad.style.paddingBottom;
    let own = 0;
    try { own = parseFloat(win.getComputedStyle(pad).paddingBottom) || 0; } catch { own = 0; }
    pad.style.paddingBottom = `${own + h}px`;
    move();
    return () => { pad.style.paddingBottom = kept; };
}

/* "digits" for a number or phone field, else "text". */
export function keyboardKind(el) {
    const type = String(el?.type || '').toLowerCase();
    const mode = String(el?.inputMode || el?.getAttribute?.('inputmode') || '').toLowerCase();
    return type === 'number' || type === 'tel' || mode === 'numeric' || mode === 'decimal' || mode === 'tel' ? 'digits' : 'text';
}

/**
 * The rows of keys to draw: the number row and the letter rows of the layout, in capitals when
 * shift is on, or the symbol page. A digits keyboard is the numbers and a few signs only.
 */
export function keyboardRows(layout, { shift = false, symbols = false, kind = 'text' } = {}) {
    if (kind === 'digits') return [['1', '2', '3'], ['4', '5', '6'], ['7', '8', '9'], ['+', '0', '.', '-']];
    if (symbols) return SYMBOL_ROWS;
    const letters = KEYBOARDS[layout] || KEYBOARDS.default;
    return [DIGITS, ...letters.map(row => row.map(k => (shift ? k.toLocaleUpperCase() : k)))];
}

/**
 * One key on the on-screen keyboard. `state` is the field's text and its selection. Returns the
 * new text, where the caret goes, and "submit" when Enter was pressed in a one-line field.
 * `max` is the field's length limit, when it has one.
 */
export function pressKey({ value = '', start = null, end = null, multiline = false, max = null }, key) {
    const text = String(value);
    const a = Number.isInteger(start) ? Math.max(0, Math.min(text.length, start)) : text.length;
    const b = Number.isInteger(end) ? Math.max(a, Math.min(text.length, end)) : a;
    const put = s => {
        const next = text.slice(0, a) + s + text.slice(b);
        if (Number.isInteger(max) && max >= 0 && next.length > max) return { value: text, caret: a, action: null };
        return { value: next, caret: a + s.length, action: null };
    };
    if (key === 'Backspace') {
        if (a !== b) return { value: text.slice(0, a) + text.slice(b), caret: a, action: null };
        if (a === 0) return { value: text, caret: 0, action: null };
        // One whole character is removed, also when it is stored as two units.
        const before = Array.from(text.slice(0, a));
        const cut = before.pop().length;
        return { value: text.slice(0, a - cut) + text.slice(a), caret: a - cut, action: null };
    }
    if (key === 'Enter') return multiline ? put('\n') : { value: text, caret: a, action: 'submit' };
    if (key === 'Space') return put(' ');
    return typeof key === 'string' && key !== '' ? put(key) : { value: text, caret: a, action: null };
}

/* -------------------------------------------------------------- tab groups */

/** The list of ids with one id moved by `delta` places. An id at the edge stays where it is. */
export function moveId(ids, id, delta) {
    const list = [...ids];
    const from = list.indexOf(id);
    const to = from + delta;
    if (from < 0 || to < 0 || to >= list.length) return list;
    list.splice(to, 0, list.splice(from, 1)[0]);
    return list;
}

/** The tabs with one more tab. A path that is already a tab is not added twice. The list stops at `max`. */
export function withTab(tabs, tab, max = 12) {
    const href = String(tab?.href || '');
    if (!href.startsWith('/') || href.startsWith('//') || tabs.some(t => t.href === href) || tabs.length >= max) return tabs;
    return [...tabs, { label: String(tab.label || href).slice(0, 60), href }];
}

export function withoutTab(tabs, href) {
    return tabs.filter(t => t.href !== href);
}

/** The id of the group that holds the page the person is on, or null. */
export function groupOfPath(groups, path) {
    const clean = String(path || '').split(/[?#]/)[0];
    return groups.find(g => (g.tabs || []).some(t => String(t.href).split(/[?#]/)[0] === clean))?.id ?? null;
}

/* ------------------------------------------------------------------ alerts */

const RANK = { urgent: 0, warning: 1, info: 2 };

/** Most urgent first, then newest. */
export function sortAlerts(alerts) {
    return [...alerts].sort((x, y) => (RANK[x.level] ?? 3) - (RANK[y.level] ?? 3) || String(y.at).localeCompare(String(x.at)));
}

/**
 * What the display shows now. One full-screen alert at a time: the most urgent one. Banners show
 * together, at most `maxBanners`. `hidden` is the ids this display already dismissed for itself.
 * While a full-screen alert is up, the other full-screen alerts wait behind it.
 */
export function splitAlerts(alerts, hidden = [], maxBanners = 3) {
    const open = sortAlerts(alerts.filter(a => !hidden.includes(a.id)));
    const fulls = open.filter(a => a.presentation === 'full');
    const banners = open.filter(a => a.presentation !== 'full');
    return { full: fulls[0] ?? null, banners: banners.slice(0, maxBanners), waiting: Math.max(0, fulls.length - 1) + Math.max(0, banners.length - maxBanners) };
}

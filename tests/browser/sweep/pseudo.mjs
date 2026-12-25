// @ts-check
// Four test languages, made from the English word lists while the sweep runs. Nothing is stored:
// the sweep answers the browser's request for a word list with the changed one.
//
//   en-XA  every text about 40 % longer, with accents. Finds cut text.
//   rtl    marked text on a right-to-left page (the page takes the locale ar).
//   long   words joined to compounds of up to 30 letters, about 30 % longer (the locale de).
//   wide   Chinese glyphs with no blank between them, one for about 2.6 letters (the locale zh-Hans).
//
// Each text stands between two marks. A text on the page with no mark did not come from a word list.
// Names in braces, linked messages (@:key), HTML tags, addresses and plural bars stay as they are.
export const OPEN = '⟦';
export const CLOSE = '⟧';

const ACCENT = Object.fromEntries([...'aáeéiíoóuúyýcçnñsšzžgğrřAÁEÉIÍOÓUÚYÝCÇNÑSŠZŽGĞRŘ'].reduce((o, c, i, a) => (i % 2 ? o : [...o, [c, a[i + 1]]]), []));
// Parts of a text that are not words. The words between them change.
const KEEP = /(\{[^}]*\}|@(?:\.[a-z]+)?:(?:\([^)]*\)|[\w.]+)|<[^>]+>|&[a-z#0-9]+;|https?:\/\/\S+|\/[a-z][\w\-/]*|\b(?:R|WF|F|I|CLK|M)-[\dA-Z-]+\b)/;
const letters = (s) => (s.match(/\p{L}/gu) || []).length;

const STYLES = {
    'en-XA': (s) => s.replace(/[a-z]/gi, (c) => ACCENT[c] || c),
    rtl: (s) => s,
    long: compound,
    wide: han,
};
// The filler for the added length. One "word" at a time, so that it wraps as a real text does.
const FILL = { 'en-XA': ' ~lörem', long: ' überlänge' };
const GROW = { 'en-XA': 0.4, long: 0.3 };

const GLYPHS = [...'公民法庭选举社区会议记录权利代表组织投票规则设置语言'];
/** A Chinese text is shorter in letters, each glyph is wider, and a line can break after any glyph. */
function han(s) {
    let at = 0;
    return s
        .replace(/\p{L}+(?:'\p{L}+)?/gu, (w) => Array.from({ length: Math.max(1, Math.round(w.length / 2.6)) }, () => GLYPHS[at++ % GLYPHS.length]).join(''))
        .replace(/[ \t]+/g, '')
        .replace(/\.$/, '。');
}

/** Join words until a compound has 14 letters or more, and at most 30. */
function compound(s) {
    return s.replace(/\p{L}+(?: \p{L}+)*/gu, (run) => {
        const out = [];
        let word = '';
        for (const w of run.split(' ')) {
            if (word && (letters(word) >= 14 || letters(word) + letters(w) > 30)) {
                out.push(word);
                word = '';
            }
            word += word ? w.toLowerCase() : w;
        }
        out.push(word);
        return out.join(' ');
    });
}

function one(text, kind) {
    if (!/\p{L}/u.test(text)) return text;
    const body = text
        .split(KEEP)
        .map((part, i) => (i % 2 ? part : STYLES[kind](part)))
        .join('');
    const lead = body.match(/^\s*/)[0];
    const tail = body.match(/\s*$/)[0];
    let fill = '';
    if (FILL[kind]) {
        const want = Math.ceil(letters(text.replace(/\{[^}]*\}/g, '')) * GROW[kind]);
        while (letters(fill) < want) fill += FILL[kind].slice(0, Math.max(2, want - letters(fill) + 2));
    }
    return lead + OPEN + body.trim() + fill + CLOSE + tail;
}

/** One text in a test language. Each branch of a plural ("one | many") changes on its own. */
export function pseudoText(text, kind) {
    if (typeof text !== 'string' || !STYLES[kind]) return text;
    return text.split(' | ').map((branch) => one(branch, kind)).join(' | ');
}

/** A whole word list in a test language. The input is not changed. */
export function pseudoCatalog(node, kind) {
    if (typeof node === 'string') return pseudoText(node, kind);
    if (Array.isArray(node)) return node.map((v) => pseudoCatalog(v, kind));
    if (node && typeof node === 'object') return Object.fromEntries(Object.entries(node).map(([k, v]) => [k, pseudoCatalog(v, kind)]));
    return node;
}

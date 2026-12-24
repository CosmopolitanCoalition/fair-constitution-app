/* Finds a space that a template draws in front of a punctuation mark: "Sign up to take part : speak".
   It happens when an element (a link, a bold word) and the next text stand apart in the template, by
   a line break or a space, and the next text starts with a mark. Vue draws the gap as one space.
   The next text is mostly a translation, so the first character is read from the catalogues of every
   language. Text joined by lib/joinText.js (tail) decides per language, so it is never a fault.

   spaceBeforeMark(source, values) -> [{ line, text, codes }]
     values(key)  the translations of one key: { code: text }  */
import { parse } from '@vue/compiler-dom';

const MARK = /^\s*(?:\.(?![\w.])|[,;:!?)\]。、，：；！？،؛؟।])/;
const BLOCK = new Set(('address article aside blockquote br button dd details dialog div dl dt fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 '
    + 'header hr img input legend li main nav ol option p pre progress section select summary svg table tbody td textarea tfoot th thead tr ul video').split(' '));
const INLINE = new Set('a abbr b bdi bdo cite code em i kbd mark q s small span strong sub sup time u template slot component Link ReferenceText'.split(' '));

/* The texts an interpolation can start with: a literal, or each t('key') of a condition. */
function starts(exp, values) {
    let e = exp.trim();
    if (/^tail\(/.test(e)) return [];
    const out = [];
    const read = (part) => {
        const t = /^\(?\s*(?:t|\$t|say|te)\(\s*'([^']+)'/.exec(part);
        if (t) { for (const [code, text] of Object.entries(values(t[1]))) if (typeof text === 'string') out.push({ code, text }); return; }
        const lit = /^\(?\s*(['"`])((?:(?!\1).)+)\1/.exec(part);
        if (lit) out.push({ code: 'source', text: lit[2] });
    };
    const q = e.indexOf(' ? ');
    if (q < 0) read(e);
    else { const rest = e.slice(q + 3); read(rest.trim()); for (const m of rest.matchAll(/ : /g)) read(rest.slice(m.index + 3).trim()); }
    return out;
}

export function spaceBeforeMark(source, values = () => ({})) {
    const ast = parse(source, { whitespace: 'condense', comments: false });
    const root = ast.children.find((n) => n.tag === 'template');
    if (!root) return [];
    const found = [];
    // drawn: something with words stands before; space: a space stands after it.
    let drawn = false;
    let space = false;
    const reset = () => { drawn = false; space = false; };
    const check = (texts, node) => {
        if (!drawn) return;
        const bad = texts.filter(({ text }) => MARK.test(text) && (space || /^\s/.test(text)));
        if (bad.length) found.push({ line: node.loc.start.line, text: bad[0].text.trim().slice(0, 60), codes: bad.map((b) => b.code) });
    };
    const walk = (nodes, parent = null) => nodes.forEach((n) => {
        if (n.type === 2) { // text
            // A sign alone in its element (the "?" of a help button) is not the end of a sentence.
            if (nodes.length === 1 && /^\s*\W\s*$/.test(n.content) && parent?.tag !== 'template') { drawn = true; space = false; return; }
            // The comma of a list (v-if="i > 0") never stands first.
            if (parent?.props.some((p) => p.type === 7 && p.name === 'if' && / > 0$/.test(p.exp?.content ?? ''))) return;
            if (!n.content.trim()) { if (drawn) space = true; return; }
            check([{ code: 'source', text: n.content }], n);
            drawn = true;
            space = /\s$/.test(n.content);
        } else if (n.type === 5) { // interpolation
            check(starts(n.content.content ?? n.content.loc?.source ?? '', values), n);
            drawn = true;
            space = false;
        } else if (n.type === 1) {
            const inline = INLINE.has(n.tag) && !BLOCK.has(n.tag);
            if (!inline) reset();
            // The parts of a v-if chain stand in the place of each other: each starts from the same point.
            const before = [drawn, space];
            walk(n.children, n);
            if (!inline) reset();
            else if (n.props.some((p) => p.type === 7 && ['else', 'else-if'].includes(p.name)) && !drawn) [drawn, space] = before;
        }
    });
    walk(root.children);
    return found;
}

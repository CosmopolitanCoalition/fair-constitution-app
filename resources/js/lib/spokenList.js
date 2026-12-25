/**
 * Does a text hold one of the ways a word list says a thing? For the few lists the page itself reads
 * (keys spoken_words_* of a catalogue of the page); every other list is read on the node (CommandWords).
 *
 * The form of a list is the form of the node: entries split by a semicolon, (a|b) one of these, [a|b] one of
 * these or none, no space before a part when it is said with or without one. An entry with a {place} is left
 * out: the page reads no name. No word of a language stands here. The letters are read as on the node
 * (plainWords, and SpokenScript::fold for the letters speech to text writes one for the other).
 */
import { NO_SPACE, plainWords } from './pageVoice.js';

/* The first letter of a group stands for all of them (SpokenScript::SAME). */
const SAME = ['اأإآٱ', 'يىیې', 'كکڪ', 'هةہۃ', 'وؤ', 'её', 'ंँ'];
const FOLD = new Map([['ı', 'i'], ['ß', 'ss'], ['\u093C', ''], ...SAME.flatMap(g => [...g].map(l => [l, [...g][0]]))]);
const MAX_FORMS = 256;

const letter = NO_SPACE.source;
const BEFORE = `(?:(?<![\\p{L}\\p{M}\\p{N}])|(?=${letter})|(?<=${letter}))`;
const AFTER = `(?:(?![\\p{L}\\p{M}\\p{N}])|(?<=${letter})|(?=${letter}))`;
const TIGHT = new RegExp(`(?<=${letter}) +| +(?=${letter})`, 'gu');

/** One text for every spelling of the same words. "hoá" and "hóa" are one word: the tone stands on the first vowel. */
export function foldWords(text) {
    const t = [...plainWords(text)].map(l => FOLD.get(l) ?? l).join('');
    const toned = /[\u1EA0-\u1EF9\u00C0-\u00FF\u0129\u0169]/.test(t)
        ? t.normalize('NFD').replace(/([ou])([aey])([\u0300\u0301\u0303\u0309\u0323])(?!\p{M})/gu, '$1$3$2').normalize('NFC') : t;
    return toned.replace(TIGHT, '');
}

/** Every way an entry is said. "~" stands where a space may be said or not. */
function forms(entry) {
    let out = [''];
    for (const [, space, tok] of entry.matchAll(/(\s*)(\([^()[\]{}]*\)|\[[^()[\]{}]*\]|[^\s()[\]{}]+)/gu)) {
        const group = tok[0] === '(' || tok[0] === '[';
        const alts = (group ? tok.slice(1, -1).split('|') : [tok]).map(foldWords).filter(Boolean);
        if (tok[0] === '[') alts.push('');
        if (!alts.length) continue;
        out = out.flatMap(head => alts.map(a => (a === '' || head === '' ? head + a : head + (space === '' ? '~' : ' ') + a))).slice(0, MAX_FORMS);
    }
    return out.filter(Boolean);
}

const made = new Map();

function pattern(list) {
    if (!made.has(list)) {
        const all = [...new Set(list.split(';').filter(e => !/[{=]/.test(e)).flatMap(forms))]
            .map(f => f.replace(TIGHT, '').replaceAll('~', ' ?'));
        // The words hold letters, digits and spaces only, so nothing in them is a sign of a pattern.
        made.set(list, all.length ? new RegExp(`${BEFORE}(?:${all.join('|')})${AFTER}`, 'u') : null);
    }
    return made.get(list);
}

/** True when the text holds an entry of the list, as whole words. */
export function holdsSpoken(list, text) {
    if (typeof list !== 'string') return false;
    const p = pattern(list);
    return p !== null && p.test(foldWords(text));
}

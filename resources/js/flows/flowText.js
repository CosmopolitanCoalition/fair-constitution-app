/**
 * Lane Q1: the linter of the WORDS of a guided flow. The shape of a flow is definition.js; this file
 * checks what a person reads and hears. The server has the same rules (App\Services\Flows\FlowText)
 * and both read one rules file (flowTextRules.json). The tests run both on every flow and compare.
 *
 * THE RULES
 *   dash        no long dash (en or em) in any text.
 *   jargon      no word a person who is not technical does not use ("node", "jurisdiction", "payload").
 *   form        no form id ("F-IND-007") in any text.
 *   term        one name for one thing: a word of a `not` list is said with its `use` word.
 *   screen      a spoken line does not lean on a screen ("click", "the button", "shown above").
 *   say         an assistant line (a step's `say`) holds at most say_max_words words.
 *   sentence    a sentence of a spoken line holds at most sentence_max_words words.
 *   repeat      an info step's say holds no sentence of its lede (the voice loop says both).
 *   minutes     the minutes of a listed flow follow minutesFor().
 * The count of the faults of each rule is held under its ceiling (rules.ceilings). A ceiling only
 * goes down.
 * A spoken line: a step's say; the lede of an info step; an option, a field, a question and its
 * options; an act's button words. The voice loop says all of them (Spoken\SpokenFlows::ask).
 * The words a person may SAY (keys spoken_words_*) are lists of accepted words, not lines: they are
 * read by the term rule never.
 */
import RULES from './flowTextRules.json' with { type: 'json' };

export { RULES };

/** The text with its {name} places taken out. A counted text is read in its last form: a person gets one form only. */
const bare = (text) => String(text ?? '').split(' | ').at(-1).replace(/\{[a-z_][a-z0-9_]*\}/gi, ' ');

/** The words of a text. */
export function wordCount(text) {
    const t = bare(text).trim();
    return t === '' ? 0 : t.split(/\s+/).filter((w) => /[A-Za-z0-9]/.test(w)).length;
}

/** The sentences of a text: split after . ? ! followed by a space. */
export function sentences(text) {
    return bare(text).split(/(?<=[.?!])\s+/).map((s) => s.trim()).filter(Boolean);
}

/**
 * The minutes a flow takes, from its steps: each step half a minute, an act step a whole minute
 * (it is read, checked and confirmed), each check question a quarter. Rounded half up, at least
 * the floor. Every step counts, the ones a condition skips too: the minutes are the longest way.
 */
export function minutesFor(def, rules = RULES) {
    const m = rules.minutes;
    let total = 0;
    for (const s of Array.isArray(def?.steps) ? def.steps : []) {
        if (s.kind === 'act') total += m.act;
        else if (s.kind === 'check') total += m.question * (Array.isArray(s.questions) ? s.questions.length : 0);
        else total += m.step;
    }
    return Math.max(m.floor, Math.round(total));
}

/**
 * The keys of a flow: [{ key, where, spoken, say }]. spoken: the voice loop says it.
 * say: it is an assistant line.
 */
export function keysOf(def) {
    const out = [];
    const add = (key, where, spoken = false, say = false) => { if (typeof key === 'string' && key) out.push({ key, where, spoken, say }); };
    add(def.title, 'title');
    add(def.learn, 'learn');
    (def.launch || []).forEach((l, i) => add(l?.label, 'launch ' + (i + 1)));
    (def.offer || []).forEach((o, i) => add(o?.reason, 'offer ' + (i + 1)));
    for (const s of Array.isArray(def.steps) ? def.steps : []) {
        const w = 'step ' + s.id;
        add(s.title, w + ' title');
        add(s.say, w + ' say', true, true);
        add(s.lede, w + ' lede', s.kind === 'info');
        add(s.source?.line, w + ' source', true);
        add(s.next, w + ' next');
        add(s.act?.label, w + ' act', true);
        (s.options || []).forEach((o) => add(o?.label, w + ' option ' + o?.value, true));
        (s.fields || []).forEach((f) => add(f?.label, w + ' field ' + (f?.name ?? ''), true));
        (s.questions || []).forEach((q) => {
            add(q?.q, w + ' question ' + q?.id, true);
            (q?.options || []).forEach((o) => add(o?.label, w + ' question ' + q?.id + ' option ' + o?.value, true));
        });
    }
    return out;
}

/** True for a key the text rules do not read: the lists of words a person may say. */
export const isWordList = (key) => /^spoken_words_/.test(key);

const word = (w, flags = 'i') => new RegExp('(?<![A-Za-z0-9_-])' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?![A-Za-z0-9_-])', flags);

/** The faults of one text: [{ rule, why }]. spoken: the voice loop says it. say: an assistant line. */
export function lineFaults(text, { spoken = false, say = false } = {}, rules = RULES) {
    const out = [];
    const t = bare(text);
    if (new RegExp(rules.long_dash).test(t)) out.push({ rule: 'dash', why: 'a long dash' });
    for (const j of rules.jargon) if (word(j).test(t)) out.push({ rule: 'jargon', why: 'the word "' + j + '"' });
    if (new RegExp(rules.form_id).test(t)) out.push({ rule: 'form', why: 'a form id' });
    for (const term of rules.terms) {
        for (const n of term.not) if (word(n, term.case ? '' : 'i').test(t)) out.push({ rule: 'term', why: '"' + n + '": say "' + term.use + '"' });
    }
    if (spoken) {
        for (const p of rules.screen_only) if (new RegExp(p, 'i').test(t)) out.push({ rule: 'screen', why: 'a spoken line leans on a screen (' + p + ')' });
        for (const s of sentences(t)) {
            const n = wordCount(s);
            if (n > rules.sentence_max_words) out.push({ rule: 'sentence', why: 'a sentence of ' + n + ' words' });
        }
    }
    if (say) {
        const n = wordCount(t);
        if (n > rules.say_max_words) out.push({ rule: 'say', why: 'an assistant line of ' + n + ' words' });
    }
    return out;
}

/**
 * The text faults of a flow: a list of { rule, key, where, why }. cat: the English words the flow
 * reads (its own catalogue over c_flow).
 */
export function textFaults(def, cat, rules = RULES) {
    const out = [];
    const seen = new Set();
    for (const k of keysOf(def)) {
        const id = k.key + '|' + k.spoken + '|' + k.say;
        if (seen.has(id)) continue;
        seen.add(id);
        const text = cat[k.key];
        if (typeof text !== 'string') continue;
        for (const f of lineFaults(text, k, rules)) out.push({ ...f, key: k.key, where: k.where });
    }
    // The voice loop says an info step's say, then its lede: a sentence of both is heard twice.
    for (const s of Array.isArray(def.steps) ? def.steps : []) {
        if (s.kind !== 'info' || typeof cat[s.say] !== 'string' || typeof cat[s.lede] !== 'string') continue;
        const lede = new Set(sentences(cat[s.lede]).map((x) => x.toLowerCase()));
        for (const x of sentences(cat[s.say])) {
            if (lede.has(x.toLowerCase())) out.push({ rule: 'repeat', key: s.say, where: 'step ' + s.id + ' say', why: 'the lede says it again: "' + x + '"' });
        }
    }
    if (def.listed !== false && Number.isInteger(def.minutes) && def.minutes !== minutesFor(def, rules)) {
        out.push({ rule: 'minutes', key: '', where: 'minutes', why: 'minutes is ' + def.minutes + '; the steps make ' + minutesFor(def, rules) });
    }
    return out;
}

/**
 * The faults of the rest of a flow catalogue: every text no flow file names (the lines of the
 * guides and screens, spoken through the read services) is read by the dash, jargon, form and
 * term rules. named: the keys the flow files name (their lines are read by textFaults).
 */
export function catalogueFaults(catalogue, named = new Set(), rules = RULES) {
    const out = [];
    for (const [key, text] of Object.entries(catalogue)) {
        if (named.has(key) || isWordList(key) || typeof text !== 'string') continue;
        for (const f of lineFaults(text, {}, rules)) out.push({ ...f, key, where: 'catalogue' });
    }
    return out;
}

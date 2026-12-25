/* ============================================================================
   CGA — lib/pageVoice.js
   Lane V1 (W-0973): the voice contract of the page in front, derived from the
   page itself. No page writes a list of commands by hand.

   Every control a person can act on in the shell has a visible label and a
   focus target. This file collects the labelled controls of the page in front
   (buttons, links, tabs, labelled fields, named rows) as entries of a name and
   a kind. The shell reports them to the node with what the screen shows, and
   the node acts on spoken words that name one of them
   (app/Services/Assistant/Voice/PageVoice.php): "press <name>", "open <name>",
   "go to the <name> tab", "set <field> to <value>", "focus <name>",
   "next page", "what can I say here".

   WHAT A PAGE MAY ADD. Where the derived name is poor, a page gives a better one
   on the control:
     data-voice-name="Cast my vote"   the name said for this control
     data-voice="off"                 the control is left out
     data-voice="act"                 the control files something (see below)
     data-voice="next"                the control "next page" presses
     data-voice="secret"              the field is never set or read by voice
     data-voice-row                   a row that is pressed by its name
     data-voice-sealed                a part of the page that shows a ballot
   or declares entries of its own with composables/usePageVoice.js.

   NEVER BY VOICE
     - A secret field (a password, a key, a code, a card number) is listed by its
       name only, with the kind "secret". runPageAct never writes a value to it
       and never reads its value. No value of any field is read here at all.
     - A part marked data-voice-sealed (a ballot's choices) gives no entry and no
       text. A page with such a part is reported as sealed.
     - A control that files (kind "act") is pressed only when the act carries
       `ok: true`, which the node sets after the person approved the card. With
       no such mark the control gets the focus and nothing is pressed.

   This file touches the page only through the few DOM calls named in factsOf,
   collect and runPageAct, so the rules are tested with plain objects
   (tests/js/pageVoice.test.mjs).
   ============================================================================ */

/** The name of the spoken act the overlay passes on (VoiceCommands::sendToScreen, act "page"). */
export const PAGE_ACT = 'page';
/** Where the shell keeps the reader of the contract while a page is open. The overlay reads it from here. */
export const VOICE_SLOT = '__cgaPageVoice';

export const MAX_CONTROLS = 150;
export const MAX_ROWS = 30;
export const NAME_CHARS = 60;

/** The kinds of control. The node keeps the same list (PageVoice::KINDS). */
export const KINDS = ['button', 'act', 'link', 'tab', 'field', 'choice', 'select', 'row', 'secret'];

/** Every element that may be a control of a page. */
export const CONTROL_SELECTOR = [
    'button', 'a[href]', 'input', 'select', 'textarea', 'summary',
    '[role="button"]', '[role="link"]', '[role="tab"]', '[role="menuitem"]', '[role="switch"]', '[role="checkbox"]', '[role="radio"]',
    '[data-voice-name]', '[data-voice-row]', 'tr[tabindex]',
].join(', ');

/** The part of the page a dialog covers the rest with. Only its controls count while it is open. */
export const DIALOG_SELECTOR = 'dialog[open], [role="dialog"][aria-modal="true"], [role="alertdialog"][aria-modal="true"]';

/* Letters of a script that writes no space between two words (SpokenLexicon::NO_SPACE). */
export const NO_SPACE = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\u30FC\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]/u;
const JOINS_NOTHING = /(?<=\p{Script=Arabic})\u200C(?=\p{Script=Arabic})/gu;
const SIGNS = /[\u00AD\u200B-\u200F\u202A-\u202E\u2060-\u2069\uFEFF\u0640\u064B-\u0652\u0670\u0591-\u05BD\u05BF\u05C1\u05C2\u05C4\u05C5\u05C7]/g;

/** A digit of any script as 0 to 9: the zero of its row is the last one before it that is no digit. */
function digit(ch) {
    let code = ch.codePointAt(0);
    let n = 0;
    while (n < 9 && /\p{Nd}/u.test(String.fromCodePoint(code - 1))) { code--; n++; }
    return String(n);
}

/** One written form for each letter and digit of every script (SpokenScript::letters). */
function letters(text) {
    if (!/[^\u0000-\u00AC\u00AE-\u02FF]/.test(text) && !text.includes('\u00AD')) return text;
    return text.normalize('NFC')
        .replace(/[\uFF01-\uFFEE\uFB50-\uFDFF\uFE70-\uFEFC]+/g, m => m.normalize('NFKC'))
        .replace(JOINS_NOTHING, ' ').replace(SIGNS, '')
        .replace(/(?![0-9])\p{Nd}/gu, digit);
}

/** Lower case, no apostrophe, every other mark a space, the digits 0 to 9: the words only (SpokenLexicon::plain). */
export function plainWords(text) {
    return letters(String(text ?? '')).toLowerCase().replace(/i\u0307/g, 'i').replace(/[’']/g, '').replace(/[^\p{L}\p{M}\p{N}]+/gu, ' ').replace(/\s+/g, ' ').trim();
}

/** A name of at most NAME_CHARS characters, cut at a word, or at a letter in a script with no space between words. */
export function voiceName(text) {
    const words = plainWords(text);
    if (words.length <= NAME_CHARS) return words;
    const cut = words.slice(0, NAME_CHARS + 1);
    if (NO_SPACE.test(cut)) return cut.slice(0, NAME_CHARS).replace(/[\uD800-\uDBFF]$/, '').trim();
    return cut.slice(0, Math.max(cut.lastIndexOf(' '), 1)).trim();
}

const SECRET_AUTOCOMPLETE = /^(?:current-password|new-password|one-time-code|cc-[a-z-]+)$/;
const SECRET_WORDS = /pass(?:word|phrase|code|key)?\b|passwor[dt]|secret|token|api[\s_-]?key|private[\s_-]?key|access[\s_-]?key|recovery|seed[\s_-]?phrase|\bpin\b|\botp\b|\bcvv\b|\bcvc\b|card[\s_-]?number|security[\s_-]?code/i;

/**
 * True for a field that is never set and never read by voice: a password field, a field the browser
 * fills as a password, a one-time code or a card, a field a page marked, and a field whose own name or
 * label says it holds a secret.
 */
export function isSecretField(f) {
    if (!f) return false;
    if (f.voice === 'secret' || f.type === 'password') return true;
    if (String(f.autocomplete ?? '').toLowerCase().split(/\s+/).some(t => SECRET_AUTOCOMPLETE.test(t))) return true;
    return [f.name, f.id, f.ariaLabel, f.labelText, f.placeholder, f.voiceName].some(s => typeof s === 'string' && SECRET_WORDS.test(s));
}

const NO_ENTRY_INPUTS = ['hidden', 'file', 'image', 'reset', 'range', 'color'];
const PRESS_INPUTS = ['submit', 'button'];
const CHOICE_INPUTS = ['checkbox', 'radio'];
const FILING_CLASS = /(?:^|\s)btn--(?:primary|danger)(?:\s|$)/;

/**
 * The entry of one control from its plain facts, or null when it is none: hidden, switched off,
 * inside a sealed part, or with no name a person can say.
 *
 * @param {object} f  the facts of an element (factsOf)
 * @returns {{name: string, kind: string, next?: boolean}|null}
 */
export function entryOf(f) {
    if (!f || f.hidden || f.sealed || f.disabled || f.voice === 'off') return null;
    const tag = String(f.tag ?? '').toLowerCase();
    const type = String(f.type ?? '').toLowerCase();
    const role = String(f.role ?? '').toLowerCase();
    let kind = null;
    let named = [f.voiceName, f.ariaLabel, f.labelledBy];
    if (tag === 'input' && NO_ENTRY_INPUTS.includes(type)) return null;
    if (tag === 'input' && PRESS_INPUTS.includes(type)) {
        kind = type === 'submit' ? 'act' : 'button';
        named.push(f.value, f.title);
    } else if ((tag === 'input' && CHOICE_INPUTS.includes(type)) || ['switch', 'checkbox', 'radio'].includes(role)) {
        kind = 'choice';
        named.push(f.labelText, f.text, f.title);
    } else if (tag === 'input' || tag === 'textarea') {
        kind = isSecretField(f) ? 'secret' : 'field';
        named.push(f.labelText, f.placeholder, f.title, f.name);
    } else if (tag === 'select') {
        kind = isSecretField(f) ? 'secret' : 'select';
        named.push(f.labelText, f.title, f.name);
    } else if (role === 'tab') {
        kind = 'tab';
        named.push(f.text, f.title);
    } else if (f.row || tag === 'tr') {
        kind = 'row';
        named.push(f.rowName, f.text);
    } else if ((tag === 'a' && role !== 'button') || role === 'link') {
        kind = 'link';
        named.push(f.text, f.title);
    } else if (tag === 'button' || tag === 'summary' || role === 'button' || role === 'menuitem' || tag === 'a') {
        // A control that files: a submit button, a button of a form with no type (the browser submits the form),
        // a button a page marked, the main or the danger button of a page.
        const files = f.voice === 'act' || (tag === 'button' && (type === 'submit' || (type === '' && f.inForm))) || FILING_CLASS.test(String(f.classes ?? ''));
        kind = files && tag !== 'a' ? 'act' : 'button';
        named.push(f.text, f.title);
    } else if (f.voiceName) {
        kind = 'button';
    } else {
        return null;
    }
    if (f.voice === 'secret') kind = 'secret';
    if (f.voice === 'act' && ['button', 'link', 'row'].includes(kind)) kind = 'act';
    const name = voiceName(named.find(s => typeof s === 'string' && plainWords(s) !== '') ?? '');
    if (name === '') return null;
    const entry = { name, kind };
    if (f.voice === 'next' || f.relNext) entry.next = true;
    return entry;
}

const attr = (el, name) => (typeof el.getAttribute === 'function' ? el.getAttribute(name) : null);
const textOf = node => String(node?.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 200);

/**
 * The plain facts of an element. This is the only place that reads a control. It reads names,
 * labels and marks. It never reads the value of a field.
 */
export function factsOf(el, doc = null) {
    const tag = String(el.tagName ?? '').toLowerCase();
    const type = attr(el, 'type') ?? '';
    const closest = sel => (typeof el.closest === 'function' ? el.closest(sel) : null);
    const labelledBy = String(attr(el, 'aria-labelledby') ?? '').split(/\s+/).filter(Boolean)
        .map(id => textOf(doc?.getElementById?.(id))).filter(Boolean).join(' ');
    const isButtonInput = tag === 'input' && PRESS_INPUTS.includes(String(type).toLowerCase());
    const firstCell = tag === 'tr' && typeof el.querySelector === 'function' ? el.querySelector('th, td') : null;
    const boxes = typeof el.getClientRects === 'function' ? el.getClientRects() : null;
    return {
        tag, type, role: attr(el, 'role') ?? '',
        voice: attr(el, 'data-voice') ?? '', voiceName: attr(el, 'data-voice-name') ?? '',
        ariaLabel: attr(el, 'aria-label') ?? '', labelledBy,
        labelText: textOf(el.labels?.[0]) || textOf(closest('label')),
        title: attr(el, 'title') ?? '', placeholder: attr(el, 'placeholder') ?? '',
        name: attr(el, 'name') ?? '', id: attr(el, 'id') ?? '', autocomplete: attr(el, 'autocomplete') ?? '',
        // The words on a button are its name. The words typed into a field are never read.
        value: isButtonInput ? (attr(el, 'value') ?? '') : '',
        text: ['input', 'select', 'textarea'].includes(tag) ? '' : textOf(el),
        classes: String(attr(el, 'class') ?? ''), inForm: !!closest('form'),
        row: attr(el, 'data-voice-row') !== null, rowName: attr(el, 'data-voice-row') || textOf(firstCell),
        relNext: String(attr(el, 'rel') ?? '').split(/\s+/).includes('next'),
        disabled: el.disabled === true || attr(el, 'aria-disabled') === 'true',
        hidden: !!closest('[hidden], [aria-hidden="true"], [inert], [data-voice="off"]') || (boxes !== null && boxes.length === 0),
        sealed: !!closest('[data-voice-sealed]'),
    };
}

/* ---------------------------------------------------------------- what a page declares */

const declared = new Set();

/**
 * A page adds to its contract: `sealed: true` for a page that shows a ballot, and entries of its own
 * ({ name, kind, run, next }) where no control of the page holds the command. Returns the undo.
 * composables/usePageVoice.js calls this for the time a page is mounted.
 */
export function declarePageVoice(spec) {
    if (!spec || typeof spec !== 'object') return () => {};
    declared.add(spec);
    return () => declared.delete(spec);
}

function declaredNow() {
    let sealed = false;
    const entries = [];
    for (const spec of declared) {
        if (spec.sealed === true || (typeof spec.sealed === 'function' && spec.sealed())) sealed = true;
        const list = typeof spec.controls === 'function' ? spec.controls() : spec.controls;
        for (const c of Array.isArray(list) ? list : []) {
            const name = voiceName(c?.name);
            // A page declares no secret and no value: a declared entry is pressed, never set.
            if (name === '' || typeof c.run !== 'function' || !['button', 'act', 'link', 'tab'].includes(c.kind ?? 'button')) continue;
            entries.push({ name, kind: c.kind ?? 'button', run: c.run, ...(c.next ? { next: true } : {}) });
        }
    }
    return { sealed, entries };
}

/* ---------------------------------------------------------------- the contract of the page in front */

/**
 * The contract of the page in front: every labelled control of the open dialog, else of the page,
 * and what the page declared. An entry keeps its element for runPageAct.
 *
 * @param {{ root?: object|null, doc?: object|null }} where  root is the <main> of the shell
 * @returns {{ sealed: boolean, entries: Array<{name: string, kind: string, next?: boolean, el?: object, run?: Function}> }}
 */
export function collectPageVoice({ root = null, doc = null } = {}) {
    const own = declaredNow();
    const dialogs = doc && typeof doc.querySelectorAll === 'function' ? [...doc.querySelectorAll(DIALOG_SELECTOR)] : [];
    const scope = dialogs.length ? dialogs[dialogs.length - 1] : root;
    const sealed = own.sealed || !!(root && typeof root.querySelector === 'function' && root.querySelector('[data-voice-sealed]'));
    const entries = [];
    const seen = new Set();
    let rows = 0;
    const add = entry => {
        const key = entry.kind + '|' + entry.name;
        if (seen.has(key) || entries.length >= MAX_CONTROLS) return;
        if (entry.kind === 'row' && ++rows > MAX_ROWS) return;
        seen.add(key);
        entries.push(entry);
    };
    own.entries.forEach(add);
    const found = scope && typeof scope.querySelectorAll === 'function' ? scope.querySelectorAll(CONTROL_SELECTOR) : [];
    for (const el of found) {
        const entry = entryOf(factsOf(el, doc));
        if (entry) add({ ...entry, el });
    }
    return { sealed, entries };
}

/** What the shell reports to the node: the sealed mark, and each control as a name and a kind. Nothing else leaves. */
export function wirePageVoice(contract) {
    return {
        sealed: !!contract?.sealed,
        controls: (contract?.entries ?? []).slice(0, MAX_CONTROLS).map(e => ({ n: e.name, k: e.kind, ...(e.next ? { x: true } : {}) })),
    };
}

/* ---------------------------------------------------------------- one spoken act on the page */

/* Said values of a choice. The spoken word lists are English for now (the node serves the lists). */
const ON = ['on', 'yes', 'true', 'checked', 'check', 'ticked', 'tick', 'enabled', 'enable', 'selected', 'select'];
const OFF = ['off', 'no', 'false', 'unchecked', 'uncheck', 'clear', 'cleared', 'disabled', 'disable', 'none'];

function focus(el) {
    try { el.scrollIntoView?.({ block: 'center' }); } catch { /* an element with no box */ }
    try { el.focus?.(); } catch { /* an element that takes no focus */ }
}

function fire(el, name, EventType) {
    if (typeof el.dispatchEvent === 'function' && typeof EventType === 'function') el.dispatchEvent(new EventType(name, { bubbles: true }));
}

/**
 * Runs one act the node sent for the page in front. Returns { ok, why }.
 *   moved     the screen shows another page than the one the words were said on
 *   gone      the page holds no such control now
 *   needs-yes the control files something and the act carries no approval: the focus went to it
 *   secret    the field is never set by voice
 *   no-value  the field cannot take this value (a list with no such option)
 *
 * @param {{verb?: string, name?: string, kind?: string, value?: string, ok?: boolean, path?: string}|null} act
 * @param {{ entries: Array }} contract
 * @param {{ path?: string, Event?: Function }} env
 */
export function runPageAct(act, contract, { path = '', Event: EventType = globalThis.Event } = {}) {
    if (!act || typeof act !== 'object' || typeof act.name !== 'string') return { ok: false, why: 'gone' };
    if (act.path && path && act.path !== path) return { ok: false, why: 'moved' };
    const name = plainWords(act.name);
    const entries = contract?.entries ?? [];
    const entry = entries.find(e => e.name === name && (!act.kind || e.kind === act.kind)) ?? entries.find(e => e.name === name);
    if (!entry) return { ok: false, why: 'gone' };
    const el = entry.el ?? null;
    if (act.verb === 'focus') {
        if (el) focus(el);
        return { ok: true, why: null };
    }
    if (act.verb === 'set') {
        // A secret field takes no value by voice, whatever the node sent.
        if (entry.kind === 'secret' || (el && isSecretField(factsOf(el)))) return { ok: false, why: 'secret' };
        if (!el || !['field', 'select', 'choice'].includes(entry.kind)) return { ok: false, why: 'gone' };
        const value = String(act.value ?? '').slice(0, 200);
        if (entry.kind === 'choice') {
            const said = plainWords(value);
            const want = ON.includes(said) ? true : (OFF.includes(said) ? false : null);
            if (want === null) return { ok: false, why: 'no-value' };
            const now = el.checked ?? (attr(el, 'aria-checked') === 'true' || attr(el, 'aria-pressed') === 'true');
            focus(el);
            if (now !== want) el.click?.();
            return { ok: true, why: null };
        }
        if (entry.kind === 'select') {
            const said = plainWords(value);
            const options = [...(el.options ?? [])];
            const hit = options.find(o => plainWords(o.textContent) === said) ?? options.find(o => plainWords(o.value) === said);
            if (!hit) return { ok: false, why: 'no-value' };
            focus(el);
            el.value = hit.value;
        } else {
            focus(el);
            el.value = value;
        }
        fire(el, 'input', EventType);
        fire(el, 'change', EventType);
        return { ok: true, why: null };
    }
    if (act.verb !== 'press') return { ok: false, why: 'gone' };
    if (entry.kind === 'secret') {
        if (el) focus(el);
        return { ok: false, why: 'secret' };
    }
    if (entry.kind === 'act' && act.ok !== true) {
        // A control that files. It is pressed only after the person approved the card of this press.
        if (el) focus(el);
        return { ok: false, why: 'needs-yes' };
    }
    if (typeof entry.run === 'function') {
        entry.run();
        return { ok: true, why: null };
    }
    if (!el) return { ok: false, why: 'gone' };
    focus(el);
    el.click?.();
    return { ok: true, why: null };
}

/* ---------------------------------------------------------------- the shell side */

/** The contract of the page in front as the shell reports it, or null when no shell is mounted. */
export function pageVoiceNow(holder = globalThis) {
    try {
        const read = holder[VOICE_SLOT];
        return typeof read === 'function' ? read() : null;
    } catch {
        return null;
    }
}

/**
 * Starts the contract for the shell: the reader the overlay reports from, and the listener that runs
 * a spoken act the overlay passes on (the event "jarvis:act" with act "page"). Returns the stop.
 *
 * @param {{ win: object, doc: object, root?: () => object|null, path?: () => string }} how
 */
export function startPageVoice({ win, doc, root = () => doc?.getElementById?.('main') ?? null, path = () => '' } = {}) {
    if (!win || !doc || typeof win.addEventListener !== 'function') return () => {};
    const contract = () => collectPageVoice({ root: root(), doc });
    const read = () => wirePageVoice(contract());
    const listen = e => {
        if (e?.detail?.act !== PAGE_ACT) return;
        let act = null;
        try { act = typeof e.detail.arg === 'string' ? JSON.parse(e.detail.arg) : e.detail.arg; } catch { return; }
        const done = runPageAct(act, contract(), { path: path(), Event: win.Event });
        win.dispatchEvent?.(new win.CustomEvent('cga:page-voice', { detail: { verb: act?.verb ?? null, name: act?.name ?? null, ...done } }));
    };
    win[VOICE_SLOT] = read;
    win.addEventListener('jarvis:act', listen);
    return () => {
        win.removeEventListener('jarvis:act', listen);
        if (win[VOICE_SLOT] === read) win[VOICE_SLOT] = null;
    };
}

/* Setup flow wave V1 (W-0767, W-0769, design R6 and R7): the browser state of the setup rehearsal.
 *
 * Every value lives in the browser under the one storage key prefix 'setup.rehearsal.'. The
 * server holds nothing, so a reset cannot fail half way.
 *   setup.rehearsal.notes     the notes per step (kept by reset; 'Clear notes' removes them)
 *   setup.rehearsal.answers   the sample answers typed on a step page (from 'setup:answered')
 *   setup.rehearsal.clock     the sample clock: elapsed seconds
 * Each function takes the storage as an argument (window.localStorage by default), so node --test
 * passes a fake one.
 *
 * This file has no imports. */

export const PREFIX = 'setup.rehearsal.';
export const NOTES_KEY = PREFIX + 'notes';
export const ANSWERS_KEY = PREFIX + 'answers';
export const CLOCK_KEY = PREFIX + 'clock';

/** The event the save helper sends in the rehearsal (resources/js/composables/useSetupSubmit.js). */
export const ANSWERED_EVENT = 'setup:answered';

/** The address of the first step with the default variant. */
export const START_URL = '/setup/rehearsal';

/** The verdicts of a note. */
export const VERDICTS = ['good', 'change', 'broken', 'question'];

/** The query keys a rehearsal address keeps, in order. */
export const QUERY_KEYS = ['variant', 'device', 'secure', 'model', 'online', 'state', 'speed', 'freeze', 'view'];

function store(storage) {
    if (storage) return storage;
    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
}

function readJson(key, fallback, storage) {
    const s = store(storage);
    if (!s) return fallback;
    try {
        const raw = s.getItem(key);
        return raw ? JSON.parse(raw) : fallback;
    } catch {
        return fallback;
    }
}

function writeJson(key, value, storage) {
    const s = store(storage);
    if (!s) return;
    try {
        s.setItem(key, JSON.stringify(value));
    } catch { /* storage full or closed: the value lasts for this page only */ }
}

/** Every key of the storage that starts with the prefix. */
export function rehearsalKeys(storage) {
    const s = store(storage);
    if (!s) return [];
    const out = [];
    for (let i = 0; i < s.length; i++) {
        const k = s.key(i);
        if (typeof k === 'string' && k.startsWith(PREFIX)) out.push(k);
    }
    return out;
}

/** The key of one note: the step with the variant and the layout it was written for. */
export function noteKey(step, variant, device) {
    return [step, variant || 'owner_full', device || 'any'].join('|');
}

/** @return {Record<string, {step,title,variant,device,state,verdict,text}>} */
export function getNotes(storage) {
    const notes = readJson(NOTES_KEY, {}, storage);
    return notes && typeof notes === 'object' ? notes : {};
}

/** Saves one note. An empty note (no verdict and no text) is removed. Gives the notes. */
export function setNote(note, storage) {
    const notes = getNotes(storage);
    const key = noteKey(note.step, note.variant, note.device);
    const verdict = VERDICTS.includes(note.verdict) ? note.verdict : null;
    const text = String(note.text ?? '');
    if (!verdict && text.trim() === '') delete notes[key];
    else {
        notes[key] = {
            step: String(note.step ?? ''),
            title: String(note.title ?? ''),
            variant: note.variant || 'owner_full',
            device: note.device || 'any',
            state: note.state || 'none',
            verdict: verdict ?? 'question',
            text,
        };
    }
    writeJson(NOTES_KEY, notes, storage);
    return notes;
}

export function noteCount(storage) {
    return Object.keys(getNotes(storage)).length;
}

/** Records one sample answer from the 'setup:answered' event detail { step, body }. */
export function recordAnswer(detail, storage) {
    if (!detail || !detail.step) return;
    const answers = readJson(ANSWERS_KEY, {}, storage) || {};
    answers[detail.step] = detail.body ?? {};
    writeJson(ANSWERS_KEY, answers, storage);
}

export function getAnswers(storage) {
    return readJson(ANSWERS_KEY, {}, storage) || {};
}

/** Listens for typed sample answers. Gives the function that stops listening. */
export function listenAnswers(target, storage) {
    const t = target ?? (typeof window !== 'undefined' ? window : null);
    if (!t) return () => {};
    const handler = (event) => recordAnswer(event?.detail, storage);
    t.addEventListener(ANSWERED_EVENT, handler);
    return () => t.removeEventListener(ANSWERED_EVENT, handler);
}

export function getClock(storage) {
    const n = Number(readJson(CLOCK_KEY, 0, storage));
    return Number.isFinite(n) && n >= 0 ? n : 0;
}

export function setClock(seconds, storage) {
    writeJson(CLOCK_KEY, Math.max(0, Number(seconds) || 0), storage);
}

/**
 * Reset in one press: removes every key of the prefix except the notes. Gives the address of the
 * first step with the default variant; the page goes there.
 */
export function reset(storage) {
    const s = store(storage);
    if (s) {
        for (const k of rehearsalKeys(s)) {
            if (k !== NOTES_KEY) s.removeItem(k);
        }
    }
    return START_URL;
}

/** 'Clear notes' asks once. Gives true when the notes were removed. */
export function clearNotes(storage, ask) {
    const confirmFn = ask ?? (typeof window !== 'undefined' && window.confirm ? (m) => window.confirm(m) : () => true);
    if (!confirmFn()) return false;
    const s = store(storage);
    if (s) s.removeItem(NOTES_KEY);
    return true;
}

function field(value) {
    return String(value ?? '').replace(/[\r\n\t]+/g, ' ').replace(/\s\|\s/g, ' / ').trim();
}

/**
 * The feedback block: one line per note, seven fields in this order, joined by ' | ':
 *   step id | title | variant | layout | state shown | verdict | note
 * The note is the last field, so a reader splits each line into seven parts at most.
 * scripts/setup/apply_setup_feedback.py reads this block.
 */
export function feedbackBlock(notes) {
    const list = Object.values(notes ?? {});
    return list
        .map((n) => [n.step, n.title, n.variant, n.device, n.state, n.verdict, n.text].map(field).join(' | '))
        .join('\n');
}

/** A rehearsal address: the step with the query of the choices, in a fixed order. */
export function rehearsalUrl(step, choices = {}) {
    const parts = [];
    for (const k of QUERY_KEYS) {
        const v = choices[k];
        if (v === null || v === undefined || v === '') continue;
        const text = v === true ? '1' : v === false ? '0' : String(v);
        parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(text));
    }
    return START_URL + (step ? '/' + step : '') + (parts.length ? '?' + parts.join('&') : '');
}

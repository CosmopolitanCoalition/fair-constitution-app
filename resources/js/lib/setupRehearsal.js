/* Setup flow wave V1 (W-0767, W-0769, design R6 and R7): the browser state of the setup rehearsal.
 *
 * Every value lives in the browser under the one storage key prefix 'setup.rehearsal.'. The
 * server holds nothing, so a reset cannot fail half way.
 *   setup.rehearsal.notes     the notes per step (kept by reset; 'Clear notes' removes them)
 *   setup.rehearsal.answers   the sample answers typed on a step page (from 'setup:answered')
 *   setup.rehearsal.clock     the sample clock: elapsed seconds
 *   setup.rehearsal.clock_stopped  set by reset: the clock stays at zero until the next step action;
 *                             true, then the id of the first step shown after the reset
 * Each function takes the storage as an argument (window.localStorage by default), so node --test
 * passes a fake one.
 *
 * This file imports only the plain text formats. */
import { formatList, pageLanguage } from './textFormats.js';

export const PREFIX = 'setup.rehearsal.';
export const NOTES_KEY = PREFIX + 'notes';
export const ANSWERS_KEY = PREFIX + 'answers';
export const CLOCK_KEY = PREFIX + 'clock';
export const CLOCK_STOPPED_KEY = PREFIX + 'clock_stopped';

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

/** Listens for typed sample answers. onChange gets every stored answer after each one. Gives the function that stops listening. */
export function listenAnswers(target, storage, onChange = null) {
    const t = target ?? (typeof window !== 'undefined' ? window : null);
    if (!t) return () => {};
    const handler = (event) => {
        recordAnswer(event?.detail, storage);
        // A sample save on a step page (its own Next) is a step action: the clock may run again.
        startClock(storage);
        if (typeof onChange === 'function') onChange(getAnswers(storage));
    };
    t.addEventListener(ANSWERED_EVENT, handler);
    return () => t.removeEventListener(ANSWERED_EVENT, handler);
}

/** The stored sample answers of one step: {} when none. */
export function answersFor(step, answers) {
    const one = answers && typeof answers === 'object' ? answers[step] : null;
    return one && typeof one === 'object' && !Array.isArray(one) ? one : {};
}

function sameKind(a, b) {
    if (a === null || a === undefined) return b === null || ['string', 'number', 'boolean'].includes(typeof b);
    return typeof a === typeof b && Array.isArray(a) === Array.isArray(b);
}

/**
 * The sample props of a page with the stored answers of its step laid over them, so a step shows
 * what was typed when the person comes back to it (Back). Only a key the props already have is
 * laid over, and only with a value of the same kind; the page gets no prop it does not know.
 */
export function withAnswers(props, answers) {
    const out = { ...(props ?? {}) };
    for (const [key, value] of Object.entries(answers ?? {})) {
        if (key === 'setup' || !Object.prototype.hasOwnProperty.call(out, key)) continue;
        if (sameKind(out[key], value)) out[key] = value;
    }
    return out;
}

/** The answer names that hold a language code. Their value shows as the name of the language. */
const LANGUAGE_FIELDS = ['locale', 'language', 'lang'];

/** The field name of an answer as words: 'day_start' gives 'Day start'. */
export function fieldWords(key) {
    const words = String(key ?? '').replace(/[_\-.]+/g, ' ').replace(/([a-z])([A-Z])/g, '$1 $2').trim().toLowerCase();
    return words === '' ? '' : words[0].toUpperCase() + words.slice(1);
}

/** The name of a language code in a language ('de' in 'en' gives 'German'), or the code when unknown. */
function languageName(code, lang) {
    try {
        return new Intl.DisplayNames([lang || 'en'], { type: 'language' }).of(String(code)) || String(code);
    } catch {
        return String(code);
    }
}

/** One answer value as plain text: yes or no, a list joined with commas, never a raw object. */
function valueWords(key, value, words) {
    if (value === true) return words.yes;
    if (value === false) return words.no;
    if (value === null || value === undefined) return '';
    if (Array.isArray(value)) return formatList(value.map((v) => valueWords(key, v, words)).filter((v) => v !== ''), pageLanguage());
    if (typeof value === 'object') return formatList(Object.values(value).map((v) => valueWords(key, v, words)).filter((v) => v !== ''), pageLanguage());
    if (LANGUAGE_FIELDS.includes(key) && String(value) !== '') return languageName(value, words.lang);
    // A list id such as 'calendar_mail' shows as words.
    if (typeof value === 'string' && /^[a-z0-9]+(_[a-z0-9]+)+$/.test(value)) return value.replace(/_/g, ' ');
    return String(value);
}

/**
 * The stored answers of a step as lines to show: [{ key, label, value }]. The label is the field
 * name as words and the value is plain text, so no raw name or raw list shows. `words` gives the
 * words for yes and no and the language of the page.
 */
export function answerLines(answers, words = {}) {
    const w = { yes: 'yes', no: 'no', lang: 'en', ...words };
    return Object.entries(answers ?? {}).map(([key, value]) => ({
        key,
        label: fieldWords(key),
        value: valueWords(key, value, w),
    }));
}

/** The catalogue key of one value of the step list: field 'asked', 'repeat' or 'kind'. */
export function wordKey(field, value) {
    return 'c_rehearsal.' + field + '_' + String(value ?? '');
}

/** The stages where the Downloads card shows: the download starts at stage 4. */
export const DOWNLOADS_STAGES = ['S4', 'S5', 'S6', 'S7', 'S8', 'S9'];

/** The steps that show the sample task with its clock controls (design R5). */
export const SAMPLE_TASK_STEPS = ['S4.1', 'S4.2'];

/** The stage that waits for the download. */
export const WAITING_STAGE = 'S8';

function stageOf(step) {
    return String(step ?? '').split('.')[0];
}

/** True when the step shows the sample task with its clock controls. */
export function showsSampleTask(step) {
    return SAMPLE_TASK_STEPS.includes(step);
}

/** True when the step shows the Downloads card: every step from stage 4 on, except the sample task steps. */
export function showsDownloads(step) {
    return DOWNLOADS_STAGES.includes(stageOf(step)) && !showsSampleTask(step);
}

/** Stage 8 opens when the sample task is done. Every other stage is always open. */
export function stageOpen(step, task) {
    if (stageOf(step) !== WAITING_STAGE) return true;
    return task?.state === 'done';
}

export function getClock(storage) {
    const n = Number(readJson(CLOCK_KEY, 0, storage));
    return Number.isFinite(n) && n >= 0 ? n : 0;
}

export function setClock(seconds, storage) {
    writeJson(CLOCK_KEY, Math.max(0, Number(seconds) || 0), storage);
}

/**
 * Reset in one press: removes every key of the prefix except the notes, and stops the clock at
 * zero (it starts again only on the next step action). Gives the address of the first step with
 * the default variant; the page goes there.
 */
export function reset(storage) {
    const s = store(storage);
    if (s) {
        for (const k of rehearsalKeys(s)) {
            if (k !== NOTES_KEY) s.removeItem(k);
        }
    }
    writeJson(CLOCK_STOPPED_KEY, true, storage);
    return START_URL;
}

/** True after a reset, until the next step action. */
export function isClockStopped(storage) {
    const v = readJson(CLOCK_STOPPED_KEY, false, storage);
    return v === true || (typeof v === 'string' && v !== '');
}

/**
 * A page of the rehearsal shows `step`. After a reset the first step shown is kept as the step
 * the clock stopped on. A later page with another step (Next, Back, the step picker, a sample
 * save) is a step action: the clock may run again. Gives true when the clock is still stopped.
 */
export function visitStep(step, storage) {
    const v = readJson(CLOCK_STOPPED_KEY, false, storage);
    if (!(v === true || (typeof v === 'string' && v !== ''))) return false;
    const id = typeof step === 'string' ? step : '';
    if (v === true) {
        if (id !== '') writeJson(CLOCK_STOPPED_KEY, id, storage);
        return true;
    }
    if (id !== '' && id !== v) {
        startClock(storage);
        return false;
    }
    return true;
}

/** A step action (Next, Back, a jump, a state): the clock may run again. */
export function startClock(storage) {
    const s = store(storage);
    if (!s) return;
    try {
        s.removeItem(CLOCK_STOPPED_KEY);
    } catch { /* storage closed */ }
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

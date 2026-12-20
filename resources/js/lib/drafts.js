/* ============================================================================
   CGA — lib/drafts.js
   Drafts that follow the person (W-0592). One draft is the unsent text of a
   message, a post or a mail. The node keeps it for the signed-in person, so
   the person finds it on their next screen.

   A ballot, a ranking, a vote, a password, a passkey, a PIN, a key, a token,
   a secret and a credential are never saved. The lists below are the same as
   in app/Services/Drafts/DraftRules.php. The server refuses them again.

   While the person types, the text is saved at most once in five seconds.
   When the person leaves the field it is saved once more. A slow or failed
   save makes the next wait longer.
   ============================================================================ */
import { nextPollDelay } from './pollBackoff.js';

/** The normal wait between two saves of one draft. */
export const SAVE_EVERY_MS = 5000;
/** A draft request that takes longer than this is stopped. */
export const REQUEST_TIMEOUT_MS = 4000;

/** Work row W-0922: the window event that saves every open draft now (the QR hand-off sends it). */
export const DRAFT_FLUSH_EVENT = 'cga:draft-flush';

/** The kinds of draft the node keeps. The kind is the first part of the draft key. */
export const DRAFT_KINDS = ['message', 'post', 'mail', 'note'];
/** A name that contains one of these is refused. */
export const DENIED_PARTS = ['ballot', 'ranking', 'vote', 'password', 'passkey', 'passcode', 'token', 'secret', 'credential'];
/** A name that has one of these as a whole word is refused. */
export const DENIED_WORDS = ['pin', 'pins', 'key', 'keys', 'rank', 'ranks', 'ranked'];

const KEY_SHAPE = /^[a-z][a-z0-9_]{0,31}(:[A-Za-z0-9_.-]{1,64}){1,3}$/;

/** True when a name is for a ballot, a ranking, a vote or any kind of secret. */
export function nameDenied(name) {
    const words = String(name ?? '').replace(/([a-z0-9])([A-Z])/g, '$1 $2').toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);
    if (words.some(w => DENIED_WORDS.includes(w))) return true;
    const joined = words.join('');
    return DENIED_PARTS.some(part => joined.includes(part));
}

/** True when the draft key or one of the field names is a refused kind. */
export function draftDenied(key, fields = {}) {
    return String(key ?? '').split(':').some(nameDenied) || Object.keys(fields || {}).some(nameDenied);
}

/** True when the key is a known kind of draft and is not refused. */
export function draftKeyOk(key) {
    return typeof key === 'string' && key.length <= 190 && !draftDenied(key) && KEY_SHAPE.test(key) && DRAFT_KINDS.includes(key.split(':')[0]);
}

const plainFields = fields => Object.fromEntries(Object.entries(fields || {}).map(([name, value]) => [name, String(value ?? '')]));
const isBlank = draft => draft.text.trim() === '' && Object.values(draft.fields).every(value => value === '');
const same = (a, b) => !!a && !!b && a.text === b.text && JSON.stringify(a.fields) === JSON.stringify(b.fields);

/**
 * The draft of one key.
 *
 * `io.request(method, payload, options)` sends one request and answers
 * `{ ok, status, json }`. The method is GET, PUT or DELETE. The payload holds
 * the key, and for PUT the text and the fields. `io.now`, `io.setTimer` and
 * `io.clearTimer` are for tests.
 */
export function createDraft(key, io = {}) {
    const now = io.now || (() => Date.now());
    const setTimer = io.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const clearTimer = io.clearTimer || (id => clearTimeout(id));
    let allowed = draftKeyOk(key);
    let pending = null; // the newest text that is not saved yet
    let saved = null; // the text the node holds, as far as this page knows
    let stored = false; // true when the node may hold a draft for this key
    let timer = null;
    let delay = SAVE_EVERY_MS;
    let chain = Promise.resolve(); // requests of one draft go one after the other

    async function ask(method, payload, options) {
        const started = now();
        try {
            const answer = await io.request(method, payload, options || {});
            return { ok: !!answer?.ok, status: answer?.status || 0, json: answer?.json || null, tookMs: now() - started };
        } catch {
            return { ok: false, status: 0, json: null, tookMs: now() - started };
        }
    }
    function stopTimer() {
        if (timer !== null) { clearTimer(timer); timer = null; }
    }
    function later() {
        if (timer === null && pending && allowed) timer = setTimer(() => { timer = null; write(); }, delay);
    }
    function write(options) {
        if (!allowed || !pending) return chain;
        const snap = pending;
        pending = null;
        chain = chain.then(async () => {
            if (!allowed) return;
            const blank = isBlank(snap);
            if (blank && !stored) return;
            const answer = blank ? await ask('DELETE', { key }, options) : await ask('PUT', { key, text: snap.text, fields: snap.fields }, options);
            delay = nextPollDelay(SAVE_EVERY_MS, delay, { ok: answer.ok, changed: true, tookMs: answer.tookMs });
            if (answer.ok) { stored = !blank; saved = blank ? null : snap; return; }
            // The server refused this kind. Nothing more is sent for this key.
            if (answer.status === 422 && answer.json?.denied) { allowed = false; pending = null; return; }
            // No answer, a busy server or a rate limit: the text is tried again after a longer wait.
            if (answer.status === 0 || answer.status === 429 || answer.status >= 500) {
                if (!pending) pending = snap;
                later();
            }
        });
        return chain;
    }

    return {
        /** False when this key is never saved. */
        get allowed() { return allowed; },

        /** Reads the draft the node holds. Answers `{ text, fields }` or null. */
        async load() {
            if (!allowed) return null;
            const answer = await ask('GET', { key });
            const draft = answer.ok ? answer.json?.draft : null;
            if (!draft || typeof draft.text !== 'string') return null;
            const got = { text: draft.text, fields: plainFields(draft.fields) };
            if (draftDenied(key, got.fields)) return null;
            stored = true;
            if (!saved) saved = got;
            return got;
        },

        /** The person changed the text. Answers false when nothing will be saved. */
        change(text, fields = {}) {
            if (!allowed) return false;
            if (draftDenied(key, fields)) { pending = null; return false; }
            const next = { text: String(text ?? ''), fields: plainFields(fields) };
            if (same(next, saved) || (isBlank(next) && !stored)) { pending = null; return true; }
            pending = next;
            later();
            return true;
        },

        /** The person left the field: what is not saved yet is saved now. */
        flush(options) {
            stopTimer();
            return write(options);
        },

        /** The text was sent or thrown away: the draft is removed from the node. */
        clear(options) {
            stopTimer();
            pending = null;
            saved = null;
            if (!allowed) return chain;
            chain = chain.then(async () => { await ask('DELETE', { key }, options); stored = false; });
            return chain;
        },
    };
}

/* ============================================================================
   CGA — lib/remoteActs.js
   The phone as a remote and a keyboard for a television (work row W-0923).

   An act is { n, kind: 'key', key } or { n, kind: 'text', text }. The phone
   sends one act to one of the person's own paired screens (Pages/Device/Remote.vue).
   The node checks the owner and keeps the acts in order for a short time
   (ScreenActs::remote). The screen takes them on the poll of its overlay
   (`screen_keys`) and runs each one once through the TV input layer.

   Typed text is never written to a log here. It goes into the focused field only.
   ============================================================================ */
import { tvRemoteKey, tvRemoteText } from './tvInput.js';

/** The kinds of act a phone sends as a remote. The same list is in ScreenActs::REMOTE_KINDS. */
export const REMOTE_KINDS = ['key', 'text'];

/** The keys of the remote. The same list is in ScreenActs::REMOTE_KEYS. */
export const REMOTE_KEYS = ['up', 'down', 'left', 'right', 'enter', 'back', 'delete'];

/** The most characters of one text act. The same number is ScreenActs::REMOTE_TEXT_MAX. */
export const REMOTE_TEXT_MAX = 200;

/** Where the phone sends an act for one screen. */
export const remoteUrl = id => `/remote/${encodeURIComponent(id)}`;

/** The body of one act, or null when the act is not one a remote sends. */
export function remoteBody(kind, value) {
    if (kind === 'key') return REMOTE_KEYS.includes(value) ? { kind, value } : null;
    if (kind === 'text') return typeof value === 'string' && value.length > 0 && value.length <= REMOTE_TEXT_MAX ? { kind, value } : null;
    return null;
}

/** The parts of a long text, each short enough for one act. The order is kept. */
export function textParts(text) {
    const all = Array.from(String(text ?? ''));
    const out = [];
    for (let i = 0; i < all.length; i += REMOTE_TEXT_MAX) out.push(all.slice(i, i + REMOTE_TEXT_MAX).join(''));
    return out.filter(p => p.length <= REMOTE_TEXT_MAX);
}

/**
 * The screen side. Runs the acts in order, each once. `ran` is a Set of the names already run on
 * this page, so an act that arrives twice runs once. Returns what each act did.
 *
 * @param {Array<{n?: string, kind?: string, key?: string, text?: string}>|null} acts
 * @param {{ doc?: object, win?: object, ran?: Set<string>, key?: Function, text?: Function }} how
 */
export function runRemoteActs(acts, { doc, win, ran = null, key = tvRemoteKey, text = tvRemoteText } = {}) {
    const out = [];
    if (!Array.isArray(acts)) return out;
    for (const act of acts) {
        if (!act || typeof act.n !== 'string' || !act.n || !REMOTE_KINDS.includes(act.kind)) continue;
        if (ran?.has(act.n)) continue;
        ran?.add(act.n);
        if (act.kind === 'key' && REMOTE_KEYS.includes(act.key)) out.push({ n: act.n, did: key(act.key, { doc, win }) });
        else if (act.kind === 'text' && typeof act.text === 'string' && act.text.length <= REMOTE_TEXT_MAX) out.push({ n: act.n, did: text(act.text, { doc, win }) });
    }
    return out;
}

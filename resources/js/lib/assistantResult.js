/* Lane wi-voice-state-card - the state word of the assistant and the card of a record it made.

   The assistant states: the overlay and the drawer show one word for each, and each has its own look.
     listening     the microphone records your words
     transcribing  the microphone closed, your words are being written down
     thinking      the words are written down, the answer is being made
     speaking      the answer is said
   The card: a turn that made or changed a record carries it as {kind, id, title, list, link}.
   The card shows what was made and where, an Open button (the link) and an Undo button. Undo
   uses the routes the pages already use, as the signed-in person. A record made on the person's
   main box and relayed here (remote) has no Open and no Undo on this box. */

export const ASSISTANT_STATES = ['listening', 'transcribing', 'thinking', 'speaking'];
export const RESULT_KINDS = ['task', 'note', 'event', 'timer', 'alarm', 'watch'];
/* The card closes by itself after this many seconds. */
export const RESULT_SECONDS = 30;

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const LINKS = {
    task: '/workspace/tasks', note: '/workspace/notes', event: '/workspace/calendar',
    timer: '/workspace/timers', alarm: '/workspace/timers', watch: '/settings/watches',
};

/**
 * The one state word to show, or null when the assistant is quiet.
 * @param {{loop?: ?string, micOn?: boolean, pending?: boolean}} s
 *   loop     the state of the room voice loop of this screen (presence.state)
 *   micOn    the browser microphone of the drawer is on
 *   pending  a typed or spoken turn of this browser waits for its answer
 * @returns {?string}
 */
export function assistantState({ loop = null, micOn = false, pending = false } = {}) {
    if (micOn) return 'listening';
    if (loop === 'listening' || loop === 'dictating' || loop === 'waiting') return 'listening';
    if (loop === 'transcribing' || loop === 'thinking' || loop === 'speaking') return loop;
    if (pending) return 'thinking';
    return null;
}

/**
 * A result from the node, checked. Null when it is not a card this screen can show.
 * @returns {{kind: string, id: string, title: string, list: ?string, link: string, remote: boolean, n: ?string}|null}
 */
export function resultCard(r) {
    if (!r || typeof r !== 'object' || !RESULT_KINDS.includes(r.kind) || typeof r.id !== 'string' || !UUID.test(r.id)) return null;
    const title = typeof r.title === 'string' ? r.title.trim().slice(0, 240) : '';
    const list = typeof r.list === 'string' && r.list.trim() ? r.list.trim().slice(0, 120) : null;
    return { kind: r.kind, id: r.id.toLowerCase(), title, list, link: LINKS[r.kind], remote: !!r.remote, n: typeof r.n === 'string' ? r.n : null };
}

/**
 * The request that takes the record back, as the signed-in person, through the routes the pages use.
 * Null for a record of another box.
 * @returns {{method: string, url: string, body: ?object}|null}
 */
export function undoRequest(card) {
    const c = resultCard(card);
    if (!c || c.remote) return null;
    const id = encodeURIComponent(c.id);
    switch (c.kind) {
        case 'task': return { method: 'DELETE', url: `/workspace/api/tasks/${id}`, body: null };
        case 'note': return { method: 'DELETE', url: `/workspace/api/notes/${id}`, body: null };
        case 'event': return { method: 'POST', url: `/workspace/api/events/${id}/cancel`, body: null };
        case 'timer':
        case 'alarm': return { method: 'POST', url: `/workspace/timers/${id}`, body: { act: 'cancel' } };
        case 'watch': return { method: 'DELETE', url: `/settings/watches/${id}`, body: null };
        default: return null;
    }
}

/** True while a card that arrived at `shownAt` (ms) still shows at `now` (ms). */
export function cardOpen(shownAt, now) {
    return Number.isFinite(shownAt) && now - shownAt < RESULT_SECONDS * 1000;
}

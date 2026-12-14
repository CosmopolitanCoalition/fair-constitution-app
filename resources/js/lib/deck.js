/* ============================================================================
   CGA — lib/deck.js
   Lane deck-factory (W-0646). The parts of a pitch deck that need no browser,
   so they can be tested:
     - the layouts a slide may have (the node checks the same list);
     - the remote keys (or keyboard keys) of the present view and the move
       each one means;
     - moving one slide up or down in the order.
   The text of a slide is plain text. It is always shown escaped.
   ============================================================================ */

/** The layouts a slide may have. Decks::LAYOUTS on the node holds the same list. */
export const DECK_LAYOUTS = ['title', 'statement', 'two_columns', 'picture_text', 'numbers', 'ask'];

/** A remote key (or a keyboard key) and the move it means in the present view. */
export const DECK_KEYS = {
    ArrowRight: 'next', ArrowDown: 'next', PageDown: 'next', ' ': 'next', Enter: 'next', MediaTrackNext: 'next', MediaFastForward: 'next',
    ArrowLeft: 'back', ArrowUp: 'back', PageUp: 'back', Backspace: 'back', MediaTrackPrevious: 'back', MediaRewind: 'back',
    Home: 'first', End: 'last',
    Escape: 'exit', BrowserBack: 'exit', GoBack: 'exit',
};

/* Back on a webOS remote and on a Tizen remote. They send a number and no key name. */
const BACK_CODES = [461, 10009];

/**
 * The move a key press means in the present view, or null.
 * A key with ctrl, alt or the system key held is not a remote key. Keys typed into a field stay there.
 * Enter on a button or a link belongs to that control.
 *
 * @param {{ key: string, keyCode?: number, defaultPrevented?: boolean, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean }} e
 * @param {{ typing?: boolean, onControl?: boolean }} where
 */
export function deckKeyMove(e, { typing = false, onControl = false } = {}) {
    if (!e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey || typing) return null;
    if (BACK_CODES.includes(e.keyCode)) return 'exit';
    const move = DECK_KEYS[e.key] ?? null;
    if (onControl && (e.key === 'Enter' || e.key === ' ')) return null;
    return move;
}

/**
 * The place of the slide shown after a move. It stays inside the deck.
 * @param {number} at the place shown now, from 0
 * @param {number} count the number of slides
 * @param {string} move next, back, first or last
 */
export function deckStep(at, count, move) {
    if (!(count > 0)) return 0;
    const here = Math.min(Math.max(0, Number(at) || 0), count - 1);
    if (move === 'next') return Math.min(here + 1, count - 1);
    if (move === 'back') return Math.max(here - 1, 0);
    if (move === 'first') return 0;
    if (move === 'last') return count - 1;
    return here;
}

/**
 * The ids of the slides with one slide moved one place up (-1) or down (+1).
 * Returns null when the slide cannot move that way.
 * @param {string[]} ids
 * @param {string} id
 * @param {number} dir -1 or 1
 */
export function deckMoved(ids, id, dir) {
    const list = Array.isArray(ids) ? [...ids] : [];
    const at = list.indexOf(id);
    const to = at + (dir < 0 ? -1 : 1);
    if (at < 0 || to < 0 || to >= list.length) return null;
    [list[at], list[to]] = [list[to], list[at]];
    return list;
}

/** The lines of a body text, for layouts that show a list. Empty lines are left out. */
export function deckLines(text) {
    return String(text || '').split('\n').map(l => l.trim()).filter(Boolean);
}

/**
 * The two columns of a two-column slide: the lines before the first empty line, and the rest.
 * With no empty line the lines are split in half.
 */
export function deckColumns(text) {
    const raw = String(text || '').replace(/\r\n/g, '\n');
    const gap = raw.search(/\n\s*\n/);
    if (gap >= 0) return [deckLines(raw.slice(0, gap)), deckLines(raw.slice(gap))];
    const lines = deckLines(raw);
    const half = Math.ceil(lines.length / 2);
    return [lines.slice(0, half), lines.slice(half)];
}

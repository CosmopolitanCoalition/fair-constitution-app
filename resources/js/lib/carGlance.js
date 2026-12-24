/* ============================================================================
   CGA — lib/carGlance.js
   The glance cards of the car home (work row W-0926): the next event, the
   unread messages and the next civic deadline.

   One owner of the words of a card: glanceLine. The card on the screen shows
   them, the Read button says them, and the voice button of the car bar says
   them when the driver asks for a card ("what is my next event").
   ============================================================================ */

/** The cards, in the order the car home shows them. */
export const GLANCE_CARDS = ['event', 'unread', 'deadline'];

/** The texts that hold the words a driver asks for each card with. */
const SAID = { event: 'c_personal.cgl_said_event', unread: 'c_personal.cgl_said_unread', deadline: 'c_personal.cgl_said_deadline' };

/** Where the car reads the cards as data. */
export const GLANCE_URL = '/car/data';

/** The time of a card in words: the day and the hour, or the day only for an all-day event. */
export function glanceWhen(iso, { allDay = false, locale = 'en', now = new Date() } = {}) {
    const at = new Date(iso);
    if (Number.isNaN(at.getTime())) return '';
    if (allDay && at.toDateString() === now.toDateString()) return '';
    const day = { weekday: 'long', day: 'numeric', month: 'long' };
    const time = allDay ? {} : { hour: 'numeric', minute: '2-digit' };
    try { return new Intl.DateTimeFormat(locale, { ...day, ...time }).format(at); } catch { return at.toISOString(); }
}

/**
 * The words of one card, as one or two short sentences. `t` is the translate function.
 * The same words are shown and said.
 *
 * @param {'event'|'unread'|'deadline'} card
 * @param {object|null} glance  the answer of the node (CarGlance::for)
 */
export function glanceLine(card, glance, t, { locale = 'en', now = new Date() } = {}) {
    const g = glance || {};
    if (card === 'event') {
        const e = g.event;
        if (!e) return t('c_personal.cgl_event_none');
        const today = new Date(e.starts_at).toDateString() === now.toDateString();
        const when = glanceWhen(e.starts_at, { allDay: !!e.all_day, locale, now });
        const first = e.all_day
            ? (today ? t('c_personal.cgl_event_today', { title: e.title }) : t('c_personal.cgl_event_day', { title: e.title, when }))
            : t('c_personal.cgl_event_at', { title: e.title, when });
        return e.place ? first + ' ' + t('c_personal.cgl_event_place', { place: e.place }) : first;
    }
    if (card === 'unread') {
        const n = Number(g.unread?.total) || 0;
        if (n === 0) return t('c_personal.cgl_unread_none');
        return t('c_personal.cgl_unread_n', { n }, n);
    }
    if (card === 'deadline') {
        const d = g.deadline;
        if (!d) return t('c_personal.cgl_deadline_none');
        const when = glanceWhen(d.at, { locale, now });
        return d.kind === 'approval'
            ? t('c_personal.cgl_deadline_approval', { place: d.place, when })
            : t('c_personal.cgl_deadline_ranked', { place: d.place, when });
    }
    return '';
}

/**
 * The card a driver asks for with spoken words, or null when the words ask for something else.
 * The words of each card are a text of the catalogue in the language of the screens: phrases with a
 * semicolon between them. A card is asked for when the words hold one of its phrases.
 */
export function spokenGlance(words, t) {
    const said = String(words ?? '').toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, ' ').replace(/\s+/g, ' ').trim();
    if (!said) return null;
    return GLANCE_CARDS.find(card => String(t(SAID[card])).split(';').some(p => p.trim() && ` ${said} `.includes(` ${p.trim()} `))) ?? null;
}

/**
 * Says one card. The cards are read from the node first, so the words are current.
 * Returns the words said, or '' when the node did not answer. Never throws.
 *
 * @param {'event'|'unread'|'deadline'} card
 * @param {{ load: () => Promise<object|null>, t: Function, say: (text: string) => void, locale?: string }} how
 */
export async function sayGlance(card, { load, t, say, locale = 'en' }) {
    if (!GLANCE_CARDS.includes(card)) return '';
    let glance = null;
    try { glance = await load(); } catch { glance = null; }
    if (!glance) return '';
    const text = glanceLine(card, glance, t, { locale });
    if (text) say(text);
    return text;
}

/** Reads the cards from the node. Null when the node did not answer. */
export async function loadGlance(fetcher = globalThis.fetch) {
    const r = await fetcher(GLANCE_URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!r.ok) return null;
    return (await r.json()).glance ?? null;
}

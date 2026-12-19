/**
 * Lane GF13: find the right guide from anywhere. The parts that need no component.
 *
 * findGuides(q, places, fetchImpl)  GET /api/flows/find: the guides that fit the words, best first
 *               (App\Services\Flows\Find\FlowFind has the scoring rule). No answer: an empty list.
 *
 * THE GUIDES OF THIS PAGE. A page places guides with FlowLaunchCards (the flow files' `launch`).
 * Each FlowLaunchCards puts its cards here while it is on the page (registerPlace / dropPlace). The
 * Learn menu reads them (pageGuides) for its "Guides for this page" entry, and the finder sends the
 * places (pagePlaces) so a guide of this page ranks higher. No page is edited for this.
 *
 * nextIndex(i, n, key)  the result a key moves to (arrows, Home, End), or null for another key.
 * isIdle(...)   a person with no role work and no open guide: the Learn page leads with the starters.
 * starters(cards)  the cards of the flow files marked `starter: true`, in the server's order.
 * filterCards(cards, { group, mine, roles })  the Learn page filters.
 */
import { reactive } from 'vue';

const placed = reactive(new Map());
let seq = 0;

/** A key for one FlowLaunchCards on the page. */
export function placeKey() {
    seq += 1;
    return 'p' + seq;
}

export function registerPlace(key, surface, cards) {
    placed.set(key, { surface: String(surface || ''), cards: Array.isArray(cards) ? cards.slice() : [] });
}

export function dropPlace(key) {
    placed.delete(key);
}

/** The launch places the page draws now. */
export function pagePlaces() {
    const out = [];
    for (const { surface, cards } of placed.values()) if (surface && cards.length && !out.includes(surface)) out.push(surface);
    return out;
}

/** The cards the page draws now, each guide once (the first place wins). */
export function pageGuides() {
    const seen = new Set();
    const out = [];
    for (const { cards } of placed.values()) {
        for (const c of cards) {
            if (!c || seen.has(c.id)) continue;
            seen.add(c.id);
            out.push(c);
        }
    }
    return out;
}

export async function findGuides(q, places = [], fetchImpl = (typeof fetch === 'function' ? fetch : null)) {
    const text = String(q ?? '').trim();
    if (!text || !fetchImpl) return [];
    const query = 'q=' + encodeURIComponent(text) + (places || []).map((p) => '&places[]=' + encodeURIComponent(p)).join('');
    try {
        const r = await fetchImpl('/api/flows/find?' + query, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r || !r.ok) return [];
        const body = await r.json();
        return Array.isArray(body?.guides) ? body.guides : [];
    } catch {
        return [];
    }
}

/** The first link inside a row: the place a key moves the focus to (a DOM node or a test node). */
export function firstLink(node) {
    if (!node) return null;
    if (typeof node.querySelector === 'function') return node.querySelector('a');
    for (const c of node.children || []) {
        if (c.tag === 'a') return c;
        const inner = firstLink(c);
        if (inner) return inner;
    }
    return null;
}

/** The result a key moves to. ArrowUp from the first result returns -1: back to the field. */
export function nextIndex(i, n, key) {
    if (!n) return null;
    switch (key) {
        case 'ArrowDown': return Math.min(n - 1, i + 1);
        case 'ArrowUp': return i - 1;
        case 'Home': return 0;
        case 'End': return n - 1;
        default: return null;
    }
}

/**
 * Nothing to do: no offer for a role or for open work, no guide left open, and no role held that a
 * guide is for, other than the roles the starter guides are for (a resident, a voter). All from data.
 */
export function isIdle({ offers = [], cards = [], roles = [] } = {}) {
    const list = Array.isArray(cards) ? cards : [];
    const work = (offers || []).some((o) => o && (o.kind === 'role' || o.kind === 'work'));
    const open = list.some((c) => c && c.open);
    const plain = new Set(starters(list).flatMap((c) => (Array.isArray(c.audience) ? c.audience : [])));
    const held = (Array.isArray(roles) ? roles : []).filter((r) => !plain.has(r));
    const role = list.some((c) => !c.starter && isMine(c, held));
    return !work && !open && !role;
}

export function starters(cards) {
    return (Array.isArray(cards) ? cards : []).filter((c) => c && c.starter === true);
}

export function isMine(card, roles) {
    const held = new Set(Array.isArray(roles) ? roles : []);
    return (Array.isArray(card?.audience) ? card.audience : []).some((a) => held.has(a));
}

export function filterCards(cards, { group = '', mine = false, roles = [] } = {}) {
    return (Array.isArray(cards) ? cards : []).filter((c) => (!group || (c.group || 'everyone') === group) && (!mine || isMine(c, roles)));
}

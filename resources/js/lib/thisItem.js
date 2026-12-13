/* ============================================================================
   CGA — lib/thisItem.js
   "This" (W-0598): the one item a detail page has in front, as plain functions.

   A detail page states its item: a kind, an id and a title. The assistant
   drawer sends the kind and the id with a turn, so "this" means that item.
   The node reads the item again by its id and checks that the person may read
   it. The title a page gives is used only on this device, for the Continue card.

   What a page never states here: a ballot, a ranking, a password, a key or any
   other secret. An item marked `secret: true` is refused.

   The server keeps the same list of kinds in app/Services/Assistant/ThisItem.php.
   ============================================================================ */

/** The seven kinds of civic item a page can state. */
export const THIS_KINDS = ['election', 'race', 'bill', 'petition', 'case', 'organization', 'place'];

/** Where the stated item is kept while its page is open. The drawer reads it from here. */
export const THIS_SLOT = '__cgaThisItem';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const NOT_A_TITLE = /ballot|ranking|password|secret|token/i;

/**
 * The item a page may state, or null. The kind is one of the seven, the id is a record id,
 * and the title is one short line. Any other field of the given object is dropped.
 *
 * @param {{kind?: string, id?: string, title?: string, secret?: boolean}|null} item
 * @returns {{kind: string, id: string, title: string|null}|null}
 */
export function cleanItem(item) {
    if (!item || typeof item !== 'object' || item.secret) return null;
    const kind = String(item.kind ?? '');
    const id = String(item.id ?? '').toLowerCase();
    if (!THIS_KINDS.includes(kind) || !UUID.test(id)) return null;
    let title = String(item.title ?? '').replace(/[\x00-\x1f\x7f]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120);
    // A title that names a ballot or a secret is not kept. The item is still stated by its kind and id.
    if (NOT_A_TITLE.test(title)) title = '';
    return { kind, id, title: title || null };
}

/** What the drawer sends with a turn: the kind and the id. The title stays on this device. */
export function wireItem(item) {
    const clean = cleanItem(item);
    return clean ? { kind: clean.kind, id: clean.id } : null;
}

/** State the item in front, or clear it with null. Returns what was kept. */
export function putItem(item, holder = globalThis) {
    const clean = cleanItem(item);
    holder[THIS_SLOT] = clean;
    return clean;
}

/** Clear the stated item. With an item given, it is cleared only while that item is still the one stated. */
export function clearItem(item = null, holder = globalThis) {
    const now = holder[THIS_SLOT] ?? null;
    if (item && now && (now.kind !== item.kind || now.id !== item.id)) return;
    holder[THIS_SLOT] = null;
}

/** The item stated now, checked again, or null. */
export function itemNow(holder = globalThis) {
    return cleanItem(holder[THIS_SLOT] ?? null);
}

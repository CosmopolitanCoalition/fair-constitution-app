/* Work row W-1108: the list of connections a page offers (App\Services\Integrations\ConnectionList), with
   no page and no words in it. The first start (Pages/FirstStart/steps/Accounts.vue) and the place in
   Settings (Pages/Personal/ConnectionOffer.vue) draw it with Components/Connect/ConnectionOffers.vue.

   A list is { owner, groups: [{ id, items: [{ id, name, does, state, remind_at, href, first }] }], counts }.
   A state is 'connected', 'later', 'no' or 'open' (not answered). No key is ever in a list. */

/** The words a person picks for "later", in the order the page shows them. 'date' asks for a day. */
export const WHENS = ['tonight', 'tomorrow', 'weekend', 'week', 'date'];

/** The seconds between two questions of the screen while a phone holds a step. */
export const PHONE_POLL_SECONDS = 3;

/** The items of a group that show at once, or all of them when the group is opened whole. */
export function shownItems(group, whole = false) {
    const items = group?.items || [];
    return whole ? items : items.filter((i) => i.first);
}

/** How many items of a group wait behind its "more" button. */
export const hiddenCount = (group) => (group?.items || []).filter((i) => !i.first).length;

/** The numbers of one group: { connected, later, no, open, all }. */
export function groupCounts(group) {
    const out = { connected: 0, later: 0, no: 0, open: 0, all: 0 };
    for (const i of group?.items || []) {
        if (out[i.state] !== undefined) out[i.state] += 1;
        out.all += 1;
    }
    return out;
}

/** A group stands open when the person answered something in it; else only the first group of the list does. */
export function opensAtStart(group, index) {
    const c = groupCounts(group);
    return index === 0 || c.connected + c.later > 0;
}

/**
 * The address of a guide with the way back to the page that offered it (`from`, for example 'first-start').
 * Only a path of this box is taken; any other value gives null, so nothing opens.
 */
export function guideHref(href, from = '') {
    if (typeof href !== 'string' || !href.startsWith('/') || href.startsWith('//')) return null;
    if (!from || /[?&]from=/.test(href)) return href;
    return `${href}${href.includes('?') ? '&' : '?'}from=${encodeURIComponent(from)}`;
}

/** What the answer "later" sends. A day is sent only with the word 'date'. Null when the answer is not whole. */
export function laterBody(when, date = '') {
    if (!WHENS.includes(when)) return null;
    if (when !== 'date') return { choice: 'later', when };
    return /^\d{4}-\d{2}-\d{2}$/.test(date) ? { choice: 'later', when, date } : null;
}

/** The owner of a list as a request names it. The person needs no id. */
export function ownerQuery(owner) {
    return !owner || owner.type === 'user' ? {} : { owner: owner.type, id: owner.id };
}

/** Today as YYYY-MM-DD on this device, for the earliest day of the date box. */
export function today(now = new Date()) {
    const p = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`;
}

/** The chip of a state: a class of the frame and an icon, so a state is never a colour alone. */
export const STATE_CHIPS = {
    connected: ['frame-chip--ok', 'check'],
    later: ['frame-chip--info', 'clock'],
    no: ['frame-chip--muted', 'x'],
};

/**
 * What the screen does with the answer about a phone step: 'done' (the connection is saved: go on),
 * 'expired' (show a new code), or 'wait'.
 */
export function phoneNext(state) {
    if (state?.connected) return 'done';
    if (state?.expired) return 'expired';
    return 'wait';
}

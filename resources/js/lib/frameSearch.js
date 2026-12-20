/* ============================================================================
   CGA — lib/frameSearch.js
   The search of the frame (work row W-0930). One field finds the pages of the
   page registry and the items a person can read: bills, cases, organizations
   and places. The node answers (app/Services/Search/FrameSearch.php).

   This file holds data and plain functions only, so a test runs it with no browser.
   ============================================================================ */

/** The page that shows every result, and the data read of the search field. */
export const SEARCH_PAGE = '/search';
export const SEARCH_DATA = '/search/data';

/** The fewest and the most characters of a search. The same numbers as FrameSearch::MIN and MAX. */
export const SEARCH_MIN = 2;
export const SEARCH_MAX = 80;

/** The message that puts the focus in the search field of the frame (the shortcut and the menu send it). */
export const SEARCH_EVENT = 'cga:frame-search';

/** The kinds of item, in the order a result list shows them, and the catalogue key of each heading. */
export const ITEM_KINDS = ['bill', 'case', 'organization', 'place'];
export const KIND_KEYS = { bill: 'c_frame.search_kind_bill', case: 'c_frame.search_kind_case', organization: 'c_frame.search_kind_organization', place: 'c_frame.search_kind_place' };

/** The words of a search as they are sent: one line, no spaces at the ends, cut at the limit. */
export function searchWords(q) {
    return String(q ?? '').replace(/\s+/g, ' ').trim().slice(0, SEARCH_MAX);
}

/** True when the words are long enough to search for. */
export function canSearch(q) {
    return searchWords(q).length >= SEARCH_MIN;
}

/** The address of the search page, or of the data read, for the words. */
export function searchHref(q, base = SEARCH_PAGE) {
    const words = searchWords(q);
    return words ? `${base}?q=${encodeURIComponent(words)}` : base;
}

/**
 * The answer of the node as one flat list of rows a person can step through: the pages first,
 * then the items by kind. `pageName(id, name)` gives the name of a page in the language of the screens.
 *
 * @returns {Array<{key: string, group: string, name: string, href: string}>}
 */
export function resultRows(results, pageName = (id, name) => name) {
    const safe = href => typeof href === 'string' && /^\/(?!\/)/.test(href);
    const rows = [];
    for (const p of Array.isArray(results?.pages) ? results.pages : []) {
        if (p && safe(p.href)) rows.push({ key: 'page:' + p.id, group: 'page', name: pageName(p.id, p.name), href: p.href });
    }
    const items = Array.isArray(results?.items) ? results.items : [];
    for (const kind of ITEM_KINDS) {
        for (const item of items) {
            if (item && item.kind === kind && safe(item.href)) rows.push({ key: kind + ':' + item.href, group: kind, name: String(item.name ?? ''), href: item.href });
        }
    }
    return rows;
}

/** The rows in groups, each with its heading key, for the page and the field. Empty groups are left out. */
export function resultGroups(rows) {
    const out = [];
    for (const group of ['page', ...ITEM_KINDS]) {
        const items = rows.filter(r => r.group === group);
        if (items.length) out.push({ group, titleKey: group === 'page' ? 'c_frame.search_kind_page' : KIND_KEYS[group], items });
    }
    return out;
}

/**
 * The live read of the search field. It waits a short time after the last key, sends one read,
 * and drops an answer that an newer read overtook. Returns { ask(q), stop() }.
 *
 * @param {{ load: (q: string) => Promise<object|null>, show: (results: object|null, state: 'short'|'loading'|'done'|'failed') => void, wait?: number, schedule?: Function, cancel?: Function }} how
 */
export function liveSearch({ load, show, wait = 250, schedule = setTimeout, cancel = clearTimeout }) {
    let timer = null, turn = 0;
    return {
        ask(q) {
            cancel(timer);
            const mine = ++turn;
            if (!canSearch(q)) { show(null, 'short'); return; }
            show(null, 'loading');
            timer = schedule(async () => {
                let results = null, state = 'done';
                try { results = await load(searchWords(q)); if (!results) state = 'failed'; } catch { state = 'failed'; }
                if (mine === turn) show(results, state);
            }, wait);
        },
        stop() { cancel(timer); turn++; },
    };
}

/** Reads the data of a search from the node. Null when the node did not answer. */
export async function loadSearch(q, fetcher = globalThis.fetch) {
    const r = await fetcher(searchHref(q, SEARCH_DATA), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    return r.ok ? r.json() : null;
}

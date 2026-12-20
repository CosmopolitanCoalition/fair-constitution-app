/* ============================================================================
   CGA — lib/continueHere.js
   Continue here (W-0589): the rules of the "where I was" record, as plain
   functions. The browser uses them to decide what it sends and when the
   Continue card shows. The server holds the same rules in
   app/Services/Continuity/ContinueHere.php, and the server decides.

   What is never recorded: sign-in pages, ballot pages, pages that show a
   secret, operator pages, and any query string value that looks secret.
   ============================================================================ */
import { PAGES } from '../registry/surfaces.js';

/** A record older than this is not offered. */
export const CONTINUE_HOURS = 12;
/** The shortest time between two writes from one device. */
export const WRITE_GAP_MS = 20000;
/** A visit waits this long before it is written, so a quick pass through a page is not recorded. */
export const WRITE_WAIT_MS = 1500;
/** Where this browser keeps its own device name. */
export const DEVICE_KEY = 'cga.continue.device';
/** Where the item to open is kept for the page that Open goes to. */
export const OPEN_KEY = 'cga.continue.open';

/* Address prefixes that are never recorded. Keep in step with ContinueHere::EXCLUDED. */
export const EXCLUDED = [
    '/login', '/register', '/reset', '/auth', '/oauth', '/continue', '/kiosk', '/logout', '/pair',
    '/operator', '/node', '/setup', '/dev',
    '/assistant-keys', '/connections', '/settings/domains', '/settings/interfaces', '/broadcasts/send',
    '/display',
    '/api', '/.well-known', '/workspace/api',
];

const SECRET_WORDS = /ballot|rank|vote|pass|secret|token|key|pin|code|otp|sig|auth|session|ticket|nonce|hash|credential|expires/i;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/* The registry pages by path. A row with a query (/civic/record?tab=settings) is kept apart. */
const LIVE = PAGES.filter((page) => typeof page.href === 'string' && page.href.startsWith('/'));
const BY_ADDRESS = new Map(LIVE.map((page) => [page.href, page]));
const BY_PATH = new Map(LIVE.filter((page) => !page.href.includes('?')).map((page) => [page.href, page]));

/** Cut an address into its path and its raw query. The part after # is dropped. */
export function splitAddress(address) {
    const text = String(address ?? '').split('#')[0];
    const cut = text.indexOf('?');
    let path = cut === -1 ? text : text.slice(0, cut);
    if (path.length > 1) path = path.replace(/\/+$/, '');
    return { path, rawQuery: cut === -1 ? '' : text.slice(cut + 1) };
}

/** True for a sign-in page, a ballot page, a page that shows a secret, an operator page or a data address. */
export function isExcluded(path) {
    const lower = String(path).toLowerCase();
    if (EXCLUDED.some((prefix) => lower === prefix || lower.startsWith(prefix + '/'))) return true;
    return lower.includes('ballot');
}

/**
 * The part of a query string that may be kept, or null. A pair is kept when its name is a
 * plain word, its value is short and plain, and neither looks like a secret. At most three.
 */
export function safeQuery(rawQuery) {
    const kept = [];
    const seen = new Set();
    for (const pair of String(rawQuery ?? '').split('&')) {
        if (!pair || kept.length >= 3) continue;
        const cut = pair.indexOf('=');
        let name;
        let value;
        try {
            name = decodeURIComponent(cut === -1 ? pair : pair.slice(0, cut));
            value = decodeURIComponent((cut === -1 ? '' : pair.slice(cut + 1)).replace(/\+/g, ' '));
        } catch (e) {
            continue;
        }
        if (!/^[a-z][a-z0-9_]{0,23}$/.test(name) || SECRET_WORDS.test(name) || seen.has(name)) continue;
        if (!UUID.test(value) && !/^[A-Za-z0-9_.-]{1,16}$/.test(value)) continue;
        seen.add(name);
        kept.push(name + '=' + encodeURIComponent(value));
    }
    return kept.length ? kept.join('&') : null;
}

/**
 * The registry page an address belongs to, or null. An address belongs to a page when it is that
 * page's address, or when it sits under it (/workspace/notes/12 belongs to Notes). The front page
 * "/" owns its own address only.
 */
export function pageFor(address) {
    const { path, rawQuery } = splitAddress(address);
    const query = safeQuery(rawQuery);
    if (query && BY_ADDRESS.has(path + '?' + query)) return BY_ADDRESS.get(path + '?' + query);
    let at = path;
    while (at && at !== '/') {
        if (BY_PATH.has(at)) return BY_PATH.get(at);
        at = at.slice(0, at.lastIndexOf('/'));
    }
    return path === '/' ? BY_PATH.get('/') ?? null : null;
}

/**
 * The address that may be sent, or null when this address is never recorded. Only an address of
 * the page registry, or one under a page of the registry, is sent.
 */
export function admitAddress(address) {
    const text = String(address ?? '');
    if (!text.startsWith('/') || text.startsWith('//') || text.includes('\\') || /[\s\x00-\x1f]/.test(text)) return null;
    const { path, rawQuery } = splitAddress(text);
    if (!path || path.length > 200 || path.includes('%') || isExcluded(path) || !pageFor(path)) return null;
    const query = safeQuery(rawQuery);
    return query ? path + '?' + query : path;
}

/** The item in front that may be sent, or null. A ballot, a secret, or an item the page marked secret is never sent. */
export function safeItem(item) {
    if (!item || typeof item !== 'object' || item.secret) return null;
    const kind = String(item.kind ?? '');
    const id = String(item.id ?? '');
    if (!/^[a-z][a-z0-9_]{0,31}$/.test(kind) || SECRET_WORDS.test(kind) || !/^[A-Za-z0-9_.:-]{1,64}$/.test(id)) return null;
    const title = String(item.title ?? '').replace(/[\x00-\x1f\x7f]+/g, ' ').trim().slice(0, 120);
    return { kind, id, title: title || null };
}

const sameItem = (a, b) => !!a && !!b && a.kind === b.kind && String(a.id) === String(b.id);

/**
 * What the Continue card shows, or null when it does not show.
 *
 * The card does not show when there is no record, when the record is from this device, when it
 * is older than 12 hours, when its page is never recorded or is not in the registry, or when the
 * person is already there. "Already there" is the same address, and the same item when the record
 * names one and the page tells which item is in front.
 *
 * @param {object|null} record       the answer of GET /api/continue-here
 * @param {{device: string, address: string, item?: object|null, now?: number, dismissed?: string[]}} here
 * The card names the open draft when the record says the item in front has one. The draft key
 * must be the item's own "<kind>:<id>"; the text of the draft is never in the record.
 *
 * @returns {{id: string, href: string, pageLabel: string, pageLabelKey: string, itemTitle: string|null, item: object|null, draft: {key: string, at: string|null}|null, deviceKind: string}|null}
 */
export function cardFor(record, here = {}) {
    if (!record || !record.id || !record.path) return null;
    if (record.device && here.device && record.device === here.device) return null;
    if ((here.dismissed ?? []).includes(record.id)) return null;
    const seen = Date.parse(record.seen_at ?? '');
    const now = here.now ?? Date.now();
    if (Number.isFinite(seen) && now - seen > CONTINUE_HOURS * 3600 * 1000) return null;
    const href = admitAddress(record.href ?? record.path);
    const page = href ? pageFor(href) : null;
    if (!href || !page) return null;
    const item = safeItem(record.item);
    const current = admitAddress(here.address ?? '');
    if (current === href) {
        // Same page. The card still helps when the other device had an item in front that is not in front here.
        if (!item || sameItem(item, here.item)) return null;
    }
    return {
        id: record.id,
        href,
        pageLabel: page.label,
        pageLabelKey: page.labelKey,
        itemTitle: item?.title ?? null,
        item,
        draft: item && record.draft && record.draft.key === item.kind + ':' + item.id
            ? { key: record.draft.key, at: typeof record.draft.at === 'string' ? record.draft.at : null }
            : null,
        deviceKind: record.device_kind ?? 'desktop',
    };
}

/**
 * The writer: it takes every visit and sends the last one, after a short wait and at most once
 * per 20 seconds. A visit that equals the last one sent is not sent again.
 *
 * @param {{send: (visit: object) => any, now?: () => number, setTimer?: Function, clearTimer?: Function, gapMs?: number, waitMs?: number}} parts
 */
export function createContinueWriter({ send, now = () => Date.now(), setTimer = setTimeout, clearTimer = clearTimeout, gapMs = WRITE_GAP_MS, waitMs = WRITE_WAIT_MS }) {
    let waiting = null;
    let timer = null;
    let lastSentAt = -Infinity;
    let lastSent = '';

    function fire() {
        timer = null;
        const visit = waiting;
        waiting = null;
        if (!visit) return;
        const text = JSON.stringify(visit);
        if (text === lastSent) return;
        lastSent = text;
        lastSentAt = now();
        send(visit);
    }

    return {
        /** A page was opened, or the item in front changed. `visit` is { address, item }. */
        visit(visit) {
            waiting = visit;
            if (timer !== null) clearTimer(timer);
            timer = setTimer(fire, Math.max(waitMs, lastSentAt + gapMs - now()));
        },
        /** Drop what waits. Used when the person signs out or opens a page that is never recorded. */
        cancel() {
            waiting = null;
            if (timer !== null) clearTimer(timer);
            timer = null;
        },
    };
}

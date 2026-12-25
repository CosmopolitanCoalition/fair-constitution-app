// @ts-check
// Guest-page roster for the L2 accessibility sweep — DERIVED from the
// authoritative route table, never hand-written, and PINNED in pins.json
// (assert-the-pin, the AuditChainSmokeTest discipline).
//
// Source of authority: tests/browser/roster/route-list.json, the output of
//   docker exec fc_app php artisan a11y:page-list
// for every GET route: {uri,name,middleware,kind,components,wheres}. "kind" is what
// the action answers (page, view, data, file, redirect), read from its source, so a
// data endpoint outside /api is out of the roster with its reason and no hand list.
// Refresh it with tests/browser/roster/refresh-route-list.mjs.
//
// deriveGuestPages() applies the documented filter below at test time. The test
// asserts the derived set deep-equals the PIN arrays; any added/removed/reguarded
// route flips the derivation and breaks the pin, forcing a deliberate update.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const TABLE = JSON.parse(fs.readFileSync(path.join(HERE, 'route-list.json'), 'utf8')).routes;

// Auth-class middleware: its presence gates the URL behind a session or role.
// 'guest' is NOT auth-class — it only redirects already-authenticated users
// away, so a guest still reads the page (e.g. /login, /register).
export function isAuthClass(m) {
    return (
        m === 'auth' ||
        m.startsWith('auth:') ||
        m === 'horizon' ||
        m === 'matrix.appservice' ||
        m.startsWith('federation.signed') ||
        m.includes('Authenticate') ||
        m.includes('DevTools') ||
        m.includes('DevTimeControls')
    );
}

// Non-HTML endpoints (JSON APIs, discovery documents, health probe): guest-
// readable but not axe-scannable pages. Recorded in the roster, never scanned.
// /federation/cluster/sync-progress is a JSON progress poll that lives outside
// /api (verified 2026-09-14: application/json, 0.1 KB); listed by name so the
// sweep never scans it as a page.
const NON_PAGE_RE = [/^\/api\//, /^\/\.well-known\//, /^\/oauth\//, /^\/federation\/cluster\/sync-progress$/];
function isNonPage(r) {
    // One rule for both derivations: the named machine endpoints below count too.
    const u = r.uri;
    return u === '/up' || NON_PAGE_RE.some((re) => re.test(u)) || routeReason(r) !== null;
}

// Viewer-bound pages: the URL names no subject, so the controller resolves the
// signed-in viewer and sends a guest to /login itself. The route table shows no
// auth middleware on them, so the derivation would list them as guest pages and
// the sweep would record a false NOT ESTABLISHED (W-0439). They are recorded
// here, never scanned, and pinned like the other two lists.
const VIEWER_BOUND = new Set(['/people']);

export function deriveGuestPages() {
    const pages = [];
    const nonPageEndpoints = [];
    const viewerBound = [];
    for (const r of TABLE) {
        const u = r.uri.startsWith('/') ? r.uri : '/' + r.uri;
        if (u.includes('{')) continue; // param-free pages only
        if ((r.middleware || []).some(isAuthClass)) continue; // authless only
        const rec = { uri: u, name: r.name || (u === '/' ? 'root' : u), components: r.components || [] };
        (VIEWER_BOUND.has(u) ? viewerBound : isNonPage(r) ? nonPageEndpoints : pages).push(rec);
    }
    const byUri = (a, b) => (a.uri < b.uri ? -1 : a.uri > b.uri ? 1 : 0);
    const dedupe = (arr) => {
        const seen = new Set();
        return arr.filter((x) => (seen.has(x.uri) ? false : (seen.add(x.uri), true))).sort(byUri);
    };
    return { pages: dedupe(pages), nonPageEndpoints: dedupe(nonPageEndpoints), viewerBound: dedupe(viewerBound) };
}

// THE PINS live in pins.json: guest pages, non-page endpoints, viewer-bound pages, signed-in
// pages, pages with parameters, and the number of machine endpoints. When route-list.json is
// refreshed and the derivation changes, read the difference and write them on purpose with
//   node tests/browser/roster/roster.mjs --write-pins
const PINS = JSON.parse(fs.readFileSync(path.join(HERE, 'pins.json'), 'utf8'));
export const PIN_PAGES = PINS.guestPages;
export const PIN_NONPAGE = PINS.nonPageEndpoints;
export const PIN_VIEWER_BOUND = PINS.viewerBound;
export const PIN_SIGNED_IN = PINS.signedInPages;
export const PIN_PARAM = PINS.paramPages;
export const PIN_MACHINE = PINS.machineEndpoints;

// Auth walls: a guest page that redirects here needs a signed-in session and is
// recorded NOT ESTABLISHED by name.
export const AUTH_WALLS = ['/login', '/register', '/operator/login'];

// ─────────────────────────────────────────────────────────────────────────
// FULL ROSTER (operator standard: every page, 2026-09-15; WCAG 2.2 AA since 2026-12-24).
// deriveGuestPages() above stays unchanged (its three pins hold). deriveRoster()
// extends the same route-table derivation to four classes for the whole app:
//   guestPages      param-free page routes a guest opens (== deriveGuestPages.pages)
//   signedInPages   param-free page routes gated by auth-class middleware
//   paramPages      page routes carrying {params} (each with its parameter names)
//   machineEndpoints non-page routes (api/, _matrix/, horizon/, oauth/, storage/,
//                    .well-known/, up, file suffixes, the sync-progress poll)
// The classification is by RULE over the route table, never a hand list.
// ─────────────────────────────────────────────────────────────────────────

// Machine (non-page) endpoints: JSON/data APIs, discovery documents, dashboards
// served as data, file downloads, tiles and the health probe. Classified by URI
// pattern, which outranks page classification (a machine URI is never a page).
// Returns the exclusion reason for the roster, or null when the URI is a page.
export function machineReason(u) {
    if (/^\/api\//.test(u)) return 'api/ endpoint (JSON)';
    if (/^\/_matrix\//.test(u)) return '_matrix/ appservice endpoint';
    if (/^\/horizon(\/|$)/.test(u)) return 'horizon/ dashboard data endpoint';
    if (/^\/oauth\//.test(u)) return 'oauth/ endpoint';
    if (/^\/storage\//.test(u)) return 'storage/ file';
    if (/^\/\.well-known\//.test(u)) return '.well-known/ discovery document';
    if (u === '/up') return 'health probe';
    if (u === '/federation/cluster/sync-progress') return 'sync-progress poll (JSON)';
    // JSON polls that live outside /api (verified 2026-09-15: application/json).
    if (u === '/system/translations/progress') return 'translations progress poll (JSON)';
    if (u === '/dev/playtest/state' || u === '/dev/scenario/state') return 'dev state poll (JSON)';
    if (u === '/civic/jurisdictions/search') return 'jurisdiction search endpoint (JSON)';
    // A redirector with no page of its own: it stores the intended URL and sends
    // the visitor to /register or /login (routes/web.php, 'continue').
    if (u === '/continue') return 'redirector to /register or /login';
    if (u === '/dev/users') return 'dev impersonation list (JSON)';
    const m = u.match(/\.(csv|geojson|png|json|xml|txt)$/);
    if (m) return `${m[1]} file download`;
    return null;
}
// Why a route is not a page: the URI rule first, then what the action answers.
const KIND_REASON = {
    data: 'answers data (JSON)',
    file: 'answers a file',
    redirect: 'sends the visitor to another page, has no page of its own',
    unknown: 'answers data (no page component in its action)',
};
export function routeReason(r) {
    const byUri = machineReason(r.uri);
    if (byUri) return byUri;
    if (/\/files?\/\{|\/videos\/\{file\}/.test(r.uri)) return 'answers a file';
    if (r.uri === '/site/{slug}/{path}') return 'old addresses of a public site: sends to the new page or to "not found"';
    return KIND_REASON[r.kind] || null;
}
export function isMachine(u) {
    return machineReason(u) !== null;
}

// Extract the ordered parameter names of a route URI template, dropping the
// optional marker. '/learn/{track}/{module?}' -> ['track','module'].
export function paramNames(u) {
    return (u.match(/\{([^}]+)\}/g) || []).map((s) => s.replace(/[{}?]/g, ''));
}

const byUriTpl = (a, b) => (a.uri < b.uri ? -1 : a.uri > b.uri ? 1 : 0);
function dedupeBy(arr) {
    const seen = new Set();
    return arr.filter((x) => (seen.has(x.uri) ? false : (seen.add(x.uri), true))).sort(byUriTpl);
}

export function deriveRoster() {
    const guestPages = deriveGuestPages().pages;
    const signedInPages = [];
    const paramPages = [];
    const machineEndpoints = [];
    const viewerBound = [];
    for (const r of TABLE) {
        const u = r.uri.startsWith('/') ? r.uri : '/' + r.uri;
        const name = r.name || (u === '/' ? 'root' : u);
        const reason = routeReason(r);
        if (reason) {
            machineEndpoints.push({ uri: u, name, reason });
            continue;
        }
        if (u.includes('{')) {
            paramPages.push({ uri: u, name, params: paramNames(u), wheres: r.wheres || {}, samples: r.samples || [], components: r.components || [], auth: (r.middleware || []).some(isAuthClass) });
            continue;
        }
        if (VIEWER_BOUND.has(u)) {
            viewerBound.push({ uri: u, name, components: r.components || [] });
            continue;
        }
        if ((r.middleware || []).some(isAuthClass)) {
            signedInPages.push({ uri: u, name, components: r.components || [] });
            continue;
        }
        // else: an authless param-free page — already in guestPages.
    }
    return {
        guestPages,
        signedInPages: dedupeBy(signedInPages),
        paramPages: dedupeBy(paramPages),
        machineEndpoints: dedupeBy(machineEndpoints),
        viewerBound: dedupeBy(viewerBound),
    };
}

// Print the derived counts when run directly: node tests/browser/roster/roster.mjs
// With --write-pins the derived lists become the pins (a change on purpose).
if (import.meta.url === `file://${process.argv[1]}` || import.meta.url === pathToFileUrlSafe(process.argv[1])) {
    const R = deriveRoster();
    const uris = (l) => l.map((p) => p.uri);
    if (process.argv.includes('--write-pins')) {
        const pins = {
            guestPages: uris(R.guestPages),
            nonPageEndpoints: uris(deriveGuestPages().nonPageEndpoints),
            viewerBound: uris(R.viewerBound),
            signedInPages: uris(R.signedInPages),
            paramPages: uris(R.paramPages),
            machineEndpoints: R.machineEndpoints.length,
        };
        fs.writeFileSync(path.join(HERE, 'pins.json'), JSON.stringify(pins, null, 1) + '\n');
    }
    // eslint-disable-next-line no-console
    console.log(
        `roster: guestPages=${R.guestPages.length} signedInPages=${R.signedInPages.length} ` +
            `paramPages=${R.paramPages.length} machineEndpoints=${R.machineEndpoints.length} viewerBound=${R.viewerBound.length}`,
    );
}
function pathToFileUrlSafe(p) {
    try {
        return p ? new URL('file://' + (p.startsWith('/') ? '' : '/') + p.replace(/\\/g, '/')).href : '';
    } catch {
        return '';
    }
}

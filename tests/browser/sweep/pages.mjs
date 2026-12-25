// @ts-check
// The page list of the accessibility sweep: every page route of the app with a real address.
//
//   node tests/browser/sweep/pages.mjs --base http://localhost:8080 [--state FILE] [--samples FILE] [--out FILE]
//
// The routes come from roster/route-list.json (the live route table). A route with a parameter
// needs a record. The records come from three places, in this order:
//   1. addresses the code itself lists (setup steps, guides, flows), in route-list.json
//   2. --samples FILE: the output of `php artisan a11y:roster-ids --json` on the box, when given
//   3. the pages of the box: this script reads each page and takes the links and the record ids in it
// Each address is asked once. Only GET requests are sent. A page with no address stays in the list
// with its reason. The committed list (roster/page-list.json) holds public records only: with --state
// the default output is in the results folder, because a signed-in person's own records are in it.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { deriveRoster } from '../roster/roster.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const PAGE_LIST = path.join(HERE, '..', 'roster', 'page-list.json');
const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
// One name can mean different records on different pages. Its value is good for its own address only.
const LOOSE = new Set(['id', 'slug', 'kind', 'type', 'page', 'step', 'sub', 'token', 'module', 'track', 'flow', 'item', 'n', 'path', 'locale', 'service', 'provider', 'recipe', 'link']);
const same = (name) => name.replace(/_id$/, '');

/** Every page route with its class. `access` is "signed" when the route or the page asks for a sign-in. */
export function pageRoutes() {
    const R = deriveRoster();
    return [
        ...R.guestPages.map((p) => ({ uri: p.uri, access: 'guest', components: p.components, params: [], wheres: {}, samples: [p.uri] })),
        ...R.viewerBound.map((p) => ({ uri: p.uri, access: 'signed', components: p.components, params: [], wheres: {}, samples: [p.uri] })),
        ...R.signedInPages.map((p) => ({ uri: p.uri, access: 'signed', components: p.components, params: [], wheres: {}, samples: [p.uri] })),
        ...R.paramPages.map((p) => ({ uri: p.uri, access: p.auth ? 'signed' : 'guest', components: p.components, params: p.params, wheres: p.wheres, samples: [...p.samples] })),
    ].sort((a, b) => (a.uri < b.uri ? -1 : 1));
}

const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** A pattern that finds the addresses of one route in text, with one group per parameter. */
export function routePattern(route) {
    const body = route.uri
        .split('/')
        .filter(Boolean)
        .map((part) => {
            const m = part.match(/^\{([^}?]+)(\?)?\}$/);
            if (!m) return '/' + esc(part);
            const where = route.wheres[m[1]] ? route.wheres[m[1]].replace(/\((?!\?)/g, '(?:') : '[^/"\'?#&\\\\<>\\s{}]+';
            return `/(${where})`;
        })
        .join('');
    return new RegExp(`(?<![A-Za-z0-9_\\-/.])${body}(?![A-Za-z0-9_\\-/])`, 'g');
}

/** The address of a route with values put in, or the names that have no value. */
export function fill(route, values) {
    const missing = [];
    const url = route.uri.replace(/\/\{([^}?]+)(\?)?\}/g, (_m, name, optional) => {
        const v = values(name, route);
        if (v !== undefined && v !== null && v !== '') return '/' + encodeURIComponent(v);
        if (optional) return '';
        missing.push(name);
        return '/{' + name + '}';
    });
    return { url: missing.length ? null : url, missing };
}

export function cookieHeader(stateFile, base) {
    if (!stateFile) return '';
    const host = new URL(base).hostname;
    const cookies = JSON.parse(fs.readFileSync(stateFile, 'utf8')).cookies || [];
    return cookies.filter((c) => c.domain.replace(/^\./, '') === host).map((c) => `${c.name}=${c.value}`).join('; ');
}

const decode = (html) => html.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&').replace(/\\\//g, '/');
const isWall = (to) => /\/(login|register|operator\/login)(\?|$)/.test(to || '');

export async function buildPageList({ base, state = null, samples = null, log = () => {} }) {
    const routes = pageRoutes();
    // An address that is a route of its own (also one that only sends on) is never a record of another route.
    const literal = new Set([...routes, ...deriveRoster().machineEndpoints].map((r) => r.uri).filter((u) => !u.includes('{')));
    const cookie = cookieHeader(state, base);
    const answers = new Map(); // url -> {code, to, type}
    const byName = new Map(); // record name -> values, best first
    const found = new Map(routes.map((r) => [r.uri, new Map()])); // route -> address -> where it comes from
    const note = (name, value) => {
        const key = same(name);
        if (!byName.has(key)) byName.set(key, new Set());
        byName.get(key).add(value);
    };
    for (const row of samples || []) if (row.value && !LOOSE.has(row.param)) note(row.param, String(row.value));
    const patterns = routes.filter((r) => r.params.length).map((r) => ({ r, re: routePattern(r) }));

    function learn(text) {
        for (const { r, re } of patterns) {
            const have = found.get(r.uri);
            for (const m of text.matchAll(re)) {
                if (literal.has(m[0]) || have.size > 40) continue;
                if (!have.has(m[0])) have.set(m[0], 'a link on a page');
                r.params.forEach((name, i) => m[i + 1] && !LOOSE.has(name) && note(name, m[i + 1]));
            }
        }
        for (const m of text.matchAll(new RegExp(`"([a-z]+(?:_[a-z]+)*)_id":"(${UUID})"`, 'g'))) if (!LOOSE.has(m[1])) note(m[1], m[2]);
    }

    async function ask(url) {
        if (answers.has(url)) return answers.get(url);
        let out;
        try {
            const res = await fetch(base + url, { redirect: 'manual', headers: { Accept: 'text/html', ...(cookie ? { Cookie: cookie } : {}) }, signal: AbortSignal.timeout(60_000) });
            const type = (res.headers.get('content-type') || '').split(';')[0];
            out = { code: res.status, to: res.headers.get('location'), type };
            const body = await res.text();
            if (res.status === 200 && type === 'text/html') learn(decode(body));
        } catch (e) {
            out = { code: 0, to: null, type: '', error: String(e?.cause?.code || e.message).slice(0, 80) };
        }
        answers.set(url, out);
        return out;
    }

    // First the pages with no parameter, then the pages they lead to, until nothing new comes.
    let n = 0;
    for (const r of routes.filter((x) => !x.params.length)) {
        await ask(r.uri);
        if (++n % 25 === 0) log(`read ${n} pages`);
    }
    const chosen = new Map();
    for (let round = 1; round <= 5; round++) {
        let fresh = 0;
        for (const r of routes.filter((x) => x.params.length && !chosen.has(x.uri))) {
            const tries = new Map(r.samples.map((u) => [u, 'a list in the code']));
            for (const [u, from] of found.get(r.uri)) if (!tries.has(u)) tries.set(u, from);
            for (let i = 0; i < 4; i++) {
                const { url } = fill(r, (name) => {
                    if (name === 'slug' && r.uri.startsWith('/jurisdictions/')) return [...(byName.get('jurisdiction') || [])][i];
                    if (LOOSE.has(name)) return name === 'type' || name === 'kind' ? (r.wheres[name] || '').split('|').find(Boolean) : undefined;
                    return [...(byName.get(same(name)) || [])][i];
                });
                if (url && !tries.has(url) && !literal.has(url)) tries.set(url, 'a record id on a page');
            }
            const good = [];
            for (const [first, from] of [...tries].slice(0, 12 + r.samples.length)) {
                let url = first;
                let a = await ask(url);
                // A record has a short address too. The page is the one the box sends to.
                const next = a.code >= 300 && a.code < 400 ? (a.to || '').replace(base, '').split(/[?#]/)[0] : '';
                if (next && !literal.has(next) && [...next.matchAll(routePattern(r))].some((m) => m[0] === next)) {
                    url = next;
                    a = await ask(url);
                }
                const ok = (a.code === 200 && a.type === 'text/html') || (a.code >= 300 && a.code < 400 && isWall(a.to));
                if (ok) good.push({ url, from });
                if (good.length && !r.samples.length) break;
            }
            if (good.length) {
                chosen.set(r.uri, good);
                fresh++;
            } else if (tries.size) {
                r.tried = [...tries.keys()].slice(0, 3).map((u) => `${u} answered ${answers.get(u)?.code ?? '?'}${answers.get(u)?.to ? ' to ' + answers.get(u).to.replace(base, '') || '/' : ''}`);
            }
        }
        log(`round ${round}: ${fresh} more routes have an address`);
        if (!fresh) break;
    }

    return routes.map((r) => {
        const list = r.params.length ? chosen.get(r.uri) || [] : [{ url: r.uri, from: 'the route' }];
        // The route may be open while its controller sends a guest to the sign-in page: the answer decides.
        const walled = !state && list.length > 0 && list.every((p) => isWall(answers.get(p.url)?.to));
        const row = { uri: r.uri, access: walled ? 'signed' : r.access, components: r.components };
        row.pages = list.map(({ url, from }) => {
            const a = answers.get(url) || {};
            const p = { url, from, answer: a.code };
            if (a.to) p.to = a.to.replace(base, '') || '/';
            if (a.error) p.error = a.error;
            return p;
        });
        if (!row.pages.length) {
            row.reason = r.tried
                ? `no address opened: ${r.tried.join('; ')}`
                : `no record found for ${r.params.join(', ')}${state ? '' : ' (read as a guest)'}`;
        }
        return row;
    });
}

if (process.argv[1] && fileURLToPath(import.meta.url) === path.resolve(process.argv[1])) {
    const arg = (name, or = '') => {
        const i = process.argv.indexOf('--' + name);
        return i > 0 ? process.argv[i + 1] : or;
    };
    const base = arg('base', process.env.CGA_BROWSER_BASE_URL || 'http://localhost:8080').replace(/\/$/, '');
    const state = arg('state') || null;
    const file = arg('samples');
    let samples = null;
    if (file) {
        const raw = fs.readFileSync(file, 'utf8');
        samples = JSON.parse(raw.slice(raw.indexOf('['), raw.lastIndexOf(']') + 1));
    }
    const out = arg('out') || (state ? '' : PAGE_LIST);
    if (!out) throw new Error('with --state give --out: the list then holds records of the signed-in person and stays out of the repository');
    const routes = await buildPageList({ base, state, samples, log: (s) => console.error(s) });
    const pages = routes.reduce((n, r) => n + r.pages.length, 0);
    const head = {
        _note: 'The pages of the accessibility sweep. Written by tests/browser/sweep/pages.mjs. "answer" is what the box answered to this reader; a page with no address has its reason.',
        _capturedAt: new Date().toISOString().slice(0, 10),
        readAs: state ? 'signed in' : 'guest',
        counts: { routes: routes.length, addresses: pages, withoutAddress: routes.filter((r) => !r.pages.length).length },
    };
    fs.mkdirSync(path.dirname(out), { recursive: true });
    fs.writeFileSync(out, JSON.stringify(head, null, 1).replace(/\n\}$/, ',\n "routes": [\n') + routes.map((r) => '  ' + JSON.stringify(r)).join(',\n') + '\n ]\n}\n');
    console.log(`${routes.length} page routes, ${pages} addresses, ${head.counts.withoutAddress} without an address. Wrote ${out}`);
}

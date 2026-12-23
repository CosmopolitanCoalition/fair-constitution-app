#!/usr/bin/env node
/* ============================================================================
   desk_matrix.mjs - THE MATRIX OF THE DESK (plan item PLAN-harness, work row
   W-0795): boxes x kinds of screen x kinds of user x pages, on top of
   desk_walk.mjs. One JSON result per cell and one summary table.

     node scripts/ops/fleet/desk_matrix.mjs <config.json> [options]

   The config (keep it in scripts/ops/control/, it names your boxes):

     { "name": "defiant-roles",
       "boxes": [ { "name": "defiant", "port": 9231, "origin": "http://192.0.2.5:8080",
                    "ssh_command": "ssh -o BatchMode=yes admin@192.0.2.5",
                    "artisan": "docker exec fc_app php artisan",
                    "ids": { "legislature": "<uuid>", "organization": "<uuid>", "department": "<uuid>" } } ],
       "screens": ["tv", "phone"],
       "users": ["guest", "resident", "speaker"],
       "routes": "box" }

     port        a debug port of a Chromium browser on this PC (127.0.0.1): the tunnel to
                 the display of the box, or an Edge started here with an empty profile
     ssh_command how to reach the box. It reads the test users file (mode 600, see
                 box_test_users.sh) and, for "routes": "box", the route table
     users       "guest" is nobody signed in. Every other name is a kind of the users file
     routes      "box": the pages the route table of the box holds; "roster": the kept list
                 tests/Browser/roster/route-list.json; or a list ["/workspace", "/civic"]
     acts        false leaves the acts out. They run once per user, on the first screen

   Options:
     --out <folder>     where the cells go (default scripts/ops/control/matrix/<name>)
     --again            measure every cell again. Without it a finished cell is kept, so a
                        run that stopped goes on where it stopped
     --faults           measure the cells with a fault again, for example after a repair
     --only <text>      only pages that hold this text
     --limit <n>        the first n pages only
     --compare          compare each page with its kept picture (the first run keeps it)
     --no-probe         no arrow-key check on a television
     --settle <ms>, --timeout <ms>   as in desk_walk.mjs

   Each cell is <out>/<box>/<screen>/<user>/<page>.json: what was expected, what the
   page did (open, moved, sign_in, refused, switched_off, missing, error), its load time, its small
   controls and its faults. An act is a cell too: act-<name>.json.
   summary.json and summary.md in <out> are made from ALL cells of the folder.

   The access table is matrix/access.json beside this file. The roles of a user are
   column 4 of the users file; columns 2 and 3 (name, password) are never asked for here.

   A box that waives the role gate (scale_demo) accepts what a role would refuse. Its acts
   are marked "waived" and are not run: give "gates": "waived" for such a box.

   Exit codes: 0 every cell is as expected, 1 there are faults or unfinished cells, 2 usage.
   No packages. Node 22.
   ============================================================================ */
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';
import { SCREENS, run as walk } from './desk_walk.mjs';
import { UsageError } from './kiosk_drive.mjs';
import { isAuthClass, machineReason } from '../../../tests/Browser/roster/roster.mjs';
import { spaceOfPath } from '../../../resources/js/lib/spaces.js';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const NAME = /^[a-z0-9][a-z0-9-]{0,39}$/;
const GUEST = 'guest';
export const ACCESS = JSON.parse(readFileSync(path.join(HERE, 'matrix', 'access.json'), 'utf8'));

/* ------------------------------------------------------------------ the plan of the matrix */

export function checkConfig(c) {
    const bad = m => { throw new UsageError(`the config: ${m}`); };
    if (!c || typeof c !== 'object') bad('it is not an object');
    if (!NAME.test(c.name ?? '')) bad('"name" is small letters, digits and -');
    if (!Array.isArray(c.boxes) || !c.boxes.length) bad('"boxes" is a list');
    for (const b of c.boxes) {
        if (!NAME.test(b.name ?? '')) bad('each box has a "name"');
        if (!Number.isInteger(b.port)) bad(`box ${b.name}: "port" is a debug port on this PC`);
        if (!/^https?:\/\/[^/\s]+$/.test(b.origin ?? '')) bad(`box ${b.name}: "origin" is http(s)://address with no path`);
    }
    if (!Array.isArray(c.screens) || !c.screens.length || c.screens.some(s => !SCREENS[s])) bad(`"screens" is a list of: ${Object.keys(SCREENS).join(' ')}`);
    if (!Array.isArray(c.users) || !c.users.length || c.users.some(u => !NAME.test(u))) bad('"users" is a list of kinds');
    if (!(c.routes === 'box' || c.routes === 'roster' || (Array.isArray(c.routes) && c.routes.length && c.routes.every(r => /^\/(?!\/)/.test(r))))) bad('"routes" is "box", "roster" or a list of paths');
    if (c.boxes.some(b => !b.ssh_command) && (c.routes === 'box' || c.users.some(u => u !== GUEST))) bad('a box with test users or "routes": "box" needs "ssh_command"');
    return c;
}

/**
 * True when the controller method of a route answers with data or a file: its return type says so,
 * or its body gives JSON (or a plain list, which Laravel sends as JSON) and never a page. `source` gives the PHP file of a class, or ''.
 */
export function answersData(action, source) {
    const [cls, method = '__invoke'] = String(action ?? '').split('@');
    const code = /^App\\/.test(cls) ? source(`app/${cls.slice(4).replaceAll('\\', '/')}.php`) : '';
    const at = code.search(new RegExp(`function ${method}\\s*\\(`));
    if (at < 0) return false;
    const rest = code.slice(at), end = rest.slice(1).search(/\n    (?:public|protected|private) (?:static )?function |\n}/);
    const body = end < 0 ? rest : rest.slice(0, end + 1);
    const type = (/\)\s*:\s*([^\n{]+)/.exec(body)?.[1] ?? '').trim();
    if (/Inertia|\bView\b/.test(type) || /Inertia::render|\bview\(/.test(body)) return false;
    return /JsonResponse|StreamedResponse|BinaryFileResponse|\barray\b/.test(type) || /response\(\)->json|^ {8}return \[/m.test(body);
}

/* The last part of an address that is a data read or a file, also where the PHP does not say it. */
const DATA_END = /\/(data|list|state|stream|subtitles|tracks|export|picture|templates|item)$/;
const phpSource = file => { try { return readFileSync(path.join(HERE, '../../..', file), 'utf8'); } catch { return ''; } };

/**
 * The pages of a route table: GET, no parameter, a page of the app and not a file or a machine
 * read. Each one with `session`: the route asks for a session, so a guest meets the sign-in page.
 */
export function pagesOf(table, source = phpSource) {
    const pages = new Map();
    for (const r of table) {
        if (r.method && !String(r.method).includes('GET')) continue;
        const uri = '/' + String(r.uri ?? '').replace(/^\/+/, '');
        const guards = (r.middleware ?? []).filter(m => isAuthClass(m) || /Middleware\\Authenticate/.test(m));
        if (uri.includes('{') || uri.includes('/api/') || ACCESS.pages.not_pages.some(p => new RegExp(p).test(uri)) || DATA_END.test(uri) || machineReason(uri) || spaceOfPath(uri) === null || answersData(r.action, source)) continue;
        // A door for machines, developers or the box operator account is not a page of a person.
        if (guards.some(m => m !== 'auth' && !/^Illuminate\\Auth\\Middleware\\Authenticate$/.test(m))) continue;
        if (spaceOfPath(uri) === 'none' && !/^\/(login|register)$/.test(uri)) continue;
        if (!pages.has(uri)) pages.set(uri, { route: uri, session: guards.length > 0 });
    }
    return [...pages.values()].sort((a, b) => (a.route < b.route ? -1 : 1));
}

/** What a page must do for a user. */
export function wantPage(page, user, access = ACCESS) {
    const rules = access.pages[user === GUEST ? 'guest' : 'signed_in'];
    const rule = rules.find(r => new RegExp(r.match).test(page.route));
    if (rule) return rule.want;
    // A page of a plain list has no route table behind it: a guest may see it or meet the sign-in page.
    if (user === GUEST) return page.session === undefined ? 'open or sign_in' : page.session ? 'sign_in' : 'open';
    return 'open';
}

/** What an act must do for a user with these roles. */
export const wantAct = (act, user, roles) => (user === GUEST ? 'sign_in' : roles.includes(act.role) ? 'role_ok' : 'refused');

/** What a page did, from the step of desk_walk that opened it and the address it ended on. */
export function pageOutcome(route, step) {
    const code = step.http_code ?? 0;
    if (code === 401 || code === 403) return 'refused';
    if (code === 404 || code === 410) return 'missing';
    if (step.error) return 'error';
    const at = step.where?.path;
    if (at === '/login' && route !== '/login') return 'sign_in';
    // A forward to another page is one more address for that page: the person got a page.
    return at && at !== route ? 'moved' : 'open';
}

const met = (want, got) => want.split(' or ').includes(got) || (want.includes('open') && got === 'moved');

export const cellName = route => (route === '/' ? 'front' : route.replace(/^\//, '').replace(/[^A-Za-z0-9]+/g, '-').replace(/-$/, '').slice(0, 100));

/* ------------------------------------------------------------------ the box */

function onBox(box, remote, spawnFn) {
    const argv = box.ssh_command.match(/"[^"]*"|\S+/g).map(p => p.replace(/^"|"$/g, ''));
    return new Promise(resolve => {
        const child = spawnFn(argv[0], [...argv.slice(1), remote], { stdio: ['pipe', 'pipe', 'pipe'] });
        let out = '';
        child.stdout.on('data', d => { out += d; });
        child.stderr.on('data', () => {});
        child.on('error', () => resolve({ code: 255, out }));
        child.on('close', code => resolve({ code: code ?? 255, out }));
        child.stdin.end('');
    });
}

/** kind => roles, from the users file of the box. Only the columns 1 and 4 leave the box. */
export function rolesFrom(text) {
    const out = {};
    for (const line of String(text).split(/\r?\n/)) {
        const [kind, roles] = line.split('\t');
        if (kind) out[kind] = /^R-\d\d(,R-\d\d)*$/.test(roles ?? '') ? roles.split(',') : [];
    }
    return out;
}

/* ------------------------------------------------------------------ the summary */

/** One table: a row per box, screen and user; then each fault with its page. */
export function summaryOf(cells) {
    const rows = new Map();
    for (const c of cells) {
        const key = [c.box, c.screen, c.user].join('\t');
        const r = rows.get(key) ?? { box: c.box, screen: c.screen, user: c.user, cells: 0, ok: 0, faults: 0, slowest_ms: 0, loads: [] };
        r.cells++;
        if (c.ok) r.ok++; else r.faults++;
        if (c.load_ms) r.loads.push(c.load_ms);
        rows.set(key, r);
    }
    return [...rows.values()].map(({ loads, ...r }) => {
        loads.sort((a, b) => a - b);
        return { ...r, middle_ms: loads.length ? loads[Math.floor(loads.length / 2)] : null, slowest_ms: loads.at(-1) ?? null };
    }).sort((a, b) => [a.box, a.screen, a.user].join().localeCompare([b.box, b.screen, b.user].join()));
}

export function summaryText(name, cells) {
    const rows = summaryOf(cells), bad = cells.filter(c => !c.ok);
    // The same fault of one page in many cells is one line.
    const groups = new Map();
    for (const c of bad) {
        const key = `${c.route}\t${c.faults[0] ?? ''}`;
        const g = groups.get(key) ?? { route: c.route, fault: c.faults[0] ?? '', where: [] };
        g.where.push(`${c.box}/${c.screen}/${c.user}`);
        groups.set(key, g);
    }
    const cell = s => String(s ?? '').replace(/\|/g, '/').replace(/\s+/g, ' ');
    return [`# Matrix ${name}`, '', `${cells.length} cells, ${cells.length - bad.length} as expected, ${bad.length} with a fault.`, '',
        '| box | screen | user | cells | as expected | faults | middle load ms | slowest load ms |', '|---|---|---|---|---|---|---|---|',
        ...rows.map(r => `| ${r.box} | ${r.screen} | ${r.user} | ${r.cells} | ${r.ok} | ${r.faults} | ${r.middle_ms ?? ''} | ${r.slowest_ms ?? ''} |`),
        ...(groups.size ? ['', '| page or act | first fault | cells | where |', '|---|---|---|---|', ...[...groups.values()].sort((a, b) => b.where.length - a.where.length)
            .map(g => `| ${cell(g.route)} | ${cell(g.fault)} | ${g.where.length} | ${cell(g.where.slice(0, 4).join(', '))}${g.where.length > 4 ? ' ...' : ''} |`)] : []), ''].join('\n');
}

/** Every finished cell of a folder. A half-written file is not a cell. */
export function readCells(folder) {
    const out = [];
    const dirs = f => (existsSync(f) ? readdirSync(f, { withFileTypes: true }).filter(d => d.isDirectory()).map(d => path.join(f, d.name)) : []);
    for (const box of dirs(folder)) for (const screen of dirs(box)) for (const user of dirs(screen)) {
        for (const f of readdirSync(user).filter(n => n.endsWith('.json'))) {
            try { const c = JSON.parse(readFileSync(path.join(user, f), 'utf8')); if (c.route && typeof c.ok === 'boolean') out.push(c); } catch { /* measured again */ }
        }
    }
    return out;
}

/* ------------------------------------------------------------------ one run */

export async function run(argv, env = {}) {
    const say = env.out ?? (line => process.stdout.write(line + '\n'));
    const spawnFn = env.spawn ?? spawn;
    let v, config;
    try {
        const p = parseArgs({ args: argv, allowPositionals: true, options: { out: { type: 'string' }, again: { type: 'boolean' }, faults: { type: 'boolean' }, only: { type: 'string' }, limit: { type: 'string' }, compare: { type: 'boolean' }, 'no-probe': { type: 'boolean' }, settle: { type: 'string' }, timeout: { type: 'string' } } });
        v = p.values;
        if (p.positionals.length !== 1) throw new UsageError('name one config file');
        config = checkConfig(JSON.parse(readFileSync(p.positionals[0], 'utf8')));
        for (const k of ['limit', 'settle', 'timeout']) if (v[k] !== undefined && !/^\d{1,6}$/.test(v[k])) throw new UsageError(`--${k} is a number`);
    } catch (e) {
        say(`${e.message}\nusage: node scripts/ops/fleet/desk_matrix.mjs <config.json> [--out folder] [--again] [--faults] [--only text] [--limit n] [--compare] [--no-probe]`);
        return 2;
    }
    const folder = path.resolve(v.out ?? path.join(HERE, '..', 'control', 'matrix', config.name));
    let left = 0;

    for (const box of config.boxes) {
        // The pages and the roles come from the box itself, before any browser is asked.
        let pages, roles = {};
        if (Array.isArray(config.routes)) pages = config.routes.map(route => ({ route }));
        else if (config.routes === 'roster') pages = pagesOf(JSON.parse(readFileSync(path.join(HERE, '../../../tests/Browser/roster/route-list.json'), 'utf8')).routes);
        else {
            const r = await onBox(box, `${box.artisan ?? 'docker exec fc_app php artisan'} route:list --json`, spawnFn);
            try { pages = pagesOf(JSON.parse(r.out.slice(r.out.indexOf('[')))); } catch { say(`${box.name}: the route table was not read. This box is left out.`); left++; continue; }
        }
        if (v.only) pages = pages.filter(p => p.route.includes(v.only));
        if (v.limit) pages = pages.slice(0, Number(v.limit));
        if (config.users.some(u => u !== GUEST)) {
            const r = await onBox(box, 'cut -f1,4 "$HOME/.statecraft-test-users"', spawnFn);
            roles = rolesFrom(r.code === 0 ? r.out : '');
        }
        const acts = config.acts === false || box.gates === 'waived' ? [] : ACCESS.acts
            .map(a => ({ ...a, post: a.post.replace(/\{(\w+)\}/g, (all, k) => (/^[0-9a-f-]{36}$/.test(box.ids?.[k] ?? '') ? box.ids[k] : all)) })).filter(a => !a.post.includes('{'));
        if (box.gates === 'waived') say(`${box.name}: the role gate is waived on this box. The acts are not run.`);

        for (const [s, screen] of config.screens.entries()) {
            for (const user of config.users) {
                if (user !== GUEST && !(user in roles)) { say(`${box.name} ${screen} ${user}: no test user of this kind on the box. Its cells stay open.`); left += pages.length; continue; }
                const at = path.join(folder, box.name, screen, user);
                const file = name => path.join(at, `${name}.json`);
                const done = name => { try { const kept = JSON.parse(readFileSync(file(name), 'utf8')).ok; return !v.again && (v.faults ? kept === true : typeof kept === 'boolean'); } catch { return false; } };
                const todo = pages.filter(p => !done(cellName(p.route)));
                const deeds = s === 0 ? acts.filter(a => !done(`act-${a.name}`)) : [];
                if (!todo.length && !deeds.length) continue;
                mkdirSync(at, { recursive: true });

                // One walk of desk_walk for this person on this screen: each page with its measures, then the acts.
                const steps = [], cellOf = [];
                const add = (cell, step) => { steps.push(step); cellOf.push(cell); };
                for (const p of todo) {
                    const cell = { box: box.name, screen, user, route: p.route, want: wantPage(p, user), name: cellName(p.route) };
                    add(cell, { open: p.route });
                    add(cell, { sizes: true });
                    if (SCREENS[screen].mode === 'tv' && !v['no-probe']) add(cell, { probe: 'arrows', presses: 40 });
                    if (v.compare) add(cell, { compare: cell.name, reference: path.join(folder, 'pictures', box.name, screen, user) });
                    cell.last = steps.length - 1;
                }
                // The acts go from a page that holds the form token of the session: the front page.
                if (deeds.length) add(null, { open: user === GUEST ? '/login' : '/workspace' });
                for (const a of deeds) {
                    const cell = { box: box.name, screen, user, route: `act ${a.name}`, form: a.form, role: a.role, want: wantAct(a, user, roles[user] ?? []), name: `act-${a.name}` };
                    add(cell, { act: { post: a.post, body: a.body }, want: cell.want });
                    cell.last = steps.length - 1;
                }

                let finished = 0, stopped = '';
                const total = todo.length + deeds.length;
                const onStep = async (rec, step, ctx) => {
                    if (user !== GUEST && !ctx.user?.signed_in) throw new Error('the test user was not signed in');
                    const cell = cellOf[rec.n - 1];
                    if (!cell) return;
                    cell.faults ??= [];
                    if (rec.do === 'open') {
                        const w = rec.where ?? {};
                        let here = w.path ?? null;
                        if (!here && w.url) { try { here = new URL(w.url).pathname; } catch { here = null; } }
                        cell.got = pageOutcome(cell.route, { ...rec, where: { path: here } });
                        Object.assign(cell, { http_code: rec.http_code ?? null, load_ms: rec.load_ms ?? null, ...(cell.got === 'moved' ? { moved_to: here } : {}) });
                        if (!met(cell.want, cell.got)) cell.faults.push(`expected ${cell.want}, got ${cell.got}${rec.error ? ` (${rec.error})` : ''}`);
                        for (const e of (ctx.errors ?? []).slice(0, 5)) if (!(cell.http_code >= 400)) cell.faults.push(`${e.kind}: ${e.text}`);
                    } else if (rec.do === 'sizes') Object.assign(cell, { controls: rec.controls ?? null, small_controls: rec.small_controls ?? null, sideways: rec.page_scrolls_sideways ?? null, component: rec.component ?? null });
                    else if (rec.do === 'probe') { cell.reached = rec.reached ?? null; for (const f of rec.probe_faults ?? []) cell.faults.push(`arrow keys: ${f}`); } else if (rec.do === 'compare') { cell.changed_percent = rec.changed_percent ?? null; if (rec.kept) cell.picture = 'kept'; } else if (rec.do === 'act') Object.assign(cell, { got: rec.got ?? 'error', http_code: rec.http_code ?? null });
                    // A box whose owner switched a part off answers its pages with this page. That is no fault.
                    if (rec.do === 'sizes' && rec.component === ACCESS.pages.switched_off && cell.got === 'refused') { cell.got = 'switched_off'; cell.faults = []; }
                    if (rec.do !== 'open' && rec.error) cell.faults.push(rec.error);
                    if (cell.last !== rec.n - 1) return;
                    const { name, last, ...kept } = cell;
                    kept.ok = kept.faults.length === 0;
                    kept.at = new Date().toISOString();
                    writeFileSync(file(name), JSON.stringify(kept, null, 1) + '\n');
                    finished++;
                    say(`${box.name} ${screen} ${user} ${finished}/${total} ${kept.route} ${kept.got}${kept.load_ms ? ` ${kept.load_ms} ms` : ''} ${kept.ok ? 'ok' : `FAULT ${kept.faults[0]}`}`);
                };
                const args = ['run', 'matrix.json', '--fresh', '--force', '--no-shots', '--screen', screen, '--port', String(box.port), '--origin', box.origin, '--out', path.join(at, 'walk', 'result.json')];
                for (const k of ['settle', 'timeout']) if (v[k]) args.push(`--${k}`, v[k]);
                if (user !== GUEST) args.push('--as', user);
                const plan = JSON.stringify({ name: config.name, keep_going: true, steps });
                const code = await (env.walk ?? walk)(args, {
                    ...env, onStep, DESK_WALK_SSH: box.ssh_command ?? '', out: line => { try { const j = JSON.parse(line); stopped = j.error ?? (j.faults ?? []).filter(f => ['sign_in', 'walk_stopped'].includes(f.fault)).map(f => f.note).join('; '); } catch { stopped = ''; } },
                    readFile: async (f, enc) => { if (f === 'matrix.json') return plan; return (env.readFile ?? (async (a, b) => readFileSync(a, b)))(f, enc); },
                });
                if (finished < total) { left += total - finished; say(`${box.name} ${screen} ${user}: ${total - finished} cells stay open${stopped ? ` (${stopped})` : ` (the walk ended with ${code})`}. Start the same command again.`); }
            }
        }
    }

    const cells = readCells(folder);
    mkdirSync(folder, { recursive: true });
    writeFileSync(path.join(folder, 'summary.json'), JSON.stringify({ matrix: config.name, cells: cells.length, as_expected: cells.filter(c => c.ok).length, open: left, rows: summaryOf(cells), faults: cells.filter(c => !c.ok) }, null, 1) + '\n');
    writeFileSync(path.join(folder, 'summary.md'), summaryText(config.name, cells));
    say(`${cells.length} cells, ${cells.filter(c => c.ok).length} as expected, ${left} open. ${path.join(folder, 'summary.md')}`);
    return left || cells.some(c => !c.ok) ? 1 : 0;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    process.exitCode = await run(process.argv.slice(2));
}

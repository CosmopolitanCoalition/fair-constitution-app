#!/usr/bin/env node
// Lane learn-text (W-0708): which pages of the page registry have Learn text.
//
//   node scripts/learn/learn_coverage.mjs           prints every page row and whether it has Learn text
//   node scripts/learn/learn_coverage.mjs --missing prints only the pages without Learn text
//   node scripts/learn/learn_coverage.mjs --json    prints the same rows as JSON
//
// A page has Learn text when one of these is true:
//   - it has an entry in resources/js/registry/pageLearn.js (text written for the page row), or
//   - its route calls a controller method that passes SurfaceMeta::for('<id>') and that surface id
//     has an authored entry in resources/js/registry/education.js.
// The Learn drawer (Components/ShellV2/LearnFlyout.vue) shows the same two sources in the same order.
//
// The script reads the route files and the controllers as text. It never runs PHP. A route it
// cannot follow counts as "no Learn text", so the list can only be too long, never too short.
// tests/js/learnCoverage.test.mjs pins the list of pages without Learn text.
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { PAGES } from '../../resources/js/registry/surfaces.js';
import { EDUCATION_BY_SURFACE } from '../../resources/js/registry/education.js';
import { PAGE_LEARN } from '../../resources/js/registry/pageLearn.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (rel) => readFileSync(path.join(ROOT, rel), 'utf8');

/** The path part of an address, without its query and its anchor. */
export const pathOf = (href) => String(href).split(/[?#]/)[0];

/**
 * The GET routes of one route file: address, controller class and method.
 * A group's prefix is added to the routes inside it. `$x = Foo::class;` lines are followed.
 */
export function readRoutes(rel) {
    const text = read(rel);
    const uses = {};
    for (const m of text.matchAll(/^use\s+([A-Za-z0-9_\\]+?)(?:\s+as\s+([A-Za-z0-9_]+))?;/gm)) {
        const full = m[1];
        uses[m[2] ?? full.split('\\').pop()] = full;
    }
    const resolve = (name) => {
        const clean = name.replace(/^\\/, '');
        if (clean.includes('\\')) return clean;
        return uses[clean] ?? null;
    };
    const vars = {};
    const groups = [];
    const found = [];
    let depth = 0;
    const noStrings = (line) => line.replace(/'(?:[^'\\]|\\.)*'/g, "''");
    for (const raw of text.split('\n')) {
        const line = raw.replace(/^\s*\/\/.*$/, '');
        if (/->group\(\s*(static\s+)?function/.test(line)) {
            const prefix = line.match(/prefix\('([^']*)'\)/);
            groups.push({ depth, prefix: prefix ? prefix[1] : '' });
        }
        const assign = line.match(/\$([A-Za-z0-9_]+)\s*=\s*\\?([A-Za-z0-9_\\]+)::class/);
        if (assign) vars[assign[1]] = resolve(assign[2]);
        const get = line.match(/Route::get\(\s*'([^']*)'\s*,\s*\[\s*(\$[A-Za-z0-9_]+|\\?[A-Za-z0-9_\\]+::class)\s*,\s*'([A-Za-z0-9_]+)'/);
        // An invokable controller: Route::get('/x', Foo::class).
        const invokable = get ? null : line.match(/Route::get\(\s*'[^']*'\s*,\s*(\$[A-Za-z0-9_]+|\\?[A-Za-z0-9_\\]+::class)\s*\)/);
        const bare = line.match(/Route::get\(\s*'([^']*)'/);
        if (bare) {
            const parts = [...groups.map((g) => g.prefix), bare[1]].filter(Boolean);
            const address = ('/' + parts.join('/')).replace(/\/+/g, '/').replace(/(.)\/$/, '$1');
            let controller = null;
            let method = null;
            const named = get ? get[2] : invokable?.[1];
            if (named) {
                controller = named.startsWith('$') ? (vars[named.slice(1)] ?? null) : resolve(named.replace(/::class$/, ''));
                method = get ? get[3] : '__invoke';
            }
            found.push({ address, controller, method });
            // /legislature/{sub?} is also the page /legislature.
            if (/\/\{[^}]+\?\}$/.test(address)) found.push({ address: address.replace(/\/\{[^}]+\?\}$/, '') || '/', controller, method });
        }
        for (const ch of noStrings(line)) {
            if (ch === '{') depth++;
            else if (ch === '}') {
                depth--;
                while (groups.length && groups[groups.length - 1].depth === depth) groups.pop();
            }
        }
    }
    return found;
}

/** The body of one public method of a PHP class file, as text, or null. */
export function methodBody(source, method) {
    const start = source.search(new RegExp('function\\s+' + method + '\\s*\\('));
    if (start < 0) return null;
    const open = source.indexOf('{', source.indexOf(')', start));
    if (open < 0) return null;
    let depth = 0;
    for (let i = open; i < source.length; i++) {
        if (source[i] === '{') depth++;
        else if (source[i] === '}') {
            depth--;
            if (depth === 0) return source.slice(open, i + 1);
        }
    }
    return null;
}

/** The controller file of a class name under App\, or null. */
function classFile(className) {
    if (!className || !className.startsWith('App\\')) return null;
    const rel = 'app/' + className.slice(4).replace(/\\/g, '/') + '.php';
    return existsSync(path.join(ROOT, rel)) ? rel : null;
}

/**
 * Setup flow (W-0790): the component of a setup step page. /setup/walk/{step} renders the
 * component its step handler names (app/Services/Setup/Steps/<slug>.php, component()), either as
 * a string or as a class constant COMPONENT of a handler of the same folder.
 */
export function stepComponent(step) {
    const slug = String(step).replace('.', '_');
    const rel = `app/Services/Setup/Steps/${slug}.php`;
    if (!/^[A-Za-z0-9_]+$/.test(slug) || !existsSync(path.join(ROOT, rel))) return null;
    const body = methodBody(read(rel), 'component') ?? '';
    const literal = body.match(/return\s+'([^']+)'/);
    if (literal) return literal[1];
    const constant = body.match(/return\s+(?:self|static|([A-Za-z0-9_]+))::COMPONENT/);
    if (!constant) return null;
    const owner = constant[1] ? `app/Services/Setup/Steps/${constant[1]}.php` : rel;
    if (!existsSync(path.join(ROOT, owner))) return null;
    return read(owner).match(/const\s+COMPONENT\s*=\s*'([^']+)'/)?.[1] ?? null;
}

/** What one route renders: the Inertia component and the surface id, when the method names them. */
export function routeTarget(route, href = null) {
    const file = classFile(route.controller);
    if (!file || !route.method) return { component: null, surface: null, file };
    const source = read(file);
    // The real page of one setup step: the handler of the step names the component.
    if (route.controller === 'App\\Http\\Controllers\\Setup\\StepController' && href) {
        const step = pathOf(href).split('/').pop();
        return { component: stepComponent(step), surface: null, file };
    }
    let body = methodBody(source, route.method) ?? '';
    // Follow the helpers of the same class that the method calls, one level deep.
    for (const call of body.matchAll(/\$this->([A-Za-z0-9_]+)\(/g)) {
        body += methodBody(source, call[1]) ?? '';
    }
    const component = body.match(/Inertia::render\(\s*'([^']+)'/)?.[1] ?? null;
    let surface = body.match(/SurfaceMeta::for\(\s*'([^']+)'/)?.[1] ?? null;
    // A standalone page (the sign-in pages) provides its surface id itself.
    if (!surface && component && existsSync(path.join(ROOT, 'resources/js/Pages', component + '.vue'))) {
        surface = read('resources/js/Pages/' + component + '.vue').match(/provide\(\s*'cga:surface'\s*,\s*ref\(\s*\{\s*id:\s*'([^']+)'/)?.[1] ?? null;
    }
    return { component, surface, file };
}

let routeCache = null;
/**
 * Every GET route of routes/web.php, routes/auth.php and the lane files routes/setup_v2/*.php
 * (web.php loads them), by address. The first route wins.
 */
export function routesByAddress() {
    if (routeCache) return routeCache;
    routeCache = new Map();
    const lanes = readdirSync(path.join(ROOT, 'routes/setup_v2')).filter((f) => f.endsWith('.php')).sort().map((f) => 'routes/setup_v2/' + f);
    for (const rel of ['routes/web.php', 'routes/auth.php', ...lanes]) {
        for (const route of readRoutes(rel)) {
            if (!routeCache.has(route.address)) routeCache.set(route.address, route);
        }
    }
    return routeCache;
}

/**
 * The setup route whose address has parameters (/setup/walk/{step}, /setup/stage/{id}) and
 * matches a path, or null. It is read only when no route has the exact address.
 */
export function routeForPattern(routes, address) {
    for (const [pattern, route] of routes) {
        // Only the setup pages: their step and stage addresses carry the step id.
        if (!pattern.includes('{') || !pattern.startsWith('/setup/')) continue;
        const re = new RegExp('^' + pattern.split('/').map((part) => (/^\{[^}]+\}$/.test(part) ? '[^/]+' : part.replace(/[.*+?^$()|[\]\\]/g, '\\$&'))).join('/') + '$');
        if (re.test(address)) return route;
    }
    return null;
}

/** One row per page of the registry that has an address: id, href, area, and where its Learn text comes from. */
export function learnCoverage() {
    const routes = routesByAddress();
    return PAGES.filter((page) => page.href && page.href.startsWith('/')).map((page) => {
        const route = routes.get(pathOf(page.href)) ?? routeForPattern(routes, pathOf(page.href));
        const target = route ? routeTarget(route, page.href) : { component: null, surface: null, file: null };
        let source = null;
        if (PAGE_LEARN[page.id]) source = 'page';
        else if (target.surface && EDUCATION_BY_SURFACE[target.surface]) source = 'surface:' + target.surface;
        return {
            id: page.id,
            href: page.href,
            area: page.area,
            component: target.component,
            controller: target.file,
            surface: target.surface,
            source,
            covered: source !== null,
        };
    });
}

/** The ids of the pages without Learn text, sorted. */
export function pagesWithoutLearn() {
    return learnCoverage().filter((row) => !row.covered).map((row) => row.id).sort();
}

const invoked = process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url;
if (invoked) {
    const rows = learnCoverage();
    const args = new Set(process.argv.slice(2));
    const shown = args.has('--missing') ? rows.filter((row) => !row.covered) : rows;
    if (args.has('--json')) {
        console.log(JSON.stringify(shown, null, 2));
    } else {
        for (const row of shown) {
            const mark = row.covered ? 'yes' : 'NO ';
            console.log(`${mark}  ${row.id.padEnd(34)} ${row.href.padEnd(40)} ${row.source ?? ''}`);
        }
        const missing = rows.filter((row) => !row.covered).length;
        console.log(`\n${rows.length} pages. ${rows.length - missing} with Learn text. ${missing} without.`);
    }
}

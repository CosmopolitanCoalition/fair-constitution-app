// @ts-check
// The accessibility and language sweep. One command, many short runs.
//
//   node tests/browser/sweep/sweep.mjs --base http://localhost:8080 --out FOLDER [options]
//
//   --slice i/n        do part i of n of the pages (all variants of a page are in one part)
//   --pages a,b        only these pages: an address (/economy), a route (/bills/{bill}) or a file
//                      with one of them per line
//   --variants a,b     only these: desktop phone en-XA rtl long wide ar de zh-Hans
//   --real all         the real languages (ar, de, zh-Hans) on every page. Without it they run on a
//                      sample (variants.mjs, realSample) and on every page that --pages names.
//   --sessions a,b     guest, signed (default: both; signed needs a sign-in, see below)
//   --list FILE        the page list (default tests/browser/roster/page-list.json)
//   --state FILE       the kept sign-in of the browser, written by tests/browser/signin.mjs
//   --browsers n       at most n browsers (default: what the free memory allows, 2 at the most)
//   --minutes n        start no new page after n minutes. The next run goes on from there.
//   --again            check pages that are done already once more
//   --browser-args "a b"  more arguments for the start of the browser, for example
//                      "--disable-gpu --disable-software-rasterizer" on a computer with a weak graphics driver
//   --plan             print the number of pages, units and slices, and stop
//
// Results: FOLDER/pages/<address>__<session>__<variant>.json, one file for each unit. A unit with a
// file is done, so the same command goes on where it stopped. FOLDER/summary.json is made by
// tests/browser/sweep/report.mjs.
//
// Read only. The browser sends GET requests alone: every other request is held back and listed in
// the result. No control is pressed; the keyboard walk uses the Tab key.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from '@playwright/test';
import { browserOf } from './browser.mjs';
import { axe, cutText, installHelpers, keyboardWalk, tooWide, unmarkedText } from './checks.mjs';
import { pseudoCatalog } from './pseudo.mjs';
import { ALL, DESKTOP, PHONE, VARIANTS, fileOf, slice, units } from './variants.mjs';
import { PAGE_LIST } from './pages.mjs';
import { LOCALES } from '../../../resources/js/i18n/locales.generated.js';

export const VERSION = 2;
const GB = 1024 ** 3;
const NEED_FREE = Number(process.env.CGA_SWEEP_MIN_FREE_GB || 0.6) * GB; // below this no new page starts
const NEED_OPEN = Number(process.env.CGA_SWEEP_MIN_FREE_OPEN_GB || 0.3) * GB; // the same with the browser open: its memory is taken already
const PER_BROWSER = Number(process.env.CGA_SWEEP_BROWSER_GB || 0.6) * GB;
const WALLS = ['/login', '/register', '/operator/login'];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function options(argv) {
    const o = {};
    for (let i = 0; i < argv.length; i++) {
        if (!argv[i].startsWith('--')) throw new Error(`unknown word: ${argv[i]}`);
        const name = argv[i].slice(2);
        o[name] = ['again', 'plan'].includes(name) ? true : argv[++i];
    }
    const known = ['base', 'out', 'slice', 'pages', 'variants', 'sessions', 'list', 'state', 'browsers', 'minutes', 'again', 'plan', 'channel', 'real', 'browser-args'];
    for (const k of Object.keys(o)) if (!known.includes(k)) throw new Error(`unknown option: --${k}`);
    return o;
}

/** The page asks for one word list per language. This gives the answer for the variant. */
async function wordList(route, code, variant, kept) {
    const read = async (c) => {
        if (!kept.has('list:' + c)) {
            const res = await route.fetch({ url: new URL(`/i18n/${c}.json`, route.request().url()).href });
            kept.set('list:' + c, res.ok() ? await res.json() : null);
        }
        return kept.get('list:' + c);
    };
    if (!variant.pseudo || code !== variant.lang) return null;
    const key = 'pseudo:' + variant.pseudo;
    if (!kept.has(key)) kept.set(key, Buffer.from(JSON.stringify(pseudoCatalog(await read('en'), variant.pseudo))));
    return kept.get(key);
}

/** Every request of the browser goes through here: GET only, and the files of the build come from memory. */
async function guard(context, base, variant, kept, held) {
    const origin = new URL(base).origin;
    await context.route('**/*', async (route) => {
        const req = route.request();
        const url = new URL(req.url());
        try {
            if (!['GET', 'HEAD', 'OPTIONS'].includes(req.method())) {
                held.push(`${req.method()} ${url.pathname}`);
                return await route.fulfill({ status: 204, body: '' });
            }
            if (url.origin !== origin) return await route.continue();
            const list = url.pathname.match(/^\/i18n\/([A-Za-z-]+)\.json$/);
            if (list) {
                const body = await wordList(route, list[1], variant, kept);
                if (body) return await route.fulfill({ status: 200, contentType: 'application/json', body });
            }
            if (/^\/(build|i18n|fonts|app-icons)\//.test(url.pathname)) {
                if (!kept.has(url.pathname)) {
                    const res = await route.fetch();
                    if (!res.ok()) return await route.fulfill({ response: res });
                    const headers = { ...res.headers() };
                    delete headers['content-encoding'];
                    delete headers['content-length'];
                    kept.set(url.pathname, { status: 200, headers, body: await res.body() });
                }
                return await route.fulfill(kept.get(url.pathname));
            }
            return await route.continue();
        } catch {
            return route.abort().catch(() => {});
        }
    });
}

/**
 * Before the app starts: the look and the language of the variant go into the page the server sent.
 * This works the same for a guest and for a person with saved choices, and it changes nothing on the box.
 */
function dressPage({ theme, lang, dir, change }) {
    document.addEventListener('readystatechange', () => {
        if (document.readyState !== 'interactive') return;
        const root = document.documentElement;
        root.setAttribute('data-theme', theme);
        const app = document.getElementById('app');
        window.__sweepProps = app?.dataset.page || '';
        if (!app?.dataset.page) return;
        try {
            const page = JSON.parse(app.dataset.page);
            const look = { theme, contrast: 'normal', scheme: 'standard', text: 'normal' };
            page.props.theme = theme;
            page.props.appearance = { ...(page.props.appearance || {}), values: look, chosen: look, display: false, person: false };
            if (change) page.props.locale = lang;
            app.dataset.page = JSON.stringify(page);
        } catch { /* a page with no app keeps what the server sent */ }
        if (change) {
            root.lang = lang;
            root.dir = dir;
        }
    });
}

/** The texts of the server word list (lang/en.json), and a test whether a text on the page is one of them. */
let serverWords = null;
export function inServerWords(text) {
    if (!serverWords) {
        const flat = (s) => s.replace(/\s+/g, ' ').trim();
        const all = Object.values(JSON.parse(fs.readFileSync(new URL('../../../lang/en.json', import.meta.url), 'utf8'))).filter((v) => typeof v === 'string').flatMap((v) => v.split('|')).map(flat);
        serverWords = {
            exact: new Set(all),
            open: all.filter((v) => /:[a-z_]+/i.test(v) && /\p{L}{3}/u.test(v.replace(/:[a-z_]+/gi, ''))).map((v) => new RegExp('^' + v.split(/:[a-z_]+/i).map((x) => x.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.+?') + '$', 'iu')),
        };
    }
    return serverWords.exact.has(text) || serverWords.open.some((re) => re.test(text));
}

/** Data as the page shows it: a JSON text holds \\u200e and \\/ where the page holds the sign itself. */
const plainData = (parts) => parts.map((x) => { try { return JSON.stringify(JSON.parse(x)); } catch { return x; } }).join('\n').replace(/\\"/g, '"').replace(/\\n/g, ' ').replace(/\s+/g, ' ');

/** Wait until the app is on the page, or say why it is not. */
async function settle(page) {
    const state = await page
        .waitForFunction(
            () => {
                const loader = document.getElementById('initial-page-loading');
                if (loader?.getAttribute('role') === 'alert') return 'the app did not start (the start failure notice shows)';
                if (loader) return false;
                return [...document.querySelectorAll('main, [role="main"], form, h1')].some((el) => (el.textContent || '').trim()) ? 'ready' : false;
            },
            null,
            { timeout: 40_000 },
        )
        .then((h) => h.jsonValue())
        .catch(() => 'no page after 40 seconds');
    if (state !== 'ready') return state;
    await page.waitForLoadState('networkidle', { timeout: 3_000 }).catch(() => {});
    return 'ready';
}

async function look(page, set) {
    await page.evaluate((s) => {
        for (const [k, v] of Object.entries(s)) document.documentElement.setAttribute('data-' + k, v);
    }, set);
    await sleep(60);
}

const COLOR = ['color-contrast', 'link-in-text-block'];

/** All checks of one unit. */
async function checkPage(page, unit, data) {
    const v = VARIANTS[unit.variant];
    const r = {};
    await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; scroll-behavior: auto !important; caret-color: auto; }' });
    await installHelpers(page);
    r.too_wide = await tooWide(page);
    if (!v.pseudo && !v.real) {
        r.axe = await axe(page);
        const other = v.theme === 'dark' ? 'light' : 'dark';
        r.looks = {};
        await look(page, { theme: other });
        r.looks[other] = await axe(page, COLOR);
        await look(page, { contrast: 'high' });
        r.looks[`${other}, high contrast`] = await axe(page, COLOR);
        await look(page, { theme: v.theme });
        r.looks[`${v.theme}, high contrast`] = await axe(page, COLOR);
        await look(page, { contrast: 'normal', text: 'largest' });
        r.largest_text = { too_wide: await tooWide(page), cut: await cutText(page) };
        await look(page, { text: 'normal' });
        r.cut = await cutText(page);
        r.keyboard = await keyboardWalk(page);
        return r;
    }
    r.cut = await cutText(page);
    if (v.real) r.axe = await axe(page);
    if (unit.variant === 'en-XA') r.no_mark = await unmarkedText(page, data(), LOCALES.map((l) => l.endonym));
    if (r.no_mark) for (const p of r.no_mark.server.parts) p.in_server_words = inServerWords(p.text);
    await page.setViewportSize(v.at.width === PHONE.width ? DESKTOP : PHONE);
    await sleep(150);
    r.other_width = { width: DESKTOP.width, too_wide: await tooWide(page), cut: await cutText(page) };
    return r;
}

async function runUnit(browser, unit, o, kept) {
    const v = VARIANTS[unit.variant];
    const result = { version: VERSION, base: o.base, url: unit.url, uri: unit.uri, components: unit.components, session: unit.session, variant: unit.variant, state: '', at: new Date().toISOString() };
    if (unit.variant === 'sign-in') {
        // The page asks for a sign-in. The guest must meet the sign-in page, not an error and not the page.
        const res = await fetch(o.base + unit.url, { redirect: 'manual', headers: { Accept: 'text/html' }, signal: AbortSignal.timeout(60_000) });
        if ([502, 504].includes(res.status)) throw new Error(`the box answers ${res.status}`);
        const to = (res.headers.get('location') || '').replace(o.base, '');
        result.state = WALLS.includes(to.split('?')[0]) ? 'sign-in page' : 'not opened';
        if (result.state === 'not opened') result.reason = `a guest gets ${res.status}${to ? ' to ' + to : ''}, not the sign-in page`;
        return result;
    }
    const held = [];
    const errors = [];
    const answers = [];
    const context = await browser.newContext({
        baseURL: o.base,
        viewport: v.at,
        colorScheme: v.theme,
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
        locale: v.real ? v.lang : 'en-US',
        ...(unit.session === 'signed' ? { storageState: o.state } : {}),
    });
    try {
        await guard(context, o.base, v, kept, held);
        const page = await context.newPage();
        page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 200)));
        page.on('response', async (res) => {
            if (unit.variant !== 'en-XA' || !/json/.test(res.headers()['content-type'] || '') || /\/i18n\//.test(res.url())) return;
            answers.push(await res.text().catch(() => ''));
        });
        page.on('dialog', (d) => d.dismiss().catch(() => {}));
        if (v.device) await page.addInitScript((d) => { try { localStorage.setItem('cga.deviceMode', d); } catch { /* storage is closed */ } }, v.device);
        await page.addInitScript(dressPage, { theme: v.theme, lang: v.lang, dir: v.dir, change: v.lang !== 'en' });
        const res = await page.goto(unit.url, { waitUntil: 'domcontentloaded', timeout: 60_000 });
        const got = new URL(page.url()).pathname;
        result.http = res?.status() ?? 0;
        if (got !== unit.url) {
            result.shown_at = got;
            result.state = WALLS.includes(got) ? 'sign-in page' : 'sends on';
            result.reason = WALLS.includes(got) && unit.session === 'signed' ? 'a signed-in person gets the sign-in page' : `the box sends the visitor to ${got}`;
            return result;
        }
        // The program behind the web server is away for a moment. The page is read again, at the next run or now.
        if ([502, 504].includes(result.http)) throw new Error(`the box answers ${result.http}`);
        if (result.http >= 400 && result.http !== unit.says) {
            result.state = 'not opened';
            result.reason = `the box answers ${result.http}`;
            return result;
        }
        const ready = await settle(page);
        if (ready !== 'ready') {
            result.state = 'not opened';
            result.reason = ready;
            return result;
        }
        const now = new URL(page.url()).pathname;
        if (now !== unit.url) result.shown_at = now;
        const shown = await page.evaluate(() => ({ lang: document.documentElement.lang, dir: document.documentElement.dir, title: document.title }));
        result.shown = shown;
        if (v.device) result.device = await page.evaluate(() => document.documentElement.dataset.device || '');
        const props = await page.evaluate(() => window.__sweepProps || '');
        // A page that the server writes itself has no app data: all its text is text of the server.
        if (!props && unit.variant === 'en-XA') answers.push(await page.evaluate(() => document.title + ' ' + document.body.innerText + ' ' + [...document.querySelectorAll('[aria-label], [title], [placeholder], img[alt]')].map((e) => ['aria-label', 'title', 'placeholder', 'alt'].map((a) => e.getAttribute(a) || '').join(' ')).join(' ')));
        result.findings = await checkPage(page, unit, () => plainData([props, ...answers]));
        // A page that the server writes itself takes a language from the server only. The test languages are no languages of the server.
        if ((props || !v.pseudo) && (shown.dir !== v.dir || (v.lang !== 'en' && shown.lang !== v.lang))) result.findings.language = { asked: `${v.lang} ${v.dir}`, shown: `${shown.lang} ${shown.dir}` };
        result.state = 'checked';
    } finally {
        if (held.length) result.held_back = [...new Set(held)];
        if (errors.length) result.page_errors = [...new Set(errors)].slice(0, 10);
        // The box renews the sign-in on each page. A browser keeps the renewed cookie, so the kept sign-in does too.
        if (unit.session === 'signed' && result.state === 'checked') {
            const state = await context.storageState().catch(() => null);
            if (state?.cookies.length) {
                fs.writeFileSync(o.state + '.part', JSON.stringify(state), { mode: 0o600 });
                fs.renameSync(o.state + '.part', o.state);
            }
        }
        await context.close().catch(() => {});
    }
    return result;
}

function pickPages(list, wanted) {
    if (!wanted) return list;
    const names = fs.existsSync(wanted) ? fs.readFileSync(wanted, 'utf8').split(/\r?\n/) : wanted.split(',');
    const want = new Set(names.map((s) => s.trim()).filter(Boolean).map((s) => (s.startsWith('/') ? s : '/' + s)));
    const hit = new Set();
    const routes = list.routes
        .map((r) => ({ ...r, pages: r.pages.filter((p) => [r.uri, p.url].some((x) => want.has(x) && hit.add(x))) }))
        .filter((r) => r.pages.length);
    for (const w of want) {
        if (hit.has(w)) continue;
        const known = list.routes.find((r) => r.uri === w);
        console.log(`${w} is not swept: ${known ? known.reason : 'it is not in the page list'}`);
    }
    return { ...list, routes };
}

const clock = (ms) => {
    const s = Math.round(ms / 1000);
    return s < 90 ? `${s}s` : s < 5400 ? `${Math.floor(s / 60)}m ${String(s % 60).padStart(2, '0')}s` : `${Math.floor(s / 3600)}h ${String(Math.floor((s % 3600) / 60)).padStart(2, '0')}m`;
};

export async function sweep(o, print = console.log) {
    if (!o.base || !o.out) throw new Error('--base and --out are needed');
    o.base = o.base.replace(/\/$/, '');
    const list = pickPages(JSON.parse(fs.readFileSync(o.list || PAGE_LIST, 'utf8')), o.pages);
    const variants = o.variants ? o.variants.split(',') : ALL;
    for (const v of variants) if (!VARIANTS[v]) throw new Error(`unknown variant: ${v}`);
    const asked = o.sessions ? o.sessions.split(',') : ['guest', 'signed'];
    for (const s of asked) if (!['guest', 'signed'].includes(s)) throw new Error(`unknown session: ${s}`);
    const canSign = !!o.state && fs.existsSync(o.state);
    if (asked.includes('signed') && o.state && !canSign) throw new Error(`no kept sign-in at ${o.state}. Run tests/browser/signin.mjs first.`);
    const sessions = asked.filter((s) => s !== 'signed' || canSign);
    const [i, n] = (o.slice || '1/1').split('/').map(Number);
    if (!(i >= 1 && n >= i)) throw new Error('--slice is i/n, for example 2/8');

    if (o.real && !['all', 'sample'].includes(o.real)) throw new Error('--real is all or sample');
    const real = o.real || (o.pages ? 'all' : 'sample');
    const work = slice(units(list, { sessions, variants, real }), i, n);
    const waiting = asked.includes('signed') && !canSign ? slice(units(list, { sessions: ['signed'], variants, real }), i, n).length : 0;
    const dir = path.join(o.out, 'pages');
    fs.mkdirSync(dir, { recursive: true });
    const isDone = (u) => {
        try {
            const r = JSON.parse(fs.readFileSync(path.join(dir, fileOf(u)), 'utf8'));
            return r.version === VERSION && r.state !== 'error';
        } catch {
            return false;
        }
    };
    const todo = o.again ? work : work.filter((u) => !isDone(u));
    const noAddress = list.routes.filter((r) => !r.pages.length).length;
    print(`slice ${i}/${n}: ${new Set(work.map((u) => u.url)).size} addresses, ${work.length} units, ${work.length - todo.length} done before, ${todo.length} to do. ${noAddress} routes have no address (see the page list).`);
    if (waiting) print(`${waiting} signed-in units wait: no kept sign-in was given (--state).`);
    if (o.plan || !todo.length) return { done: 0, left: todo.length, waiting };

    const cap = Math.max(1, Number(o.browsers || 2));
    const count = Math.max(1, Math.min(cap, todo.length, Math.floor((os.freemem() - NEED_FREE) / PER_BROWSER)));
    const which = browserOf(o);
    print(`${count} browser(s), ${(os.freemem() / GB).toFixed(1)} GB of memory free, browser ${which.channel || path.basename(which.executablePath)}.`);

    const started = Date.now();
    const stopAt = o.minutes ? started + Number(o.minutes) * 60_000 : Infinity;
    let next = 0;
    let done = 0;
    let stop = '';
    let away = 0;
    const spent = { browser: 0, units: 0 };
    const kept = new Map(); // the files of the build and the word lists, shared by the browsers
    async function lane() {
        let browser = null;
        let used = 0;
        const open = () => chromium.launch({ headless: true, ...which, args: ['--disable-dev-shm-usage', '--mute-audio', ...String(o['browser-args'] || '').split(' ').filter(Boolean)] });
        try {
            while (next < todo.length && !stop) {
                if (Date.now() > stopAt) { stop = 'the time is up'; break; }
                // The check of a sign-in page is one request with no browser, so it does not wait for memory.
                const light = todo[next].variant === 'sign-in';
                for (let waited = 0; !light && os.freemem() < (browser?.isConnected() ? NEED_OPEN : NEED_FREE); waited += 5) {
                    if (waited === 0) print(`waiting: ${(os.freemem() / GB).toFixed(2)} GB of memory free`);
                    // An open browser that waits a minute gives its memory back.
                    if (waited === 60) { await browser?.close().catch(() => {}); browser = null; }
                    if (waited >= 300) { stop = 'too little memory for 5 minutes'; break; }
                    await sleep(5000);
                }
                if (stop) break;
                if (next >= todo.length) break;
                const unit = todo[next++];
                const t = Date.now();
                let result;
                for (let turn = 1; turn <= 2; turn++) {
                    try {
                        if (unit.variant !== 'sign-in' && (!browser || !browser.isConnected() || used >= 60)) {
                            await browser?.close().catch(() => {});
                            browser = await open();
                            used = 0;
                        }
                        used++;
                        result = await runUnit(browser, unit, o, kept);
                        break;
                    } catch (e) {
                        // A page that breaks the browser gets one more try in a new one.
                        await browser?.close().catch(() => {});
                        browser = null;
                        result = { version: VERSION, base: o.base, ...unit, state: 'error', reason: String(e.message).split('\n')[0].slice(0, 300) };
                    }
                }
                away = result.state === 'error' ? away + 1 : 0;
                if (away >= 5) stop = 'five pages in a row did not open: the box is away';
                result.seconds = Math.round((Date.now() - t) / 100) / 10;
                const file = path.join(dir, fileOf(unit));
                fs.writeFileSync(file + '.part', JSON.stringify(result, null, 1));
                fs.renameSync(file + '.part', file);
                done++;
                if (unit.variant !== 'sign-in') { spent.browser += result.seconds; spent.units++; }
                const gone = Date.now() - started;
                print(`[${done}/${todo.length}] ${unit.session} ${unit.url} ${unit.variant}: ${result.state}${result.reason ? ' (' + result.reason + ')' : ''} ${result.seconds}s | elapsed ${clock(gone)}, left about ${clock((gone / done) * (todo.length - done))}`);
            }
        } finally {
            await browser?.close().catch(() => {});
        }
    }
    await Promise.all(Array.from({ length: count }, lane));
    const wall = Date.now() - started;
    print(`${stop ? 'stopped: ' + stop + '. ' : ''}${done} units in ${clock(wall)}, ${todo.length - done} left. ${spent.units ? (spent.browser / spent.units).toFixed(1) + 's of browser time for each unit.' : ''}`);
    return { done, left: todo.length - done, waiting, wall, perUnit: spent.units ? spent.browser / spent.units : 0 };
}

if (process.argv[1] && path.basename(process.argv[1]) === 'sweep.mjs') {
    sweep(options(process.argv.slice(2)))
        .then((r) => process.exit(r.left && !process.argv.includes('--plan') ? 3 : 0))
        .catch((e) => {
            console.error(e.message);
            process.exit(1);
        });
}

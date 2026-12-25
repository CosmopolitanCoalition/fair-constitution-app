// @ts-check
// Tests of the accessibility sweep against a small made-up app with known faults.
//   node --test tests/browser/sweep/sweep.test.mjs
// Needs one headless browser. It opens no box and no database.
import test, { after, before } from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { fill, pageRoutes, routePattern } from './pages.mjs';
import { pseudoText } from './pseudo.mjs';
import { faultsOf, summarize } from './report.mjs';
import { ALL, fileOf, realSample, slice, units } from './variants.mjs';
import { sweep } from './sweep.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WORDS = { save: 'Save the changes', head: 'Election results', n: '{n} vote | {n} votes' };
const posts = [];

const shell = (body, locale = 'en', props = {}) => `<!DOCTYPE html><html lang="${locale}" dir="ltr"><head><title>x</title><style>
  body { margin: 0 } :focus-visible { outline: 3px solid #000 } .none:focus-visible { outline: none } .wide { width: 700px } .cut { width: 60px; overflow: hidden; white-space: nowrap }
</style></head><body><div id="initial-page-loading">Loading</div><div id="app" data-page='${JSON.stringify({ props: { locale, ...props } })}'></div>
<script type="module">
  const locale = JSON.parse(document.getElementById('app').dataset.page).props.locale;
  const words = await (await fetch('/i18n/' + locale + '.json')).json();
  await fetch('/api/seen', { method: 'POST' }).catch(() => {});
  document.title = words.head;
  document.getElementById('app').innerHTML = ${JSON.stringify(body)}.replace(/%(\\w+)%/g, (_, k) => words[k]);
  document.getElementById('initial-page-loading').remove();
  document.getElementById('trap')?.addEventListener('keydown', (e) => { if (e.key === 'Tab') e.preventDefault(); });
</script></body></html>`;

const PAGES = {
    '/good': shell('<main><h1>%head%</h1><a href="/good">%save%</a> <button>%save%</button><p>Anna Berg</p></main>', 'en', { person: 'Anna Berg' }),
    '/bad': shell('<main><h1>%head%</h1><button class="none">%save%</button><button></button><div class="wide">%head%</div><p class="cut">%save%</p><p>Written in the code</p><p style="color:#ccc;background:#fff">%save%</p><input id="trap" aria-label="%save%"><a href="/good">%save%</a></main>'),
    '/login': '<!DOCTYPE html><html lang="en"><head><title>Sign in</title></head><body><main><h1>Sign in</h1><form method="post" action="/login"><input name="email" type="email" aria-label="a"><input name="password" type="password" aria-label="b"><button type="submit">Go</button></form></main></body></html>',
};

let base = '';
let server;
let out;
before(async () => {
    out = fs.mkdtempSync(path.join(os.tmpdir(), 'sweep-test-'));
    server = http.createServer((req, res) => {
        const signed = /who=owner/.test(req.headers.cookie || '');
        const send = (code, body, type = 'text/html', more = {}) => res.writeHead(code, { 'Content-Type': type, ...more }).end(body);
        if (req.method === 'POST') {
            posts.push(req.url);
            let body = '';
            req.on('data', (d) => (body += d));
            req.on('end', () => (req.url === '/login' && body === 'email=owner%40example.org&password=made-up-test-value' ? send(302, '', 'text/html', { Location: '/good', 'Set-Cookie': 'who=owner; Path=/' }) : send(302, '', 'text/html', { Location: '/login' })));
            return;
        }
        if (/^\/i18n\/(en|ar|de|zh-Hans)\.json$/.test(req.url)) return send(200, JSON.stringify(WORDS), 'application/json');
        if (req.url === '/mine') return signed ? send(200, PAGES['/good']) : send(302, '', 'text/html', { Location: '/login' });
        if (PAGES[req.url]) return send(200, PAGES[req.url]);
        return send(404, 'no');
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    base = `http://127.0.0.1:${server.address().port}`;
});
after(() => {
    server.close();
    fs.rmSync(out, { recursive: true, force: true });
});

const list = {
    routes: [
        { uri: '/bad', access: 'guest', components: ['Try/Bad'], pages: [{ url: '/bad' }] },
        { uri: '/good', access: 'guest', components: ['Try/Good'], pages: [{ url: '/good' }] },
        { uri: '/gone', access: 'guest', components: ['Try/Gone'], pages: [{ url: '/gone' }] },
        { uri: '/mine', access: 'signed', components: ['Mine/Page'], pages: [{ url: '/mine' }] },
        { uri: '/x/{y}', access: 'guest', components: ['Try/X'], pages: [], reason: 'no record found for y' },
    ],
};
const read = (url, session, variant) => JSON.parse(fs.readFileSync(path.join(out, 'pages', fileOf({ url, session, variant })), 'utf8'));

test('the test languages keep names, links and plural bars', () => {
    assert.equal(pseudoText('{n} vote | {n} votes', 'rtl'), '⟦{n} vote⟧ | ⟦{n} votes⟧');
    const longer = pseudoText('Open the ballot of {name} at /elections/board', 'en-XA');
    assert.match(longer, /^⟦.*\{name\}.*\/elections\/board.*⟧$/);
    assert.ok(longer.length >= 'Open the ballot of {name} at /elections/board'.length * 1.3);
    assert.match(pseudoText('Board election results', 'long'), /Boardelectionresults/);
    assert.doesNotMatch(pseudoText('Board election results are ready', 'wide'), / /);
    assert.equal(pseudoText('12:30', 'en-XA'), '12:30');
});

test('the address of a route is found in the text of a page', () => {
    const r = { uri: '/bills/{bill}', wheres: { bill: '[a-z0-9]{8,10}' } };
    assert.deepEqual([...'"/bills/abcd1234" "/bills/abcd1234/conversation" "/old/bills/abcd1234"'.matchAll(routePattern(r))].map((m) => m[0]), ['/bills/abcd1234']);
    assert.deepEqual(fill({ uri: '/learn/{track}/{module?}' }, (n) => (n === 'track' ? 'a b' : undefined)), { url: '/learn/a%20b', missing: [] });
    assert.deepEqual(fill(r, () => undefined), { url: null, missing: ['bill'] });
});

test('the committed page list names every page route, with an address or a reason', () => {
    const kept = JSON.parse(fs.readFileSync(path.join(HERE, '..', 'roster', 'page-list.json'), 'utf8'));
    assert.deepEqual(kept.routes.map((r) => r.uri), pageRoutes().map((r) => r.uri));
    for (const r of kept.routes) assert.ok(r.pages.length || r.reason, `${r.uri} has no address and no reason`);
});

test('slices share the pages, and no page is in two', () => {
    const all = units(list);
    const parts = [1, 2, 3].flatMap((i) => slice(all, i, 3));
    assert.equal(parts.length, all.length);
    assert.equal(new Set(parts.map(fileOf)).size, all.length);
    assert.deepEqual(ALL.filter((v) => !units(list, { sessions: ['guest'] }).some((u) => u.variant === v)), []);
    assert.ok(realSample(list).has('/mine'), 'each part of the app is in the sample of the real languages');
});

test('the sweep finds the known faults, changes nothing and goes on where it stopped', { timeout: 240_000 }, async () => {
    const file = path.join(out, 'list.json');
    fs.writeFileSync(file, JSON.stringify(list));
    const lines = [];
    const o = { base, out, list: file, browsers: '1', variants: 'desktop,phone,en-XA,rtl,wide' };
    await sweep(o, (s) => lines.push(s));
    assert.ok(lines.some((l) => /signed-in units wait/.test(l)), 'the signed-in part is named, not dropped');
    assert.ok(lines.some((l) => /elapsed .*left about/.test(l)));

    const faults = (r) => faultsOf(r).map((f) => f.check);
    const bad = faults(read('/bad', 'guest', 'phone'));
    for (const want of ['axe color-contrast', 'axe button-name', 'the page scrolls sideways', 'text cut', 'no focus mark', 'keyboard trap', 'not reached with Tab', 'control with no name']) assert.ok(bad.includes(want), `${want} is not in ${bad}`);
    const xa = read('/bad', 'guest', 'en-XA').findings.no_mark;
    assert.deepEqual(xa.code.parts.map((p) => p.text), ['Written in the code']);

    for (const v of ['desktop', 'phone', 'rtl', 'wide']) assert.deepEqual(faults(read('/good', 'guest', v)), [], v);
    const good = read('/good', 'guest', 'en-XA').findings.no_mark;
    assert.deepEqual([good.code.count, good.server.parts.map((p) => p.text)], [0, ['Anna Berg']]);
    assert.deepEqual([read('/good', 'guest', 'rtl').shown.dir, read('/good', 'guest', 'wide').shown.lang], ['rtl', 'zh-Hans']);

    assert.match(read('/gone', 'guest', 'desktop').reason, /404/);
    assert.equal(read('/mine', 'guest', 'sign-in').state, 'sign-in page');
    assert.deepEqual(posts, [], 'no request but GET reached the app');
    assert.deepEqual(read('/good', 'guest', 'desktop').held_back, ['POST /api/seen']);

    const again = [];
    assert.equal((await sweep({ ...o }, (s) => again.push(s))).done, 0);
    assert.match(again[0], / 0 to do/);
    const s = summarize(fs.readdirSync(path.join(out, 'pages')).map((f) => JSON.parse(fs.readFileSync(path.join(out, 'pages', f), 'utf8'))), list);
    assert.deepEqual(s.no_address.map((r) => r.uri), ['/x/{y}']);
    assert.ok(s.checks['keyboard trap'].pages === 1);
});

test('the sign-in reads the users file of the box, prints nothing of it, and the signed-in part runs', { timeout: 120_000 }, async () => {
    const box = path.join(out, 'box.mjs');
    fs.writeFileSync(box, "process.stdout.write('600\\nowner\\towner@example.org\\tmade-up-test-value\\n')");
    const state = path.join(out, 'state.json');
    // Not spawnSync: the made-up app answers in this process.
    const res = await new Promise((done) => {
        const child = spawn(process.execPath, [path.join(HERE, '..', 'signin.mjs'), '--as', 'owner'], { env: { ...process.env, DESK_WALK_SSH: `"${process.execPath}" "${box}"`, CGA_BROWSER_BASE_URL: base, CGA_A11Y_STATE: state, CGA_SWEEP_EMAIL: '', CGA_SWEEP_PASSWORD: '' } });
        let text = '';
        child.stdout.on('data', (d) => (text += d));
        child.stderr.on('data', (d) => (text += d));
        child.on('close', (code) => done({ code, text }));
    });
    assert.equal(res.code, 0, res.text);
    assert.doesNotMatch(res.text, /made-up-test-value|owner@example/);
    await sweep({ base, out, list: path.join(out, 'list.json'), state, browsers: '1', sessions: 'signed', variants: 'desktop', pages: '/mine' }, () => {});
    assert.equal(read('/mine', 'signed', 'desktop').state, 'checked');
});

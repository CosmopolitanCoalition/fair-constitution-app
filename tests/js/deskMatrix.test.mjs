// node --test tests/js/deskMatrix.test.mjs
//
// THE MATRIX OF THE DESK (scripts/ops/fleet/desk_matrix.mjs, plan item PLAN-harness, work row
// W-0795). The walk and the box are stand-ins. Pins: a cell per box, screen, user and page, each
// in its own file as soon as the page is done; a second run measures only what is open; what a
// guest, a resident and an office holder must see; an act by role; the summary; and that neither a
// name nor a password of a test user is ever asked of the box by the matrix.
import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { deflateSync } from 'node:zlib';
import { ACCESS, answersData, checkConfig, pageOutcome, pagesOf, rolesFrom, run, summaryText, wantAct, wantPage } from '../../scripts/ops/fleet/desk_matrix.mjs';
import { ACT_WANTS, actVerdict, checkPlan, pictureChange } from '../../scripts/ops/fleet/desk_walk.mjs';
import { UsageError } from '../../scripts/ops/fleet/kiosk_drive.mjs';
import { pngToGrey } from '../../scripts/ops/fleet/qr_read.mjs';

const LEG = '11111111-1111-4111-8111-111111111111';
const TABLE = [
    { method: 'GET|HEAD', uri: 'workspace', middleware: ['web', 'auth'] },
    { method: 'GET|HEAD', uri: 'laws', middleware: ['web'] },
    { method: 'GET|HEAD', uri: 'login', middleware: ['web', 'guest'] },
    { method: 'POST', uri: 'laws', middleware: ['web'] },
    { method: 'GET|HEAD', uri: 'laws/{law}', middleware: ['web'] },
    { method: 'GET|HEAD', uri: 'api/health', middleware: ['web'] },
    { method: 'GET|HEAD', uri: 'horizon', middleware: ['horizon'] },
];

/* A box that answers the route table and the kinds, and a walk that opens what the plan says. */
function world({ signedIn = true, stopAfter = Infinity, broken = null, off = null, over = {} } = {}) {
    const dir = mkdtempSync(path.join(os.tmpdir(), 'matrix-'));
    const config = { name: 'try', boxes: [{ name: 'one', port: 9231, origin: 'http://192.0.2.5:8080', ssh_command: 'ssh box-one', ids: { legislature: LEG } }], screens: ['tv', 'phone'], users: ['guest', 'resident', 'member'], routes: 'box', ...over };
    writeFileSync(path.join(dir, 'c.json'), JSON.stringify(config));
    const asked = [], walks = [], lines = [];
    const env = {
        out: l => lines.push(l),
        spawn: (cmd, args) => {
            const remote = args.at(-1), h = {};
            asked.push(remote);
            return { stdout: { on: (n, f) => { h.out = f; } }, stderr: { on() {} }, on: (n, f) => { h[n] = f; }, stdin: { end: () => queueMicrotask(() => { h.out(remote.includes('route:list') ? JSON.stringify(TABLE) : 'owner\nresident\tR-01,R-04\nmember\tR-01,R-04,R-09\n'); h.close(0); }) } };
        },
        walk: async (args, e) => {
            const plan = JSON.parse(await e.readFile('matrix.json', 'utf8'));
            checkPlan(plan);
            const user = args.includes('--as') ? args[args.indexOf('--as') + 1] : null;
            walks.push({ args, plan, user });
            let now = null;
            try {
                for (const [i, step] of plan.steps.entries()) {
                    if (i >= stopAfter) return 1;
                    const rec = { n: i + 1 };
                    if (step.open) { const to = !user && step.open === '/workspace' ? '/login' : user && step.open === '/login' ? '/workspace' : step.open; Object.assign(rec, { do: 'open', http_code: step.open === broken ? 500 : 200, load_ms: 100 + i, where: { path: to } }); if (step.open === broken) rec.error = 'the page answered HTTP 500'; if (step.open === off) Object.assign(rec, { http_code: 403, error: 'the page answered HTTP 403' }); now = step.open; }
                    else if (step.act) Object.assign(rec, { do: 'act', got: step.want, http_code: 422 });
                    else Object.assign(rec, { do: Object.keys(step)[0], controls: 5, small_controls: 0, component: now === off ? 'Node/KitOff' : 'Any/Page', reached: 5, probe_faults: [] });
                    await e.onStep(rec, step, { errors: [], user: user ? { signed_in: signedIn } : null, faults: [] });
                }
            } catch { return 1; }
            return 0;
        },
    };
    return { dir, env, asked, walks, lines, out: path.join(dir, 'out'), go: (...a) => run([path.join(dir, 'c.json'), '--out', path.join(dir, 'out'), ...a], env), cell: (...p) => JSON.parse(readFileSync(path.join(dir, 'out', 'one', ...p), 'utf8')), end: () => rmSync(dir, { recursive: true, force: true }) };
}

test('the pages of a route table: pages of a person only, and which ones ask for a session', () => {
    assert.deepEqual(pagesOf(TABLE), [{ route: '/laws', session: false }, { route: '/login', session: false }, { route: '/workspace', session: true }]);
    // artisan route:list names the same guard by its class.
    assert.equal(pagesOf([{ method: 'GET|HEAD', uri: 'workspace', middleware: ['web', 'Illuminate\\Auth\\Middleware\\Authenticate'] }])[0].session, true);
});

test('a data read is not a page: the return type or the body of its PHP method says so', () => {
    const php = `class A {
    public function show(Request $r): Response
    {
        return Inertia::render('A');
    }

    public function rows(Request $r): JsonResponse
    {
        return response()->json([]);
    }

    public function plain(Request $r)
    {
        return ['speaker' => null];
    }

    public function either(Request $r)
    {
        return $r->wantsJson() ? response()->json([]) : Inertia::render('A');
    }
}`;
    const asked = [];
    const source = f => { asked.push(f); return php; };
    assert.deepEqual(['show', 'rows', 'plain', 'either', 'none'].map(m => answersData(`App\\Http\\Controllers\\A@${m}`, source)), [false, true, true, false, false]);
    assert.equal(asked[0], 'app/Http/Controllers/A.php');
    assert.equal(answersData('Closure', source), false);
    const row = (uri, action) => ({ method: 'GET|HEAD', uri, middleware: ['web', 'auth'], action });
    assert.deepEqual(pagesOf([row('settings/mail', 'App\\A@show'), row('settings/mail/rows', 'App\\A@rows'), row('settings/mail/data', 'Closure'), row('workspace/api/tasks', 'Closure')], source).map(p => p.route), ['/settings/mail']);
});

test('what a user must see: every page for a signed-in person, the sign-in page for a guest, an act by role', () => {
    assert.equal(wantPage({ route: '/workspace', session: true }, 'guest'), 'sign_in');
    assert.equal(wantPage({ route: '/laws', session: false }, 'guest'), 'open');
    assert.equal(wantPage({ route: '/workspace', session: true }, 'resident'), 'open');
    assert.equal(wantPage({ route: '/login', session: false }, 'resident'), 'moved');
    const act = ACCESS.acts.find(a => a.role === 'R-10');
    assert.deepEqual(['guest', 'member', 'speaker'].map((u, i) => wantAct(act, u, [[], ['R-09'], ['R-09', 'R-10']][i])), ['sign_in', 'refused', 'role_ok']);
    for (const a of ACCESS.acts) {
        assert.match(a.role, /^R-\d\d$/);
        assert.match(JSON.stringify(a.body), /00000000-0000-0000-0000-000000000000/, `${a.name}: the body can never be completed`);
    }
    assert.equal(pageOutcome('/workspace', { http_code: 200, where: { path: '/login' } }), 'sign_in');
    assert.equal(pageOutcome('/x', { http_code: 403, error: 'HTTP 403', where: { path: '/x' } }), 'refused');
    assert.equal(pageOutcome('/x', { http_code: 404, error: 'HTTP 404', where: { path: '/x' } }), 'missing');
    assert.equal(pageOutcome('/x', { http_code: 200, error: 'no load', where: { path: '/x' } }), 'error');
});

test('the answer to an act: refused by role, stopped at a later rule, nobody signed in, accepted', () => {
    assert.equal(actVerdict({ status: 422, url: 'http://x/a', citation: 'CGA Roles & Forms Chart' }), 'refused');
    assert.equal(actVerdict({ status: 403, url: 'http://x/a' }), 'refused');
    assert.equal(actVerdict({ status: 422, url: 'http://x/a', citation: 'Art. II §4' }), 'role_ok');
    assert.equal(actVerdict({ status: 401 }), 'sign_in');
    assert.equal(actVerdict({ status: 200, url: 'http://x/login' }), 'sign_in');
    assert.equal(actVerdict({ status: 200, url: 'http://x/a' }), 'accepted');
    assert.equal(actVerdict({ status: 500, url: 'http://x/a' }), 'failed');
    assert.deepEqual([404, 405].map(status => actVerdict({ status, url: 'http://x/a' })), ['failed', 'failed'], 'a wrong address says nothing about the role');
    assert.equal(actVerdict(null), 'failed');
    assert.ok(!ACT_WANTS.includes('accepted'), 'no plan can want an act to go through');
    assert.throws(() => checkPlan({ steps: [{ act: { post: 'https://elsewhere/x' }, want: 'refused' }] }), UsageError);
});

test('the kinds of the box: columns 1 and 4 only', () => {
    assert.deepEqual(rolesFrom('owner\nspeaker\tR-09,R-10\nodd\tnot roles\n'), { owner: [], speaker: ['R-09', 'R-10'], odd: [] });
    assert.throws(() => checkConfig({ name: 'x', boxes: [{ name: 'a', port: 1, origin: 'http://a' }], screens: ['tv'], users: ['member'], routes: ['/'] }), /ssh_command/);
    assert.throws(() => checkConfig({ name: 'x', boxes: [{ name: 'a', port: 1, origin: 'http://a' }], screens: ['watch'], users: ['guest'], routes: ['/'] }), /screens/);
});

test('one file per cell, a summary, and a second run that has nothing to do', async () => {
    const w = world();
    try {
        assert.equal(await w.go(), 0, w.lines.join('\n'));
        // 3 pages x 2 screens x 3 users, and the two acts of a chamber this box has an id for, once per user.
        const s = JSON.parse(readFileSync(path.join(w.out, 'summary.json'), 'utf8'));
        assert.deepEqual([s.cells, s.as_expected, s.open], [24, 24, 0]);
        assert.equal(w.cell('tv', 'guest', 'workspace.json').got, 'sign_in');
        assert.deepEqual([w.cell('tv', 'resident', 'act-committee-preferences.json').want, w.cell('tv', 'member', 'act-committee-preferences.json').want], ['refused', 'role_ok']);
        assert.ok(!existsSync(path.join(w.out, 'one', 'phone', 'member', 'act-committee-preferences.json')), 'an act does not depend on the screen');
        assert.equal(w.cell('tv', 'member', 'laws.json').reached, 5);
        assert.match(readFileSync(path.join(w.out, 'summary.md'), 'utf8'), /\| one \| phone \| member \| 3 \| 3 \| 0 \|/);
        assert.equal(w.walks.length, 6);
        assert.ok(w.asked.every(r => !/cat |f2|f3|-f1-4/.test(r)), 'the matrix asks for the kinds and the roles only');
        assert.equal(await w.go(), 0);
        assert.equal(w.walks.length, 6, 'no cell is measured twice');
        await w.go('--again', '--only', '/laws');
        assert.equal(w.walks.length, 12);
    } finally { w.end(); }
});

test('a run that stops goes on where it stopped; a broken page is one line of the summary', async () => {
    const first = world({ stopAfter: 3, over: { screens: ['phone'], users: ['resident'] } });
    try {
        assert.equal(await first.go(), 1);
        assert.match(first.lines.at(-1), /^1 cells, 1 as expected, 4 open/);
        const plan = first.walks[0].plan.steps.filter(s => s.open).length;
        first.env.walk = world({ broken: '/workspace' }).env.walk;
        assert.equal(await first.go(), 1);
        assert.equal(plan, 4, 'three pages and the page the act goes from');
        const s = JSON.parse(readFileSync(path.join(first.out, 'summary.json'), 'utf8'));
        assert.deepEqual([s.cells, s.as_expected, s.open], [5, 4, 0]);
        const before = first.lines.length;
        first.env.walk = world().env.walk;
        assert.equal(await first.go('--faults'), 0);
        assert.equal(first.lines.slice(before).filter(l => /\d+\/\d+ /.test(l)).length, 1, 'only the cell with the fault is measured again');
        assert.match(summaryText('try', s.faults), /\| \/workspace \| expected open, got error/);
    } finally { first.end(); }
});

test('a part the owner of the box switched off is no fault; a refusal without that page is one', async () => {
    const w = world({ off: '/laws', over: { screens: ['phone'], users: ['resident'], acts: false } });
    try {
        assert.equal(await w.go(), 0, w.lines.join('\n'));
        assert.deepEqual([w.cell('phone', 'resident', 'laws.json').got, w.cell('phone', 'resident', 'workspace.json').got], ['switched_off', 'open']);
        assert.ok(!existsSync(path.join(w.out, 'one', 'phone', 'resident', 'act-committee-preferences.json')));
    } finally { w.end(); }
});

test('a test user who was not signed in leaves no cell, and a kind the box does not have is named', async () => {
    const w = world({ signedIn: false, over: { users: ['resident', 'juror'] } });
    try {
        assert.equal(await w.go(), 1);
        assert.equal(JSON.parse(readFileSync(path.join(w.out, 'summary.json'), 'utf8')).cells, 0);
        assert.ok(w.lines.some(l => /juror: no test user of this kind/.test(l)));
    } finally { w.end(); }
});

test('a picture against its kept picture: the share of the view that changed', () => {
    const png = (w, h, at) => {
        const chunk = (n, d) => { const b = Buffer.alloc(12 + d.length); b.writeUInt32BE(d.length, 0); b.write(n, 4, 'latin1'); d.copy(b, 8); return b; };
        const head = Buffer.alloc(13); head.writeUInt32BE(w, 0); head.writeUInt32BE(h, 4); head[8] = 8;
        const raw = Buffer.alloc((w + 1) * h);
        for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) raw[y * (w + 1) + 1 + x] = at(x, y);
        return pngToGrey(Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 13, 10, 26, 10]), chunk('IHDR', head), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]));
    };
    const plain = png(64, 64, () => 200);
    assert.equal(pictureChange(plain, png(64, 64, () => 205)), 0, 'a small change of light is no change');
    assert.equal(pictureChange(plain, png(64, 64, (x, y) => (x < 16 && y < 16 ? 0 : 200))), 6.3);
    assert.equal(pictureChange(plain, png(64, 64, () => 0)), 100);
    assert.equal(pictureChange(plain, png(32, 64, () => 200)), 100);
});

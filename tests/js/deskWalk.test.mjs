// node --test tests/js/deskWalk.test.mjs
//
// THE TEST HARNESS OF THE DESK (scripts/ops/fleet/desk_walk.mjs, work row W-0795). The browser and
// the box are stand-ins here. Pins: one JSON result per walk with the time of each step, the errors
// of the page console, the faults of the arrow-key check and a picture per page; the five kinds of
// screen and their sizes; a kind of screen the page does not take is a fault, and --force sets the
// choice by hand and puts the former choice back; a test user is read from a mode 600 file on the
// box and neither its name nor its password is printed or written; a spoken phrase goes to the box
// as text and its answer text is not kept; --fresh walks in a private window that is closed after.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
    SCREENS, MODE_KEY, checkPlan, expectFails, parseWalkArgs, pickTestUser, planFromRoutes, probeVerdict, routeList, run, screenOf, typeWithOsk,
} from '../../scripts/ops/fleet/desk_walk.mjs';
import { UsageError } from '../../scripts/ops/fleet/kiosk_drive.mjs';

const LOGIN = 'desk-resident-1@example.org', SECRET = 'generated-on-the-box-1';
const TARGETS = [{ id: 'P1', type: 'page', url: 'http://localhost:8080/workspace?t=one-time', title: 'Home', webSocketDebuggerUrl: 'ws://localhost:9222/devtools/page/P1' }];

const focus = (id, over = {}) => ({ id, tag: 'button', type: null, role: 'button', name: `b${id}`, selector: 'button', text_field: false, box: { x: 10, y: id * 50, width: 100, height: 40 }, on_screen: true, fully_on_screen: true, under_keyboard: false, ...over });

/* A stand-in browser. `page` holds what the page is: its path, its device mode, its focus. `onKey`
   changes it for a key press. */
function fakeBrowser({ device = 'tv', kept = null, onKey = null, controls = 6, errors = [], http = 200, takesAgent = true } = {}) {
    const page = { path: '/workspace', device, kept, focus: null, keyboard: false, agent: 'Chrome' };
    const state = { sent: [], urls: [], closed: 0, storage: [], inserted: [], page };
    class FakeSocket {
        constructor(url) { state.urls.push(url); this.on = {}; queueMicrotask(() => this.on.open?.({})); }
        addEventListener(name, fn) { this.on[name] = fn; }
        close() { state.closed++; }
        emit(method, params) { queueMicrotask(() => this.on.message({ data: JSON.stringify({ method, params }) })); }
        send(text) {
            const msg = JSON.parse(text);
            state.sent.push(msg);
            let result = {};
            const ex = msg.params?.expression ?? '';
            const mode = () => page.kept ?? (takesAgent && /SmartTV/.test(page.agent) ? 'tv' : takesAgent && /Automotive/.test(page.agent) ? 'car' : page.device);
            if (msg.method === 'Runtime.evaluate') {
                let value;
                if (ex.includes('function whereInPage')) value = { url: `http://localhost:8080${page.path}?k=v`, title: 'T', focus: page.focus, scroll: { x: 0, y: 0 }, scroll_max: { x: 0, y: 0 }, viewport: { width: 1920, height: 1080, scale: 1 }, keyboard_open: page.keyboard, text_field_ready: false, screen_class: mode() };
                else if (ex.includes('function pageFacts')) value = { controls, text_fields: 1, device: mode(), screen: 'tv', pointer: { coarse: false, fine: false, hover: false }, viewport: { width: 1920, height: 1080, scale: 1 }, layer_open: false };
                else if (ex.includes('function sizesInPage')) value = { smallest_font_px: 18, small_text_count: 0, controls, small_controls_count: 1, cut_off_count: 0, wider_than_view_count: 0, page_scrolls_sideways: false, small_controls: [{ selector: 'a', name: 'x', box: {} }], cut_off: [], wider_than_view: [] };
                else if (ex.includes('function findInPage')) value = { found: true, x: 100, y: 200, tag: 'input' };
                else if (ex.includes('location.href, origin')) value = { href: `http://localhost:8080${page.path}`, origin: 1 };
                else if (ex.includes('getEntriesByType')) value = { http_code: http, response_start_ms: 40, dom_content_loaded_ms: 300, load_ms: 420, first_contentful_paint_ms: 350, files: 12 };
                else if (ex === 'navigator.userAgent') value = page.agent;
                else if (ex.includes('localStorage.getItem')) { state.storage.push('read'); value = page.kept; }
                else if (ex.includes('localStorage.setItem')) { page.kept = /setItem\("cga\.deviceMode", "(\w+)"\)/.exec(ex)[1]; state.storage.push(`set ${page.kept}`); value = true; }
                else if (ex.includes('localStorage.removeItem')) { page.kept = null; state.storage.push('remove'); value = true; }
                else if (ex.includes('requestSubmit')) { page.path = '/workspace'; value = null; }
                else if (ex.includes('document.activeElement ===')) value = true;
                else if (ex.includes('getBoundingClientRect')) value = true;
                result = { result: { value } };
            } else if (msg.method === 'Emulation.setUserAgentOverride') {
                page.agent = msg.params.userAgent;
            } else if (msg.method === 'Page.navigate') {
                page.path = new URL(msg.params.url).pathname;
                page.focus = null;
                for (const e of errors) this.emit('Runtime.consoleAPICalled', { type: 'error', args: [{ value: e }] });
                this.emit('Page.loadEventFired', { timestamp: 1 });
                result = { frameId: 'F' };
            } else if (msg.method === 'Input.dispatchKeyEvent' && msg.params.type !== 'keyUp') {
                onKey?.(msg.params.key, page);
            } else if (msg.method === 'Input.insertText') {
                state.inserted.push(msg.params.text);
            } else if (msg.method === 'Page.captureScreenshot') {
                result = { data: Buffer.from('picture').toString('base64') };
            } else if (msg.method === 'Target.createBrowserContext') {
                result = { browserContextId: 'CTX' };
            } else if (msg.method === 'Target.createTarget') {
                result = { targetId: 'NEW' };
            }
            queueMicrotask(() => this.on.message({ data: JSON.stringify({ id: msg.id, result }) }));
        }
    }
    const lines = [], files = new Map(), ran = [];
    const env = {
        WebSocket: FakeSocket,
        fetch: async url => ({ json: async () => (String(url).endsWith('/json/version') ? { webSocketDebuggerUrl: 'ws://localhost:9222/devtools/browser/B' } : TARGETS) }),
        out: line => lines.push(line),
        sleep: async () => {},
        writeFile: async (file, data) => { files.set(String(file).replace(/\\/g, '/'), data); },
        mkdir: async () => {},
        readFile: async () => { throw new Error('no file'); },
        now: () => new Date('2026-12-22T19:00:00Z'),
        spawn: (cmd, args) => {
            ran.push([cmd, ...args]);
            const remote = args[args.length - 1];
            const h = {};
            const child = { stdout: { on: (n, fn) => { h.out = fn; } }, stderr: { on: () => {} }, on: (n, fn) => { h[n] = fn; }, stdin: { end: text => { child.stdinText = text; queueMicrotask(() => {
                if (remote.includes('statecraft-test-users')) h.out(`600\nowner\tdesk-owner@example.org\tother-secret\nresident\t${LOGIN}\t${SECRET}\n`);
                else h.out(JSON.stringify({ ok: true, heard_words: 4, answer_words: 5, follow: false, fault: null, ignored: false }) + '\n');
                h.close(0);
            }); } } };
            ran[ran.length - 1].child = child;
            return child;
        },
    };
    const result = () => JSON.parse([...files.entries()].find(([f]) => f.endsWith('result.json'))[1]);
    return { env, state, lines, files, ran, result, last: () => JSON.parse(lines[lines.length - 1]) };
}

test('the five kinds of screen: a size, a pointer and the mode the app must take', () => {
    assert.deepEqual(Object.keys(SCREENS), ['tv', 'tablet', 'phone', 'desktop', 'vehicle', 'native']);
    assert.equal(SCREENS.tv.mode, 'tv');
    assert.equal(SCREENS.vehicle.mode, 'car');
    assert.ok(SCREENS.phone.width < 600 && SCREENS.phone.touch && SCREENS.phone.mobile);
    assert.ok(SCREENS.tablet.width < 1100 && SCREENS.tablet.touch);
    assert.ok(!SCREENS.desktop.touch && !SCREENS.tv.touch);
    assert.deepEqual({ width: screenOf('tv', '1280x720').width, height: screenOf('tv', '1280x720').height }, { width: 1280, height: 720 });
    assert.throws(() => screenOf('watch'), UsageError);
});

test('the command line: one address only, known options, a plan is checked step by step', () => {
    assert.throws(() => parseWalkArgs(['--host', '192.0.2.1', 'screens']), UsageError);
    assert.throws(() => parseWalkArgs(['routes', '/a', '--screen', 'watch']), UsageError);
    assert.throws(() => parseWalkArgs(['routes', '/a', '--as', 'Owner; rm']), UsageError);
    assert.throws(() => parseWalkArgs(['routes', '/a', '--ssh', 'box; rm -rf']), UsageError);
    assert.equal(parseWalkArgs(['routes', '/a,/b', '--screen', 'phone', '--port', '9231']).options.port, 9231);
    assert.deepEqual(routeList('/a\n# note\n/b,/c\r\n'), ['/a', '/b', '/c']);
    assert.throws(() => checkPlan({ steps: [{ key: 'F5' }] }), /step 1/);
    assert.throws(() => checkPlan({ steps: [{ open: '/a', key: 'Enter' }] }), /exactly one/);
    assert.throws(() => checkPlan({ steps: [{ click: { name: 'x' } }] }), /step 1/);
    assert.ok(checkPlan({ steps: [{ open: '/a' }, { click: { text: 'Sign in' } }, { touch: [3, 4] }, { osk: 'hi' }, { say: 'what time is it' }, { expect: { keyboard_open: true } }] }));
    const plan = planFromRoutes(['/a', '/b'], { screen: 'tv' });
    assert.deepEqual(plan.steps.map(s => Object.keys(s)[0]), ['open', 'sizes', 'probe', 'shot', 'open', 'sizes', 'probe', 'shot']);
    assert.ok(!planFromRoutes(['/a'], { screen: 'phone' }).steps.some(s => 'probe' in s));
});

test('the arrow-key check names each fault', () => {
    const p = (key, id, flags = [], over = {}) => ({ key, flags, focus: id === null ? null : focus(id, over) });
    assert.deepEqual(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 2), p('ArrowDown', 2, ['no_move'])], 6).faults, []);
    assert.equal(probeVerdict([p('ArrowDown', null, ['no_focus', 'no_move'])], 6).faults[0].fault, 'no_first_focus');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('Enter', null, ['no_focus'])], 6).faults[0].fault, 'focus_lost');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 2, ['keyboard_opened'])], 6).faults[0].fault, 'keyboard_opened_by_arrow');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 2)], 6, [{ name: 'E-mail', left: false }]).faults[0].fault, 'text_field_trap');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 1, ['no_move'])], 6).faults[0].fault, 'trapped');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 2, ['off_screen'])], 6).faults[0].fault, 'off_screen');
    assert.equal(probeVerdict([p('ArrowDown', 1), p('ArrowDown', 2)], 6).reached, 2);
});

test('expect compares the page with what the plan wants', () => {
    const where = { url: 'http://x/login', keyboard_open: true, screen_class: 'tv', focus: focus(1, { name: 'E-mail', text_field: true, tag: 'input' }) };
    assert.deepEqual(expectFails({ screen: 'tv', url_has: '/login', keyboard_open: true, focus: true, focus_name: 'e-mail', focus_text_field: true, focus_tag: 'input' }, where), []);
    assert.equal(expectFails({ keyboard_open: false, screen: 'phone' }, where).length, 2);
    assert.equal(expectFails({ focus: true }, { focus: null }).length, 1);
});

test('a walk of pages writes one JSON result: times, console errors, sizes, the arrow check and a picture per page', async () => {
    let id = 0;
    const b = fakeBrowser({ errors: ['TypeError: x is undefined at http://localhost:8080/build/a.js?token=abc'], onKey: (key, page) => { if (key === 'ArrowDown' && id < 3) page.focus = focus(++id); } });
    const code = await run(['routes', '/workspace,/reference', '--screen', 'tv', '--port', '9231'], b.env);
    assert.equal(code, 1, 'console errors are a fault');
    const r = b.result();
    assert.equal(r.screen.asked, 'tv');
    assert.equal(r.screen.got, 'tv');
    assert.equal(r.totals.pages, 2);
    const open = r.steps.find(s => s.do === 'open');
    assert.equal(open.http_code, 200);
    assert.equal(open.load_ms, 420);
    assert.ok(Number.isInteger(open.ms));
    assert.equal(r.steps.filter(s => s.shot).length, 2, 'one picture per page');
    assert.equal(r.steps.find(s => s.do === 'sizes').small_controls, 1);
    assert.equal(r.steps.find(s => s.do === 'probe').reached, 3);
    assert.equal(r.console_errors.length, 2);
    assert.ok(!JSON.stringify(r).includes('abc'), 'a value of an address in a console line is not kept');
    assert.ok(r.faults.some(f => f.fault === 'console_errors'));
    assert.ok(b.state.urls.every(u => u.startsWith('ws://127.0.0.1:9231/')));
    // The size of a television and the name of a television browser were set for this session.
    const metrics = b.state.sent.find(m => m.method === 'Emulation.setDeviceMetricsOverride').params;
    assert.deepEqual([metrics.width, metrics.height, metrics.mobile], [1920, 1080, false]);
    assert.match(b.state.sent.find(m => m.method === 'Emulation.setUserAgentOverride').params.userAgent, /SmartTV/);
    assert.equal(b.last().result.replace(/\\/g, '/').includes('walks/20261222-190000-routes-tv/result.json'), true);
});

test('a page that does not take the kind of screen is a fault; --force sets the choice by hand and puts the former one back', async () => {
    const plain = fakeBrowser({ device: 'desktop', takesAgent: false });
    assert.equal(await run(['routes', '/workspace', '--screen', 'tv', '--no-shots'], plain.env), 1);
    assert.equal(plain.result().faults[0].fault, 'screen_kind');
    assert.deepEqual(plain.state.storage, [], 'without --force the storage of the browser is not touched');

    const forced = fakeBrowser({ device: 'desktop', kept: 'tablet', takesAgent: false });
    forced.state.page.kept = null; // the display kept no choice
    await run(['routes', '/workspace', '--screen', 'tv', '--force', '--no-shots'], forced.env);
    const r = forced.result();
    assert.equal(r.screen.got, 'tv');
    assert.equal(r.screen.forced, true);
    assert.equal(r.screen.choice_put_back, true);
    assert.deepEqual(forced.state.storage, ['read', 'set tv', 'remove']);
    assert.equal(forced.state.page.kept, null);
    // Only the key of the device mode is ever named.
    const touched = forced.state.sent.filter(m => /localStorage/.test(m.params?.expression ?? '')).map(m => m.params.expression);
    assert.ok(touched.length && touched.every(e => e.includes(JSON.stringify(MODE_KEY)) && !/cookie|sessionStorage/.test(e)));
});

test('a test user: read on the box from a mode 600 file, typed by the harness, never printed or written', async () => {
    assert.throws(() => pickTestUser('644\nresident\ta\tb\n', 'resident'), /not mode 600/);
    assert.throws(() => pickTestUser('absent\n', 'resident'), /not mode 600/);
    assert.throws(() => pickTestUser('600\nowner\ta\tb\n', 'resident'), /no test user/);
    assert.deepEqual(pickTestUser(`600\nresident\t${LOGIN}\t${SECRET}\n`, 'resident'), { login: LOGIN, secret: SECRET });

    const b = fakeBrowser({ device: 'phone' });
    const code = await run(['routes', '/workspace', '--screen', 'phone', '--as', 'resident', '--ssh', 'box-one', '--no-shots'], b.env);
    assert.equal(code, 0, JSON.stringify(b.result().faults));
    assert.deepEqual(b.state.inserted, [LOGIN, SECRET], 'the harness types the name and the password of that kind only');
    assert.deepEqual(b.ran[0].slice(0, 6), ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=30', 'box-one']);
    const r = b.result();
    assert.deepEqual([r.user.as, r.user.signed_in], ['resident', true]);
    const all = JSON.stringify(r) + b.lines.join('\n');
    for (const secret of [LOGIN, SECRET, 'other-secret', 'desk-owner@example.org']) assert.ok(!all.includes(secret), 'no name and no password in the result or in a printed line');
    // Without the name of the box there is no test user: a usage error, nothing typed.
    const none = fakeBrowser();
    assert.equal(await run(['routes', '/workspace', '--as', 'resident', '--no-shots'], none.env), 2);
    assert.deepEqual(none.state.inserted, []);
});

test('a plan: keys, a touch, a named control, a spoken phrase as text, and expectations', async () => {
    const b = fakeBrowser({ device: 'tv', onKey: (key, page) => { if (key === 'ArrowDown') page.focus = focus(2, { name: 'E-mail', text_field: true, tag: 'input' }); if (key === 'Enter') page.keyboard = true; if (key === 'Escape') page.keyboard = false; } });
    const plan = { name: 'tv field', screen: 'tv', steps: [
        { open: '/login' }, { key: 'ArrowDown' }, { expect: { focus_text_field: true, keyboard_open: false } },
        { key: 'Enter' }, { expect: { keyboard_open: true } }, { key: 'Escape' }, { expect: { keyboard_open: false, focus_name: 'E-mail' } },
        { touch: { text: 'Sign in' } }, { click: [5, 6] }, { seek: { name: 'e-mail' }, keys: ['ArrowDown'] }, { say: 'what time is it now' }, { expect: { keyboard_open: true }, note: 'this one fails on purpose' }, { shot: 'end' },
    ] };
    b.env.readFile = async () => JSON.stringify(plan);
    const code = await run(['run', 'plan.json', '--ssh', 'box-one'], b.env);
    const r = b.result();
    assert.equal(code, 1);
    assert.deepEqual(r.faults.map(f => [f.fault, f.step]), [['step_failed', 12], ['walk_stopped', 12]]);
    assert.equal(r.stopped_at, 12, 'a plan stops at the first failed step: no key goes to a page the plan does not expect');
    assert.equal(r.steps.length, 12);
    assert.deepEqual([r.steps[9].found, r.steps[9].presses], [true, 0], 'seek ends when the focus is on the named control');
    assert.equal(r.steps[2].error, undefined);
    assert.equal(r.steps[4].where.keyboard_open, true);
    assert.equal(r.steps[6].where.focus.name, 'E-mail');
    assert.ok(b.state.sent.some(m => m.method === 'Input.dispatchTouchEvent' && m.params.type === 'touchStart' && m.params.touchPoints[0].x === 100));
    const say = r.steps[10];
    assert.deepEqual([say.said_words, say.answer_words, say.fault], [5, 5, null]);
    assert.equal(b.ran[0].child.stdinText, 'what time is it now\n', 'the phrase goes to the box on standard input');
    assert.ok(!('answer' in say));
    assert.equal(r.steps.filter(s => s.shot).length, 1, 'a picture of the failed step');
});

test('the command say sends one phrase to the box with no browser', async () => {
    const b = fakeBrowser();
    b.env.fetch = async () => { throw new Error('no browser is asked'); };
    assert.equal(await run(['say', 'what', 'time', 'is', 'it', '--ssh', 'box-one'], b.env), 0);
    assert.deepEqual([b.last().command, b.last().said_words, b.last().answer_words], ['say', 4, 5]);
    assert.equal(b.ran[0].child.stdinText, 'what time is it\n');
    assert.equal(await run(['say', 'hello'], b.env), 2, 'the box must be named');
});

test('--fresh walks in a private window of the same browser and closes it', async () => {
    let id = 0;
    const b = fakeBrowser({ device: 'tv', onKey: (key, page) => { if (key === 'ArrowDown' && id < 2) page.focus = focus(++id); } });
    assert.equal(await run(['routes', '/login', '--screen', 'tv', '--fresh', '--no-shots'], b.env), 0);
    assert.ok(b.state.urls.includes('ws://127.0.0.1:9222/devtools/browser/B'));
    assert.ok(b.state.urls.includes('ws://127.0.0.1:9222/devtools/page/NEW'));
    const methods = b.state.sent.map(m => m.method);
    assert.ok(methods.indexOf('Target.createBrowserContext') < methods.indexOf('Target.createTarget'));
    assert.ok(methods.includes('Target.disposeBrowserContext'));
    assert.equal(b.result().fresh, true);
});

test('no browser on the port: one line that says what to do', async () => {
    const b = fakeBrowser();
    b.env.fetch = async () => { throw new Error('refused'); };
    assert.equal(await run(['routes', '/a'], b.env), 1);
    assert.match(b.last().error, /KIOSK_DRIVE_PORT/);
});

test('a sign on the other page of the on-screen keyboard is reached through the key that turns the page', async () => {
    const PAGES = { letters: ['a', 'b'], signs: ['1', '@'] };
    let shown = 'letters', at = 0;
    const typed = [];
    const row = () => [...PAGES[shown], 'symbols'];
    const session = {
        call: async () => ({ open: true, keys: row().map((sign, i) => ({ sign, x: i * 100, y: 0, current: i === at })) }),
        send: async (method, p) => {
            if (method !== 'Input.dispatchKeyEvent' || p.type === 'keyUp') return;
            if (p.key === 'ArrowRight') at = Math.min(at + 1, 2);
            if (p.key === 'ArrowLeft') at = Math.max(at - 1, 0);
            if (p.key === 'Enter') { if (row()[at] === 'symbols') shown = shown === 'letters' ? 'signs' : 'letters'; else typed.push(row()[at]); }
        },
    };
    const out = await typeWithOsk(session, 'a@b?', 0, async () => {});
    assert.deepEqual(typed, ['a', '@', 'b']);
    assert.deepEqual([out.typed_signs, out.not_typed], [3, 1]);
});

// node --test tests/js/kioskDrive.test.mjs
//
// THE DESK DRIVER OF A BOX DISPLAY (scripts/ops/fleet/kiosk_drive.mjs, W-0740). The browser is a
// stand-in here: a list of pages for fetch and a socket that answers the protocol messages. Pins:
// the address is 127.0.0.1 and nothing else; a key is a real key-down and key-up; each command
// prints one JSON line; walk flags a press after which the focus did not move, went off the
// screen, or a keyboard opened; no cookie, no storage and no field value is read or printed; an
// address is printed without the values of its question-mark part.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    HOST, KEYS, UsageError, keyEvents, parseArgs, pickPage, pressFlags, run, safeUrl, sizesInPage, socketUrl, whereInPage,
} from '../../scripts/ops/fleet/kiosk_drive.mjs';

const SECRET = 'what-stands-in-the-field';
const TARGETS = [
    { id: 'D1', type: 'page', url: 'devtools://devtools/x', title: 'tools', webSocketDebuggerUrl: 'ws://127.0.0.1:9222/devtools/page/D1' },
    { id: 'P1', type: 'page', url: 'http://localhost:8080/kiosk/enter?t=one-time-secret', title: 'Home', webSocketDebuggerUrl: 'ws://localhost:9222/devtools/page/P1' },
    { id: 'W1', type: 'service_worker', url: 'http://localhost:8080/sw.js', title: 'sw' },
    { id: 'P2', type: 'page', url: 'http://localhost:8080/reference', title: 'Second', webSocketDebuggerUrl: 'ws://127.0.0.1:9222/devtools/page/P2' },
];

/* A stand-in browser. `wheres` are the answers of "where" in order (the last one repeats). */
function fakeBrowser({ wheres = [], evals = {}, targets = TARGETS, down = false } = {}) {
    const state = { sent: [], urls: [], sockets: [], whereAt: 0, fetched: [] };
    class FakeSocket {
        constructor(url) { state.urls.push(url); state.sockets.push(this); this.on = {}; queueMicrotask(() => this.on.open?.({})); }
        addEventListener(name, fn) { this.on[name] = fn; }
        close() { this.closed = true; }
        send(text) {
            const msg = JSON.parse(text);
            state.sent.push(msg);
            let result = {};
            if (msg.method === 'Runtime.evaluate') {
                const ex = msg.params.expression;
                if (ex.includes('function whereInPage')) {
                    result = { result: { value: wheres[Math.min(state.whereAt++, wheres.length - 1)] } };
                } else if (ex.includes('function sizesInPage')) {
                    result = { result: { value: evals.sizes } };
                } else if (ex.includes('location.href, origin')) {
                    result = { result: { value: { href: 'http://localhost:8080/workspace', origin: 1000 } } };
                } else if (ex.includes('getEntriesByType')) {
                    result = { result: { value: evals.times } };
                } else if (ex.includes('document.querySelector(')) {
                    result = { result: { value: evals.until?.() } };
                }
            } else if (msg.method === 'Page.captureScreenshot') {
                result = { data: Buffer.from('picture').toString('base64') };
            } else if (msg.method === 'Page.navigate') {
                queueMicrotask(() => this.on.message({ data: JSON.stringify({ method: 'Page.loadEventFired', params: { timestamp: 1 } }) }));
                result = { frameId: 'F' };
            }
            queueMicrotask(() => this.on.message({ data: JSON.stringify({ id: msg.id, result }) }));
        }
    }
    const lines = [], files = [];
    const env = {
        WebSocket: FakeSocket,
        fetch: async url => { state.fetched.push(url); if (down) throw new Error('refused'); return { json: async () => targets }; },
        out: line => lines.push(line),
        sleep: async () => {},
        writeFile: async (file, bytes) => { files.push([file, bytes.length]); },
    };
    return { env, state, lines, files, last: () => JSON.parse(lines[lines.length - 1]) };
}

const at = (id, y, over = {}) => ({
    url: 'http://localhost:8080/workspace?person=7', title: 'Home',
    focus: id === null ? null : { id, tag: 'button', type: null, role: 'button', name: `b${id}`, selector: 'button', text_field: false, box: { x: 10, y, width: 100, height: 40 }, on_screen: true, fully_on_screen: true, under_keyboard: false },
    scroll: { x: 0, y: 0 }, scroll_max: { x: 0, y: 900 }, viewport: { width: 1920, height: 1080, scale: 1 }, keyboard_open: false, text_field_ready: false, screen_class: 'tv',
    ...over,
});

test('the address is 127.0.0.1 and no option changes it', async () => {
    assert.equal(HOST, '127.0.0.1');
    assert.throws(() => parseArgs(['--host', '192.0.2.7', 'where']), UsageError);
    assert.throws(() => parseArgs(['--address', '0.0.0.0', 'where']), UsageError);
    const b = fakeBrowser({ wheres: [at(1, 100)] });
    assert.equal(await run(['--port', '9333', '--page', 'reference', 'where'], b.env), 0);
    assert.deepEqual(b.state.fetched, ['http://127.0.0.1:9333/json/list']);
    assert.deepEqual(b.state.urls, ['ws://127.0.0.1:9333/devtools/page/P2'], 'the socket goes to the local end of the tunnel');
    // A page socket that names another host is still opened on 127.0.0.1.
    assert.equal(socketUrl({ webSocketDebuggerUrl: 'ws://box.example.org:9222/devtools/page/X' }, 9222), 'ws://127.0.0.1:9222/devtools/page/X');
    assert.equal(socketUrl({ webSocketDebuggerUrl: 'https://box.example.org/x' }, 9222), null);
    const src = await readFile(new URL('../../scripts/ops/fleet/kiosk_drive.mjs', import.meta.url), 'utf8');
    assert.doesNotMatch(src, /0\.0\.0\.0/);
    assert.doesNotMatch(src, /^import .* from '(?!node:)/m, 'no package is used');
});

test('the command line: commands, counts and numbers are checked', () => {
    assert.deepEqual(parseArgs(['key', 'ArrowDown']).args, ['ArrowDown', 1]);
    assert.deepEqual(parseArgs(['key', 'Enter', '3']).args, ['Enter', 3]);
    assert.deepEqual(parseArgs(['walk', 'ArrowDown', '12']).args, ['ArrowDown', 12]);
    assert.deepEqual(parseArgs(['click', '100', '200']).args, [100, 200]);
    assert.deepEqual(parseArgs(['type', 'two', 'words']).args, ['two words']);
    assert.deepEqual(parseArgs(['type', '--page']).args, ['--page'], 'text that looks like an option is still text');
    const o = parseArgs(['open', '/elections', '--until', '.leaflet-tile-loaded', '--timeout', '5000']);
    assert.deepEqual(o.args, ['/elections']);
    assert.equal(o.options.until, '.leaflet-tile-loaded');
    assert.equal(o.options.timeout, 5000);
    assert.equal(parseArgs(['where']).options.port, 9222);
    for (const bad of [[], ['dance'], ['key', 'F5'], ['key', 'a'], ['walk', 'ArrowDown'], ['walk', 'ArrowDown', '0'], ['walk', 'ArrowDown', '501'],
        ['click', '1'], ['click', 'a', 'b'], ['move', '-1', '2'], ['type'], ['open'], ['shot'], ['--port', '0', 'where'], ['--port', '70000', 'where'], ['--port', 'x', 'where'], ['--nothing', '1', 'where']]) {
        assert.throws(() => parseArgs(bad), UsageError, JSON.stringify(bad));
    }
    assert.deepEqual(Object.keys(KEYS), ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter', 'Escape', 'Backspace', 'Tab']);
});

test('a key is a real key-down and key-up of the browser', async () => {
    assert.deepEqual(keyEvents('ArrowDown'), [
        { type: 'rawKeyDown', key: 'ArrowDown', code: 'ArrowDown', windowsVirtualKeyCode: 40, nativeVirtualKeyCode: 40 },
        { type: 'keyUp', key: 'ArrowDown', code: 'ArrowDown', windowsVirtualKeyCode: 40, nativeVirtualKeyCode: 40 },
    ]);
    assert.equal(keyEvents('Enter')[0].type, 'keyDown', 'Enter carries its character, so a form is sent as by a person');
    assert.equal(keyEvents('Enter')[0].text, '\r');
    assert.equal(keyEvents('Escape')[0].windowsVirtualKeyCode, 27);
    assert.throws(() => keyEvents('F5'), UsageError);
    const b = fakeBrowser({ wheres: [at(2, 200)] });
    assert.equal(await run(['key', 'ArrowDown', '2'], b.env), 0);
    const keys = b.state.sent.filter(m => m.method === 'Input.dispatchKeyEvent').map(m => m.params.type);
    assert.deepEqual(keys, ['rawKeyDown', 'keyUp', 'rawKeyDown', 'keyUp']);
    assert.equal(b.lines.length, 1, 'one JSON line');
    assert.equal(b.last().where.focus.id, 2);
    assert.equal(b.last().count, 2);
});

test('the first page is driven, and pages lists them without the secret of a sign-in link', async () => {
    assert.equal(pickPage(TARGETS).id, 'P1', 'not the tools page and not a worker');
    assert.equal(pickPage(TARGETS, '1').id, 'P2');
    assert.equal(pickPage(TARGETS, 'reference').id, 'P2');
    assert.equal(pickPage(TARGETS, 'nothing'), null);
    assert.equal(pickPage([]), null);
    const b = fakeBrowser();
    assert.equal(await run(['pages'], b.env), 0);
    assert.equal(b.lines.length, 1);
    assert.doesNotMatch(b.lines[0], /one-time-secret/);
    assert.equal(b.last().pages.find(p => p.id === 'P1').url, 'http://localhost:8080/kiosk/enter?t=(not shown)');
    assert.equal(b.state.sockets.length, 0, 'pages opens no page socket');
});

test('an address is printed without the values of its question-mark part', () => {
    assert.equal(safeUrl('https://node.example.org/kiosk/enter?t=abc&to=%2Fworkspace#frag'), 'https://node.example.org/kiosk/enter?t=(not shown)&to=(not shown)#(not shown)');
    assert.equal(safeUrl('http://localhost:8080/workspace'), 'http://localhost:8080/workspace');
    assert.equal(safeUrl('https://anna:pw@node.example.org/x'), 'https://(name not shown)@node.example.org/x');
    assert.equal(safeUrl('data:text/html;base64,AAAA'), 'data:(not shown)');
    assert.equal(safeUrl('not an address?key=1'), 'not an address');
});

test('where reads the focus and the layout, never what stands in a field', () => {
    const rect = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height });
    const label = { textContent: '  Your   name ' };
    const input = {
        tagName: 'INPUT', id: 'name', className: 'field wide extra', isContentEditable: false, labels: [label],
        attrs: { type: 'text', placeholder: 'Type here' },
        getAttribute(n) { return this.attrs[n] ?? null; },
        getBoundingClientRect: () => rect(100, 700, 400, 60),
        get value() { throw new Error('the value of the field was read'); },
        get textContent() { throw new Error('the text of the field was read'); },
    };
    const keyboard = { getBoundingClientRect: () => rect(0, 680, 1920, 400) };
    const page = (active, { osk = null, ready = null } = {}) => {
        const doc = {
            activeElement: active, title: 'Sign in', body: { tagName: 'BODY' },
            documentElement: { dataset: { device: 'tv' }, scrollWidth: 1920, scrollHeight: 3000 },
            querySelector: sel => (sel === '.osk' ? osk : sel === '.osk-ready' ? ready : null),
            getElementById: () => null,
            get cookie() { throw new Error('the cookie was read'); },
        };
        const win = {
            innerWidth: 1920, innerHeight: 1080, devicePixelRatio: 1, scrollX: 0, scrollY: 240.4, location: { href: 'http://localhost:8080/sign-in?next=x' },
            get localStorage() { throw new Error('the storage was read'); },
            get sessionStorage() { throw new Error('the storage was read'); },
        };
        return [doc, win];
    };
    const [doc, win] = page(input, { osk: keyboard });
    const w = whereInPage(doc, win);
    assert.deepEqual(w.focus, {
        id: 1, tag: 'input', type: 'text', role: 'textbox', name: 'Your name', selector: '#name', text_field: true,
        box: { x: 100, y: 700, width: 400, height: 60 }, on_screen: true, fully_on_screen: true, under_keyboard: true,
    });
    assert.deepEqual(w.scroll, { x: 0, y: 240 });
    assert.deepEqual(w.scroll_max, { x: 0, y: 1920 });
    assert.deepEqual(w.viewport, { width: 1920, height: 1080, scale: 1 });
    assert.equal(w.keyboard_open, true);
    assert.equal(w.screen_class, 'tv');
    assert.equal(whereInPage(doc, win).focus.id, 1, 'the same control keeps its number');
    // A button: its text is its name. Off the screen is said.
    const button = { tagName: 'BUTTON', id: '', className: 'btn', isContentEditable: false, textContent: 'Save', getAttribute: () => null, getBoundingClientRect: () => rect(100, 1200, 120, 40) };
    const [d2, w2] = page(button, { ready: {} });
    const out = whereInPage(d2, w2);
    assert.equal(out.focus.name, 'Save');
    assert.equal(out.focus.role, 'button');
    assert.equal(out.focus.selector, 'button.btn');
    assert.equal(out.focus.on_screen, false);
    assert.equal(out.keyboard_open, false);
    assert.equal(out.text_field_ready, true);
    // Nothing has the focus.
    const [d3, w3] = page(null);
    d3.activeElement = d3.body;
    assert.equal(whereInPage(d3, w3).focus, null);
    // The text the page runs holds no read of a cookie, of storage or of a field value.
    for (const fn of [whereInPage, sizesInPage]) {
        assert.doesNotMatch(fn.toString(), /cookie|localStorage|sessionStorage|indexedDB|\.value\b|innerHTML|outerHTML/);
    }
});

test('no command prints what stands in a field, a cookie or storage, and none asks the browser for them', async () => {
    const src = await readFile(new URL('../../scripts/ops/fleet/kiosk_drive.mjs', import.meta.url), 'utf8');
    const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    assert.doesNotMatch(code, /Network\.getCookies|Network\.getAllCookies|Storage\.|DOMStorage|IndexedDB|document\.cookie|localStorage|sessionStorage/);
    assert.doesNotMatch(code, /\.value\b/, 'no field value is read');
    // type: the text goes to the browser, and the line says only how many characters.
    const b = fakeBrowser({ wheres: [at(4, 300)] });
    assert.equal(await run(['type', SECRET], b.env), 0);
    assert.deepEqual(b.state.sent.find(m => m.method === 'Input.insertText').params, { text: SECRET });
    assert.doesNotMatch(b.lines.join('\n'), new RegExp(SECRET));
    assert.equal(b.last().typed_characters, SECRET.length);
    // The address of the page keeps the names of its question-mark part only.
    assert.equal(b.last().where.url, 'http://localhost:8080/workspace?person=(not shown)');
});

test('click and move send pointer messages at that place', async () => {
    const b = fakeBrowser({ wheres: [at(5, 300)] });
    assert.equal(await run(['click', '640', '360'], b.env), 0);
    const mouse = b.state.sent.filter(m => m.method === 'Input.dispatchMouseEvent').map(m => m.params);
    assert.deepEqual(mouse.map(p => p.type), ['mouseMoved', 'mousePressed', 'mouseReleased']);
    assert.ok(mouse.every(p => p.x === 640 && p.y === 360));
    assert.equal(mouse[1].button, 'left');
    assert.deepEqual(b.last().clicked, { x: 640, y: 360 });
    const m = fakeBrowser();
    assert.equal(await run(['move', '10', '20'], m.env), 0);
    assert.deepEqual(m.state.sent.filter(x => x.method === 'Input.dispatchMouseEvent').map(x => x.params.type), ['mouseMoved']);
    assert.deepEqual(m.last(), { ok: true, command: 'move', moved: { x: 10, y: 20 } });
});

test('walk gives the focus after each press and flags the press that went wrong', async () => {
    assert.deepEqual(pressFlags(at(1, 100), at(2, 200)), []);
    assert.deepEqual(pressFlags(at(1, 100), at(1, 100)), ['no_move']);
    assert.deepEqual(pressFlags(at(1, 100), at(1, 100, { scroll: { x: 0, y: 300 } })), [], 'the page scrolled: that is a move');
    assert.deepEqual(pressFlags(at(1, 100), at(2, 200, { keyboard_open: true })), ['keyboard_opened']);
    assert.deepEqual(pressFlags(at(1, 100, { keyboard_open: true }), at(1, 100, { keyboard_open: true })), ['no_move'], 'a keyboard that was open already is not flagged again');
    const off = at(3, 1500); off.focus.on_screen = false;
    assert.deepEqual(pressFlags(at(2, 200), off), ['off_screen']);
    assert.deepEqual(pressFlags(at(2, 200), at(null, 0)), ['no_focus']);
    assert.deepEqual(pressFlags(at(null, 0), at(null, 0)), ['no_focus', 'no_move']);
    // The fault the operator saw: down reaches a text field, a keyboard opens, and the next presses do not move.
    const field = at(3, 300, { keyboard_open: true });
    const b = fakeBrowser({ wheres: [at(1, 100), at(2, 200), field, field, field] });
    assert.equal(await run(['walk', 'ArrowDown', '4'], b.env), 0);
    assert.equal(b.lines.length, 1);
    const out = b.last();
    assert.deepEqual(out.flagged, [{ press: 2, flags: ['keyboard_opened'] }, { press: 3, flags: ['no_move'] }, { press: 4, flags: ['no_move'] }]);
    assert.deepEqual(out.steps.map(s => s.focus.id), [2, 3, 3, 3]);
    assert.equal(b.state.sent.filter(m => m.method === 'Input.dispatchKeyEvent').length, 8);
});

test('open goes to the page of the same node and gives the times', async () => {
    let asked = 0;
    const times = { response_start_ms: 180, dom_content_loaded_ms: 900, load_ms: 1400, first_contentful_paint_ms: 950, largest_contentful_paint_ms: 2100, largest_contentful_paint_part: 'img', files: 40, last_file_end_ms: 2600, pictures: 12, pictures_not_shown: 0, page_hidden: false };
    const b = fakeBrowser({
        wheres: [at(null, 0)],
        evals: { times, until: () => (++asked < 3 ? { ms: 50, origin: 1000 } : { ms: 2350, origin: 2000 }) },
    });
    assert.equal(await run(['open', '/elections/map?layer=2', '--until', '.leaflet-tile-loaded'], b.env), 0);
    assert.equal(b.state.sent.find(m => m.method === 'Page.navigate').params.url, 'http://localhost:8080/elections/map?layer=2');
    const out = b.last();
    assert.equal(out.opened, 'http://localhost:8080/elections/map?layer=(not shown)');
    assert.equal(out.response_start_ms, 180);
    assert.equal(out.dom_content_loaded_ms, 900);
    assert.equal(out.load_ms, 1400);
    assert.equal(out.largest_contentful_paint_ms, 2100);
    assert.equal(out.until, '.leaflet-tile-loaded');
    assert.equal(out.until_ms, 2350, 'the part of the page before does not count');
    assert.equal(out.load_seen, true);
    assert.equal(b.lines.length, 1);
    const bad = fakeBrowser();
    assert.equal(await run(['open', 'javascript:alert(1)'], bad.env), 2);
    assert.equal(bad.state.sent.some(m => m.method === 'Page.navigate'), false);
});

test('sizes passes the limits to the page, and shot writes the picture to the file', async () => {
    const sizes = { smallest_font_px: 11, small_text: [{ selector: 'p.note', font_px: 11, text: 'Small' }], small_text_count: 1, small_controls: [], small_controls_count: 0, cut_off: [], cut_off_count: 0 };
    const b = fakeBrowser({ evals: { sizes } });
    assert.equal(await run(['--min-font', '18', '--min-control', '48', 'sizes'], b.env), 0);
    assert.match(b.state.sent.find(m => m.method === 'Runtime.evaluate').params.expression, /\(document, window, 18, 48\)$/);
    assert.equal(b.last().smallest_font_px, 11);
    const s = fakeBrowser();
    assert.equal(await run(['shot', 'screen.png'], s.env), 0);
    assert.deepEqual(s.files, [['screen.png', 7]]);
    assert.deepEqual(s.last(), { ok: true, command: 'shot', file: 'screen.png', bytes: 7 });
    assert.doesNotMatch(s.lines[0], /cGljdHVyZQ/, 'the picture is not printed');
});

test('sizes finds small text, small controls and text cut off in its box', () => {
    const rect = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height });
    const body = { nodeType: 1, tagName: 'BODY', id: '', className: '', parentElement: null, children: [] };
    const el = (tagName, r, style = {}, over = {}) => {
        const e = {
            nodeType: 1, tagName, id: '', className: '', parentElement: body, isContentEditable: false, disabled: false,
            style: { visibility: 'visible', display: 'block', opacity: '1', fontSize: '20px', overflowX: 'visible', overflowY: 'visible', textOverflow: 'clip', ...style },
            scrollWidth: r.width, clientWidth: r.width, scrollHeight: r.height, clientHeight: r.height,
            getAttribute: () => null, getBoundingClientRect: () => r, textContent: '', ...over,
        };
        body.children.push(e);
        return e;
    };
    const big = el('H1', rect(40, 40, 600, 60), { fontSize: '40px' });
    const small = el('P', rect(40, 120, 600, 20), { fontSize: '11.5px' }, { className: 'note fine print' });
    const cut = el('SPAN', rect(40, 160, 200, 30), { overflowX: 'hidden', textOverflow: 'ellipsis' }, { scrollWidth: 420, id: 'title' });
    const below = el('P', rect(40, 5000, 600, 20), { fontSize: '8px' });
    const hidden = el('P', rect(40, 200, 600, 20), { fontSize: '6px', visibility: 'hidden' });
    const tiny = el('BUTTON', rect(700, 40, 24, 24), {}, { textContent: 'x' });
    const fine = el('BUTTON', rect(800, 40, 160, 56), {}, { textContent: 'Save' });
    const field = el('INPUT', rect(40, 240, 300, 30), {}, { type: 'text', textContent: 'never read', getAttribute: n => (n === 'name' ? 'email' : null) });
    const texts = [[big, 'Title'], [small, 'A small note'], [cut, 'A long name that does not fit'], [below, 'far down'], [hidden, 'not shown'], [tiny, 'x'], [fine, 'Save']];
    let i = 0;
    const doc = {
        body, documentElement: { scrollWidth: 1920 }, scrollingElement: { scrollWidth: 1920 },
        createTreeWalker: () => ({ nextNode: () => (i < texts.length ? { nodeValue: texts[i][1], parentElement: texts[i++][0] } : null) }),
        querySelectorAll: () => [tiny, fine, field],
    };
    const win = { innerWidth: 1920, innerHeight: 1080, devicePixelRatio: 1, getComputedStyle: e => e.style };
    const out = sizesInPage(doc, win, 16, 44);
    assert.equal(out.smallest_font_px, 11.5, 'text out of the view and hidden text do not count');
    assert.equal(out.smallest_font_at.selector, 'body > p.note.fine:nth-of-type(1)');
    assert.deepEqual(out.small_text, [{ selector: 'body > p.note.fine:nth-of-type(1)', font_px: 11.5, text: 'A small note' }]);
    assert.deepEqual(out.cut_off, [{ selector: '#title', how: 'width', text: 'A long name that does not fit', box: { x: 40, y: 160, width: 200, height: 30 } }]);
    assert.equal(out.controls, 3);
    assert.deepEqual(out.small_controls.map(c => [c.name, c.box.width, c.box.height]), [['x', 24, 24], ['email', 300, 30]]);
    assert.equal(out.small_controls_count, 2);
    assert.equal(out.page_scrolls_sideways, false);
    assert.doesNotMatch(JSON.stringify(out), /never read/);
});

test('with no browser on the port the line says how to open it', async () => {
    const b = fakeBrowser({ down: true });
    assert.equal(await run(['where'], b.env), 1);
    assert.equal(b.last().ok, false);
    assert.match(b.last().error, /KIOSK_DRIVE_PORT/);
    assert.match(b.last().error, /ssh -N -L 9222:127\.0\.0\.1:/);
    const none = fakeBrowser({ targets: [] });
    assert.equal(await run(['where'], none.env), 1);
    const usage = fakeBrowser();
    assert.equal(await run(['dance'], usage.env), 2);
    assert.equal(usage.state.fetched.length, 0, 'a bad command line asks the browser nothing');
});

test('a display with the browser rules on: the pages are listed, and the refused page is said in plain words', async () => {
    // Discovery (Raspberry Pi 3B+), 2026-12-22: the browser lists its pages and refuses each page socket.
    const b = fakeBrowser();
    b.env.WebSocket = class {
        constructor() { this.on = {}; queueMicrotask(() => this.on.error?.({})); }
        addEventListener(name, fn) { this.on[name] = fn; }
        close() {}
        send() {}
    };
    assert.equal(await run(['pages'], b.env), 0);
    assert.ok(b.last().pages.length > 0);
    assert.equal(await run(['where'], b.env), 1);
    assert.equal(b.last().ok, false);
    assert.equal(b.last().error, 'the page socket did not open');
    assert.match(b.last().cause, /LOCK_BROWSER=yes/);
    assert.match(b.last().cause, /lists the pages and does nothing else/);
    const example = await readFile(new URL('../../scripts/kiosk-display.conf.example', import.meta.url), 'utf8');
    assert.match(example, /with LOCK_BROWSER=yes the rule "no developer tools" is\r?\n# off only while this port is set/);
    assert.match(b.last().cause, /off only while the desk tool port is set/);
});

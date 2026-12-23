#!/usr/bin/env node
/* kiosk_drive.mjs - the desk drives the display browser of a box (work row W-0740).
 *
 * The display browser of a box is Chromium. With KIOSK_DRIVE_PORT set on the box
 * (scripts/kiosk-display.conf.example) it opens its remote debugging port on 127.0.0.1 of the box.
 * The desk opens an SSH tunnel to that port and runs this file. This file never opens the tunnel
 * and never talks to another address than 127.0.0.1.
 *
 *   on the box   KIOSK_DRIVE_PORT=9222 in the settings file of the display, then start the screen again
 *   on the desk  ssh -N -L 9222:127.0.0.1:9222 <box>
 *   on the desk  node scripts/ops/fleet/kiosk_drive.mjs where
 *
 * Commands. Each one prints one JSON line.
 *   pages                 the pages of the browser
 *   where                 address, title, the control that has the focus (tag, role, name or label,
 *                         its box on the screen), the scroll position, the size of the view, and
 *                         whether the on-screen keyboard of the app is open
 *   key <name> [count]    a real key press: ArrowUp ArrowDown ArrowLeft ArrowRight Enter Escape
 *                         Backspace Tab (the remote: arrows, OK = Enter, Back = Escape). Then "where".
 *   type <text>           the text goes into the text field that has the focus. Then "where".
 *                         (Seen with Chrome: when a button has the focus, the text goes into the
 *                         text field that had the focus last, and the focus goes back to it.)
 *   click <x> <y>         a pointer press and release at that place of the view. Then "where".
 *   move <x> <y>          the pointer moves to that place
 *   open <path>           go to that page of the same node (or a full address), then the times in
 *                         milliseconds from the start of the page: first answer byte, DOM content
 *                         loaded, load, largest contentful paint, and with --until <selector> the
 *                         time until that part shows. Also the HTTP code of the page, the number
 *                         of files it loaded and the pictures that do not show.
 *   sizes                 of the text and controls in the view: the smallest font size, text below
 *                         --min-font, controls below --min-control, text cut off in its box, and
 *                         parts wider than the view. A short list with selectors.
 *   shot <file>           a picture of the view as a PNG file, for the cases that need a picture
 *   walk <key> <count>    press the key that many times and give the focus after each press. A
 *                         press is flagged when the focus did not move (no_move), when the focus
 *                         is off the screen (off_screen), or when a keyboard opened (keyboard_opened).
 *
 * Options
 *   --port <n>          the local end of the tunnel (9222)
 *   --page <text>       which page: a number of "pages", or a part of its address (the first page)
 *   --until <selector>  for open: wait until this part is in the view
 *   --timeout <ms>      the longest wait of open (30000)
 *   --settle <ms>       the wait after a key before the focus is read (150)
 *   --min-font <px>     for sizes (16)
 *   --min-control <px>  for sizes (44)
 *
 * What it never prints: a cookie, browser storage, or what stands in a form field. An address is
 * printed without the values of its question-mark part (a one-time sign-in link stays secret).
 *
 * In Git Bash on Windows a path that starts with / is changed by the shell. Put MSYS_NO_PATHCONV=1
 * before the command: MSYS_NO_PATHCONV=1 node scripts/ops/fleet/kiosk_drive.mjs open /workspace
 *
 * Needs Node 22 or newer (the WebSocket of Node itself). No package is used.
 */
import { writeFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';

export const HOST = '127.0.0.1';

/* The keys of a remote, as the browser names them. */
export const KEYS = {
    ArrowUp: { code: 'ArrowUp', vk: 38 },
    ArrowDown: { code: 'ArrowDown', vk: 40 },
    ArrowLeft: { code: 'ArrowLeft', vk: 37 },
    ArrowRight: { code: 'ArrowRight', vk: 39 },
    Enter: { code: 'Enter', vk: 13, text: '\r' },
    Escape: { code: 'Escape', vk: 27 },
    Backspace: { code: 'Backspace', vk: 8 },
    Tab: { code: 'Tab', vk: 9 },
};

const COMMANDS = ['pages', 'where', 'key', 'type', 'click', 'move', 'open', 'sizes', 'shot', 'walk'];
const OPTIONS = { port: 9222, page: '', until: '', timeout: 30000, settle: 150, 'min-font': 16, 'min-control': 44 };
const NUMBER_OPTIONS = ['port', 'timeout', 'settle', 'min-font', 'min-control'];

export class UsageError extends Error {}

/** The command line as { command, args, options }. Throws UsageError on a line that cannot be used. */
export function parseArgs(argv) {
    const options = { ...OPTIONS };
    const rest = [];
    for (let i = 0; i < argv.length; i++) {
        const a = argv[i];
        if (rest.length === 0 && a.startsWith('--')) {
            const name = a.slice(2);
            if (name === 'host' || name === 'address') throw new UsageError(`the address is always ${HOST}; open an SSH tunnel to the box`);
            if (!(name in OPTIONS)) throw new UsageError(`unknown option ${a}`);
            const value = argv[++i];
            if (value === undefined) throw new UsageError(`${a} needs a value`);
            options[name] = NUMBER_OPTIONS.includes(name) ? wholeNumber(value, a) : value;
        } else if (rest.length > 0 && a.startsWith('--') && a.slice(2) in OPTIONS && rest[0] !== 'type') {
            const name = a.slice(2);
            const value = argv[++i];
            if (value === undefined) throw new UsageError(`${a} needs a value`);
            options[name] = NUMBER_OPTIONS.includes(name) ? wholeNumber(value, a) : value;
        } else {
            rest.push(a);
        }
    }
    const [command, ...args] = rest;
    if (!command) throw new UsageError('no command');
    if (!COMMANDS.includes(command)) throw new UsageError(`unknown command ${command}`);
    if (options.port < 1 || options.port > 65535) throw new UsageError('--port is a number from 1 to 65535');
    if (command === 'key' || command === 'walk') {
        if (!KEYS[args[0]]) throw new UsageError(`${command} needs one of: ${Object.keys(KEYS).join(' ')}`);
        const count = args[1] === undefined ? (command === 'walk' ? NaN : 1) : wholeNumber(args[1], 'the count');
        if (!(count >= 1 && count <= 500)) throw new UsageError(`${command} needs a count from 1 to 500`);
        return { command, args: [args[0], count], options };
    }
    if (command === 'click' || command === 'move') {
        if (args.length !== 2) throw new UsageError(`${command} needs x and y`);
        return { command, args: [wholeNumber(args[0], 'x'), wholeNumber(args[1], 'y')], options };
    }
    if (command === 'type' && args.length === 0) throw new UsageError('type needs the text');
    if (command === 'type') return { command, args: [args.join(' ')], options };
    if ((command === 'open' || command === 'shot') && args.length !== 1) throw new UsageError(`${command} needs one value`);
    return { command, args, options };
}

function wholeNumber(text, what) {
    if (!/^\d{1,9}$/.test(String(text))) throw new UsageError(`${what} is not a whole number: ${text}`);
    return Number(text);
}

/**
 * An address that is safe to print: the values of the question-mark part and of the part after #
 * are taken out. A one-time sign-in link keeps its secret.
 */
export function safeUrl(url) {
    const text = String(url ?? '');
    let u;
    try { u = new URL(text); } catch { return text.split(/[?#]/)[0]; }
    if (u.protocol === 'data:' || u.protocol === 'blob:') return `${u.protocol}(not shown)`;
    const names = [...new Set([...u.searchParams.keys()])];
    const user = u.username || u.password ? '(name not shown)@' : '';
    return `${u.protocol}//${user}${u.host}${u.pathname}${names.length ? '?' + names.map(n => `${n}=(not shown)`).join('&') : ''}${u.hash ? '#(not shown)' : ''}`;
}

/** The two messages of one key press, as Input.dispatchKeyEvent takes them. */
export function keyEvents(name) {
    const k = KEYS[name];
    if (!k) throw new UsageError(`unknown key ${name}`);
    const base = { key: name, code: k.code, windowsVirtualKeyCode: k.vk, nativeVirtualKeyCode: k.vk };
    return [
        k.text ? { type: 'keyDown', ...base, text: k.text, unmodifiedText: k.text } : { type: 'rawKeyDown', ...base },
        { type: 'keyUp', ...base },
    ];
}

/** The page to drive: the one `want` names (a number of the list, or a part of its address), else the first page. */
export function pickPage(targets, want = '') {
    const pages = (Array.isArray(targets) ? targets : []).filter(t => t && t.type === 'page' && t.webSocketDebuggerUrl && !String(t.url).startsWith('devtools://'));
    if (!pages.length) return null;
    const w = String(want);
    if (w === '') return pages[0];
    if (/^\d+$/.test(w)) return pages[Number(w)] ?? null;
    return pages.find(t => String(t.url).includes(w)) ?? null;
}

/** The address of a page socket is used only when it is on 127.0.0.1 and on the port of the tunnel. */
export function socketUrl(target, port) {
    let u;
    try { u = new URL(target.webSocketDebuggerUrl); } catch { return null; }
    if (u.protocol !== 'ws:') return null;
    // The browser names its own host and port here. Behind a tunnel the local end can differ, so both are set again.
    u.hostname = HOST;
    u.port = String(port);
    return u.toString();
}

/**
 * What one press did, for `walk`. `before` and `after` are answers of "where".
 * Flags: no_move (same control and same scroll), off_screen, keyboard_opened, no_focus.
 */
export function pressFlags(before, after) {
    const flags = [];
    const b = before?.focus, a = after?.focus;
    const sameScroll = before?.scroll?.x === after?.scroll?.x && before?.scroll?.y === after?.scroll?.y;
    if (!a) {
        flags.push('no_focus');
        if (!b && sameScroll) flags.push('no_move');
    } else {
        if (b && a.id === b.id && sameScroll && (before?.url === after?.url)) flags.push('no_move');
        if (a.on_screen === false) flags.push('off_screen');
    }
    if (after?.keyboard_open && !before?.keyboard_open) flags.push('keyboard_opened');
    return flags;
}

/* ------------------------------------------------------------------ run in the page
   These two functions are sent to the page as text. They read the layout only. They never read
   document.cookie, the storage of the browser, or the value of a field. */

/* eslint-disable no-var */
export function whereInPage(doc, win) {
    var clip = function (s) { s = String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); return s.length > 80 ? s.slice(0, 79) + '…' : s; };
    var el = doc.activeElement;
    // Into an open shadow root and a frame of the same site, as far as the focus goes.
    for (var hop = 0; hop < 8 && el; hop++) {
        var inner = null;
        try { inner = (el.shadowRoot && el.shadowRoot.activeElement) || (el.contentDocument && el.contentDocument.activeElement) || null; } catch (e) { inner = null; }
        if (!inner || inner === el) break;
        el = inner;
    }
    var vw = win.innerWidth, vh = win.innerHeight;
    var out = {
        url: String(win.location.href),
        title: clip(doc.title),
        focus: null,
        scroll: { x: Math.round(win.scrollX || 0), y: Math.round(win.scrollY || 0) },
        scroll_max: { x: 0, y: 0 },
        viewport: { width: vw, height: vh, scale: win.devicePixelRatio || 1 },
        keyboard_open: false,
        text_field_ready: false,
        screen_class: (doc.documentElement.dataset && (doc.documentElement.dataset.device || doc.documentElement.dataset.screen)) || null,
    };
    var root = doc.scrollingElement || doc.documentElement;
    out.scroll_max = { x: Math.max(0, Math.round(root.scrollWidth - vw)), y: Math.max(0, Math.round(root.scrollHeight - vh)) };
    var kb = doc.querySelector('.osk');
    if (kb) {
        var kr = kb.getBoundingClientRect();
        out.keyboard_open = kr.width > 0 && kr.height > 0;
        if (out.keyboard_open) out.keyboard_box = { x: Math.round(kr.left), y: Math.round(kr.top), width: Math.round(kr.width), height: Math.round(kr.height) };
    }
    out.text_field_ready = !!doc.querySelector('.osk-ready');
    if (!el || el === doc.body || el === doc.documentElement) return out;
    var tag = String(el.tagName || '').toLowerCase();
    var type = tag === 'input' ? String(el.getAttribute('type') || 'text').toLowerCase() : null;
    var field = tag === 'textarea' || tag === 'select' || tag === 'input' || el.isContentEditable === true;
    var textField = tag === 'textarea' || el.isContentEditable === true
        || (tag === 'input' && ['text', 'search', 'email', 'url', 'tel', 'number', 'password'].indexOf(type) >= 0);
    var implicit = { a: 'link', button: 'button', select: 'combobox', textarea: 'textbox', summary: 'button' };
    var role = el.getAttribute('role') || implicit[tag] || (tag === 'input' ? ({ checkbox: 'checkbox', radio: 'radio', range: 'slider', button: 'button', submit: 'button' }[type] || 'textbox') : null);
    var name = el.getAttribute('aria-label') || '';
    if (!name && el.getAttribute('aria-labelledby')) {
        name = el.getAttribute('aria-labelledby').split(/\s+/).map(function (id) { var n = doc.getElementById(id); return n ? n.textContent : ''; }).join(' ');
    }
    if (!name && el.labels && el.labels.length) name = el.labels[0].textContent;
    if (!name) name = el.getAttribute('title') || el.getAttribute('alt') || '';
    // The text of a link or a button is its name. What stands in a field is never read.
    if (!name && !field) name = el.textContent;
    if (!name && field) name = el.getAttribute('placeholder') || el.getAttribute('name') || '';
    var r = el.getBoundingClientRect();
    var ids = win.__kioskDriveIds || (win.__kioskDriveIds = { map: new WeakMap(), next: 1 });
    if (!ids.map.has(el)) ids.map.set(el, ids.next++);
    var cls = typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
    out.focus = {
        id: ids.map.get(el),
        tag: tag,
        type: type,
        role: role,
        name: clip(name),
        selector: el.id ? '#' + el.id : tag + cls,
        text_field: textField,
        box: { x: Math.round(r.left), y: Math.round(r.top), width: Math.round(r.width), height: Math.round(r.height) },
        on_screen: r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < vh && r.left < vw,
        fully_on_screen: r.width > 0 && r.height > 0 && r.top >= 0 && r.left >= 0 && r.bottom <= vh && r.right <= vw,
        under_keyboard: !!(out.keyboard_box && r.bottom > out.keyboard_box.y && r.top < out.keyboard_box.y + out.keyboard_box.height),
    };
    return out;
}

export function sizesInPage(doc, win, minFont, minControl) {
    var LIMIT = 15;
    var vw = win.innerWidth, vh = win.innerHeight;
    var clip = function (s) { s = String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); return s.length > 40 ? s.slice(0, 39) + '…' : s; };
    var sel = function (el) {
        var parts = [];
        for (var n = el, d = 0; n && n.nodeType === 1 && d < 4; n = n.parentElement, d++) {
            if (n.id) { parts.unshift('#' + n.id); break; }
            var tag = n.tagName.toLowerCase();
            var cls = typeof n.className === 'string' && n.className.trim() ? '.' + n.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
            var nth = '';
            if (n.parentElement) {
                var same = Array.prototype.filter.call(n.parentElement.children, function (c) { return c.tagName === n.tagName; });
                if (same.length > 1) nth = ':nth-of-type(' + (same.indexOf(n) + 1) + ')';
            }
            parts.unshift(tag + cls + nth);
        }
        return parts.join(' > ');
    };
    var inView = function (r) { return r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < vh && r.left < vw; };
    var shown = function (el) {
        // The inside of a closed part (details) has a size and is not drawn.
        if (el.checkVisibility && !el.checkVisibility()) return false;
        var s = win.getComputedStyle(el);
        return s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) !== 0;
    };
    var isField = function (el) { var t = el.tagName; return t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || el.isContentEditable === true; };
    var box = function (r) { return { x: Math.round(r.left), y: Math.round(r.top), width: Math.round(r.width), height: Math.round(r.height) }; };
    var out = {
        viewport: { width: vw, height: vh, scale: win.devicePixelRatio || 1 },
        limits: { min_font_px: minFont, min_control_px: minControl },
        text_elements: 0, smallest_font_px: null, smallest_font_at: null,
        small_text: [], small_text_count: 0,
        controls: 0, small_controls: [], small_controls_count: 0,
        cut_off: [], cut_off_count: 0,
        wider_than_view: [], wider_than_view_count: 0,
        page_scrolls_sideways: (doc.scrollingElement || doc.documentElement).scrollWidth > vw + 1,
    };
    var push = function (list, key, item) { out[key]++; if (list.length < LIMIT) list.push(item); };
    // Text: every element that holds text of its own and is in the view.
    var walker = doc.createTreeWalker(doc.body, 4 /* text nodes */);
    var seen = new Set();
    for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        if (!node.nodeValue || !node.nodeValue.trim()) continue;
        var el = node.parentElement;
        if (!el || seen.has(el)) continue;
        seen.add(el);
        var tagName = el.tagName;
        if (tagName === 'SCRIPT' || tagName === 'STYLE' || tagName === 'NOSCRIPT' || tagName === 'OPTION') continue;
        var r = el.getBoundingClientRect();
        if (!inView(r) || !shown(el)) continue;
        var cs = win.getComputedStyle(el);
        var px = Math.round(parseFloat(cs.fontSize) * 10) / 10;
        if (!(px > 0)) continue;
        out.text_elements++;
        var text = isField(el) ? '' : clip(node.nodeValue);
        if (out.smallest_font_px === null || px < out.smallest_font_px) { out.smallest_font_px = px; out.smallest_font_at = { selector: sel(el), text: text }; }
        if (px < minFont) push(out.small_text, 'small_text_count', { selector: sel(el), font_px: px, text: text });
        var hidesX = /hidden|clip/.test(cs.overflowX) || cs.textOverflow === 'ellipsis';
        var hidesY = /hidden|clip/.test(cs.overflowY);
        var cutX = hidesX && el.scrollWidth > el.clientWidth + 1;
        var cutY = hidesY && el.scrollHeight > el.clientHeight + 1 && !cs.webkitLineClamp;
        if (cutX || cutY) push(out.cut_off, 'cut_off_count', { selector: sel(el), how: cutX ? 'width' : 'height', text: text, box: box(r) });
        if (r.right > vw + 1 || r.left < -1) push(out.wider_than_view, 'wider_than_view_count', { selector: sel(el), text: text, box: box(r) });
    }
    // Controls: what a person presses.
    var controls = doc.querySelectorAll('a[href], button, input, select, textarea, summary, [role="button"], [role="link"], [role="tab"], [tabindex]');
    for (var i = 0; i < controls.length; i++) {
        var c = controls[i];
        if (c.disabled || c.getAttribute('tabindex') === '-1' || (c.tagName === 'INPUT' && c.type === 'hidden')) continue;
        var cr = c.getBoundingClientRect();
        if (!inView(cr) || !shown(c)) continue;
        out.controls++;
        if (cr.width < minControl || cr.height < minControl) {
            push(out.small_controls, 'small_controls_count', { selector: sel(c), name: isField(c) ? clip(c.getAttribute('aria-label') || c.getAttribute('name') || '') : clip(c.getAttribute('aria-label') || c.textContent), box: box(cr) });
        }
    }
    return out;
}
/* eslint-enable no-var */

/* ------------------------------------------------------------------ the protocol */

const SOCKET_REFUSED = 'the page socket did not open';

/** One page of the browser over its socket. `Socket` is the WebSocket class to use. */
export class Session {
    constructor(url, Socket) {
        this.next = 1;
        this.waiting = new Map();
        this.listeners = new Map();
        this.ws = new Socket(url);
        this.ready = new Promise((resolve, reject) => {
            this.ws.addEventListener('open', () => resolve());
            this.ws.addEventListener('error', () => reject(new Error(SOCKET_REFUSED)));
        });
        this.ws.addEventListener('message', ev => this.#heard(ev.data));
        this.ws.addEventListener('close', () => {
            for (const w of this.waiting.values()) w.reject(new Error('the page socket closed'));
            this.waiting.clear();
        });
    }

    #heard(data) {
        let msg;
        try { msg = JSON.parse(typeof data === 'string' ? data : String(data)); } catch { return; }
        if (msg.id && this.waiting.has(msg.id)) {
            const w = this.waiting.get(msg.id);
            this.waiting.delete(msg.id);
            if (msg.error) w.reject(new Error(`${w.method}: ${msg.error.message}`)); else w.resolve(msg.result ?? {});
        } else if (msg.method) {
            for (const fn of this.listeners.get(msg.method) ?? []) fn(msg.params ?? {});
        }
    }

    async send(method, params = {}) {
        await this.ready;
        const id = this.next++;
        return new Promise((resolve, reject) => {
            this.waiting.set(id, { resolve, reject, method });
            this.ws.send(JSON.stringify({ id, method, params }));
        });
    }

    /** Calls `fn` with every message of that name. Answers a function that ends the listening. */
    on(method, fn) {
        const list = this.listeners.get(method) ?? [];
        this.listeners.set(method, list);
        list.push(fn);
        return () => { const at = list.indexOf(fn); if (at !== -1) list.splice(at, 1); };
    }

    /** Resolves with the next message of that name, or with null after `ms`. */
    once(method, ms) {
        return new Promise(resolve => {
            const list = this.listeners.get(method) ?? [];
            this.listeners.set(method, list);
            let timer = null;
            const fn = params => { clearTimeout(timer); list.splice(list.indexOf(fn), 1); resolve(params); };
            list.push(fn);
            timer = setTimeout(() => { list.splice(list.indexOf(fn), 1); resolve(null); }, ms);
        });
    }

    /** Run a function of this file in the page and return its answer. */
    async call(fn, ...args) {
        const expression = `(${fn.toString()})(document, window${args.map(a => ', ' + JSON.stringify(a)).join('')})`;
        return this.eval(expression);
    }

    async eval(expression, awaitPromise = false) {
        const res = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise });
        if (res.exceptionDetails) throw new Error(`the page could not answer: ${res.exceptionDetails.exception?.description ?? res.exceptionDetails.text ?? 'error'}`.split('\n')[0]);
        const { value: answer } = res.result ?? {};
        return answer;
    }

    close() { try { this.ws.close(); } catch { /* already closed */ } }
}

async function where(session) {
    const w = await session.call(whereInPage);
    return { ...w, url: safeUrl(w.url) };
}

async function press(session, name, settle, sleep) {
    for (const ev of keyEvents(name)) await session.send('Input.dispatchKeyEvent', ev);
    await sleep(settle);
}

/* The times of the page that is open now, in milliseconds from its start. */
const TIMES = `(() => {
    const n = performance.getEntriesByType('navigation')[0];
    const paints = Object.fromEntries(performance.getEntriesByType('paint').map(p => [p.name, Math.round(p.startTime)]));
    const res = performance.getEntriesByType('resource');
    const imgs = [...document.images];
    return new Promise(resolve => {
        let lcp = null;
        try {
            new PerformanceObserver(list => { for (const e of list.getEntries()) lcp = { ms: Math.round(e.startTime), tag: e.element ? e.element.tagName.toLowerCase() : null, size: e.size }; })
                .observe({ type: 'largest-contentful-paint', buffered: true });
        } catch (e) { /* this browser does not measure it */ }
        setTimeout(() => resolve({
            http_code: n && n.responseStatus ? n.responseStatus : null,
            response_start_ms: n ? Math.round(n.responseStart) : null,
            dom_content_loaded_ms: n && n.domContentLoadedEventEnd ? Math.round(n.domContentLoadedEventEnd) : null,
            load_ms: n && n.loadEventEnd ? Math.round(n.loadEventEnd) : null,
            first_contentful_paint_ms: paints['first-contentful-paint'] ?? null,
            largest_contentful_paint_ms: lcp ? lcp.ms : null,
            largest_contentful_paint_part: lcp ? lcp.tag : null,
            files: res.length,
            last_file_end_ms: res.length ? Math.round(Math.max(...res.map(r => r.responseEnd))) : null,
            pictures: imgs.length,
            pictures_not_shown: imgs.filter(i => !(i.complete && i.naturalWidth > 0)).length,
            page_hidden: document.hidden,
        }), 300);
    });
})()`;

/* Is the part of `selector` in the view? Answers the time of the page, or null. */
const untilExpr = selector => `(() => {
    let el = null;
    try { el = document.querySelector(${JSON.stringify(selector)}); } catch (e) { return { bad: true }; }
    if (!el) return { ms: null, origin: performance.timeOrigin };
    const r = el.getBoundingClientRect(), s = getComputedStyle(el);
    const shown = r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none';
    return { ms: shown ? Math.round(performance.now()) : null, origin: performance.timeOrigin };
})()`;

async function open(session, target, opts, sleep) {
    await session.send('Page.enable');
    const before = await session.eval('({ href: location.href, origin: performance.timeOrigin })');
    let url;
    try { url = new URL(target, before.href).toString(); } catch { throw new UsageError(`not an address: ${target}`); }
    if (!/^https?:/.test(url)) throw new UsageError('open takes a page address (http or https)');
    const loaded = session.once('Page.loadEventFired', opts.timeout);
    const nav = await session.send('Page.navigate', { url });
    if (nav.errorText) return { opened: safeUrl(url), error: nav.errorText };
    let until = opts.until ? { selector: opts.until, ms: null } : null;
    const deadline = Date.now() + opts.timeout;
    const poll = async () => {
        while (until && until.ms === null && Date.now() < deadline) {
            let a = null;
            try { a = await session.eval(untilExpr(opts.until)); } catch { a = null; } // the page changes under the question
            if (a?.bad) { until.error = 'the selector cannot be read'; return; }
            // Only the new page counts: the old one can still hold a part of that name.
            if (a && a.origin !== before.origin && a.ms !== null) { until.ms = a.ms; return; }
            await sleep(50);
        }
    };
    const polling = poll();
    const fired = await loaded;
    await polling;
    let times = null;
    try { times = await session.eval(TIMES, true); } catch (e) { times = { error: e.message }; }
    const out = { opened: safeUrl(url), load_seen: fired !== null, ...times };
    if (until) { out.until = until.selector; out.until_ms = until.ms; if (until.error) out.until_error = until.error; if (until.ms === null && !until.error) out.until_error = `not in the view after ${opts.timeout} ms`; }
    out.where = await where(session);
    return out;
}

/**
 * One run. `env` gives fetch, WebSocket, out (a function that takes one line), sleep and writeFile,
 * so a test can stand in for the browser. Returns the exit code.
 */
export async function run(argv, env = {}) {
    const out = env.out ?? (line => process.stdout.write(line + '\n'));
    const sleep = env.sleep ?? (ms => new Promise(r => setTimeout(r, ms)));
    const fetchFn = env.fetch ?? globalThis.fetch;
    const Socket = env.WebSocket ?? globalThis.WebSocket;
    const save = env.writeFile ?? writeFile;
    const print = obj => out(JSON.stringify(obj));
    let parsed;
    try { parsed = parseArgs(argv); } catch (e) {
        print({ ok: false, error: e.message, usage: 'node scripts/ops/fleet/kiosk_drive.mjs [--port 9222] <pages|where|key|type|click|move|open|sizes|shot|walk> ...' });
        return 2;
    }
    const { command, args, options } = parsed;
    if (typeof Socket !== 'function') { print({ ok: false, error: 'this Node has no WebSocket of its own; use Node 22 or newer' }); return 2; }
    let targets;
    try {
        const res = await fetchFn(`http://${HOST}:${options.port}/json/list`);
        targets = await res.json();
    } catch {
        print({ ok: false, error: `no browser answers on ${HOST}:${options.port}. Set KIOSK_DRIVE_PORT on the box, start its screen again, and open the tunnel: ssh -N -L ${options.port}:127.0.0.1:<port on the box> <box>` });
        return 1;
    }
    if (command === 'pages') {
        const list = (Array.isArray(targets) ? targets : []).filter(t => t.type === 'page');
        print({ ok: true, pages: list.map((t, i) => ({ number: i, id: t.id, url: safeUrl(t.url), title: String(t.title ?? '').slice(0, 80) })) });
        return 0;
    }
    const page = pickPage(targets, options.page);
    const url = page ? socketUrl(page, options.port) : null;
    if (!url) { print({ ok: false, error: 'no page to drive. See the command "pages".' }); return 1; }
    const session = new Session(url, Socket);
    try {
        let result;
        if (command === 'where') {
            result = await where(session);
        } else if (command === 'key') {
            for (let i = 0; i < args[1]; i++) await press(session, args[0], options.settle, sleep);
            result = { key: args[0], count: args[1], where: await where(session) };
        } else if (command === 'walk') {
            let before = await where(session);
            const steps = [], flagged = [];
            for (let i = 1; i <= args[1]; i++) {
                await press(session, args[0], options.settle, sleep);
                const after = await where(session);
                const flags = pressFlags(before, after);
                steps.push({ press: i, flags, url: after.url === before.url ? undefined : after.url, focus: after.focus, scroll: after.scroll, keyboard_open: after.keyboard_open, text_field_ready: after.text_field_ready });
                if (flags.length) flagged.push({ press: i, flags });
                before = after;
            }
            result = { key: args[0], count: args[1], flagged, steps };
        } else if (command === 'type') {
            await session.send('Input.insertText', { text: args[0] });
            await sleep(options.settle);
            result = { typed_characters: [...args[0]].length, where: await where(session) };
        } else if (command === 'move' || command === 'click') {
            const [x, y] = args;
            await session.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x, y });
            if (command === 'click') {
                await session.send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
                await session.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
            }
            await sleep(options.settle);
            result = command === 'click' ? { clicked: { x, y }, where: await where(session) } : { moved: { x, y } };
        } else if (command === 'open') {
            result = await open(session, args[0], options, sleep);
        } else if (command === 'sizes') {
            result = await session.call(sizesInPage, options['min-font'], options['min-control']);
        } else if (command === 'shot') {
            const shot = await session.send('Page.captureScreenshot', { format: 'png' });
            const bytes = Buffer.from(shot.data ?? '', 'base64');
            await save(args[0], bytes);
            result = { file: args[0], bytes: bytes.length };
        }
        print({ ok: true, command, ...result });
        return 0;
    } catch (e) {
        const message = e instanceof Error ? e.message : String(e);
        // The list of pages was read, so the port and the tunnel work. Seen on Discovery (2026-12-22):
        // with the browser rules of the display on, the browser lists its pages and refuses each
        // page socket with HTTP 403 "Target is not inspectable". Since the ruling of 2026-12-23 the
        // rule is off while KIOSK_DRIVE_PORT is set under /etc (kiosk/browser-policy.sh), so this
        // answer now means: the port came from another place, or the screen was not started again.
        if (message === SOCKET_REFUSED) {
            print({ ok: false, command, error: message, cause: 'The browser answered the list of pages and refused the page. The browser rules of the display do this: with LOCK_BROWSER=yes the developer tools are off, and the driver uses them. The rule is off only while the desk tool port is set in /etc/statecraft-kiosk/kiosk.conf (KIOSK_DRIVE_PORT) and the screen was started again after that: sudo systemctl restart statecraft-kiosk. Until then the driver lists the pages and does nothing else.' });
            return 1;
        }
        print({ ok: false, command, error: message });
        return e instanceof UsageError ? 2 : 1;
    } finally {
        session.close();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    run(process.argv.slice(2)).then(code => { process.exitCode = code; });
}

#!/usr/bin/env node
/* desk_walk.mjs - the test harness of the desk and of every lane (work row W-0795, lane harness).
 *
 * It drives the display browser of a box as a person does, on top of kiosk_drive.mjs: the keys of
 * a remote, a pointer, a finger, typed text and a spoken phrase sent as text. It sets the kind and
 * the size of the screen, signs in as a named kind of test user, walks a list of pages, and writes
 * ONE JSON result for the walk with the time of each step, the errors of the page console, the
 * places where the focus is caught, and a picture of each step.
 *
 * The box side is the same as for kiosk_drive.mjs: KIOSK_DRIVE_PORT set on the box, the display
 * started again, and an SSH tunnel from the desk. This file talks to 127.0.0.1 only.
 *
 *   node scripts/ops/fleet/desk_walk.mjs screens
 *   node scripts/ops/fleet/desk_walk.mjs routes /login,/workspace --screen tv --port 9231
 *   node scripts/ops/fleet/desk_walk.mjs routes routes.txt --screen phone --as resident --ssh vinculum
 *   node scripts/ops/fleet/desk_walk.mjs run plan.json --port 9231 --out result.json
 *
 * Commands
 *   screens            the kinds of screen and their sizes, as one JSON line
 *   routes <list>      walk pages. <list> is a file with one path per line, or paths with commas.
 *                      Each page: open, times, console errors, sizes of text and controls, and on a
 *                      TV screen (or with --probe) the arrow-key check. One picture per page.
 *   run <plan.json>    run a plan: { "screen", "size", "as", "fresh", "steps": [ ... ] }. Steps below.
 *                      A plan stops at the first step that fails, so no key is pressed on a page
 *                      that is not the page the plan expects ("keep_going": true in the plan, or
 *                      in one step, goes on). The command "routes" always goes on to the next page.
 *   say <phrase>       send one phrase to the voice loop of the box as text (needs --ssh, no browser)
 *
 * Options
 *   --port <n>         the local end of the tunnel (9222)
 *   --page <text>      which page of the browser: a number, or a part of its address (the first)
 *   --screen <kind>    tv | tablet | phone | desktop | vehicle | native (native = the display as it is)
 *   --size <WxH>       another size for that kind of screen, for example 1280x720
 *   --force            when the page does not take the kind of screen from its size and its browser
 *                      name, set the choice "by hand" of the app for this walk and put the former
 *                      choice back at the end
 *   --fresh            walk in a new private window of the same browser: no sign-in of the display,
 *                      no kept choice. It is closed at the end. This is "a browser that is not paired".
 *   --origin <url>     the address of the node for --fresh (default: that of the page of the display)
 *   --as <kind>        sign in as that kind of test user. The name and the password are read on the
 *                      box from ~/.statecraft-test-users (mode 600, made by box_test_users.sh) and
 *                      are typed by this file. They are never printed and never written to the result.
 *   --ssh <alias>      the SSH name of the box, for --as and for the step "say"
 *                      (DESK_WALK_SSH holds a whole ssh command in place of "ssh -o BatchMode=yes <alias>")
 *   --probe            the arrow-key check on every page, on any kind of screen
 *   --presses <n>      the most key presses of one arrow-key check (60)
 *   --out <file>       the result file (scripts/ops/control/walks/<time>-<name>/result.json)
 *   --shots <dir>      the folder of the pictures (beside the result). --no-shots: no pictures.
 *   --name <text>      a name for the walk, used in the folder name
 *   --settle <ms>      the wait after a key before the focus is read (200)
 *   --timeout <ms>     the longest wait for a page (45000)
 *
 * Steps of a plan (each is one object; "note" may stand in any step)
 *   { "open": "/path", "until": "css selector" }     go to a page; times, HTTP code
 *   { "key": "ArrowDown", "count": 3 }               remote keys: the names of kiosk_drive.mjs
 *   { "walk": "ArrowDown", "count": 20 }             press and read the focus after each press
 *   { "seek": { "text_field": true }, "keys": ["ArrowDown", "ArrowRight"], "max": 40 }
 *   { "seek": { "name": "Stop broadcast" }, "keys": ["ArrowUp"] }
 *                                                    press the keys in turn (the next key when one
 *                                                    no longer moves) until the focus is on a text
 *                                                    field, or on a control whose name holds the text
 *   { "probe": "arrows", "presses": 60 }             the arrow-key check of the page that is open
 *   { "type": "text" }                               text into the field that has the focus
 *   { "click": [x, y] }  { "click": { "text": "Sign in" } }  { "click": { "selector": "#id" } }
 *   { "touch": [x, y] }  { "touch": { "text": "…" } }        a finger: touch start and touch end
 *   { "move": [x, y] }                               the pointer moves
 *   { "osk": "hello" }                               type with the on-screen keyboard of the app:
 *                                                    each sign is reached with the arrows and pressed with OK
 *   { "say": "what time is it" }                     the phrase goes to the voice loop of the box as text
 *   { "sizes": true }                                sizes of text and controls in the view
 *   { "act": { "post": "/legislatures/<id>/committees/assign", "body": { … } }, "want": "refused" }
 *                                                    the page files an act as the person who is signed in.
 *                                                    want: "refused" (the role does not carry it), "role_ok"
 *                                                    (the role carries it; the act stops at a later rule) or
 *                                                    "sign_in" (nobody is signed in). Give a body that can
 *                                                    never be completed: an act that is accepted is a fault.
 *   { "compare": "name", "reference": "folder", "most": 5 }
 *                                                    a picture against the kept picture <folder>/<name>.png:
 *                                                    the share of the view that changed, in percent. With no
 *                                                    kept picture this one is kept.
 *   { "wait": 500 }  { "wait_for": "css selector" }  { "shot": "name" }
 *   { "expect": { "screen": "tv", "url_has": "/login", "keyboard_open": true, "focus": true,
 *                 "focus_name": "E-mail", "focus_text_field": true, "focus_tag": "input",
 *                 "focus_under_keyboard": false, "focus_on_screen": true, "url_has_not": "/login" } }
 *
 * What it never prints or writes: a cookie, browser storage, what stands in a form field, the name
 * or the password of a test user, the answer text of the voice loop (only its length and its kind).
 *
 * Exit code: 0 the walk ran and found no fault, 1 a fault or a failed step, 2 a usage error.
 * Needs Node 22 or newer. No package is used.
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { spawn } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { pngToGrey } from './qr_read.mjs';
import { HOST, KEYS, Session, UsageError, keyEvents, pickPage, pressFlags, safeUrl, sizesInPage, socketUrl, whereInPage } from './kiosk_drive.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WALKS = path.join(HERE, '..', 'control', 'walks');

/* The kinds of screen. `mode` is the device mode the app must take (resources/js/lib/deviceMode.js).
   `agent` is added to the browser name: the app reads a television and a car from it. `mobile`
   makes the pointer of the page a finger (coarse, no hover). */
export const SCREENS = {
    tv: { mode: 'tv', width: 1920, height: 1080, scale: 1, mobile: false, touch: false, agent: ' SmartTV' },
    tablet: { mode: 'tablet', width: 1024, height: 768, scale: 2, mobile: true, touch: true, agent: '' },
    phone: { mode: 'phone', width: 390, height: 844, scale: 3, mobile: true, touch: true, agent: '' },
    desktop: { mode: 'desktop', width: 1440, height: 900, scale: 1, mobile: false, touch: false, agent: '' },
    vehicle: { mode: 'car', width: 1280, height: 720, scale: 1, mobile: true, touch: true, agent: ' Android Automotive' },
    native: { mode: null, width: 0, height: 0, scale: 0, mobile: false, touch: false, agent: '' },
};
export const MODE_KEY = 'cga.deviceMode';
export const USERS_FILE = '~/.statecraft-test-users';
const STEP_KINDS = ['open', 'key', 'walk', 'seek', 'probe', 'type', 'click', 'touch', 'move', 'osk', 'say', 'sizes', 'wait', 'wait_for', 'shot', 'expect', 'act', 'compare'];
export const ACT_WANTS = ['refused', 'role_ok', 'sign_in'];
/* The citation of a refusal by role (ConstitutionalEngine::authorize). */
const ROLE_RULE = 'CGA Roles & Forms Chart';
const OPTIONS = { port: 9222, page: '', screen: 'native', size: '', force: false, fresh: false, origin: '', as: '', ssh: '', probe: false, presses: 60, out: '', shots: '', 'no-shots': false, name: '', settle: 200, timeout: 45000 };
const FLAGS = ['force', 'fresh', 'probe', 'no-shots'];
const NUMBERS = ['port', 'presses', 'settle', 'timeout'];

/** The command line as { command, args, options }. */
export function parseWalkArgs(argv) {
    const options = { ...OPTIONS };
    const rest = [];
    for (let i = 0; i < argv.length; i++) {
        const a = argv[i];
        if (!a.startsWith('--')) { rest.push(a); continue; }
        const name = a.slice(2);
        if (name === 'host' || name === 'address') throw new UsageError(`the address is always ${HOST}; open an SSH tunnel to the box`);
        if (!(name in OPTIONS)) throw new UsageError(`unknown option ${a}`);
        if (FLAGS.includes(name)) { options[name] = true; continue; }
        const value = argv[++i];
        if (value === undefined) throw new UsageError(`${a} needs a value`);
        if (NUMBERS.includes(name)) {
            if (!/^\d{1,9}$/.test(value)) throw new UsageError(`${a} is not a whole number: ${value}`);
            options[name] = Number(value);
        } else options[name] = value;
    }
    const [command, ...args] = rest;
    if (!command) throw new UsageError('no command');
    if (!['screens', 'routes', 'run', 'say'].includes(command)) throw new UsageError(`unknown command ${command}`);
    if (command === 'say' && !args.length) throw new UsageError('say needs the phrase');
    if (command === 'say') return { command, args: [args.join(' ')], options };
    if (command !== 'screens' && args.length !== 1) throw new UsageError(`${command} needs one value`);
    if (options.port < 1 || options.port > 65535) throw new UsageError('--port is a number from 1 to 65535');
    if (!SCREENS[options.screen]) throw new UsageError(`--screen is one of: ${Object.keys(SCREENS).join(' ')}`);
    if (options.size && !parseSize(options.size)) throw new UsageError('--size is WIDTHxHEIGHT, for example 1280x720');
    if (options.as && !/^[a-z][a-z0-9_-]{0,31}$/.test(options.as)) throw new UsageError('--as is a short name in small letters, for example owner or resident');
    if (options.ssh && !/^[A-Za-z0-9._@-]{1,80}$/.test(options.ssh)) throw new UsageError('--ssh is the SSH name of the box');
    return { command, args, options };
}

export function parseSize(text) {
    const m = /^(\d{3,5})x(\d{3,5})$/.exec(String(text));
    return m ? { width: Number(m[1]), height: Number(m[2]) } : null;
}

/** The screen to set: a kind and, when given, another size. */
export function screenOf(kind, size = '') {
    const base = SCREENS[kind];
    if (!base) throw new UsageError(`unknown kind of screen ${kind}`);
    const s = size ? parseSize(size) : null;
    if (size && !s) throw new UsageError('the size is WIDTHxHEIGHT');
    return { kind, ...base, ...(s && kind !== 'native' ? s : {}) };
}

/** The lines of a route list: a file text or paths with commas. Lines that start with # are skipped. */
export function routeList(text) {
    return String(text).split(/[\r\n,]+/).map(s => s.trim()).filter(s => s && !s.startsWith('#'));
}

/** The plan of the command "routes": each page is opened, measured, checked and pictured. */
export function planFromRoutes(routes, options = {}) {
    const steps = [];
    const tv = (SCREENS[options.screen ?? 'native'] ?? SCREENS.native).mode === 'tv';
    routes.forEach((route, i) => {
        steps.push({ open: route });
        steps.push({ sizes: true });
        if (tv || options.probe) steps.push({ probe: 'arrows', presses: options.presses ?? 60 });
        steps.push({ shot: `${String(i + 1).padStart(2, '0')}-${route.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 40) || 'home'}` });
    });
    return { screen: options.screen ?? 'native', size: options.size ?? '', as: options.as ?? '', fresh: !!options.fresh, steps };
}

/** A plan that can run, or a UsageError that names the step that cannot. */
export function checkPlan(plan) {
    if (!plan || typeof plan !== 'object' || !Array.isArray(plan.steps)) throw new UsageError('a plan is an object with a list "steps"');
    if (plan.steps.length > 2000) throw new UsageError('a plan holds at most 2000 steps');
    plan.steps.forEach((s, i) => {
        const at = `step ${i + 1}`;
        if (!s || typeof s !== 'object') throw new UsageError(`${at} is not an object`);
        const kinds = STEP_KINDS.filter(k => k in s);
        if (kinds.length !== 1) throw new UsageError(`${at} needs exactly one of: ${STEP_KINDS.join(' ')}`);
        const k = kinds[0], v = s[k];
        if ((k === 'key' || k === 'walk') && !KEYS[v]) throw new UsageError(`${at}: ${k} needs one of: ${Object.keys(KEYS).join(' ')}`);
        if ((k === 'key' || k === 'walk') && s.count !== undefined && !(Number.isInteger(s.count) && s.count >= 1 && s.count <= 500)) throw new UsageError(`${at}: the count is from 1 to 500`);
        if (k === 'seek') {
            if (!v || typeof v !== 'object' || !(v.text_field === true || (typeof v.name === 'string' && v.name))) throw new UsageError(`${at}: seek needs { "text_field": true } or { "name": "text" }`);
            if (s.keys !== undefined && !(Array.isArray(s.keys) && s.keys.length && s.keys.every(x => KEYS[x]))) throw new UsageError(`${at}: keys is a list of: ${Object.keys(KEYS).join(' ')}`);
            if (s.max !== undefined && !(Number.isInteger(s.max) && s.max >= 1 && s.max <= 500)) throw new UsageError(`${at}: max is from 1 to 500`);
        }
        if (k === 'probe' && v !== 'arrows') throw new UsageError(`${at}: the only probe is "arrows"`);
        if (['open', 'type', 'say', 'osk', 'shot', 'wait_for'].includes(k) && (typeof v !== 'string' || !v)) throw new UsageError(`${at}: ${k} needs a text`);
        if (['click', 'touch', 'move'].includes(k) && !pointOk(v, k !== 'move')) throw new UsageError(`${at}: ${k} needs [x, y]${k !== 'move' ? ', { "text" } or { "selector" }' : ''}`);
        if (k === 'wait' && !(Number.isInteger(v) && v >= 0 && v <= 600000)) throw new UsageError(`${at}: wait is a number of milliseconds`);
        if (k === 'act' && !(v && typeof v === 'object' && typeof v.post === 'string' && /^\/(?!\/)/.test(v.post))) throw new UsageError(`${at}: act needs { "post": "/path" }`);
        if (k === 'act' && !ACT_WANTS.includes(s.want)) throw new UsageError(`${at}: want is one of: ${ACT_WANTS.join(' ')}`);
        if (k === 'compare' && (typeof v !== 'string' || !v || typeof s.reference !== 'string' || !s.reference)) throw new UsageError(`${at}: compare needs a name and "reference", the folder of the kept pictures`);
        if (k === 'expect' && (!v || typeof v !== 'object')) throw new UsageError(`${at}: expect is an object`);
    });
    if (plan.screen !== undefined && plan.screen !== '' && !SCREENS[plan.screen]) throw new UsageError(`the screen of the plan is one of: ${Object.keys(SCREENS).join(' ')}`);
    return plan;
}

function pointOk(v, named) {
    if (Array.isArray(v)) return v.length === 2 && v.every(n => Number.isInteger(n) && n >= 0);
    return named && !!v && typeof v === 'object' && (typeof v.text === 'string' || typeof v.selector === 'string');
}

/**
 * What an expect step says about "where". Returns the list of the things that are not as wanted.
 */
export function expectFails(want, where) {
    const fails = [];
    const f = where?.focus ?? null;
    const say = (what, wanted, got) => fails.push(`${what}: wanted ${JSON.stringify(wanted)}, got ${JSON.stringify(got)}`);
    for (const [k, v] of Object.entries(want ?? {})) {
        if (k === 'screen') { if (where?.screen_class !== v) say('screen', v, where?.screen_class ?? null); }
        else if (k === 'url_has') { if (!String(where?.url ?? '').includes(v)) say('address', v, where?.url ?? null); }
        else if (k === 'url_has_not') { if (String(where?.url ?? '').includes(v)) say('address without', v, where?.url ?? null); }
        else if (k === 'keyboard_open') { if (!!where?.keyboard_open !== !!v) say('keyboard open', !!v, !!where?.keyboard_open); }
        else if (k === 'focus') { if (!!f !== !!v) say('a control has the focus', !!v, !!f); }
        else if (k === 'focus_name') { if (!String(f?.name ?? '').toLowerCase().includes(String(v).toLowerCase())) say('name of the focused control', v, f?.name ?? null); }
        else if (k === 'focus_text_field') { if (!!f?.text_field !== !!v) say('the focus is in a text field', !!v, !!f?.text_field); }
        else if (k === 'focus_tag') { if (f?.tag !== v) say('tag of the focused control', v, f?.tag ?? null); }
        else if (k === 'focus_under_keyboard') { if (!!f?.under_keyboard !== !!v) say('the focused control is under the on-screen keyboard', !!v, !!f?.under_keyboard); }
        else if (k === 'focus_on_screen') { if ((f?.on_screen !== false && !!f) !== !!v) say('the focused control is on the screen', !!v, f?.on_screen ?? null); }
        else fails.push(`unknown expectation ${k}`);
    }
    return fails;
}

/**
 * What the answer to an act means. `answer` is { status, url, citation }.
 * accepted: the act went through. refused: the role does not carry it. sign_in: nobody is signed in.
 * role_ok: the role gate let it pass and a later rule stopped it. failed: the box failed or has no such act.
 */
export function actVerdict(answer) {
    const { status = 0, url = '', citation = '' } = answer ?? {};
    if (status === 401 || status === 419 || /\/login(\?|$)/.test(url)) return 'sign_in';
    if (status === 403 || (status === 422 && citation === ROLE_RULE)) return 'refused';
    if (status >= 200 && status < 300) return 'accepted';
    // 404 and 405: the address of the act is wrong, so no gate was asked.
    if (status >= 500 || [0, 404, 405, 429].includes(status)) return 'failed';
    return 'role_ok';
}

/**
 * How much of a picture changed, in percent: the two pictures in blocks of 16 by 16 dots, and the
 * share of the blocks whose mean grey differs by more than 12 of 255. A clock or a cursor changes
 * a few blocks. A page that lost its style changes most of them. Two sizes: 100.
 */
export function pictureChange(a, b, block = 16, step = 12) {
    if (a.width !== b.width || a.height !== b.height) return 100;
    let blocks = 0, changed = 0;
    for (let y = 0; y < a.height; y += block) {
        for (let x = 0; x < a.width; x += block) {
            let sa = 0, sb = 0, n = 0;
            for (let j = y; j < Math.min(y + block, a.height); j++) for (let i = x; i < Math.min(x + block, a.width); i++) { sa += a.grey[j * a.width + i]; sb += b.grey[j * a.width + i]; n++; }
            blocks++;
            if (Math.abs(sa - sb) / n > step) changed++;
        }
    }
    return Math.round((changed / blocks) * 1000) / 10;
}

/**
 * The verdict of one arrow-key check. `presses` is the list of { key, flags, focus } in the order
 * pressed, `controls` the number of controls a person can reach on the page, `escapes` the result
 * of each text-field check ({ name, left: true|false }).
 * Faults: no_first_focus (no arrow ever gave a control the focus), focus_lost (a press left no
 * control with the focus), off_screen (the focus went to a control that cannot be seen),
 * keyboard_opened_by_arrow (an arrow alone opened the on-screen keyboard), text_field_trap (no
 * arrow leaves a text field), trapped (the page has more controls and no arrow moves).
 */
export function probeVerdict(presses, controls, escapes = []) {
    const faults = [];
    const seen = new Map();
    let hadFocus = false, lost = 0, off = 0, opened = 0;
    for (const p of presses) {
        if (p.focus) { hadFocus = true; seen.set(p.focus.id, p.focus.name || p.focus.selector || p.focus.tag); }
        if (p.flags.includes('no_focus') && hadFocus) lost++;
        if (p.flags.includes('off_screen')) off++;
        if (p.flags.includes('keyboard_opened') && String(p.key).startsWith('Arrow')) opened++;
    }
    if (!hadFocus && controls > 0) faults.push({ fault: 'no_first_focus', note: `${controls} controls on the page and no arrow gave one the focus` });
    if (lost) faults.push({ fault: 'focus_lost', count: lost });
    if (off) faults.push({ fault: 'off_screen', count: off });
    if (opened) faults.push({ fault: 'keyboard_opened_by_arrow', count: opened });
    for (const e of escapes) if (!e.left) faults.push({ fault: 'text_field_trap', at: e.name });
    if (hadFocus && seen.size < 2 && controls >= 2) faults.push({ fault: 'trapped', note: `${controls} controls on the page, the arrows reached ${seen.size}` });
    return { reached: seen.size, controls, presses: presses.length, faults };
}

/* ------------------------------------------------------------------ run in the page
   Sent to the page as text. They read the layout only: never a cookie, never the storage of the
   browser, never what stands in a field. */

/* eslint-disable no-var */
/** The middle of the first control that can be seen and that `want` names: { text } or { selector }. */
export function findInPage(doc, win, want) {
    var vw = win.innerWidth, vh = win.innerHeight;
    var shown = function (el) {
        var r = el.getBoundingClientRect(), s = win.getComputedStyle(el);
        return r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < vh && r.left < vw && s.visibility !== 'hidden' && s.display !== 'none';
    };
    var answer = function (el) {
        var r = el.getBoundingClientRect();
        return { found: true, x: Math.round(Math.min(vw - 1, Math.max(0, r.left + r.width / 2))), y: Math.round(Math.min(vh - 1, Math.max(0, r.top + r.height / 2))), tag: el.tagName.toLowerCase() };
    };
    var list = [];
    if (want && typeof want.selector === 'string') {
        try { list = Array.prototype.slice.call(doc.querySelectorAll(want.selector)); } catch (e) { return { found: false, error: 'the selector cannot be read' }; }
        for (var i = 0; i < list.length; i++) if (shown(list[i])) return answer(list[i]);
        return { found: false, matches: list.length };
    }
    var text = String((want && want.text) || '').toLowerCase().replace(/\s+/g, ' ').trim();
    if (!text) return { found: false };
    list = doc.querySelectorAll('a[href], button, input, select, textarea, summary, label, [role="button"], [role="link"], [role="tab"], [role="menuitem"], [tabindex]');
    var best = null, bestLen = Infinity;
    for (var j = 0; j < list.length; j++) {
        var el = list[j], tag = el.tagName;
        var field = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
        var name = el.getAttribute('aria-label') || (el.labels && el.labels.length ? el.labels[0].textContent : '') || (field ? (el.getAttribute('placeholder') || el.getAttribute('name') || '') : el.textContent) || '';
        name = String(name).toLowerCase().replace(/\s+/g, ' ').trim();
        if (name.indexOf(text) < 0 || !shown(el)) continue;
        if (name.length < bestLen) { best = el; bestLen = name.length; }
    }
    return best ? answer(best) : { found: false };
}

/** How many controls a person can reach on this page, and the facts the app keeps about the screen. */
export function pageFacts(doc, win) {
    var list = doc.querySelectorAll('a[href], button, input, select, textarea, summary, [tabindex], [contenteditable="true"]');
    var n = 0, fields = 0;
    for (var i = 0; i < list.length; i++) {
        var el = list[i];
        if (el.disabled || el.getAttribute('tabindex') === '-1' || el.getAttribute('aria-disabled') === 'true') continue;
        if (el.tagName === 'INPUT' && el.type === 'hidden') continue;
        if (el.closest('[hidden], [inert], [aria-hidden="true"], [data-tv-input="off"], .osk')) continue;
        var r = el.getBoundingClientRect();
        if (!(r.width > 0 && r.height > 0)) continue;
        if (typeof el.checkVisibility === 'function' && !el.checkVisibility()) continue;
        var s = win.getComputedStyle(el);
        if (s.visibility === 'hidden' || s.display === 'none') continue;
        n++;
        if (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && ['text', 'search', 'email', 'url', 'tel', 'number', 'password'].indexOf(el.type) >= 0)) fields++;
    }
    var m = function (q) { try { return win.matchMedia(q).matches; } catch (e) { return null; } };
    var root = doc.documentElement;
    return {
        controls: n, text_fields: fields,
        device: (root.dataset && root.dataset.device) || null,
        screen: (root.dataset && root.dataset.screen) || null,
        pointer: { coarse: m('(any-pointer: coarse)'), fine: m('(any-pointer: fine)'), hover: m('(any-hover: hover)') },
        viewport: { width: win.innerWidth, height: win.innerHeight, scale: win.devicePixelRatio || 1 },
        layer_open: !!doc.querySelector('dialog[open], [aria-modal="true"], [data-tv-layer]'),
    };
}

/** The keys of the on-screen keyboard that can be seen: their sign and their middle. Never a field. */
export function oskKeysInPage(doc) {
    var kb = doc.querySelector('.osk');
    if (!kb) return { open: false, keys: [] };
    var r0 = kb.getBoundingClientRect();
    if (!(r0.width > 0 && r0.height > 0)) return { open: false, keys: [] };
    var out = [], list = kb.querySelectorAll('.osk-key');
    for (var i = 0; i < list.length; i++) {
        var b = list[i], r = b.getBoundingClientRect();
        if (!(r.width > 0 && r.height > 0)) continue;
        // A key of a sign carries a place name (r0c3) and shows its sign. A key of an act carries the name of the act.
        var id = b.getAttribute('data-osk-id') || '';
        var sign = /^r\d+c\d+$/.test(id) || !id ? String(b.textContent || '').trim() : id;
        out.push({ sign: sign.slice(0, 24), x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2), current: b.classList.contains('cursor') });
    }
    return { open: true, keys: out };
}
/* eslint-enable no-var */

/* ------------------------------------------------------------------ the walk */

const sleepReal = ms => new Promise(r => setTimeout(r, ms));
const clip = (s, n = 200) => { const t = String(s ?? '').replace(/\s+/g, ' ').trim(); return t.length > n ? t.slice(0, n - 1) + '…' : t; };
/* An address inside a console line keeps no value of its question-mark part. */
const safeText = s => clip(String(s ?? '').replace(/https?:\/\/[^\s'")]+/g, u => safeUrl(u)), 300);

/** Collects the errors of the page: console errors, uncaught errors, failed loads and HTTP codes from 400. */
export class ErrorWatch {
    constructor(session) {
        this.items = [];
        this.mark = 0;
        const on = (method, fn) => { const l = session.listeners.get(method) ?? []; session.listeners.set(method, l); l.push(fn); };
        on('Runtime.exceptionThrown', p => this.add('uncaught', p.exceptionDetails?.exception?.description ?? p.exceptionDetails?.text));
        on('Runtime.consoleAPICalled', p => { if (p.type === 'error' || p.type === 'assert') this.add('console', (p.args ?? []).map(a => a.value ?? a.description ?? a.type).join(' ')); });
        on('Log.entryAdded', p => { if (p.entry?.level === 'error') this.add(p.entry.source ?? 'log', `${p.entry.text ?? ''} ${p.entry.url ?? ''}`); });
        on('Network.responseReceived', p => { const s = p.response?.status ?? 0; if (s >= 400) this.add('http', `${s} ${safeUrl(p.response.url)}`); });
        on('Network.loadingFailed', p => { if (!p.canceled) this.add('load', `${p.errorText ?? 'failed'} ${p.type ?? ''}`); });
    }

    add(kind, text) { if (this.items.length < 500) this.items.push({ kind, text: safeText(String(text ?? '').split('\n')[0]) }); }

    /** The errors since the last call. */
    take() { const out = this.items.slice(this.mark); this.mark = this.items.length; return out; }
}

async function where(session) {
    const w = await session.call(whereInPage);
    return { ...w, url: safeUrl(w.url) };
}

async function press(session, name, settle, sleep) {
    for (const ev of keyEvents(name)) await session.send('Input.dispatchKeyEvent', ev);
    await sleep(settle);
}

async function point(session, v) {
    if (Array.isArray(v)) return { x: v[0], y: v[1] };
    const at = await session.call(findInPage, v);
    if (!at?.found) throw new Error(`no control that can be seen is named ${JSON.stringify(v.text ?? v.selector)}`);
    return { x: at.x, y: at.y, tag: at.tag };
}

/** Set the kind of screen for this session of the browser. It ends when the session ends. */
export async function applyScreen(session, screen) {
    if (screen.kind === 'native') return { asked: 'native' };
    await session.send('Emulation.setDeviceMetricsOverride', { width: screen.width, height: screen.height, deviceScaleFactor: screen.scale, mobile: screen.mobile });
    await session.send('Emulation.setTouchEmulationEnabled', { enabled: screen.touch, maxTouchPoints: screen.touch ? 5 : 1 });
    if (screen.agent) {
        const agent = await session.eval('navigator.userAgent');
        if (!String(agent).includes(screen.agent.trim())) await session.send('Emulation.setUserAgentOverride', { userAgent: String(agent) + screen.agent });
    }
    return { asked: screen.kind, width: screen.width, height: screen.height };
}

/* Only the key of the device mode is read or written, and its value is one of five mode names. */
const readMode = `(() => { try { const v = localStorage.getItem(${JSON.stringify(MODE_KEY)}); return ['phone','tablet','desktop','tv','car'].includes(v) ? v : null; } catch (e) { return null; } })()`;
const writeMode = v => `(() => { try { ${v ? `localStorage.setItem(${JSON.stringify(MODE_KEY)}, ${JSON.stringify(v)})` : `localStorage.removeItem(${JSON.stringify(MODE_KEY)})`}; return true; } catch (e) { return false; } })()`;

async function openPage(session, target, opts, sleep) {
    const before = await session.eval('({ href: location.href, origin: performance.timeOrigin })');
    let url;
    try { url = new URL(target, opts.base || before.href).toString(); } catch { throw new UsageError(`not an address: ${target}`); }
    if (!/^https?:/.test(url)) throw new UsageError('open takes a page address (http or https)');
    const started = Date.now();
    const loaded = session.once('Page.loadEventFired', opts.timeout);
    const nav = await session.send('Page.navigate', { url });
    if (nav.errorText) return { opened: safeUrl(url), error: nav.errorText };
    const fired = await loaded;
    let until_ms = null;
    if (opts.until) {
        const deadline = Date.now() + opts.timeout;
        while (Date.now() < deadline) {
            let ok = false;
            try { ok = await session.eval(`(() => { try { const e = document.querySelector(${JSON.stringify(opts.until)}); if (!e) return false; const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0; } catch (e) { return false; } })()`); } catch { ok = false; }
            if (ok) { until_ms = Date.now() - started; break; }
            await sleep(100);
        }
    }
    // On a busy box the page can be loaded before the app has started. The app writes the kind of screen when it starts.
    for (let i = 0; i < 40; i++) {
        let up = null;
        try { up = (await session.call(pageFacts)).device; } catch { up = null; }
        if (up) break;
        await sleep(250);
    }
    await sleep(opts.settle);
    let t = null;
    try {
        t = await session.eval(`(() => { const n = performance.getEntriesByType('navigation')[0]; const p = Object.fromEntries(performance.getEntriesByType('paint').map(x => [x.name, Math.round(x.startTime)]));
            return { http_code: n && n.responseStatus ? n.responseStatus : null, response_start_ms: n ? Math.round(n.responseStart) : null, dom_content_loaded_ms: n && n.domContentLoadedEventEnd ? Math.round(n.domContentLoadedEventEnd) : null,
                load_ms: n && n.loadEventEnd ? Math.round(n.loadEventEnd) : null, first_contentful_paint_ms: p['first-contentful-paint'] ?? null, files: performance.getEntriesByType('resource').length }; })()`);
    } catch (e) { t = { error: clip(e.message) }; }
    const out = { opened: safeUrl(url), load_seen: fired !== null, wall_ms: Date.now() - started, ...t };
    if (opts.until) { out.until = opts.until; out.until_ms = until_ms; if (until_ms === null) out.error = `"${opts.until}" not in the view after ${opts.timeout} ms`; }
    if (!out.error && out.http_code && out.http_code >= 400) out.error = `the page answered HTTP ${out.http_code}`;
    if (!out.error && !out.load_seen) out.error = `no load after ${opts.timeout} ms`;
    return out;
}

/** The arrow-key check of the page that is open. */
export async function probeArrows(session, budget, settle, sleep) {
    const facts = await session.call(pageFacts);
    const presses = [], escapes = [], checked = new Set();
    let before = await where(session);
    let left = budget;
    const one = async key => {
        await press(session, key, settle, sleep);
        const after = await where(session);
        const flags = pressFlags(before, after);
        presses.push({ key, flags, focus: after.focus ? { id: after.focus.id, name: after.focus.name, tag: after.focus.tag, selector: after.focus.selector, text_field: after.focus.text_field } : null });
        const moved = !flags.includes('no_move');
        // An arrow alone must never open the keyboard. When it did, Back closes it so the check goes on.
        if (after.keyboard_open && !before.keyboard_open) { await press(session, 'Escape', settle, sleep); before = await where(session); } else before = after;
        left--;
        return { moved, after };
    };
    const escape = async () => {
        const f = before.focus;
        if (!f?.text_field || checked.has(f.id) || left < 4) return;
        checked.add(f.id);
        let out = false;
        for (const key of ['ArrowDown', 'ArrowUp', 'ArrowRight', 'ArrowLeft']) {
            const r = await one(key);
            if (r.after.focus && r.after.focus.id !== f.id) { out = true; break; }
        }
        escapes.push({ name: f.name || f.selector, left: out });
    };
    for (const key of ['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft']) {
        let still = 0;
        while (left > 0 && still < 2) {
            const r = await one(key);
            still = r.moved ? 0 : still + 1;
            await escape();
        }
    }
    const verdict = probeVerdict(presses, facts.controls, escapes);
    return { ...verdict, text_fields: facts.text_fields, device: facts.device, pointer: facts.pointer, escapes, flagged: presses.map((p, i) => ({ press: i + 1, key: p.key, flags: p.flags, focus: p.focus?.name ?? null })).filter(p => p.flags.some(f => f !== 'no_move')).slice(0, 20) };
}

/** Type a text with the on-screen keyboard of the app: each sign is reached with the arrows and pressed with OK. */
export async function typeWithOsk(session, text, settle, sleep) {
    const typed = [], missing = [];
    const find = async ch => {
        const kb = await session.call(oskKeysInPage);
        if (!kb.open) throw new Error('the on-screen keyboard is not open');
        return ch === ' ' ? kb.keys.find(k => k.sign === 'space') : (kb.keys.find(k => k.sign === ch) ?? kb.keys.find(k => k.sign.length === 1 && k.sign.toLowerCase() === ch.toLowerCase()));
    };
    // The cursor of the keyboard goes to the key by arrows: rows first, then columns. Then OK.
    const pressKeyOf = async key => {
        for (let tries = 0; tries < 60; tries++) {
            const cur = (await session.call(oskKeysInPage)).keys.find(k => k.current);
            if (!cur) return false;
            if (Math.abs(cur.y - key.y) > 8) await press(session, cur.y < key.y ? 'ArrowDown' : 'ArrowUp', settle, sleep);
            else if (Math.abs(cur.x - key.x) > 8) await press(session, cur.x < key.x ? 'ArrowRight' : 'ArrowLeft', settle, sleep);
            else { await press(session, 'Enter', settle, sleep); return true; }
        }
        return false;
    };
    for (const ch of [...text]) {
        let key = await find(ch);
        if (!key) {
            // The sign is on the other page of the keyboard: letters or signs. A person presses the key that turns the page.
            const turn = (await session.call(oskKeysInPage)).keys.find(k => k.sign === 'symbols');
            if (turn && await pressKeyOf(turn)) key = await find(ch);
        }
        if (key && await pressKeyOf(key)) typed.push(ch); else missing.push(ch);
    }
    return { typed_signs: typed.length, by: 'arrows and OK', not_typed: missing.length };
}

/* ------------------------------------------------------------------ the box: test users and the voice loop */

function sshCommand(options, env) {
    const whole = (env.DESK_WALK_SSH ?? process.env.DESK_WALK_SSH ?? '').trim();
    if (whole) return whole.match(/"[^"]*"|\S+/g).map(p => p.replace(/^"|"$/g, ''));
    if (!options.ssh) throw new UsageError('this needs --ssh <the SSH name of the box>');
    return ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=30', options.ssh];
}

function runOnBox(argv, remote, stdin, spawnFn) {
    return new Promise(resolve => {
        const child = spawnFn(argv[0], [...argv.slice(1), remote], { stdio: ['pipe', 'pipe', 'pipe'] });
        let out = '', err = '';
        child.stdout.on('data', d => { out += d; });
        child.stderr.on('data', d => { err += d; });
        child.on('error', () => resolve({ code: 255, out, err }));
        child.on('close', code => resolve({ code: code ?? 255, out, err }));
        child.stdin.end(stdin ?? '');
    });
}

/**
 * One line of the users file of the box: kind, name, password, separated by tabs. Returns
 * { login, secret } or throws. The file must be mode 600. Nothing of it is printed.
 */
export function pickTestUser(text, kind) {
    const lines = String(text).split(/\r?\n/);
    const mode = (lines.shift() ?? '').trim();
    if (mode !== '600') throw new Error(`the users file of the box is not mode 600 (it is ${/^\d{3,4}$/.test(mode) ? mode : 'absent'}). Run box_test_users.sh on the box.`);
    for (const l of lines) {
        const p = l.split('\t');
        if (p.length >= 3 && p[0] === kind && p[1] && p[2]) return { login: p[1], secret: p[2] };
    }
    throw new Error(`the users file of the box has no test user of the kind "${kind}"`);
}

async function signIn(session, kind, options, env, sleep) {
    const res = await runOnBox(sshCommand(options, env), `f=${USERS_FILE}; stat -c %a "$f" 2>/dev/null || echo absent; cat "$f" 2>/dev/null`, '', env.spawn ?? spawn);
    if (res.code !== 0) throw new Error('the box did not give the users file (ssh failed)');
    const user = pickTestUser(res.out, kind);
    const opened = await openPage(session, '/login', { base: options.base, timeout: options.timeout, settle: options.settle, until: 'input[name="email"]' }, sleep);
    if (opened.error) throw new Error(`the sign-in page did not open: ${opened.error}`);
    for (const [selector, value] of [['input[name="email"]', user.login], ['input[name="password"]', user.secret]]) {
        const at = await point(session, { selector });
        await session.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: at.x, y: at.y, button: 'left', clickCount: 1 });
        await session.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: at.x, y: at.y, button: 'left', clickCount: 1 });
        await sleep(options.settle);
        const ok = await session.eval(`document.activeElement === document.querySelector(${JSON.stringify(selector)}) || (document.querySelector(${JSON.stringify(selector)}).focus(), true)`);
        if (!ok) throw new Error('the sign-in field did not take the focus');
        await session.send('Input.insertText', { text: value });
    }
    // The form is sent, not the Enter key: on a television OK on a text field opens the on-screen keyboard.
    await session.eval(`document.querySelector('input[name="password"]').form.requestSubmit()`);
    const deadline = Date.now() + options.timeout;
    let w = null;
    while (Date.now() < deadline) {
        await sleep(300);
        try { w = await where(session); } catch { continue; }
        if (!/\/login$/.test(new URL(w.url).pathname)) break;
    }
    await sleep(800);
    const signedIn = !!w && !/\/login$/.test(new URL(w.url).pathname);
    return { as: kind, signed_in: signedIn, landed: w ? new URL(w.url).pathname : null };
}

/** A phrase goes to the voice loop of the box as text. The answer text is not kept: only its length and kind. */
async function sayOnBox(phrase, options, env) {
    const cmd = env.DESK_WALK_VOICE ?? process.env.DESK_WALK_VOICE ?? 'cd ~/statecraft-voice/app/voice-assistant && ~/statecraft-voice/venv/bin/python -m statecraft_voice.heard';
    const started = Date.now();
    const res = await runOnBox(sshCommand(options, env), cmd, phrase + '\n', env.spawn ?? spawn);
    const line = res.out.trim().split(/\r?\n/).filter(l => l.startsWith('{')).pop();
    let j = null;
    try { j = JSON.parse(line ?? ''); } catch { j = null; }
    if (res.code !== 0 || !j) return { said_words: phrase.split(/\s+/).length, ms: Date.now() - started, error: 'the voice loop of the box did not take the phrase (is statecraft_voice.heard on the box, and its key file?)' };
    return { said_words: phrase.split(/\s+/).length, ms: Date.now() - started, answer_words: j.answer_words ?? null, follow: !!j.follow, fault: j.fault ?? null, ignored: !!j.ignored, ...(j.fault ? { error: `the voice loop answered with the failure ${j.fault}` } : {}) };
}

/* ------------------------------------------------------------------ one run */

function stamp(d = new Date()) { return d.toISOString().replace(/[-:]/g, '').replace(/\..*/, '').replace('T', '-'); }

/**
 * One run. `env` gives fetch, WebSocket, out, sleep, writeFile, mkdir, readFile, spawn and now, so a
 * test can stand in for the browser and the box. Returns the exit code.
 */
export async function run(argv, env = {}) {
    const out = env.out ?? (line => process.stdout.write(line + '\n'));
    const sleep = env.sleep ?? sleepReal;
    const fetchFn = env.fetch ?? globalThis.fetch;
    const Socket = env.WebSocket ?? globalThis.WebSocket;
    const save = env.writeFile ?? writeFile;
    const makeDir = env.mkdir ?? mkdir;
    const read = env.readFile ?? readFile;
    const print = obj => out(JSON.stringify(obj));
    let parsed, plan;
    try {
        parsed = parseWalkArgs(argv);
        if (parsed.command === 'screens') { print({ ok: true, screens: SCREENS }); return 0; }
        if (parsed.command === 'say') {
            // No browser is needed: the phrase goes to the voice loop of the box, and one line comes back.
            const said = await sayOnBox(parsed.args[0], parsed.options, env);
            print({ ok: !said.error, command: 'say', ...said });
            return said.error ? 1 : 0;
        }
        if (parsed.command === 'routes') {
            const a = parsed.args[0];
            let text = a;
            if (!a.startsWith('/') && !a.includes(',')) { try { text = await read(a, 'utf8'); } catch { throw new UsageError(`the route list ${a} cannot be read`); } }
            const routes = routeList(text);
            if (!routes.length) throw new UsageError('the route list is empty');
            plan = planFromRoutes(routes, parsed.options);
        } else {
            let text;
            try { text = await read(parsed.args[0], 'utf8'); } catch { throw new UsageError(`the plan ${parsed.args[0]} cannot be read`); }
            try { plan = JSON.parse(text); } catch { throw new UsageError('the plan is not JSON'); }
        }
        checkPlan(plan);
    } catch (e) {
        print({ ok: false, error: e.message, usage: 'node scripts/ops/fleet/desk_walk.mjs <screens | routes <list> | run <plan.json> | say <phrase>> [--screen tv] [--port 9222] ...' });
        return 2;
    }
    const options = parsed.options;
    // The command line wins over the plan.
    const given = name => argv.includes(`--${name}`);
    const kind = given('screen') ? options.screen : (plan.screen || options.screen);
    const size = given('size') ? options.size : (plan.size || options.size);
    const as = given('as') ? options.as : (plan.as || options.as);
    const fresh = options.fresh || !!plan.fresh;
    const force = options.force || !!plan.force;
    let screen;
    try { screen = screenOf(kind, size); } catch (e) { print({ ok: false, error: e.message }); return 2; }
    if (typeof Socket !== 'function') { print({ ok: false, error: 'this Node has no WebSocket of its own; use Node 22 or newer' }); return 2; }

    const name = (options.name || plan.name || parsed.command).replace(/[^A-Za-z0-9_-]+/g, '-').slice(0, 40);
    const folder = options.out ? path.dirname(options.out) : path.join(WALKS, `${stamp(env.now ? env.now() : new Date())}-${name}-${screen.kind}`);
    const outFile = options.out || path.join(folder, 'result.json');
    const shots = options['no-shots'] ? '' : (options.shots || path.join(folder, 'shots'));

    let targets, version;
    try {
        targets = await (await fetchFn(`http://${HOST}:${options.port}/json/list`)).json();
        if (fresh) version = await (await fetchFn(`http://${HOST}:${options.port}/json/version`)).json();
    } catch {
        print({ ok: false, error: `no browser answers on ${HOST}:${options.port}. Set KIOSK_DRIVE_PORT on the box, start its screen again, and open the tunnel: ssh -N -L ${options.port}:127.0.0.1:<port on the box> <box>` });
        return 1;
    }
    const first = pickPage(targets, options.page);
    let base = options.origin;
    if (!base && first) { try { const u = new URL(first.url); if (/^https?:$/.test(u.protocol)) base = u.origin; } catch { /* no address */ } }
    if (!base) { print({ ok: false, error: 'no page of the node is open on the display. Give --origin <the address of the node>.' }); return 1; }

    const result = { ok: false, walk: name, started: (env.now ? env.now() : new Date()).toISOString(), node: safeUrl(base), fresh, screen: { asked: screen.kind }, user: as ? { as } : null, steps: [], console_errors: [], faults: [], totals: {} };
    let browser = null, context = null, session = null, keptMode, forced = false;
    const t0 = Date.now();
    try {
        let pageUrl;
        if (fresh) {
            const b = socketUrl({ webSocketDebuggerUrl: version?.webSocketDebuggerUrl }, options.port);
            if (!b) throw new Error('the browser gave no address for a new window');
            browser = new Session(b, Socket);
            context = (await browser.send('Target.createBrowserContext', { disposeOnDetach: true })).browserContextId;
            const made = await browser.send('Target.createTarget', { url: 'about:blank', browserContextId: context, newWindow: true });
            pageUrl = `ws://${HOST}:${options.port}/devtools/page/${made.targetId}`;
        } else {
            pageUrl = first ? socketUrl(first, options.port) : null;
            if (!pageUrl) throw new Error('no page to drive');
        }
        session = new Session(pageUrl, Socket);
        const watch = new ErrorWatch(session);
        await session.send('Page.enable');
        await session.send('Runtime.enable');
        await session.send('Log.enable');
        await session.send('Network.enable');
        Object.assign(result.screen, await applyScreen(session, screen));
        const opts = { base, timeout: options.timeout, settle: options.settle };

        // The first page: the kind of screen is read from the page itself.
        const firstOpen = plan.steps.find(s => 'open' in s)?.open ?? '/';
        const home = await openPage(session, as ? '/login' : firstOpen, opts, sleep);
        let facts = await session.call(pageFacts);
        if (screen.mode && facts.device !== screen.mode && force) {
            keptMode = await session.eval(readMode);
            await session.eval(writeMode(screen.mode));
            forced = true;
            await openPage(session, as ? '/login' : firstOpen, opts, sleep);
            facts = await session.call(pageFacts);
        }
        Object.assign(result.screen, { got: facts.device, screen_class: facts.screen, forced, viewport: facts.viewport, pointer: facts.pointer, first_page_ms: home.wall_ms });
        if (screen.mode && facts.device !== screen.mode) result.faults.push({ fault: 'screen_kind', step: 0, note: `asked ${screen.mode}, the page reads ${facts.device ?? 'nothing'}${force ? '' : ' (try --force)'}` });
        watch.take();

        if (as) {
            const s0 = Date.now();
            try {
                const r = await signIn(session, as, { ...options, base }, env, sleep);
                result.user = { ...r, ms: Date.now() - s0 };
                if (!r.signed_in) result.faults.push({ fault: 'sign_in', step: 0, note: 'the page stayed on the sign-in page' });
            } catch (e) {
                if (e instanceof UsageError) throw e;
                result.user = { as, signed_in: false, error: clip(e.message) };
                result.faults.push({ fault: 'sign_in', step: 0, note: clip(e.message) });
            }
            watch.take();
        }

        let shotN = 0, route = null;
        for (let i = 0; i < plan.steps.length; i++) {
            const step = plan.steps[i];
            const k = STEP_KINDS.find(x => x in step);
            const rec = { n: i + 1, do: k, ...(step.note ? { note: clip(step.note, 120) } : {}) };
            const started = Date.now();
            let w = null;
            try {
                if (k === 'open') {
                    route = step.open;
                    Object.assign(rec, { route }, await openPage(session, step.open, { ...opts, until: step.until }, sleep));
                } else if (k === 'key') {
                    for (let n = 0; n < (step.count ?? 1); n++) await press(session, step.key, options.settle, sleep);
                    Object.assign(rec, { key: step.key, count: step.count ?? 1 });
                } else if (k === 'walk') {
                    let before = await where(session);
                    const flagged = [];
                    for (let n = 1; n <= (step.count ?? 1); n++) {
                        await press(session, step.walk, options.settle, sleep);
                        const after = await where(session);
                        const flags = pressFlags(before, after);
                        if (flags.length) flagged.push({ press: n, flags, focus: after.focus?.name ?? null });
                        before = after;
                    }
                    Object.assign(rec, { key: step.walk, count: step.count ?? 1, flagged });
                } else if (k === 'seek') {
                    const hit = x => !!x.focus && (step.seek.text_field ? x.focus.text_field === true : String(x.focus.name ?? '').toLowerCase().includes(step.seek.name.toLowerCase()));
                    const keys = step.keys ?? ['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft'];
                    let before = await where(session), n = 0, ki = 0, still = 0;
                    const used = [];
                    while (!hit(before) && n < (step.max ?? 40) && ki < keys.length) {
                        await press(session, keys[ki], options.settle, sleep);
                        const after = await where(session);
                        n++; used.push(keys[ki]);
                        still = pressFlags(before, after).includes('no_move') ? still + 1 : 0;
                        if (still >= 2) { ki++; still = 0; }
                        before = after;
                    }
                    Object.assign(rec, { presses: n, found: hit(before), keys_used: [...new Set(used)] });
                    if (!rec.found) rec.error = `the arrows did not reach ${step.seek.text_field ? 'a text field' : `a control named "${step.seek.name}"`} in ${n} presses`;
                } else if (k === 'probe') {
                    const p = await probeArrows(session, step.presses ?? options.presses, options.settle, sleep);
                    Object.assign(rec, p);
                    for (const f of p.faults) result.faults.push({ ...f, step: i + 1, route });
                    delete rec.faults;
                    rec.probe_faults = p.faults.map(f => f.fault);
                } else if (k === 'type') {
                    await session.send('Input.insertText', { text: step.type });
                    await sleep(options.settle);
                    rec.typed_characters = [...step.type].length;
                } else if (k === 'osk') {
                    Object.assign(rec, await typeWithOsk(session, step.osk, options.settle, sleep));
                    if (rec.not_typed) rec.error = `${rec.not_typed} signs are not on the on-screen keyboard or were not reached`;
                } else if (k === 'click' || k === 'move') {
                    const at = await point(session, step[k]);
                    await session.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: at.x, y: at.y });
                    if (k === 'click') {
                        await session.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: at.x, y: at.y, button: 'left', clickCount: 1 });
                        await session.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: at.x, y: at.y, button: 'left', clickCount: 1 });
                    }
                    await sleep(options.settle);
                    rec.at = at;
                } else if (k === 'touch') {
                    const at = await point(session, step.touch);
                    await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: at.x, y: at.y }] });
                    await session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
                    await sleep(options.settle);
                    rec.at = at;
                } else if (k === 'say') {
                    Object.assign(rec, await sayOnBox(step.say, options, env));
                    await sleep(options.settle);
                } else if (k === 'sizes') {
                    const s = await session.call(sizesInPage, 16, 44);
                    Object.assign(rec, { smallest_font_px: s.smallest_font_px, small_text: s.small_text_count, controls: s.controls, small_controls: s.small_controls_count, cut_off: s.cut_off_count, wider_than_view: s.wider_than_view_count, page_scrolls_sideways: s.page_scrolls_sideways,
                        examples: { small_controls: s.small_controls.slice(0, 3), cut_off: s.cut_off.slice(0, 3), wider_than_view: s.wider_than_view.slice(0, 3) } });
                    // The name of the page file: the switched-off page and an error page answer on any address.
                    const page = await session.eval(`(() => { try { return JSON.parse((document.querySelector('[data-page]')?.dataset.page || document.querySelector('script[data-page]')?.textContent) ?? 'null')?.component ?? null; } catch (e) { return null; } })()`);
                    rec.component = typeof page === 'string' ? clip(page, 80) : null;
                } else if (k === 'wait') {
                    await sleep(step.wait);
                } else if (k === 'wait_for') {
                    const deadline = Date.now() + options.timeout;
                    let ok = false;
                    while (!ok && Date.now() < deadline) {
                        const at = await session.call(findInPage, { selector: step.wait_for });
                        ok = !!at?.found;
                        if (!ok) await sleep(100);
                    }
                    if (!ok) rec.error = `"${step.wait_for}" not in the view after ${options.timeout} ms`;
                } else if (k === 'shot') {
                    rec.name = step.shot;
                } else if (k === 'act') {
                    // The page itself files the act: its own session and its own form token, as a button does.
                    const answer = await session.eval(`(async () => { const t = document.querySelector('meta[name="csrf-token"]'); const c = new AbortController(); setTimeout(() => c.abort(), ${JSON.stringify(options.timeout)});
                        try { const r = await fetch(${JSON.stringify(step.act.post)}, { method: 'POST', signal: c.signal, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': t ? t.content : '' }, body: ${JSON.stringify(JSON.stringify(step.act.body ?? {}))} });
                            let j = null; try { j = await r.json(); } catch (e) { j = null; } return { status: r.status, url: r.url, citation: j && typeof j.citation === 'string' ? j.citation : '' }; } catch (e) { return { status: 0, url: '', citation: '' }; } })()`, true);
                    Object.assign(rec, { act: step.act.post, want: step.want, got: actVerdict(answer), http_code: answer?.status ?? null });
                    if (rec.got !== rec.want) rec.error = `the act was expected to be ${rec.want} and is ${rec.got} (HTTP ${rec.http_code})`;
                    watch.take(); // the refused call itself is not an error of the page
                } else if (k === 'compare') {
                    const shot = Buffer.from((await session.send('Page.captureScreenshot', { format: 'png' })).data ?? '', 'base64');
                    const file = path.join(step.reference, `${step.compare.replace(/[^A-Za-z0-9_-]+/g, '-').slice(0, 80)}.png`);
                    let kept = null;
                    try { kept = await read(file); } catch { kept = null; }
                    if (kept) {
                        rec.changed_percent = pictureChange(pngToGrey(kept), pngToGrey(shot));
                        if (rec.changed_percent > (step.most ?? 5)) rec.error = `${rec.changed_percent} percent of the view differs from the kept picture`;
                    } else {
                        await makeDir(step.reference, { recursive: true });
                        await save(file, shot);
                        rec.kept = true;
                    }
                } else if (k === 'expect') {
                    w = await where(session);
                    const fails = expectFails(step.expect, w);
                    if (fails.length) rec.error = fails.join('; ');
                }
            } catch (e) {
                if (e instanceof UsageError) throw e;
                rec.error = clip(e instanceof Error ? e.message : String(e));
            }
            rec.ms = Date.now() - started;
            try {
                w = w ?? await where(session);
                rec.where = { path: (() => { try { return new URL(w.url).pathname; } catch { return w.url; } })(), focus: w.focus ? { name: w.focus.name, tag: w.focus.tag, role: w.focus.role, text_field: w.focus.text_field, on_screen: w.focus.on_screen, under_keyboard: w.focus.under_keyboard, box: w.focus.box } : null, keyboard_open: w.keyboard_open, screen: w.screen_class };
            } catch { rec.where = null; }
            const errs = watch.take();
            if (errs.length) { rec.console_errors = errs.length; for (const e of errs) result.console_errors.push({ step: i + 1, route, ...e }); }
            if (shots && (k === 'shot' || rec.error)) {
                try {
                    const shot = await session.send('Page.captureScreenshot', { format: 'png' });
                    const file = path.join(shots, `${String(++shotN).padStart(3, '0')}-${(k === 'shot' ? step.shot : `step-${i + 1}-failed`).replace(/[^A-Za-z0-9_-]+/g, '-').slice(0, 60)}.png`);
                    await makeDir(shots, { recursive: true });
                    await save(file, Buffer.from(shot.data ?? '', 'base64'));
                    rec.shot = file;
                } catch (e) { rec.shot_error = clip(e.message); }
            }
            if (rec.error) result.faults.push({ fault: 'step_failed', step: i + 1, route, note: rec.error });
            result.steps.push(rec);
            // A caller in the same process (desk_matrix.mjs) keeps each page as soon as it is done.
            if (env.onStep) await env.onStep(rec, step, { errors: errs, screen: result.screen, user: result.user, faults: result.faults });
            if (rec.error && parsed.command === 'run' && !plan.keep_going && !step.keep_going) {
                result.stopped_at = i + 1;
                result.faults.push({ fault: 'walk_stopped', step: i + 1, route, note: `the plan stopped at step ${i + 1} of ${plan.steps.length}` });
                break;
            }
        }
        if (result.console_errors.length) result.faults.push({ fault: 'console_errors', count: result.console_errors.length });
    } catch (e) {
        if (e instanceof UsageError) { print({ ok: false, error: e.message }); return 2; }
        result.faults.push({ fault: 'walk_stopped', note: clip(e instanceof Error ? e.message : String(e)) });
    } finally {
        // The choice "by hand" goes back to what it was before the walk.
        if (forced && session) { try { await session.eval(writeMode(keptMode ?? null)); result.screen.choice_put_back = true; } catch { result.screen.choice_put_back = false; } }
        if (session) session.close();
        if (browser) { try { if (context) await browser.send('Target.disposeBrowserContext', { browserContextId: context }); } catch { /* the window is gone with the session */ } browser.close(); }
    }
    const opens = result.steps.filter(s => s.do === 'open');
    result.totals = { ms: Date.now() - t0, steps: result.steps.length, pages: opens.length, slowest_page_ms: opens.reduce((m, s) => Math.max(m, s.wall_ms ?? 0), 0), console_errors: result.console_errors.length, faults: result.faults.length };
    result.ok = result.faults.length === 0;
    try {
        await makeDir(path.dirname(outFile), { recursive: true });
        await save(outFile, JSON.stringify(result, null, 1));
    } catch (e) { print({ ok: false, error: `the result file could not be written: ${clip(e.message)}` }); return 1; }
    print({ ok: result.ok, result: outFile, screen: result.screen.got ?? result.screen.asked, user: result.user ? { as: result.user.as, signed_in: !!result.user.signed_in } : null, ...result.totals, faults: result.faults.slice(0, 12) });
    return result.ok ? 0 : 1;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    run(process.argv.slice(2)).then(code => { process.exitCode = code; });
}

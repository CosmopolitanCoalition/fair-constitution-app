/* phone_drive.mjs - the desk uses the app as a person with a phone (work rows W-0548, W-0680, W-0702, W-0742).
 *
 * A phone is played by a browser of the desk with its own empty profile: the size of a phone, touch,
 * and the name of a phone browser. The browser is started by hand with its remote debugging port on
 * 127.0.0.1. Service workers and notifications need a secure address, so the box is opened through an
 * SSH tunnel as http://localhost:<port>.
 *
 *   ssh -N -L 18095:127.0.0.1:8080 <box>
 *   msedge --headless=new --remote-debugging-port=9241 --user-data-dir=<empty folder> about:blank
 *
 * This file is a library for a run. A run opens one Phone for each person:
 *
 *   const ann = await Phone.open({ port: 9241, base: 'http://localhost:18095' });
 *   await ann.go('/login');  await ann.fill('#email', 'ann@example.org');  await ann.tap('Sign in');
 *   const codes = await ann.camera(otherPhone);   // reads the QR codes on the screen of another phone
 *
 * What it never prints: a password, a cookie, or what stands in a field. It uses the parts of
 * kiosk_drive.mjs that drive one page. Needs Node 22 or newer. No package is used.
 */
import { writeFile } from 'node:fs/promises';
import { HOST, Session, safeUrl, sizesInPage, socketUrl } from './kiosk_drive.mjs';
import { readQrPng } from './qr_read.mjs';

/** The phone sizes a run may use: small, usual and large, upright. turned() gives the same phone on its side. */
export const PHONES = {
    small: { width: 360, height: 640, scale: 3 },
    usual: { width: 390, height: 844, scale: 3 },
    large: { width: 430, height: 932, scale: 3 },
};
export const turned = p => ({ ...p, width: p.height, height: p.width });
const AGENT = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';

/* Sent to the page as text. The control a person means by `what`: a selector (# . [ first), else the words on it. */
/* eslint-disable no-var */
export function findInPage(doc, win, what) {
    var shown = function (el) { var r = el.getBoundingClientRect(), s = win.getComputedStyle(el); return (!el.checkVisibility || el.checkVisibility()) && r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
    var el = null;
    if (/^[#.[]/.test(what)) {
        el = Array.prototype.find.call(doc.querySelectorAll(what), shown) || null;
    } else {
        var clean = function (s) { return String(s || '').replace(/\s+/g, ' ').trim().toLowerCase(); };
        var want = clean(what), all = Array.prototype.filter.call(doc.querySelectorAll('a[href], button, summary, label, [role="button"], [role="tab"], [role="menuitem"], input[type="submit"]'), shown);
        var name = function (e) { return clean(e.getAttribute('aria-label') || e.textContent || e.value); };
        el = all.find(function (e) { return name(e) === want; }) || all.find(function (e) { return name(e).indexOf(want) >= 0; }) || null;
    }
    if (!el) return null;
    el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
    var r = el.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
    var top = doc.elementFromPoint(x, y);
    return { x: x, y: y, disabled: !!el.disabled, tag: el.tagName.toLowerCase(),
        covered: !(top && (el === top || el.contains(top) || top.contains(el))),
        by: top ? top.tagName.toLowerCase() + (typeof top.className === 'string' && top.className ? '.' + top.className.trim().split(/\s+/)[0] : '') : 'outside the screen' };
}
/* eslint-enable no-var */

export class Phone {
    constructor(session, { base, size, targetId = null, sleep } = {}) {
        this.session = session;
        this.base = base;
        this.size = size;
        this.targetId = targetId;
        this.sleep = sleep ?? (ms => new Promise(r => setTimeout(r, ms)));
    }

    /**
     * A new phone with its own empty profile: no cookie and no storage of another person. A browser
     * gives such a profile no push address. `kept` uses the profile of the browser itself, as an
     * installed app does: notifications reach it. One phone of a run may be the kept one.
     */
    static async open({ port, base, size = PHONES.usual, permissions = [], kept = false, fetch: fetchFn = globalThis.fetch, WebSocket: Socket = globalThis.WebSocket, sleep }) {
        const root = await (await fetchFn(`http://${HOST}:${port}/json/version`)).json();
        const browser = new Session(socketUrl(root, port), Socket);
        const { browserContextId } = kept ? {} : await browser.send('Target.createBrowserContext', { disposeOnDetach: false });
        const { targetId } = await browser.send('Target.createTarget', { url: 'about:blank', ...(browserContextId ? { browserContextId } : {}) });
        if (permissions.length) await browser.send('Browser.grantPermissions', { origin: new URL(base).origin, ...(browserContextId ? { browserContextId } : {}), permissions });
        const session = new Session(socketUrl({ webSocketDebuggerUrl: `ws://${HOST}:${port}/devtools/page/${targetId}` }, port), Socket);
        const phone = new Phone(session, { base, size, targetId, sleep });
        phone.browser = browser;
        phone.contextId = browserContextId;
        await phone.hold(size);
        return phone;
    }

    /** Hold the phone in this size: usual, or turned on its side. */
    async hold(size) {
        this.size = size;
        const wide = size.width > size.height;
        await this.session.send('Page.enable');
        await this.session.send('Emulation.setDeviceMetricsOverride', { width: size.width, height: size.height, deviceScaleFactor: size.scale, mobile: true,
            screenOrientation: { type: wide ? 'landscapePrimary' : 'portraitPrimary', angle: wide ? 90 : 0 } });
        await this.session.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
        await this.session.send('Emulation.setUserAgentOverride', { userAgent: AGENT, platform: 'Linux armv81' });
    }

    /** Opens a page of the box, or a full address (what a camera does with a code). Gives the address the page ended on. */
    async go(path, { timeout = 45000 } = {}) {
        const loaded = this.session.once('Page.loadEventFired', timeout);
        const nav = await this.session.send('Page.navigate', { url: new URL(path, this.base).toString() });
        if (nav.errorText) throw new Error(`the page did not open: ${nav.errorText}`);
        if (await loaded === null) throw new Error(`the page did not finish in ${timeout} ms: ${safeUrl(new URL(path, this.base))}`);
        await this.settled();
        return this.eval('location.href');
    }

    eval(expression) { return this.session.eval(expression, true); }

    /** Waits until the app has drawn something and the answer of `test` (an expression in the page) is true. */
    async until(test, { timeout = 20000, what = test } = {}) {
        const end = Date.now() + timeout;
        for (;;) {
            let ok = false;
            try { ok = await this.eval(`Boolean(${test})`); } catch { ok = false; } // the page changes under the question
            if (ok) return true;
            if (Date.now() >= end) throw new Error(`not seen after ${timeout} ms: ${what}`);
            await this.sleep(150);
        }
    }

    settled() { return this.until("document.readyState === 'complete' && document.querySelector('main, [role=main], .app-shell') && !/^Loading…?$/.test(document.body.innerText.trim())", { timeout: 45000, what: 'the page with its content' }); }

    sees(text, options) { return this.until(`document.body.innerText.toLowerCase().includes(${JSON.stringify(text.toLowerCase())})`, { what: `"${text}"`, ...options }); }

    text() { return this.eval('document.body.innerText'); }

    async find(what, { timeout = 15000 } = {}) {
        const end = Date.now() + timeout;
        for (;;) {
            const at = await this.session.call(findInPage, what);
            if (at && !at.disabled && !at.covered) return at;
            if (Date.now() >= end) throw new Error(!at ? `no control on the screen: ${what}` : at.disabled ? `the control is switched off: ${what}` : `the control is under another part (${at.by}): ${what}`);
            await this.sleep(150);
        }
    }

    /** One touch of a finger on a control. A control that is switched off or covered cannot be touched. */
    async tap(what, options) {
        const { x, y } = await this.find(what, options);
        await this.session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
        await this.session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await this.sleep(400); // two touches on one place in less time are a double touch, and the second one presses nothing
    }

    /** Touches a text field and types into it. The text is never printed. */
    async fill(what, text) {
        await this.tap(what);
        const field = "document.activeElement && document.activeElement.matches('input, textarea, [contenteditable]')";
        if (!await this.eval(`Boolean(${field})`)) throw new Error(`the touch opened no text field: ${what}`);
        await this.eval('document.activeElement.select && document.activeElement.select()');
        await this.session.send('Input.insertText', { text });
    }

    /** The picture of the screen as PNG bytes. With a file name it is also written there. */
    async picture(file = null) {
        const { data } = await this.session.send('Page.captureScreenshot', { format: 'png' });
        const bytes = Buffer.from(data, 'base64');
        if (file) await writeFile(file, bytes);
        return bytes;
    }

    /** Points the camera of this phone at another screen. Gives the texts of the codes it sees. */
    async camera(other) { return readQrPng(await other.picture()).map(c => c.text); }

    /** What does not fit on this phone: text cut off, parts wider than the screen, controls smaller than a finger. */
    fit({ font = 12, control = 24 } = {}) { return this.session.call(sizesInPage, font, control); }

    /** Puts the phone away: its page and its profile are removed. */
    async close() {
        try { await (this.contextId ? this.browser?.send('Target.disposeBrowserContext', { browserContextId: this.contextId }) : this.browser?.send('Target.closeTarget', { targetId: this.targetId })); } catch { /* it is gone already */ }
        this.session.close();
        this.browser?.close();
    }
}

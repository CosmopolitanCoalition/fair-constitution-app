// The guides, the first start and the pages of the main menu with no pointer (row W-1110).
//
//   node --test tests/browser/guides.test.mjs
//
// The real app runs in headless Edge over the fake node (harness/fakeNode.mjs): no box, no database, no
// network. In each device form every control must be reached, take the focus with a visible ring, and stand on
// the screen; no part may stand out of the side; no key of a word list may show; axe must find no fault.
// The TV is walked with the four arrows only, every other form with Tab.
//
//   GUIDES_FORMS   the forms to walk (default phone,tv,car,tablet; the phone is 320 px wide)
//   GUIDES_ALL=1   every step of every guide. Default: one step for each kind of step and each screen.
//   GUIDES_ONLY    a pattern of "<guide>:<step>" or of a page address
//   GUIDES_PAGES   the file with the menu pages (tests/Feature/Frame/MenuPagesOpenTest.php writes it).
//                  Without it the menu is not walked and the test says so.
//   GUIDES_URL     a fake node that already runs
//   GUIDES_OUT     a folder for the results; a new run goes on after the steps it already holds
import assert from 'node:assert/strict';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import test, { after, before } from 'node:test';
import { chromium } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { arrowWalk, lookAt, tabWalk } from './harness/keysWalk.mjs';
import { MENU_PAGES } from './harness/menuPages.mjs';

const SIZES = { phone: { width: 320, height: 640 }, tv: { width: 1280, height: 720 }, car: { width: 1024, height: 600 }, tablet: { width: 768, height: 1024 } };
const FORMS = (process.env.GUIDES_FORMS || Object.keys(SIZES).join()).split(',');
const ONLY = new RegExp(process.env.GUIDES_ONLY || '.');
const OUT = process.env.GUIDES_OUT || '';
let browser, node, url = process.env.GUIDES_URL;

before(async () => {
    if (!url) url = (node = await (await import('./harness/fakeNode.mjs')).startFakeNode()).url;
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || 'msedge' });
});
after(async () => { await browser?.close(); await node?.close(); });

/* One page of the app in one form. `open` goes to an address inside the app, with no reload after the first. */
async function pageIn(form) {
    const context = await browser.newContext({ viewport: SIZES[form], serviceWorkers: 'block', reducedMotion: 'reduce' });
    await context.addInitScript((m) => localStorage.setItem('cga.deviceMode', m), form);
    const page = await context.newPage();
    page.setDefaultTimeout(120000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message.slice(0, 200)));
    let live = false;
    return {
        page, errors, close: () => context.close(),
        async open(at, ready) {
            errors.length = 0;
            if (!live) {
                await page.goto(url + at, { waitUntil: 'commit' });
                await page.waitForSelector(ready);
                await page.waitForFunction(() => window.__go);
                live = true;
            } else {
                await page.evaluate((sel) => document.querySelector(sel)?.setAttribute('data-old', '1'), ready);
                await page.evaluate((to) => window.__go(to), at);
                if (ready === '#fs-next') await page.waitForSelector('#fs-next:not([data-old])');
            }
            // The guide asks for one press before it speaks.
            if (await page.locator('.fs-tap').count()) { await page.keyboard.press('Enter'); await page.waitForTimeout(1200); }
            await page.waitForTimeout(ready === '#fs-next' ? 350 : 1200);
            // On a busy machine a list can come later. Wait until the page stands still, at most 8 seconds.
            await page.evaluate(() => new Promise((done) => {
                let quiet = setTimeout(done, 400);
                const w = new MutationObserver(() => { clearTimeout(quiet); quiet = setTimeout(done, 400); });
                w.observe(document.body, { childList: true, subtree: true });
                setTimeout(done, 8000);
            }));
        },
        lost() { live = false; },
    };
}

/* What is wrong on the page that is open now, as a list of sentences. */
async function faultsOf(page, form, root) {
    const look = await lookAt(page, root);
    const walk = form === 'tv' ? await arrowWalk(page) : await tabWalk(page);
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    return [
        ...walk.missed.map((m) => 'not reached: ' + m),
        ...walk.bad.map((b) => (b.hidden ? 'the focus is out of sight on ' : 'no ring on ') + b.name),
        ...look.over.map((o) => 'stands out of the side: ' + o), ...(look.sideways > 1 ? ['the page scrolls sideways'] : []),
        ...look.raw.map((r) => 'a key shows: ' + r), ...(look.h1 === 1 ? [] : [look.h1 + ' main headings']),
        ...axe.violations.map((v) => v.id + ': ' + v.nodes.slice(0, 2).map((n) => n.target.join(' ') + ' ' + (n.any[0]?.message || '').slice(0, 160)).join(' | ')),
    ];
}

/* Walk a list of [name, address] and write each result, so a stopped run goes on where it was. */
async function walkAll(t, form, kind, list, ready, more = async () => []) {
    const file = OUT ? path.join(OUT, kind + '-' + form + '.json') : '';
    const done = file && existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};
    const app = await pageIn(form);
    try {
        for (const [name, at] of list) {
            if (done[name]) continue;
            let faults;
            try {
                await app.open(at, ready);
                faults = [...await more(app.page), ...await faultsOf(app.page, form, 'body'), ...app.errors.map((e) => 'script error: ' + e)];
            } catch (e) { app.lost(); faults = ['the step did not open: ' + e.message.slice(0, 200)]; }
            done[name] = faults;
            if (file) writeFileSync(file, JSON.stringify(done));
        }
    } finally { await app.close(); }
    const bad = list.filter(([n]) => done[n]?.length).map(([n]) => n + '\n    ' + done[n].join('\n    '));
    t.diagnostic(list.length + ' walked, ' + bad.length + ' with a fault');
    assert.equal(bad.length, 0, '\n' + bad.join('\n'));
}

/* The step is named, its words are on the screen as a caption, and a screen reader hears of the change. */
const stepWords = (page) => page.evaluate(() => {
    const text = (sel) => document.querySelector(sel)?.textContent.trim() || '';
    return [
        ...(text('#fs-h') || text('.fs-stage h1') ? [] : ['the step has no title']),
        ...(text('.fs-cap-txt') ? [] : ['the step has no spoken line on the screen']),
        ...(text('[data-fs-live]') ? [] : ['the live region is empty']),
    ];
});

async function stops() {
    const all = (await (await fetch(url + '/__stops')).json()).filter((s) => ONLY.test(s.flow + ':' + s.step));
    if (process.env.GUIDES_ALL) return all;
    const seen = new Set();
    return all.filter((s) => { const k = s.kind + ':' + s.screen; return !seen.has(k) && seen.add(k); });
}
const addressOf = (s) => (s.flow === 'first-start' ? '/first-start?mode=real&at=' : '/flows/' + s.flow + '?at=') + s.step + (s.variant ? '&variant=' + s.variant : '');

for (const form of FORMS) {
    test('the steps of the guides: ' + form, async (t) => {
        await walkAll(t, form, 'guides', (await stops()).map((s) => [s.flow + ':' + s.step, addressOf(s)]), '#fs-next', stepWords);
    });
    const pages = Object.keys(MENU_PAGES).filter((p) => ONLY.test(p));
    test('the pages of the main menu: ' + form, { skip: pages.length ? false : 'GUIDES_PAGES names no file' }, async (t) => {
        // The car page draws its car form on every screen, so it has no TV form. Tab walks it in the other forms.
        await walkAll(t, form, 'menu', pages.filter((p) => !(form === 'tv' && p === '/car')).map((p) => [p, p]), 'main');
    });
}

test('Next pressed on the keyboard changes the step and tells it to a screen reader', async () => {
    const app = await pageIn('tablet');
    try {
        await app.open('/flows/invite-household?at=start', '#fs-next');
        const said = () => app.page.evaluate(() => document.querySelector('[data-fs-live]')?.textContent.trim());
        const live = await app.page.evaluate(() => { const e = document.querySelector('[data-fs-live]'); return e?.getAttribute('aria-live') || e?.getAttribute('role'); });
        assert.match(live || '', /polite|status|assertive/);
        const before = await said();
        await app.page.locator('#fs-next').focus();
        await app.page.keyboard.press('Enter');
        // The region is emptied first, so the same words are said again. Wait for the new words.
        await app.page.waitForFunction((old) => { const now = document.querySelector('[data-fs-live]')?.textContent.trim(); return now && now !== old; }, before);
    } finally { await app.close(); }
});

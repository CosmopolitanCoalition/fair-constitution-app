// @ts-check
// The checks of the accessibility sweep. Each function that runs in the page gets no value from
// outside its arguments. No check presses a control: the keyboard walk uses the Tab key only.
import fs from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const AXE = fs.readFileSync(require.resolve('axe-core/axe.min.js', { paths: [require.resolve('@axe-core/playwright')] }), 'utf8');

/** What the statement page claims (/system/accessibility): WCAG 2.2 AA, 320 CSS pixels. */
export const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];
/** The statement also claims one h1, heading levels in order and the landmarks. No WCAG tag holds these. */
export const STATEMENT_RULES = ['page-has-heading-one', 'heading-order', 'landmark-one-main', 'landmark-unique', 'region', 'empty-heading'];

function rows(list) {
    return list.flatMap((v) =>
        v.nodes.map((n) => ({
            rule: v.id,
            claim: STATEMENT_RULES.includes(v.id) ? 'statement page' : 'WCAG 2.2 AA',
            impact: n.impact || v.impact || 'unknown',
            help: v.help,
            selector: n.target.flat().join(' '),
            html: n.html.slice(0, 160),
            why: (n.failureSummary || '').replace(/\s+/g, ' ').trim().slice(0, 300),
        })),
    );
}

/** axe on the whole page. With `only` it runs these rules and no other. */
export async function axe(page, only = null) {
    if (!(await page.evaluate(() => typeof window.axe !== 'undefined'))) await page.evaluate(AXE);
    const found = await page.evaluate(
        async ({ tags, extra, rules }) => {
            const options = rules
                ? { runOnly: { type: 'rule', values: rules } }
                : { runOnly: { type: 'tag', values: tags }, rules: Object.fromEntries(extra.map((r) => [r, { enabled: true }])) };
            const res = await window.axe.run(document, { ...options, resultTypes: ['violations'] });
            return res.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.map((n) => ({ impact: n.impact, target: n.target, html: n.html, failureSummary: n.failureSummary })) }));
        },
        { tags: AXE_TAGS, extra: STATEMENT_RULES, rules: only },
    );
    return rows(found);
}

/** Helpers that every page check uses. They go into the page once per load. */
export async function installHelpers(page) {
    await page.evaluate(() => {
        if (window.__sweep) return;
        const desc = (el) => {
            const cls = typeof el.className === 'string' ? el.className.trim().split(/\s+/).filter(Boolean).slice(0, 2).join('.') : '';
            return el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (cls ? '.' + cls : '');
        };
        const where = (el) => {
            const up = [];
            for (let e = el.parentElement; e && up.length < 2; e = e.parentElement) if (e.id || (typeof e.className === 'string' && e.className.trim())) up.unshift(desc(e));
            return [...up, desc(el)].join(' > ');
        };
        const text = (s) => (s || '').replace(/\s+/g, ' ').trim();
        const name = (el) => {
            const by = el.getAttribute('aria-labelledby');
            const alt = [...el.querySelectorAll('img[alt], svg title, [aria-label]')].map((e) => e.getAttribute('alt') || e.getAttribute('aria-label') || e.textContent).join(' ');
            return (
                text(el.getAttribute('aria-label')) ||
                (by && text(by.split(/\s+/).map((id) => document.getElementById(id)?.textContent || '').join(' '))) ||
                (el.labels && text([...el.labels].map((l) => l.textContent).join(' '))) ||
                text(el.innerText) || text(alt) || text(el.getAttribute('title')) || text(el.getAttribute('alt')) || text(el.getAttribute('placeholder')) ||
                (el.tagName === 'INPUT' && /^(submit|button|reset)$/.test(el.type) ? text(el.value) || el.type : '')
            );
        };
        const shown = (el) => {
            if (el.checkVisibility && !el.checkVisibility({ visibilityProperty: true, opacityProperty: true, contentVisibilityAuto: true })) return false;
            const r = el.getBoundingClientRect();
            return r.width > 1 && r.height > 1;
        };
        // Text for a screen reader only: one pixel, or cut to nothing.
        const readerOnly = (el) => {
            for (let e = el; e && e !== document.body; e = e.parentElement) {
                const r = e.getBoundingClientRect();
                const cs = getComputedStyle(e);
                if ((r.width <= 1.5 || r.height <= 1.5) && cs.overflow !== 'visible') return true;
                if (/inset\(50%|inset\(100%|rect\(0/.test(cs.clipPath + cs.clip)) return true;
            }
            return false;
        };
        window.__sweep = { desc, where, text, name, shown, readerOnly };
    });
}

/** Content wider than the screen: the page scrolls sideways, or a part stands outside it with no scroll bar of its own. */
export function tooWide(page) {
    return page.evaluate(() => {
        const S = window.__sweep;
        const root = document.documentElement;
        const w = root.clientWidth;
        const scrolls = Math.max(root.scrollWidth, document.body?.scrollWidth || 0) - w;
        const parts = [];
        const inScroller = (el) => {
            for (let e = el.parentElement; e && e !== document.body; e = e.parentElement) {
                const cs = getComputedStyle(e);
                if (/auto|scroll/.test(cs.overflowX) && e.scrollWidth > e.clientWidth) return true;
                if (cs.position === 'fixed' && e.getBoundingClientRect().right <= w && /hidden|clip/.test(cs.overflowX)) return true;
            }
            return false;
        };
        for (const el of document.body.querySelectorAll('*')) {
            const own = [...el.childNodes].some((n) => n.nodeType === 3 && n.nodeValue.trim());
            if (!own && !el.matches('a[href], button, input, select, textarea, img, video, canvas, table, iframe')) continue;
            const r = el.getBoundingClientRect();
            if (r.width < 2 || r.height < 2) continue;
            const over = Math.max(r.right - w, -r.left);
            if (over <= 2 || r.left >= w + 400 || r.right <= -400) continue;
            if (el.closest('.leaflet-container, .maplibregl-map, .ol-viewport, svg')) continue;
            if (!S.shown(el) || S.readerOnly(el) || inScroller(el)) continue;
            parts.push({ where: S.where(el), text: S.text(el.innerText).slice(0, 60), over: Math.round(over), side: r.right - w > -r.left ? 'right' : 'left' });
        }
        parts.sort((a, b) => b.over - a.over);
        return { scrolls: scrolls > 2 ? scrolls : 0, count: parts.length, parts: parts.slice(0, 8) };
    });
}

/** Text that is cut (hidden or with "...") or that runs out of its own box. */
export function cutText(page) {
    return page.evaluate(() => {
        const S = window.__sweep;
        const out = [];
        for (const el of document.body.querySelectorAll('*')) {
            if (![...el.childNodes].some((n) => n.nodeType === 3 && n.nodeValue.trim())) continue;
            if (el.closest('svg, script, style, noscript, option') || !S.shown(el) || S.readerOnly(el)) continue;
            if (el.closest('[data-preview]')) continue; // the start of a message in a list: the message itself is one press away
            // The box that cuts is the element or a close parent.
            for (let box = el, up = 0; box && box !== document.body && up < 3; box = box.parentElement, up++) {
                const cs = getComputedStyle(box);
                if (cs.display === 'inline') continue;
                const wide = box.scrollWidth - box.clientWidth;
                const high = box.scrollHeight - box.clientHeight;
                const hidesX = /hidden|clip/.test(cs.overflowX);
                const hidesY = /hidden|clip/.test(cs.overflowY);
                let kind = '';
                if (hidesX && wide > 2) kind = 'cut';
                else if (hidesY && high > 4 && (cs.webkitLineClamp !== 'none' || up === 0)) kind = 'cut_below';
                else if (up === 0 && !hidesX && !/auto|scroll/.test(cs.overflowX) && wide > 3) kind = 'out_of_box';
                if (kind) {
                    const whole = !!(el.closest('[title]') || el.closest('[aria-label]'));
                    out.push({ kind, where: S.where(box), text: S.text(el.innerText).slice(0, 60), px: kind === 'cut_below' ? high : wide, whole_text_in_name: whole });
                    break;
                }
                if (/auto|scroll/.test(cs.overflowX + cs.overflowY)) break;
            }
        }
        const seen = new Set();
        const uniq = out.filter((o) => (seen.has(o.where + o.kind + o.text) ? false : seen.add(o.where + o.kind + o.text)));
        return { count: uniq.length, parts: uniq.slice(0, 25) };
    });
}

/**
 * Text with no mark on a page in a test language. `data` is every text the server sent as data
 * (page props and answers to the page's own requests). A text in the data is a name, a record or a
 * sentence of the server. A text that is not in the data stands in the code of the page.
 */
export function unmarkedText(page, data, languageNames = []) {
    return page.evaluate(
        ({ data, languageNames }) => {
            const languages = new Set(languageNames); // a language stands in its own name on purpose
            const S = window.__sweep;
            const SKIP = '.citation, .cc-citation, code, kbd, .kbd, pre, [data-no-i18n], script, style, noscript, svg text';
            const have = data.toLowerCase();
            // The browser writes months, weekdays and list words by itself, in the language of the page: they are in no word list.
            const made = new Set();
            for (const loc of ['en', document.documentElement.lang || 'en']) {
                for (const [part, days] of [['month', 31], ['weekday', 1]]) for (const style of ['long', 'short']) for (let i = 0; i < 12; i++) {
                    const at = new Date(Date.UTC(2026, 0, 1 + i * days));
                    try { made.add(new Intl.DateTimeFormat(loc, { [part]: style, timeZone: 'UTC' }).format(at).toLowerCase()); } catch { /* the page has a language that the browser does not know */ }
                }
            }
            const byBrowser = (text) => (text.toLowerCase().match(/\p{L}+/gu) || []).every((w) => made.has(w) || w === 'am' || w === 'pm' || w === 'at' || w === 'and');
            const code = new Map();
            const server = new Map();
            const take = (raw, el, kind) => {
                // The part between marks came from a word list. Digits, signs and ids are no text.
                const rest = S.text(raw.replace(/⟦[^⟧]*⟧/g, ' ').replace(/⟦.*$/, ' ').replace(/^.*⟧/, ' '));
                if (raw.includes('⟦') !== raw.includes('⟧')) return;
                if (languages.has(rest) || byBrowser(rest)) return;
                if ((rest.match(/\p{L}/gu) || []).length < 3 || /^(R|WF|F|I|CLK|M)-?[\dA-Z-]*$/.test(rest) || /^\S+[@/_]\S+$/.test(rest)) return;
                const low = rest.toLowerCase();
                const known = have.includes(low) || low.split(/[^\p{L}\p{M}\p{N}]+/u).filter((x) => x.length > 2).every((x) => have.includes(x));
                const to = known ? server : code;
                if (!to.has(rest)) to.set(rest, { text: rest.slice(0, 400), where: S.where(el), in: kind });
            };
            const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            for (let n = walk.nextNode(); n; n = walk.nextNode()) {
                const el = n.parentElement;
                if (!el || !n.nodeValue.trim() || el.closest(SKIP) || el.closest('[lang]:not(html)')) continue;
                if (!el.closest('option') && !S.shown(el) && !S.readerOnly(el)) continue;
                take(n.nodeValue, el, 'text');
            }
            for (const el of document.body.querySelectorAll('[aria-label], [placeholder], [title], img[alt]')) {
                if (el.closest(SKIP) || el.closest('[lang]:not(html)')) continue;
                for (const a of ['aria-label', 'placeholder', 'title', 'alt']) if (el.getAttribute(a)?.trim()) take(el.getAttribute(a), el, a);
            }
            if (document.title && !document.title.includes('⟦')) take(document.title, document.documentElement, 'page title');
            const list = (m) => ({ count: m.size, parts: [...m.values()].slice(0, 40) });
            return { code: list(code), server: list(server) };
        },
        { data, languageNames },
    );
}

/** Mark every control that the Tab key must reach, and keep its look before the focus. */
function markControls() {
    const S = window.__sweep;
    const sel = 'a[href], button, input:not([type=hidden]), select, textarea, summary, iframe, audio[controls], video[controls], [contenteditable=""], [contenteditable=true], [tabindex]';
    const list = [];
    const radios = new Set();
    // A field that has the focus from the start would look the same before and after.
    document.activeElement?.blur?.();
    for (const el of document.querySelectorAll(sel)) {
        if (el.disabled || el.tabIndex < 0 || el.closest('[inert]') || !S.shown(el)) continue;
        if (el.tagName === 'SUMMARY' && el !== el.closest('details')?.querySelector(':scope > summary')) continue;
        if (el.matches('fieldset[disabled] *')) continue;
        if (el.type === 'radio' && el.name) {
            // The Tab key stops once in a group of radio buttons.
            const key = (el.form ? [...document.forms].indexOf(el.form) : 'x') + el.name;
            if (radios.has(key)) continue;
            radios.add(key);
            el.__sweepGroup = key;
        }
        el.__sweep = list.length;
        el.__look = window.__sweepLook(el);
        list.push(el);
    }
    window.__sweepList = list;
    window.scrollTo(0, 0);
    // Start before the first element of the page.
    const start = document.createElement('span');
    start.tabIndex = -1;
    start.id = '__sweep_start';
    document.body.prepend(start);
    start.focus({ preventScroll: true });
    return list.length;
}

function readFocus() {
    const S = window.__sweep;
    let el = document.activeElement;
    while (el?.shadowRoot?.activeElement) el = el.shadowRoot.activeElement;
    if (!el || el === document.body || el === document.documentElement || el.id === '__sweep_start') return { body: true };
    let at = el.__sweep;
    if (at === undefined && el.type === 'radio' && el.name) {
        const first = (window.__sweepList || []).find((x) => x.type === 'radio' && x.name === el.name && x.form === el.form);
        at = first?.__sweep;
    }
    if (el.__seenFocus) return { at: at ?? null, again: true, where: S.where(el) };
    el.__seenFocus = true;
    const r = el.getBoundingClientRect();
    const now = window.__sweepLook(el);
    const before = el.__look;
    const outline = now.outline !== '' && now.outline !== before?.outline;
    const visible = outline || (before ? ['shadow', 'border', 'back', 'line', 'near'].some((k) => now[k] !== before[k]) : now.outline !== '' || now.shadow !== 'none');
    // Hidden behind a fixed bar: no point of the control can be seen (WCAG 2.4.11).
    const pts = [[0.5, 0.5], [0.1, 0.5], [0.9, 0.5], [0.5, 0.15], [0.5, 0.85]].map(([x, y]) => [r.left + r.width * x, r.top + r.height * y]);
    const seen = pts.some(([x, y]) => {
        const top = document.elementFromPoint(x, y);
        return top && (el.contains(top) || top.contains(el) || (el.labels && [...el.labels].some((l) => l.contains(top))));
    });
    return { at: at ?? null, where: S.where(el), role: el.getAttribute('role') || '', name: S.name(el).slice(0, 80), visible, covered: r.width > 1 && !seen, small: r.width <= 1 || r.height <= 1 };
}

/** The keyboard walk: every control is reached with Tab, the focus is seen, and no part holds the focus. */
export async function keyboardWalk(page, { max = 400 } = {}) {
    await page.evaluate(() => {
        // The parts of the look that a focus mark changes, also on the frame around the control.
        window.__sweepLook = (el) => {
            const cs = getComputedStyle(el);
            const clear = /^(transparent|rgba\(0, 0, 0, 0\))$/;
            const line = (c) => (c.outlineStyle !== 'none' && parseFloat(c.outlineWidth) > 0 && !clear.test(c.outlineColor) ? c.outlineWidth + c.outlineStyle + c.outlineColor : '');
            const near = [el.parentElement, el.nextElementSibling, el.previousElementSibling, ...(el.labels || [])].filter(Boolean).map((e) => {
                const c = getComputedStyle(e);
                return line(c) + c.boxShadow + c.borderColor;
            });
            const parts = ['::before', '::after'].map((p) => {
                const c = getComputedStyle(el, p);
                return line(c) + c.boxShadow;
            });
            return { outline: line(cs), shadow: cs.boxShadow, border: cs.borderColor + cs.borderWidth, back: cs.backgroundColor, line: cs.textDecorationLine, near: near.join('|') + parts.join('|') };
        };
    });
    const expected = await page.evaluate(markControls);
    const reached = new Set();
    const noFocus = [];
    const noName = [];
    const covered = [];
    let trap = null;
    let stay = 0;
    let presses = 0;
    let repeats = 0;
    let last = null;
    let end = 'limit';
    for (; presses < Math.min(max, expected * 2 + 25); presses++) {
        await page.keyboard.press('Tab');
        const f = await page.evaluate(readFocus);
        if (f.body) {
            // After the last control the focus leaves the page. That is the end of the walk.
            if (reached.size || ++repeats > 2) { end = 'left the page'; break; }
            continue;
        }
        if (f.again) {
            stay = f.where === last ? stay + 1 : 0;
            if (stay >= 6) { trap = { where: f.where, kind: 'the focus stays on one control' }; end = 'trap'; break; }
            if (++repeats > 12) {
                const back = f.at !== null && f.at <= 12;
                if (reached.size < expected * 0.9 && !back) trap = { where: f.where, kind: 'the focus goes round in one part of the page' };
                end = trap ? 'trap' : 'went round';
                break;
            }
            last = f.where;
            continue;
        }
        last = f.where;
        stay = 0;
        if (f.at !== null) reached.add(f.at);
        if (f.small) continue;
        if (!f.visible) noFocus.push({ where: f.where, name: f.name });
        if (!f.name) noName.push({ where: f.where, role: f.role });
        if (f.covered) covered.push({ where: f.where, name: f.name });
    }
    const missed = await page.evaluate((got) => {
        const S = window.__sweep;
        document.getElementById('__sweep_start')?.remove();
        const seen = new Set(got);
        return (window.__sweepList || [])
            .filter((el, i) => !seen.has(i) && el.isConnected && S.shown(el) && !el.disabled && el.tabIndex >= 0 && !el.__seenFocus)
            .map((el) => ({ where: S.where(el), name: S.name(el).slice(0, 80) }));
    }, [...reached]);
    const limit = end === 'limit';
    return {
        controls: expected, reached: reached.size, presses, end, trap,
        not_reached: limit ? { count: 0, parts: [], note: `the walk stopped after ${presses} presses; ${missed.length} controls were not walked` } : { count: missed.length, parts: missed.slice(0, 15) },
        no_focus_mark: { count: noFocus.length, parts: noFocus.slice(0, 15) },
        no_name: { count: noName.length, parts: noName.slice(0, 15) },
        focus_covered: { count: covered.length, parts: covered.slice(0, 15) },
    };
}

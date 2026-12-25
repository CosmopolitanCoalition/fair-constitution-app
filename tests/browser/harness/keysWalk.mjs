// The keyboard walk (row W-1110): what a person with no pointer can reach on the page that is open.
//
// tabWalk    presses Tab through the page, as a person with a keyboard or a switch does;
// arrowWalk  presses the four arrows from every control it reaches, as a person with a TV remote does.
// Both answer { n, missed, bad }: the controls on screen, those never reached, and those that took the focus
// with no visible ring or behind another part of the page. A control that is switched off is not counted.

/* The controls of the page, each with its number in data-k. In the page: `tv` counts the choices beside the Tab stop too. */
function number({ root, tv }) {
    const F = 'a[href],button,input,select,textarea,summary,[tabindex]';
    let i = 0;
    const layers = [...document.querySelectorAll('dialog[open],[aria-modal="true"],[data-tv-layer]')].filter((l) => l.getBoundingClientRect().height > 0);
    const scope = layers.at(-1) || document.querySelector(root) || document.body;
    const roving = (e) => tv && /^(radio|checkbox|tab)$/.test(e.getAttribute('role') || '');
    const live = (e) => {
        const q = e.getBoundingClientRect();
        return !e.disabled && e.getAttribute('aria-disabled') !== 'true' && (e.tabIndex >= 0 || roving(e)) && q.width > 0 && q.height > 0
            && e.checkVisibility({ visibilityProperty: true }) && !e.closest('[inert],[aria-hidden="true"],.osk,.skip-link,[data-tv-input="off"]');
    };
    document.querySelectorAll('[data-k]').forEach((e) => delete e.dataset.k);
    const all = [...scope.querySelectorAll(F)].filter(live);
    // One radio of a native group is the Tab stop of the group.
    window.__controls = tv ? all : all.filter((e) => !(e.type === 'radio' && e.name && e !== (all.find((x) => x.type === 'radio' && x.name === e.name && x.checked) || all.find((x) => x.type === 'radio' && x.name === e.name))));
    window.__controls.forEach((e) => { e.dataset.k = String(i++); });
    return i;
}

/* The control that has the focus now: its number, whether a ring shows, and what stands over it. */
export function probe() {
    const e = document.activeElement;
    if (!e || e === document.body) return {};
    const q = e.getBoundingClientRect(), cs = getComputedStyle(e);
    const ringOf = (s) => (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || s.boxShadow !== 'none';
    const label = e.closest('label') || (e.id ? document.querySelector('label[for="' + CSS.escape(e.id) + '"]') : null);
    const ring = ringOf(cs) || Boolean(label && ringOf(getComputedStyle(label))) || Boolean(e.parentElement?.matches(':focus-within') && ringOf(getComputedStyle(e.parentElement)));
    const hit = [[0.5, 0.5], [0.1, 0.5], [0.9, 0.5], [0.5, 0.15], [0.5, 0.85]].some(([fx, fy]) => {
        const x = Math.min(Math.max(q.left + q.width * fx, 1), innerWidth - 1), y = Math.min(Math.max(q.top + q.height * fy, 1), innerHeight - 1);
        if (x < q.left - 1 || x > q.right + 1 || y < q.top - 1 || y > q.bottom + 1) return false;
        const top = document.elementFromPoint(x, y);
        return top && (e.contains(top) || top.contains(e) || label?.contains(top));
    });
    return { k: e.dataset.k, ring, hidden: !hit, name: e.tagName + '.' + String(e.className).slice(0, 40) + ':' + (e.getAttribute('aria-label') || e.textContent || e.name || '').trim().slice(0, 40) };
}

const result = async (page, n, seen, bad) => ({
    n, bad,
    missed: await page.evaluate((s) => window.__controls.filter((e) => e.isConnected && e.dataset.k && !s.includes(e.dataset.k) && e.checkVisibility({ visibilityProperty: true }) && !e.disabled && e.getAttribute('aria-disabled') !== 'true')
        .map((e) => e.tagName + '.' + String(e.className).slice(0, 40) + ':' + (e.getAttribute('aria-label') || e.textContent || e.name || '').trim().slice(0, 40)), [...seen]),
});

export async function tabWalk(page, root = 'body') {
    const n = await page.evaluate(number, { root, tv: false });
    const seen = new Set(), bad = [];
    for (let i = 0; i < n + 25 && seen.size < n; i++) {
        await page.keyboard.press('Tab');
        const f = await page.evaluate(probe);
        if (f.k === undefined || seen.has(f.k)) continue;
        seen.add(f.k);
        if (!f.ring || f.hidden) bad.push(f);
    }
    return result(page, n, seen, bad);
}

export async function arrowWalk(page, root = 'body', { presses = 12 } = {}) {
    const n = await page.evaluate(number, { root, tv: true });
    const seen = new Set(), bad = [], queue = [];
    const note = (f) => {
        if (f.k === undefined || seen.has(f.k)) return;
        seen.add(f.k);
        queue.push(f.k);
        if (!f.ring || f.hidden) bad.push(f);
    };
    // As a person finds it: the arrow until something has the focus.
    let at = await page.evaluate(probe);
    for (let i = 0; at.k === undefined && i < presses; i++) { await page.keyboard.press('ArrowDown'); at = await page.evaluate(probe); }
    note(at);
    while (queue.length && seen.size < n) {
        const k = queue.shift();
        for (const dir of ['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft']) {
            await page.evaluate((key) => document.querySelector('[data-k="' + key + '"]')?.focus(), k);
            // A press may scroll the words first. Go on until the focus moves, or the page stands still.
            let before = '';
            for (let i = 0; i < presses; i++) {
                await page.keyboard.press(dir);
                const f = await page.evaluate(probe);
                if (f.k !== k) { note(f); break; }
                const now = await page.evaluate(() => { let s = ''; for (let e = document.activeElement; e; e = e.parentElement) s += Math.round(e.scrollTop) + ','; return s; });
                if (now === before) break;
                before = now;
            }
        }
    }
    // A control not found yet: where an arrow goes depends on how far the page is scrolled, and the walk above set
    // the focus itself. Now as a person does it: the same arrow again and again from each control that was reached.
    for (const k of seen.size < n ? [...seen] : []) {
        for (const dir of ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight']) {
            await page.evaluate((key) => document.querySelector('[data-k="' + key + '"]')?.focus(), k);
            for (let i = 0; i < presses && seen.size < n; i++) { await page.keyboard.press(dir); note(await page.evaluate(probe)); }
        }
    }
    return result(page, n, seen, bad);
}

/** Words cut off, parts that stand out of the side of the screen, and raw keys. */
export function lookAt(page, root) {
    return page.evaluate((sel) => {
        const box = document.querySelector(sel);
        const vis = (e) => { const q = e.getBoundingClientRect(); return q.width > 0 && q.height > 0 && e.checkVisibility({ visibilityProperty: true }); };
        const clipped = (e) => { for (let p = e.parentElement; p; p = p.parentElement) if (/(auto|scroll|hidden|clip)/.test(getComputedStyle(p).overflowX) && p !== document.body && p !== document.documentElement && !p.matches('main,.fs')) return true; return false; };
        const over = [...box.querySelectorAll('*')].filter((e) => !e.closest('svg,.visually-hidden,.fs-aura') && vis(e) && (e.getBoundingClientRect().right > innerWidth + 1 || e.getBoundingClientRect().left < -1) && !clipped(e))
            .slice(0, 4).map((e) => e.tagName + '.' + e.className + ':' + e.textContent.trim().slice(0, 30));
        // A control that the side of the screen cuts off, also in a part that hides what stands out. A strip that scrolls is no fault.
        const strip = (e) => { for (let p = e.parentElement; p; p = p.parentElement) if (/(auto|scroll)/.test(getComputedStyle(p).overflowX) && p.scrollWidth > p.clientWidth + 1) return true; return false; };
        over.push(...[...box.querySelectorAll('a[href],button,input,select,textarea,summary')].filter((e) => !over.length && !e.closest('.visually-hidden,.skip-link,[inert]') && vis(e) && (e.getBoundingClientRect().right > innerWidth + 1 || e.getBoundingClientRect().left < -1) && !strip(e))
            .slice(0, 4).map((e) => e.tagName + '.' + e.className + ':' + e.textContent.trim().slice(0, 30)));
        const cut = [...box.querySelectorAll('button,p,span,h1,h2,a')].filter((e) => !e.closest('.visually-hidden,svg') && vis(e) && e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).overflowX !== 'visible' && getComputedStyle(e).display !== 'inline')
            .slice(0, 4).map((e) => e.className + ':' + e.textContent.trim().slice(0, 40));
        const raw = [...(box.innerText || '').matchAll(/\bc_[a-z]+\.[a-z0-9_]+|\{[a-z_]+\}/g)].map((m) => m[0]).slice(0, 5);
        return { over, cut, raw, h1: box.querySelectorAll('h1').length, sideways: document.documentElement.scrollWidth - innerWidth };
    }, root);
}

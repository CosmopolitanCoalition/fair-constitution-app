// @ts-check
// Puts the results of the sweep together.
//
//   node tests/browser/sweep/report.mjs --out FOLDER [--list FILE] [--part /economy] [--pages]
//
// Writes FOLDER/summary.json and prints it short. A fault is one check and one place in the page. The
// same fault on many pages stands once, with its pages, so a fault of the frame is one repair.
//   --part TEXT   only the pages whose address or component starts with TEXT
//   --pages       also print the pages of each fault
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PAGE_LIST } from './pages.mjs';

/** The faults of one result, each with its check, its place and one example. */
export function faultsOf(r) {
    const out = [];
    const f = r.findings;
    const add = (check, where, example, extra = {}) => out.push({ check, where, example, ...extra });
    if (r.session === 'signed' && r.state === 'sign-in page') add('page not open to a signed-in person', r.uri, r.reason);
    if (r.variant === 'sign-in' && r.state === 'not opened') add('page not open, and no sign-in page', r.uri, r.reason);
    for (const e of r.page_errors || []) add('script error', r.uri, e);
    if (!f) return out;
    const axe = (list, look) => (list || []).forEach((x) => add(`axe ${x.rule}`, x.selector, x.html, { claim: x.claim, ...(look ? { look } : {}) }));
    axe(f.axe);
    for (const [look, list] of Object.entries(f.looks || {})) axe(list, look);
    const wide = (w, look) => {
        if (!w) return;
        if (w.scrolls) add('the page scrolls sideways', r.uri, `${w.scrolls}px`, { look });
        w.parts.forEach((p) => add('outside the screen', p.where, p.text, { look }));
    };
    wide(f.too_wide, 'first width');
    wide(f.other_width?.too_wide, 'second width');
    wide(f.largest_text?.too_wide, 'largest text');
    // Shortened text whose whole text a screen reader gets is listed apart: a person who sees may still miss it.
    const cut = (c, look) => c?.parts.forEach((p) => add(p.kind === 'out_of_box' ? 'text out of its box' : p.whole_text_in_name ? 'text cut (whole text in the name)' : 'text cut', p.where, p.text, { look }));
    cut(f.cut, 'first width');
    cut(f.other_width?.cut, 'second width');
    cut(f.largest_text?.cut, 'largest text');
    f.no_mark?.code.parts.forEach((p) => add('text not in the word lists', p.where, p.text, { in: p.in }));
    f.no_mark?.server.parts.forEach((p) => add(p.in_server_words ? 'text from the server, in its word list' : 'text from the server, not in its word list (a name, a record or a fixed sentence)', p.where, p.text, { in: p.in }));
    const k = f.keyboard;
    if (k) {
        if (k.trap) add('keyboard trap', k.trap.where, k.trap.kind);
        k.not_reached.parts.forEach((p) => add('not reached with Tab', p.where, p.name));
        k.no_focus_mark.parts.forEach((p) => add('no focus mark', p.where, p.name));
        k.no_name.parts.forEach((p) => add('control with no name', p.where, p.role));
        k.focus_covered.parts.forEach((p) => add('focus hidden behind another part', p.where, p.name));
    }
    if (f.language) add('language or direction not taken', r.uri, `${f.language.asked}, shown ${f.language.shown}`);
    return out;
}

export function summarize(results, list = null) {
    const states = {};
    const seconds = { units: 0, total: 0, by_variant: {} };
    const faults = new Map();
    const notOpened = [];
    for (const r of results) {
        states[r.state] = (states[r.state] || 0) + 1;
        if (r.variant !== 'sign-in' && r.seconds) {
            seconds.units++;
            seconds.total += r.seconds;
            const v = (seconds.by_variant[r.variant] ??= { units: 0, total: 0 });
            v.units++;
            v.total += r.seconds;
        }
        if (!['checked', 'sign-in page'].includes(r.state)) notOpened.push({ url: r.url, session: r.session, variant: r.variant, state: r.state, reason: r.reason });
        for (const f of faultsOf(r)) {
            const key = f.check + ' @ ' + f.where.replace(/\d+/g, '#');
            const row = faults.get(key) || { check: f.check, claim: f.claim, where: f.where, example: f.example, pages: new Set(), components: new Set(), variants: new Set(), looks: new Set() };
            row.pages.add(r.url);
            r.components?.forEach((c) => row.components.add(c));
            row.variants.add(r.variant);
            if (f.look) row.looks.add(f.look);
            faults.set(key, row);
        }
    }
    const rows = [...faults.values()].map((f) => ({ ...f, pages: [...f.pages].sort(), components: [...f.components].sort(), variants: [...f.variants], looks: [...f.looks] })).sort((a, b) => b.pages.length - a.pages.length);
    const by = {};
    for (const f of rows) {
        const b = (by[f.check] ??= { faults: 0, pages: new Set() });
        b.faults++;
        f.pages.forEach((p) => b.pages.add(p));
    }
    for (const v of Object.values(seconds.by_variant)) v.mean = Math.round((v.total / v.units) * 10) / 10;
    return {
        results: results.length, states, seconds_per_unit: seconds.units ? Math.round((seconds.total / seconds.units) * 10) / 10 : 0, by_variant: seconds.by_variant,
        checks: Object.fromEntries(Object.entries(by).map(([k, v]) => [k, { faults: v.faults, pages: v.pages.size }]).sort((a, b) => b[1].pages - a[1].pages)),
        faults: rows, not_opened: notOpened,
        no_address: list ? list.routes.filter((r) => !r.pages.length).map((r) => ({ uri: r.uri, components: r.components, reason: r.reason })) : [],
    };
}

if (process.argv[1] && fileURLToPath(import.meta.url) === path.resolve(process.argv[1])) {
    const arg = (name, or = '') => (process.argv.includes('--' + name) ? process.argv[process.argv.indexOf('--' + name) + 1] : or);
    const dir = arg('out');
    const part = arg('part');
    const listFile = arg('list', PAGE_LIST);
    let results = fs.readdirSync(path.join(dir, 'pages')).filter((f) => f.endsWith('.json')).map((f) => JSON.parse(fs.readFileSync(path.join(dir, 'pages', f), 'utf8')));
    if (part) results = results.filter((r) => r.url.startsWith(part) || r.components?.some((c) => c.startsWith(part)));
    const s = summarize(results, JSON.parse(fs.readFileSync(listFile, 'utf8')));
    fs.writeFileSync(path.join(dir, 'summary.json'), JSON.stringify(s, null, 1));
    console.log(`${s.results} results: ${Object.entries(s.states).map(([k, v]) => `${v} ${k}`).join(', ')}. ${s.seconds_per_unit}s a unit. ${s.no_address.length} routes with no address.`);
    for (const [check, n] of Object.entries(s.checks)) console.log(`\n${check}: ${n.faults} places on ${n.pages} pages`);
    console.log('');
    for (const f of s.faults.filter((x) => !x.check.startsWith('text from the server')).slice(0, 80)) {
        console.log(`${String(f.pages.length).padStart(4)} pages  ${f.check}  ${f.where}  "${String(f.example).slice(0, 70)}"  [${f.variants.join(' ')}]${process.argv.includes('--pages') ? '\n        ' + f.pages.join(' ') : ''}`);
    }
    console.log(`\nAll of it: ${path.join(dir, 'summary.json')}`);
}

#!/usr/bin/env node
/* tour_screen.mjs - the desk plays the grand tour on the own screen of a box and keeps the result (work row W-1024).
 *
 * `php artisan tour:prove` plays the tour with no screen. This file plays it as a viewer sees it: it
 * drives the display browser of a box through the desk driver port (kiosk_drive.mjs has the setup),
 * presses Play with a real pointer press, turns "The box answers the check questions" on, and
 * watches the page until each guide is over. The page speaks and shows the text by itself.
 *
 *   on the desk  ssh -N -L 9222:127.0.0.1:9222 <box>
 *   on the desk  node scripts/ops/fleet/tour_screen.mjs --out <file.jsonl> [--from <guide>[:<branch>]] [--minutes 18]
 *
 * One line of JSON goes into --out for each branch of each guide: the steps that showed, how many
 * showed their text, how many the voice said and for how many seconds, and the faults. A run ends
 * after --minutes, at the end of the guide on screen, and prints where the next run starts. So a long
 * tour is played in parts, and the lock of the display is held for one part only.
 *
 * Options
 *   --port <n>       the local end of the tunnel (9222)
 *   --from <stop>    the first guide, or guide:branch (first-start)
 *   --minutes <n>    start no new guide after this time (18)
 *   --guides <n>     end after this number of guides (0: no limit). tour_run.sh gives the display back between parts
 *   --stall <s>      a step that shows no change for this time is a fault, and the guide is skipped (150)
 *   --out <file>     the result lines are added to this file
 *   --shots <dir>    a picture of the first spoken step of each guide goes here. On a slow box leave it out: the page
 *                    does not answer while it makes the picture, and a short line then counts as not said
 *   --only           play the one stop of --from and end
 *
 * A guide is `ok` when it came to its summary, every step showed its text, every step was said by
 * the voice, and no step showed an error. Exit code 0: every guide played was ok. 1: not.
 */
import { appendFile, writeFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import { HOST, Session, pickPage, socketUrl } from './kiosk_drive.mjs';

const DEFAULTS = { port: 9222, from: 'first-start', minutes: 18, guides: 0, stall: 150, out: '', shots: '', only: false };

export function parseTourArgs(argv) {
    const o = { ...DEFAULTS };
    for (let i = 0; i < argv.length; i++) {
        const name = argv[i].replace(/^--/, '');
        if (!argv[i].startsWith('--') || !(name in DEFAULTS)) throw new Error(`unknown option ${argv[i]}`);
        if (name === 'only') { o.only = true; continue; }
        const value = argv[++i];
        if (value === undefined) throw new Error(`--${name} needs a value`);
        if (typeof DEFAULTS[name] === 'number') {
            if (!(Number(value) > 0) && !(name === 'guides' && value === '0')) throw new Error(`--${name} is a number above 0`);
            o[name] = Number(value);
        } else o[name] = value;
    }
    if (!/^[a-z][a-z0-9-]*(:[a-z][a-z0-9-]*)?$/.test(o.from)) throw new Error('--from is a guide, or guide:branch');
    return o;
}

export const stopPath = stop => {
    const [flow, walk] = String(stop).split(':');
    return `/tour/flows/${flow}${walk ? `?walk=${walk}` : ''}`;
};

/* What the viewer sees now. Runs in the page. */
export function tourInPage(doc, win) {
    const text = el => (el ? String(el.textContent || '').replace(/\s+/g, ' ').trim() : '');
    const seen = el => { if (!el) return false; const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && win.getComputedStyle(el).visibility !== 'hidden'; };
    const at = win.location;
    const m = at.pathname.match(/^\/tour\/flows\/([a-z0-9-]+)$/);
    const cap = doc.querySelector('.fs-cap-txt');
    const play = doc.querySelector('#ft-play');
    const watch = doc.querySelector('[data-tour="watch"]');
    return {
        path: at.pathname, flow: m ? m[1] : null, walk: new win.URLSearchParams(at.search).get('walk'),
        door: at.pathname === '/tour/flows', ready: !!play,
        status: text(doc.querySelector('.ft-status')),
        // The state of the tour; a box with an older page has no data-tour-status, and there the word on the button tells it.
        paused: doc.querySelector('[data-tour-status]') ? doc.querySelector('[data-tour-status]').getAttribute('data-tour-status') === 'paused' : text(play) === 'Play', place: text(doc.querySelector('.ft-place')),
        title: text(doc.querySelector('.fs-stage #fs-h')) || text(doc.querySelector('.fs-stage h1')),
        progress: Number(doc.querySelector('.fs-prog-bar')?.getAttribute('aria-valuenow')) || 0,
        caption: text(cap), caption_shown: seen(cap) && text(cap) !== '',
        speaking: doc.querySelector('.fs-orb')?.getAttribute('data-state') === 'speaking',
        no_voice: seen(doc.querySelector('[data-no-box-voice]')),
        summary: text(doc.querySelector('[data-tour="summary"] .fs-lede')),
        error: text(doc.querySelector('.fs-error')),
        watch: watch ? watch.getAttribute('aria-checked') === 'true' : null,
    };
}

/* The page keeps what it showed, so a line of one second between two questions of the desk is not lost. Runs in the page:
 * starts the record once, and answers what was seen since the last question, each look with its time in ms. */
export function recordInPage(doc, win, look) {
    if (!win.__tourRecord) {
        const r = win.__tourRecord = { seen: [], at: win.performance.now() };
        r.take = () => {
            const v = look(doc, win), t = win.performance.now(), ms = Math.min(1000, t - r.at), last = r.seen[r.seen.length - 1];
            r.at = t;
            if (last && JSON.stringify({ ...last, ms: 0 }) === JSON.stringify({ ...v, ms: 0 })) last.ms += ms;
            else r.seen.push({ ...v, ms });
            if (r.seen.length > 500) r.seen.shift();
        };
        win.setInterval(r.take, 150);
    }
    win.__tourRecord.take();
    return win.__tourRecord.seen.splice(0);
}

/** Collects the looks at one stop of the tour into its result. */
export function createLog(stop) {
    const steps = [];
    let summary = '', error = '', spokeSummary = 0, last = null, early = 0, line = '', blank = false;
    return {
        /** One look, `ms` after the look before it. Answers true when the page changed. */
        look(v, ms) {
            if (v.error) error = v.error;
            // A new title is a new step. The answer of a step can move the progress bar: that is a change of the same step.
            const key = v.summary ? 'summary' : `${v.title}|${v.progress}`;
            const changed = key !== last;
            last = key;
            if (v.summary) {
                summary = v.summary;
                if (v.speaking) spokeSummary += ms;
                return changed;
            }
            // A screen that reads its facts has no title yet. What the voice says then belongs to the step that comes.
            if (!v.title) { if (v.speaking) early += ms; blank = true; line = v.caption; return changed; }
            // A screen can change its title when its facts come (the board becomes the name of its organization): the line stays, so it is the same step.
            const before = steps[steps.length - 1];
            if (before && !blank && v.caption && v.caption === line) before.title = v.title;
            blank = false; line = v.caption;
            if (changed && before?.title !== v.title) { steps.push({ title: v.title, text: false, voice_ms: early }); early = 0; }
            const s = steps[steps.length - 1];
            if (s) {
                if (v.caption_shown) s.text = true;
                if (v.speaking) s.voice_ms += ms;
            }
            return changed;
        },
        result(fault = null) {
            const faults = [];
            if (fault) faults.push(fault);
            if (!summary) faults.push('no summary showed');
            if (!steps.length) faults.push('no step showed');
            if (error) faults.push(`the page showed an error: ${error}`);
            const silent = steps.filter(s => !s.voice_ms).map(s => s.title), blank = steps.filter(s => !s.text).map(s => s.title);
            if (silent.length) faults.push(`not said: ${silent.join('; ')}`);
            if (blank.length) faults.push(`no text: ${blank.join('; ')}`);
            if (summary && !spokeSummary) faults.push('the summary was not said');
            return {
                stop, ok: faults.length === 0, faults, steps: steps.length, with_text: steps.length - blank.length,
                said: steps.length - silent.length, voice_s: Math.round((steps.reduce((a, s) => a + s.voice_ms, 0) + spokeSummary) / 1000), summary,
            };
        },
    };
}

const wall = ms => new Promise((_, no) => setTimeout(() => no(new Error('no answer')), ms).unref?.());

/** Plays the tour. `env` stands in for the browser in a test: { page, now, sleep, line, shot }. */
export async function playTour(o, env) {
    const { page, now, sleep, line = async () => {}, shot = async () => {}, lost = wall } = env;
    // A page that is being replaced may never answer. Each question to it ends after a few seconds, and the next one asks the new page.
    const soon = (asked, ms = 5000) => Promise.race([asked, lost(ms)]).catch(() => null);
    const press = selector => soon(page.press(selector));
    const began = now(), results = [];
    const stopOf = v => (v.flow ? v.flow + (v.walk ? `:${v.walk}` : '') : null);
    await page.open(stopPath(o.from));
    let stop = o.from, log = createLog(stop), pressed = 0, changedAt = now(), lookAt = now(), pictured = false, said = '';
    const end = async (fault = null) => {
        const r = { at: new Date(now()).toISOString(), ...log.result(fault) };
        results.push(r);
        await line(r);
    };
    for (;;) {
        // The looks the page kept come one after another; the desk waits only when none is left.
        const behind = page.more?.() ?? false;
        if (!behind) await sleep(400);
        const v = await soon(page.look());
        if (!v) {
            if (now() - changedAt > o.stall * 1000) { await end('the page did not answer'); return { results, next: stop, ended: false }; }
            continue;
        }
        const t = now(), ms = v.ms ?? t - lookAt;
        lookAt = t;
        const here = stopOf(v);
        if (v.door || (here && here !== stop)) {
            await end();
            if (v.door) return { results, next: null, ended: true };
            if (o.only || (o.guides && results.length >= o.guides) || t - began > o.minutes * 60000) { await press('#ft-play'); return { results, next: here, ended: false }; }
            stop = here; log = createLog(stop); changedAt = t; pressed = 0; pictured = false;
        }
        const old = page.more?.() ?? false;
        if (!v.ready) { if (t - changedAt > o.stall * 1000) { await end(here ? 'the guide did not open' : `the screen left the tour (${v.path})`); return { results, next: stop, ended: false }; } continue; }
        if (v.watch === false && !old) { await press('[data-tour="watch"]'); continue; }
        if (log.look(v, ms)) changedAt = t;
        if (v.caption !== said) { said = v.caption; changedAt = t; }
        if (v.speaking) {
            changedAt = t;
            // The picture is not waited for: a slow box needs seconds for it, and a short line is said in that time.
            if (!pictured) { pictured = true; soon(shot(stop), 15000); }
        }
        // The tour waits for its first Play, and again after a full load of the page. After that it plays on by itself.
        if (v.paused && !v.summary && !old) {
            if (++pressed > 5) { await end('Play did not start the guide'); return { results, next: stop, ended: false }; }
            await press('#ft-play');
            await sleep(1000);
            continue;
        }
        if (t - changedAt > o.stall * 1000) {
            await end(`stood still at "${v.title}" (${v.status})`);
            log = createLog(stop);
            const from = stop;
            await press('[data-tour="skip"]');
            for (let n = 0; n < 50 && stop === from; n++) {
                await sleep(400);
                const w = await soon(page.look());
                if (w?.door) return { results, next: null, ended: true };
                if (w && stopOf(w) && stopOf(w) !== from) stop = stopOf(w);
            }
            if (stop === from || o.only || (o.guides && results.length >= o.guides)) return { results, next: stop, ended: false };
            log = createLog(stop); changedAt = now(); lookAt = now(); pressed = 0; pictured = false;
        }
    }
}

/* The page of a real display. A press is a real pointer press on the middle of the part. */
function displayPage(session, sleep) {
    const press = async selector => {
        const at = await session.eval(`(async () => { const el = document.querySelector(${JSON.stringify(selector)}); if (!el) return null;
            const d = el.closest('details'); if (d) d.open = true; el.scrollIntoView({ block: 'center' }); await new Promise(r => setTimeout(r, 300));
            const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()`, true);
        if (!at) return false;
        for (const type of ['mousePressed', 'mouseReleased']) await session.send('Input.dispatchMouseEvent', { type, ...at, button: 'left', clickCount: 1 });
        await sleep(400);
        return true;
    };
    const kept = [];
    return {
        press,
        async look() {
            if (!kept.length) kept.push(...await session.eval(`(${recordInPage})(document, window, ${tourInPage})`));
            return kept.shift();
        },
        more: () => kept.length > 0,
        async open(path) {
            await session.send('Page.enable');
            const loaded = session.once('Page.loadEventFired', 60000);
            await session.send('Page.navigate', { url: new URL(path, await session.eval('location.href')).toString() });
            await loaded;
            await sleep(1500);
        },
    };
}

async function main() {
    let o;
    try { o = parseTourArgs(process.argv.slice(2)); } catch (e) { console.log(JSON.stringify({ ok: false, error: e.message })); return 2; }
    const targets = await (await fetch(`http://${HOST}:${o.port}/json/list`)).json();
    const target = pickPage(targets);
    if (!target) { console.log(JSON.stringify({ ok: false, error: 'no page to drive' })); return 1; }
    const session = new Session(socketUrl(target, o.port), WebSocket);
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    try {
        const run = await playTour(o, {
            page: displayPage(session, sleep), now: () => Date.now(), sleep,
            line: async r => { const s = JSON.stringify(r); console.log(s); if (o.out) await appendFile(o.out, s + '\n'); },
            shot: async stop => {
                if (!o.shots) return;
                const p = await session.send('Page.captureScreenshot', { format: 'png' });
                await writeFile(`${o.shots}/${stop.replace(':', '--')}.png`, Buffer.from(p.data ?? '', 'base64'));
            },
        });
        console.log(JSON.stringify({ ok: run.results.every(r => r.ok), played: run.results.length, faults: run.results.filter(r => !r.ok).length, ended: run.ended, next: run.next }));
        return run.results.every(r => r.ok) ? 0 : 1;
    } finally { session.close(); }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main().then(c => { process.exitCode = c; }, e => { console.log(JSON.stringify({ ok: false, error: e.message })); process.exitCode = 1; });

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
 *   --record <dir>   record mode (guide videos): one video file for each branch of each guide goes here, named
 *                    <guide>.mp4 or <guide>--<branch>.mp4, with the text of the screen as captions beside it
 *                    (<name>.vtt). The pictures come from the display browser over the driver port, at most --fps
 *                    a second, and only when the screen changed. ffmpeg on the desk makes the file at the end of
 *                    each branch. With no ffmpeg the pictures stay in <name>.frames with their list (<name>.ffconcat).
 *   --fps <n>        the most pictures a second in record mode (4). The next picture is asked for only after this
 *                    wait, so a slow box makes fewer pictures and keeps answering.
 *   --width <n>      the most pixels across of a picture in record mode (1280)
 *   --quality <n>    the JPEG quality of a picture in record mode, 1 to 100 (70)
 *   --sound <file>   the sound of the whole run, as tour_sound.mjs writes it while the run goes on. Each video takes
 *                    its part of it. The file may still grow: a video reads only what came before its end.
 *   --sound-start <ms>  the moment that sound starts, in milliseconds of the desk clock (tour_sound.mjs prints it)
 *   --sound-rate <n>    the sound file is plain samples (16 bit, one channel) at this rate, as tour_sound.mjs
 *                    writes them. Leave it out for a file with a header (wav).
 *
 * A guide is `ok` when it came to its summary, every step showed its text, every step was said by
 * the voice, and no step showed an error. Exit code 0: every guide played was ok. 1: not.
 */
import { spawn } from 'node:child_process';
import { appendFile, mkdir, rm, stat, writeFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import { HOST, Session, pickPage, socketUrl } from './kiosk_drive.mjs';

const DEFAULTS = { port: 9222, from: 'first-start', minutes: 18, guides: 0, stall: 150, out: '', shots: '', only: false, record: '', fps: 4, width: 1280, quality: 70, sound: '', 'sound-start': 0, 'sound-rate': 0 };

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
    if (o.fps > 30) throw new Error('--fps is at most 30');
    if (o.quality > 100) throw new Error('--quality is from 1 to 100');
    if (!o.sound !== !o['sound-start']) throw new Error('--sound and --sound-start go together');
    if (o.sound && !o.record) throw new Error('--sound needs --record');
    return o;
}

export const stopPath = stop => {
    const [flow, walk] = String(stop).split(':');
    return `/tour/flows/${flow}${walk ? `?walk=${walk}` : ''}`;
};

/* ── Record mode (guide videos) ─────────────────────────────────────────────────────────────── */

/** The file name of the video of one stop: "guide" or "guide--branch". */
export const takeName = stop => String(stop).replace(':', '--');

/** A moment of a video as WebVTT writes it: 00:01:02.345. */
export function vttTime(ms) {
    const t = Math.max(0, Math.round(ms));
    const two = n => String(n).padStart(2, '0');
    return `${two(Math.floor(t / 3600000))}:${two(Math.floor(t / 60000) % 60)}:${two(Math.floor(t / 1000) % 60)}.${String(t % 1000).padStart(3, '0')}`;
}

/** The captions of one video. `cues` are { text, from, to } in milliseconds from the start of the video. */
export function vttOf(cues) {
    const lines = ['WEBVTT', ''];
    cues.filter(c => c.text && c.to > c.from).forEach((c, i) => lines.push(String(i + 1), `${vttTime(c.from)} --> ${vttTime(c.to)}`, c.text.replace(/-->/g, '->'), ''));
    return lines.join('\n');
}

/**
 * The list ffmpeg reads to make one video of the pictures: each picture shows until the next one
 * came, and the last one until the end. `frames` are { file, t }; `end` is the moment the video ends.
 */
export function concatList(frames, end) {
    const lines = ['ffconcat version 1.0'];
    frames.forEach((f, i) => {
        const until = i + 1 < frames.length ? frames[i + 1].t : Math.max(end, f.t + 40);
        lines.push(`file '${f.file}'`, `duration ${(Math.max(1, until - f.t) / 1000).toFixed(3)}`);
    });
    // ffmpeg reads the duration of the last picture only when the picture is named once more.
    if (frames.length) lines.push(`file '${frames[frames.length - 1].file}'`);
    return lines.join('\n') + '\n';
}

/** The ffmpeg arguments that make the video of one stop. `sound` is { file, offset in seconds, rate of plain samples or 0 }, or null. */
export function ffmpegArgs(list, out, seconds, sound = null) {
    return ['-hide_banner', '-loglevel', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', list,
        ...(sound ? [...(sound.rate ? ['-f', 's16le', '-ar', String(sound.rate), '-ac', '1'] : []), '-ss', sound.offset.toFixed(3), '-t', seconds.toFixed(3), '-i', sound.file] : []),
        '-vf', 'scale=trunc(iw/2)*2:trunc(ih/2)*2', '-fps_mode', 'vfr', '-pix_fmt', 'yuv420p', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26',
        ...(sound ? ['-c:a', 'aac', '-b:a', '96k'] : []), '-t', seconds.toFixed(3), '-movflags', '+faststart', out];
}

/**
 * The recorder of record mode. It keeps the pictures and the screen text of one stop at a time and
 * makes one video file at the end of the stop. `io` does the work on the disk and stands in for it
 * in a test: { mkdir(dir), write(file, data), remove(dir), size(file), encode(args) -> true when the
 * video was made }. Pictures that come while no stop is open are dropped. The next stop may begin while
 * the video of the one before is still made. A disk that refuses a file is a fault in the answer of end():
 * it never ends the tour.
 *
 * @param {{ dir: string, fps: number, sound?: string, soundStart?: number, soundRate?: number }} o
 */
export function createRecorder(o, io) {
    let take = null, work = Promise.resolve();
    const disk = (it, step) => { work = work.then(step).catch(e => { it.broken ??= e.message; }); };
    const gap = 1000 / o.fps;
    const rel = name => `${o.dir}/${name}`;
    return {
        /** A new stop starts at the moment `t`. */
        begin(stop, t) {
            const name = takeName(stop);
            take = { stop, name, t0: t, frames: [], cues: [], said: '', saidAt: t, dropped: 0, broken: null };
            disk(take, () => io.mkdir(rel(`${name}.frames`)));
        },
        /** One picture of the screen. A picture that comes sooner than the gap after the one before is dropped. */
        frame(data, t) {
            if (!take) return false;
            const last = take.frames[take.frames.length - 1];
            if (last && t - last.t < gap * 0.9) { take.dropped++; return false; }
            const file = `${take.name}.frames/${String(take.frames.length + 1).padStart(6, '0')}.jpg`;
            take.frames.push({ file, t });
            disk(take, () => io.write(rel(file), data));
            return true;
        },
        /** The text the screen shows now. A new text ends the caption before it. */
        caption(text, t) {
            if (!take || text === take.said) return;
            if (take.said) take.cues.push({ text: take.said, from: take.saidAt - take.t0, to: t - take.t0 });
            take.said = text; take.saidAt = t;
        },
        /** The stop is over at the moment `t`: the video and its captions are written. Answers what was made. */
        async end(t) {
            if (!take) return null;
            const it = take;
            take = null;
            if (it.said) it.cues.push({ text: it.said, from: it.saidAt - it.t0, to: t - it.t0 });
            const seconds = Math.max(0.04, (t - it.t0) / 1000);
            const out = { file: null, captions: `${it.name}.vtt`, seconds: Math.round(seconds * 10) / 10, frames: it.frames.length, dropped: it.dropped, cues: it.cues.length, bytes: 0, sound: false };
            try {
                await work;
                if (it.broken) return { ...out, fault: `the pictures could not be kept: ${it.broken}` };
                await io.write(rel(out.captions), vttOf(it.cues));
                if (!it.frames.length) return { ...out, fault: 'no picture came from the screen' };
                // The first picture shows from the start of the stop, so the video and the captions keep one clock.
                const frames = it.frames.map((f, i) => ({ file: f.file, t: i === 0 ? it.t0 : f.t }));
                await io.write(rel(`${it.name}.ffconcat`), concatList(frames, t));
                const sound = o.sound && o.soundStart && it.t0 >= o.soundStart ? { file: o.sound, offset: (it.t0 - o.soundStart) / 1000, rate: o.soundRate || 0 } : null;
                const made = await io.encode(ffmpegArgs(rel(`${it.name}.ffconcat`), rel(`${it.name}.mp4`), seconds, sound));
                if (!made) return { ...out, fault: 'ffmpeg made no video; the pictures stay beside their list' };
                await io.remove(rel(`${it.name}.frames`));
                await io.remove(rel(`${it.name}.ffconcat`));
                return { ...out, file: `${it.name}.mp4`, bytes: await io.size(rel(`${it.name}.mp4`)), sound: !!sound };
            } catch (e) { return { ...out, fault: `the video could not be made: ${e.message}` }; }
        },
    };
}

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
    const { page, now, sleep, line = async () => {}, shot = async () => {}, lost = wall, record = null } = env;
    // A page that is being replaced may never answer. Each question to it ends after a few seconds, and the next one asks the new page.
    const soon = (asked, ms = 5000) => Promise.race([asked, lost(ms)]).catch(() => null);
    const press = selector => soon(page.press(selector));
    const began = now(), results = [];
    const stopOf = v => (v.flow ? v.flow + (v.walk ? `:${v.walk}` : '') : null);
    await page.open(stopPath(o.from));
    let stop = o.from, log = createLog(stop), pressed = 0, changedAt = now(), lookAt = now(), pictured = false, said = '';
    record?.begin(stop, now());
    let written = Promise.resolve(), over = 0;
    const full = () => o.guides > 0 && over >= o.guides;
    const end = (fault = null) => {
        over++;
        const r = { at: new Date(now()).toISOString(), ...log.result(fault) };
        // Record mode: the video of this stop is made now. A stop with no video is a fault of the recording, not of the guide.
        const making = record ? record.end(now()) : null;
        written = written.then(async () => {
            const video = await making;
            if (video) r.video = video;
            results.push(r);
            await line(r);
        });
        return written;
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
            // The tour plays on by itself. In record mode the next guide is kept from this moment, while the video of the last one is made.
            const closing = o.only || v.door || !record || t - began > o.minutes * 60000 || (o.guides > 0 && over + 1 >= o.guides);
            if (closing) await end(); else end().catch(() => {});
            if (v.door) return { results, next: null, ended: true };
            if (o.only || full() || t - began > o.minutes * 60000) { await press('#ft-play'); return { results, next: here, ended: false }; }
            stop = here; log = createLog(stop); changedAt = t; pressed = 0; pictured = false;
            record?.begin(stop, now());
        }
        const old = page.more?.() ?? false;
        if (!v.ready) { if (t - changedAt > o.stall * 1000) { await end(here ? 'the guide did not open' : `the screen left the tour (${v.path})`); return { results, next: stop, ended: false }; } continue; }
        if (v.watch === false && !old) { await press('[data-tour="watch"]'); continue; }
        if (log.look(v, ms)) changedAt = t;
        if (v.caption !== said) { said = v.caption; changedAt = t; }
        record?.caption(v.caption_shown ? v.caption : '', t);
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
            if (stop === from || o.only || full()) return { results, next: stop, ended: false };
            log = createLog(stop); changedAt = now(); lookAt = now(); pressed = 0; pictured = false;
            record?.begin(stop, now());
        }
    }
}

/* The disk and ffmpeg of record mode on the desk. */
function deskIo() {
    return {
        mkdir: dir => mkdir(dir, { recursive: true }),
        write: (file, data) => writeFile(file, data),
        remove: path => rm(path, { recursive: true, force: true }),
        size: async file => (await stat(file)).size,
        encode: args => new Promise(resolve => {
            let child;
            try { child = spawn('ffmpeg', args, { stdio: ['ignore', 'ignore', 'inherit'] }); } catch { resolve(false); return; }
            child.on('error', () => resolve(false));
            child.on('close', code => resolve(code === 0));
        }),
    };
}

/**
 * Starts the pictures of record mode: the display browser sends a picture when the screen changed,
 * and the next one only after this file said it took the one before. The wait before that answer
 * is the gap of --fps, so the box makes no more pictures than the video keeps.
 */
async function startPictures(session, o, recorder, sleep) {
    const gap = 1000 / o.fps;
    const off = session.on('Page.screencastFrame', p => {
        recorder.frame(Buffer.from(p.data ?? '', 'base64'), Date.now());
        sleep(gap).then(() => session.send('Page.screencastFrameAck', { sessionId: p.sessionId })).catch(() => {});
    });
    await session.send('Page.startScreencast', { format: 'jpeg', quality: o.quality, maxWidth: o.width, maxHeight: o.width, everyNthFrame: 1 });
    return async () => { off(); await Promise.race([session.send('Page.stopScreencast'), sleep(3000)]).catch(() => {}); };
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

const WATCH_KEY = 'cga-tour-watch';
/** The line for the page that puts the "watch" switch back to the value it had before the run. */
export const backTo = was => (typeof was === 'string' ? `localStorage.setItem('${WATCH_KEY}', ${JSON.stringify(was)})` : `localStorage.removeItem('${WATCH_KEY}')`);

async function main() {
    let o;
    try { o = parseTourArgs(process.argv.slice(2)); } catch (e) { console.log(JSON.stringify({ ok: false, error: e.message })); return 2; }
    const targets = await (await fetch(`http://${HOST}:${o.port}/json/list`)).json();
    const target = pickPage(targets);
    if (!target) { console.log(JSON.stringify({ ok: false, error: 'no page to drive' })); return 1; }
    const session = new Session(socketUrl(target, o.port), WebSocket);
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    let stopPictures = async () => {};
    const watchBack = backTo(await session.eval(`localStorage.getItem('${WATCH_KEY}')`));
    try {
        let record = null;
        if (o.record) {
            await mkdir(o.record, { recursive: true });
            record = createRecorder({ dir: o.record.replace(/\\/g, '/').replace(/\/$/, ''), fps: o.fps, sound: o.sound, soundStart: o['sound-start'], soundRate: o['sound-rate'] }, deskIo());
            await session.send('Page.enable');
            stopPictures = await startPictures(session, o, record, sleep);
        }
        const run = await playTour(o, {
            page: displayPage(session, sleep), now: () => Date.now(), sleep, record,
            line: async r => { const s = JSON.stringify(r); console.log(s); if (o.out) await appendFile(o.out, s + '\n'); },
            shot: async stop => {
                if (!o.shots) return;
                const p = await session.send('Page.captureScreenshot', { format: 'png' });
                await writeFile(`${o.shots}/${stop.replace(':', '--')}.png`, Buffer.from(p.data ?? '', 'base64'));
            },
        });
        console.log(JSON.stringify({ ok: run.results.every(r => r.ok), played: run.results.length, faults: run.results.filter(r => !r.ok).length, ended: run.ended, next: run.next }));
        return run.results.every(r => r.ok) ? 0 : 1;
    } finally {
        await stopPictures();
        // The switch "The box answers the check questions" stays in the browser of the display: it goes back to what it was.
        await Promise.race([session.eval(watchBack), wall(5000)]).catch(() => {});
        session.close();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main().then(c => { process.exitCode = c; }, e => { console.log(JSON.stringify({ ok: false, error: e.message })); process.exitCode = 1; });

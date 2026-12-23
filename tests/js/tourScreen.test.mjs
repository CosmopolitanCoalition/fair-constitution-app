// node --test tests/js/tourScreen.test.mjs
//
// W-1024: scripts/ops/fleet/tour_screen.mjs plays the tour on a box screen and keeps one result for each guide.
import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import { backTo, concatList, createLog, createRecorder, ffmpegArgs, parseTourArgs, playTour, recordInPage, stopPath, takeName, vttOf, vttTime } from '../../scripts/ops/fleet/tour_screen.mjs';

/* A tour of guides, each { stop, steps, silent, stuck }. A step shows for three looks; time moves 400 ms a look. */
function box(guides, { reload = false } = {}) {
    let g = 0, step = 0, look = 0, time = 0, playing = false, watch = false;
    const presses = [], lines = [];
    const next = () => { g++; step = 0; look = 0; if (reload) playing = false; };
    return {
        presses, lines,
        env: {
            now: () => time, sleep: async ms => { time += ms; }, line: async r => lines.push(r),
            page: {
                open: async p => { g = guides.findIndex(x => stopPath(x.stop) === p); },
                press: async s => { presses.push(s); if (s === '#ft-play') playing = !playing; if (s.includes('watch')) watch = true; if (s.includes('skip')) next(); return true; },
                look: async () => {
                    const it = guides[g];
                    if (!it) return { door: true };
                    const [flow, walk = null] = it.stop.split(':');
                    const v = { flow, walk, ready: true, watch, paused: !playing, title: '', caption: '', progress: 0, summary: '', error: '' };
                    if (step < it.steps) {
                        const mid = look % 3 === 1;
                        Object.assign(v, { title: 'Step ' + step, caption: 'Line ' + step, caption_shown: true, progress: step, speaking: playing && mid && it.silent !== step });
                        if (playing && it.stuck !== step && ++look % 3 === 0) step++;
                    } else {
                        Object.assign(v, { summary: 'You saw it.', speaking: true });
                        if (look++ % 3 === 2) next();
                    }
                    return v;
                },
            },
        },
    };
}
const args = (...a) => parseTourArgs(a);

test('every guide gets one result: its steps, its text and its voice', async () => {
    const b = box([{ stop: 'one', steps: 3 }, { stop: 'one:second', steps: 2 }, { stop: 'two', steps: 2, silent: 1 }]);
    const run = await playTour(args('--from', 'one'), b.env);
    assert.equal(run.ended, true);
    assert.deepEqual(run.results.map(r => [r.stop, r.ok, r.steps, r.with_text, r.said]), [['one', true, 3, 3, 3], ['one:second', true, 2, 2, 2], ['two', false, 2, 2, 1]]);
    assert.deepEqual(run.results[2].faults, ['not said: Step 1']);
    assert.equal(b.lines.length, 3);
    assert.deepEqual(b.presses, ['[data-tour="watch"]', '#ft-play'], 'one press starts the whole tour');
});

test('a full load of the page needs Play again', async () => {
    const run = await playTour(args('--from', 'one'), box([{ stop: 'one', steps: 1 }, { stop: 'two', steps: 1 }], { reload: true }).env);
    assert.deepEqual(run.results.map(r => r.ok), [true, true]);
});

test('a guide that stands still is a fault, and the next one plays', async () => {
    const run = await playTour(args('--from', 'one', '--stall', '20'), box([{ stop: 'one', steps: 3, stuck: 1 }, { stop: 'two', steps: 1 }]).env);
    assert.match(run.results[0].faults[0], /stood still at "Step 1"/);
    assert.equal(run.results[1].stop, 'two');
    assert.equal(run.results[1].ok, true);
});

test('a screen that something else took to another page is named as that', async () => {
    const b = box([{ stop: 'one', steps: 2 }]);
    b.env.page.look = async () => ({ flow: null, path: '/other/page', ready: false });
    const run = await playTour(args('--from', 'one', '--stall', '5'), b.env);
    assert.deepEqual([run.results[0].faults[0], run.next, run.ended], ['the screen left the tour (/other/page)', 'one', false]);
});

test('the run ends after its time and says where the next one starts', async () => {
    const run = await playTour(args('--from', 'one', '--minutes', '0.01'), box([{ stop: 'one', steps: 3 }, { stop: 'two', steps: 3 }]).env);
    assert.deepEqual([run.results.length, run.next, run.ended], [1, 'two', false]);
});

test('a part of the tour ends after its number of guides, also when the last one stood still', async () => {
    const three = stuck => box([{ stop: 'one', steps: 2 }, { stop: 'two', steps: 2, stuck }, { stop: 'three', steps: 2 }]).env;
    for (const stuck of [undefined, 1]) {
        const run = await playTour(args('--from', 'one', '--guides', '2', '--stall', '20'), three(stuck));
        assert.deepEqual([run.results.length, run.next, run.ended], [2, 'three', false]);
    }
    assert.equal((await playTour(args('--from', 'one', '--guides', '0'), three())).ended, true);
    assert.throws(() => args('--guides', '-1'));
});

test('an answer that moves the progress bar stays the same step, and a page that never answers does not end the run', async () => {
    const log = createLog('one');
    for (const [title, progress, speaking] of [['How', 40, true], ['How', 38, false], ['How', 40, false], ['Next', 47, true]]) log.look({ title, progress, caption: title, caption_shown: true, speaking }, 400);
    log.look({ title: '', progress: 60, caption: 'x', caption_shown: true, speaking: true }, 400);
    log.look({ title: 'Sample workshop', progress: 60, caption: 'x', caption_shown: true, speaking: false }, 400);
    log.look({ summary: 'Done.', speaking: true }, 400);
    assert.deepEqual([log.result().steps, log.result().faults], [3, []]);
    const b = box([{ stop: 'one', steps: 2 }]), look = b.env.page.look;
    let n = 0;
    b.env.page.look = () => (++n === 4 ? new Promise(() => {}) : look());
    b.env.lost = async () => { for (let i = 0; i < 20; i++) await null; throw new Error('no answer'); };
    b.env.shot = () => new Promise(() => {});
    assert.equal((await playTour(args('--from', 'one'), b.env)).ended, true);
});

test('a screen that changes its title when its facts come is one step; a new line is a new step', () => {
    const log = createLog('one');
    const at = (title, caption, speaking) => log.look({ title, progress: 20, caption, caption_shown: true, speaking }, 400);
    at('Your board', 'Who sits on the board.', true);
    at('Sample workshop', 'Who sits on the board.', false);
    at('The ballot', 'Open the ballot.', false);
    log.look({ summary: 'Done.', speaking: true }, 400);
    assert.deepEqual([log.result().steps, log.result().faults], [2, ['not said: The ballot']]);
});

test('the page keeps what it showed, so a line of one second between two questions of the desk counts', async () => {
    let time = 0, tick = null, starts = 0;
    const win = { performance: { now: () => time }, setInterval: f => { tick = f; starts++; } };
    let now = { title: 'A', speaking: false };
    const ask = () => recordInPage({}, win, () => ({ ...now }));
    ask();
    for (const speaking of [false, true, true, false, false]) { now = { title: 'A', speaking }; time += 150; tick(); }
    assert.deepEqual(ask(), [{ title: 'A', speaking: false, ms: 150 }, { title: 'A', speaking: true, ms: 300 }, { title: 'A', speaking: false, ms: 300 }]);
    assert.equal(starts, 1);

    // The desk takes the kept looks one after another; it presses nothing on a look that is over.
    const v = { flow: 'one', walk: null, ready: true, watch: true, title: 'A', progress: 0, caption: 'x', caption_shown: true, summary: '', error: '' };
    const kept = [{ ...v, paused: true, ms: 100 }, { ...v, paused: false, speaking: true, ms: 1000 }, { ...v, paused: false, title: '', caption: '', summary: 'Done.', speaking: true, ms: 1000 }, { door: true, ms: 0 }];
    const presses = [];
    let t = 0;
    const run = await playTour(args('--from', 'one'), { now: () => t, sleep: async ms => { t += ms; },
        page: { open: async () => {}, press: async s => presses.push(s), look: async () => kept.shift(), more: () => kept.length > 0 } });
    assert.deepEqual([run.results[0].ok, run.results[0].voice_s, presses], [true, 2, []]);
});

test('the switch of the check questions goes back to what it was before the run', () => {
    for (const was of [null, 'off', 'on']) {
        const kept = new Map([['cga-tour-watch', 'on']]);
        new Function('localStorage', backTo(was))({ setItem: (k, v) => kept.set(k, v), removeItem: k => kept.delete(k) });
        assert.equal(kept.get('cga-tour-watch') ?? null, was);
    }
});

test('a guide with no summary, and wrong options', () => {
    const log = createLog('one');
    log.look({ title: 'A', progress: 0, caption: 'x', caption_shown: true, speaking: true }, 400);
    assert.deepEqual(log.result().faults, ['no summary showed']);
    assert.throws(() => args('--host', 'x'));
    assert.throws(() => args('--from', '../x'));
    assert.throws(() => args('--minutes', '0'));
});

// ── Record mode (guide videos, W-1024): one video file for each branch of each guide ─────────────

/* A disk and an ffmpeg that only keep what they were asked. */
function fakeIo({ ffmpeg = true } = {}) {
    const files = new Map(), removed = [], encodes = [];
    return {
        files, removed, encodes,
        io: {
            mkdir: async dir => { files.set(dir + '/', 'dir'); },
            write: async (file, data) => { files.set(file, data); },
            remove: async path => { removed.push(path); },
            size: async () => 4321,
            encode: async args => { encodes.push(args); if (ffmpeg) files.set(args[args.length - 1], 'video'); return ffmpeg; },
        },
    };
}

test('record mode: the names, the captions file and the list of pictures', () => {
    assert.equal(takeName('join-mesh'), 'join-mesh');
    assert.equal(takeName('join-mesh:ask-in-practice'), 'join-mesh--ask-in-practice');
    assert.equal(vttTime(0), '00:00:00.000');
    assert.equal(vttTime(3723456), '01:02:03.456');
    // An empty text and a caption of no length are left out. An arrow in the text cannot end a time line.
    assert.equal(vttOf([{ text: 'Hello.', from: 0, to: 1500 }, { text: '', from: 1500, to: 2000 }, { text: 'a --> b', from: 2000, to: 2600 }, { text: 'x', from: 5, to: 5 }]),
        'WEBVTT\n\n1\n00:00:00.000 --> 00:00:01.500\nHello.\n\n2\n00:00:02.000 --> 00:00:02.600\na -> b\n');
    // Each picture shows until the next one came; the last one until the end, and it is named once more.
    assert.equal(concatList([{ file: 'a.frames/000001.jpg', t: 1000 }, { file: 'a.frames/000002.jpg', t: 1250 }], 3000),
        "ffconcat version 1.0\nfile 'a.frames/000001.jpg'\nduration 0.250\nfile 'a.frames/000002.jpg'\nduration 1.750\nfile 'a.frames/000002.jpg'\n");
    assert.equal(concatList([], 10), 'ffconcat version 1.0\n');
    // The video keeps the time of the stop. With a sound file of the run, the part of this stop is taken.
    const plain = ffmpegArgs('d/a.ffconcat', 'd/a.mp4', 12.5);
    assert.deepEqual(plain.slice(0, 9), ['-hide_banner', '-loglevel', 'error', '-y', '-f', 'concat', '-safe', '0', '-i']);
    assert.equal(plain[plain.length - 1], 'd/a.mp4');
    assert.ok(!plain.includes('aac'));
    const loud = ffmpegArgs('d/a.ffconcat', 'd/a.mp4', 12.5, { file: 'run.wav', offset: 61.25 });
    assert.deepEqual(loud.slice(10, 16), ['-ss', '61.250', '-t', '12.500', '-i', 'run.wav']);
    assert.ok(loud.includes('aac'));
});

test('record mode: the recorder keeps at most --fps pictures a second and makes one video with its captions', async () => {
    const d = fakeIo();
    const rec = createRecorder({ dir: 'out', fps: 4 }, d.io);
    assert.equal(rec.frame(Buffer.from('early'), 900), false, 'a picture with no stop open is dropped');
    rec.begin('join-mesh:ask-in-practice', 1000);
    assert.deepEqual([1100, 1150, 1400, 1500, 1700].map(t => rec.frame(Buffer.from('p' + t), t)), [true, false, true, false, true]);
    rec.caption('', 1000);
    rec.caption('Welcome.', 1200);
    rec.caption('Welcome.', 1600);
    rec.caption('Now ask.', 2000);
    const made = await rec.end(4000);
    assert.deepEqual(made, { file: 'join-mesh--ask-in-practice.mp4', captions: 'join-mesh--ask-in-practice.vtt', seconds: 3, frames: 3, dropped: 2, cues: 2, bytes: 4321, sound: false });
    assert.equal(d.files.get('out/join-mesh--ask-in-practice.vtt'), 'WEBVTT\n\n1\n00:00:00.200 --> 00:00:01.000\nWelcome.\n\n2\n00:00:01.000 --> 00:00:03.000\nNow ask.\n');
    assert.equal(String(d.files.get('out/join-mesh--ask-in-practice.frames/000002.jpg')), 'p1400');
    // The first picture shows from the start of the stop, so the video and the captions keep one clock.
    assert.match(d.files.get('out/join-mesh--ask-in-practice.ffconcat'), /^ffconcat version 1\.0\nfile 'join-mesh--ask-in-practice\.frames\/000001\.jpg'\nduration 0\.400\n/);
    assert.equal(d.encodes.length, 1);
    assert.equal(d.encodes[0][d.encodes[0].length - 1], 'out/join-mesh--ask-in-practice.mp4');
    // The pictures are removed once the video is made.
    assert.deepEqual(d.removed, ['out/join-mesh--ask-in-practice.frames', 'out/join-mesh--ask-in-practice.ffconcat']);
    assert.equal(await rec.end(5000), null, 'no stop is open after the end');
});

test('record mode: with no ffmpeg the pictures stay, a stop with no picture is named, and the sound of the run is cut to the stop', async () => {
    const d = fakeIo({ ffmpeg: false });
    const rec = createRecorder({ dir: 'out', fps: 4 }, d.io);
    rec.begin('one', 0);
    rec.frame(Buffer.from('p'), 100);
    const kept = await rec.end(2000);
    assert.deepEqual([kept.file, kept.fault, kept.frames], [null, 'ffmpeg made no video; the pictures stay beside their list', 1]);
    assert.deepEqual(d.removed, []);
    rec.begin('two', 3000);
    assert.equal((await rec.end(4000)).fault, 'no picture came from the screen');
    assert.equal(d.encodes.length, 1);

    const s = fakeIo();
    const loud = createRecorder({ dir: 'out', fps: 4, sound: 'run.wav', soundStart: 500 }, s.io);
    loud.begin('one', 60500);
    loud.frame(Buffer.from('p'), 60600);
    assert.equal((await loud.end(70500)).sound, true);
    assert.deepEqual(s.encodes[0].slice(10, 16), ['-ss', '60.000', '-t', '10.000', '-i', 'run.wav']);
    // The sound that tour_sound.mjs writes is plain samples: ffmpeg is told their form.
    const raw = createRecorder({ dir: 'out', fps: 4, sound: 'run.s16le', soundStart: 500, soundRate: 16000 }, s.io);
    raw.begin('two', 1500);
    raw.frame(Buffer.from('p'), 1600);
    await raw.end(3500);
    assert.deepEqual(s.encodes[1].slice(10, 22), ['-f', 's16le', '-ar', '16000', '-ac', '1', '-ss', '1.000', '-t', '2.000', '-i', 'run.s16le']);
});

test('record mode: a tour gives one video for each branch of each guide, named in its result line', async () => {
    const d = fakeIo();
    const b = box([{ stop: 'one', steps: 2 }, { stop: 'one:second', steps: 2 }, { stop: 'two', steps: 1 }]);
    const rec = createRecorder({ dir: 'out', fps: 4 }, d.io);
    // The display sends a picture with each look of the test box.
    const look = b.env.page.look;
    b.env.page.look = async () => { rec.frame(Buffer.from('p'), b.env.now()); return look(); };
    b.env.record = rec;
    const run = await playTour(args('--from', 'one', '--record', 'out'), b.env);
    assert.equal(run.ended, true);
    assert.deepEqual(run.results.map(r => [r.stop, r.ok, r.video.file]), [['one', true, 'one.mp4'], ['one:second', true, 'one--second.mp4'], ['two', true, 'two.mp4']]);
    assert.deepEqual(b.lines.map(l => l.video.captions), ['one.vtt', 'one--second.vtt', 'two.vtt']);
    for (const r of run.results) { assert.ok(r.video.frames > 0, r.stop); assert.ok(r.video.cues > 0, r.stop); assert.ok(r.video.seconds > 0, r.stop); }
    assert.match(d.files.get('out/one.vtt'), /Line 0\n[\s\S]*Line 1\n/);
    assert.deepEqual(d.encodes.map(a => a[a.length - 1]), ['out/one.mp4', 'out/one--second.mp4', 'out/two.mp4']);
    // A run with no record mode carries no video in its lines.
    const plain = await playTour(args('--from', 'one'), box([{ stop: 'one', steps: 1 }]).env);
    assert.equal('video' in plain.results[0], false);
});

test('record mode: the next guide is kept while the video of the last one is still made, and a full disk does not end the tour', async () => {
    const d = fakeIo(), events = [];
    const b = box([{ stop: 'one', steps: 2 }, { stop: 'two', steps: 2 }, { stop: 'three', steps: 1 }]);
    // ffmpeg needs real time. The tour of the box does not wait for it.
    d.io.encode = async () => { await new Promise(r => setImmediate(r)); events.push('made'); return true; };
    const rec = createRecorder({ dir: 'out', fps: 4 }, d.io), begin = rec.begin, look = b.env.page.look;
    rec.begin = (stop, t) => { events.push(stop); begin(stop, t); };
    b.env.page.look = async () => { rec.frame(Buffer.from('p'), b.env.now()); return look(); };
    b.env.record = rec;
    const run = await playTour(args('--from', 'one', '--record', 'out'), b.env);
    assert.deepEqual(events, ['one', 'two', 'three', 'made', 'made', 'made']);
    assert.deepEqual(run.results.map(r => [r.stop, r.ok, r.video.file]), [['one', true, 'one.mp4'], ['two', true, 'two.mp4'], ['three', true, 'three.mp4']]);
    assert.deepEqual(b.lines.map(l => l.stop), ['one', 'two', 'three']);

    const full = fakeIo(), c = box([{ stop: 'one', steps: 1 }, { stop: 'two', steps: 1 }]);
    full.io.write = async () => { throw new Error('no space left'); };
    const bad = createRecorder({ dir: 'out', fps: 4 }, full.io), see = c.env.page.look;
    c.env.page.look = async () => { bad.frame(Buffer.from('p'), c.env.now()); return see(); };
    c.env.record = bad;
    const played = await playTour(args('--from', 'one', '--record', 'out'), c.env);
    assert.equal(played.ended, true);
    for (const r of played.results) assert.deepEqual([r.ok, r.video.file, r.video.fault], [true, null, 'the pictures could not be kept: no space left']);
});

test('record mode: the options, and the driver session gives every picture to a listener', async () => {
    const o = args('--from', 'one', '--record', 'out', '--fps', '2', '--width', '960', '--quality', '60');
    assert.deepEqual([o.record, o.fps, o.width, o.quality], ['out', 2, 960, 60]);
    assert.equal(args('--from', 'one').record, '');
    assert.throws(() => args('--fps', '31'));
    assert.throws(() => args('--quality', '101'));
    assert.throws(() => args('--sound', 'run.wav'), /go together/);
    assert.throws(() => args('--sound', 'run.wav', '--sound-start', '5'), /needs --record/);
    const runner = await readFile(new URL('../../scripts/ops/fleet/tour_screen.mjs', import.meta.url), 'utf8');
    // The next picture is asked for only after the gap of --fps: a slow box makes fewer pictures.
    assert.match(runner, /sleep\(gap\)\.then\(\(\) => session\.send\('Page\.screencastFrameAck', \{ sessionId: p\.sessionId \}\)\)/);
    assert.match(runner, /session\.send\('Page\.startScreencast', \{ format: 'jpeg', quality: o\.quality, maxWidth: o\.width/);
    assert.match(runner, /finally \{\s+await stopPictures\(\);[\s\S]*?session\.close\(\);\s+\}/);
    const { Session } = await import('../../scripts/ops/fleet/kiosk_drive.mjs');
    class Socket { constructor() { this.fns = {}; } addEventListener(n, fn) { this.fns[n] = fn; } }
    const session = new Session('ws://127.0.0.1:1/x', Socket), got = [];
    const off = session.on('Page.screencastFrame', p => got.push(p.sessionId));
    const say = n => session.ws.fns.message({ data: JSON.stringify({ method: 'Page.screencastFrame', params: { sessionId: n } }) });
    say(1); say(2); off(); say(3);
    assert.deepEqual(got, [1, 2]);
});

test('record mode: the sound of the box is read from one sink only, and its start is the desk clock at the first samples', async () => {
    const { boxCommand, parseSoundArgs, startOf } = await import('../../scripts/ops/fleet/tour_sound.mjs');
    const o = parseSoundArgs(['--out', 'run.s16le', '--sink', 'guidevideo', '--', 'ssh', '-o', 'BatchMode=yes', 'box']);
    assert.deepEqual([o.out, o.sink, o.rate, o.ssh], ['run.s16le', 'guidevideo', 16000, ['ssh', '-o', 'BatchMode=yes', 'box']]);
    // The monitor of a sink (what the box plays), never a microphone; plain samples to the SSH session.
    assert.equal(boxCommand(o), "XDG_RUNTIME_DIR=/run/user/$(id -u) exec pw-record -P '{ stream.capture.sink=true }' --target guidevideo --raw --format s16 --rate 16000 --channels 1 -");
    // 16000 bytes at 16000 samples a second and two bytes a sample are half a second of sound.
    assert.equal(startOf(100000, 16000, 16000), 99500);
    // A sink name cannot carry a command to the box.
    for (const bad of ['a b', 'x;reboot', '$(id)', '', "a'b"]) assert.throws(() => parseSoundArgs(['--out', 'f', '--sink', bad, '--', 'ssh', 'box']), /sink/, bad);
    assert.throws(() => parseSoundArgs(['--out', 'f', '--sink', 'ok']), /SSH command/);
    assert.throws(() => parseSoundArgs(['--sink', 'ok', '--', 'ssh', 'box']), /--out/);
    assert.throws(() => parseSoundArgs(['--out', 'f', '--sink', 'ok', '--rate', '100', '--', 'ssh', 'box']), /--rate/);
});

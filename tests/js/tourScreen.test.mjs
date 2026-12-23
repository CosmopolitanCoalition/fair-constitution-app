// node --test tests/js/tourScreen.test.mjs
//
// W-1024: scripts/ops/fleet/tour_screen.mjs plays the tour on a box screen and keeps one result for each guide.
import assert from 'node:assert/strict';
import test from 'node:test';
import { createLog, parseTourArgs, playTour, recordInPage, stopPath } from '../../scripts/ops/fleet/tour_screen.mjs';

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

test('a guide with no summary, and wrong options', () => {
    const log = createLog('one');
    log.look({ title: 'A', progress: 0, caption: 'x', caption_shown: true, speaking: true }, 400);
    assert.deepEqual(log.result().faults, ['no summary showed']);
    assert.throws(() => args('--host', 'x'));
    assert.throws(() => args('--from', '../x'));
    assert.throws(() => args('--minutes', '0'));
});

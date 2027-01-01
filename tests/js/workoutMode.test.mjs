// node --test tests/js/workoutMode.test.mjs
//
// WORKOUT MODE, THE SCREEN SIDE (lib/workoutMode.js, W-0628, W-0630). Behavioural pins: each remote
// key sends one workout step, keys typed into a field and Enter on another control are left alone,
// the steps match the list the node accepts, the rest counts down from the node's end time, and the
// progress chart places its points inside the box.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { CUES_KEY, KEY_STEPS, STEPS, chartPoints, cueFor, keyStep, lastSeconds, phaseOf, programsAfterChange, restLeft, rowTarget, sessionList, groupSets, speaksCues, videoLink, viewOf } from '../../resources/js/lib/workoutMode.js';

test('the remote keys send the workout steps', () => {
    assert.equal(keyStep({ key: 'Enter' }), 'done');
    assert.equal(keyStep({ key: 'ArrowRight' }), 'next');
    assert.equal(keyStep({ key: 'ArrowLeft' }), 'back');
    assert.equal(keyStep({ key: 'MediaPlayPause' }), 'toggle');
    assert.equal(keyStep({ key: 'MediaPause' }), 'pause');
    assert.equal(keyStep({ key: 'MediaPlay' }), 'resume');
    // Up and down keep moving the focus between the controls.
    assert.equal(keyStep({ key: 'ArrowUp' }), null);
    assert.equal(keyStep({ key: 'ArrowDown' }), null);
});

test('keys in a field, keys with a modifier and Enter on another control are left alone', () => {
    assert.equal(keyStep({ key: 'ArrowRight' }, { typing: true }), null);
    assert.equal(keyStep({ key: 'Enter', ctrlKey: true }), null);
    assert.equal(keyStep({ key: 'Enter', defaultPrevented: true }), null);
    assert.equal(keyStep({ key: 'Enter' }, { onOtherControl: true }), null);
    // W-0628: on another button, left and right move the focus between the buttons and send no step.
    assert.equal(keyStep({ key: 'ArrowRight' }, { onOtherControl: true }), null);
    assert.equal(keyStep({ key: 'ArrowLeft' }, { onOtherControl: true }), null);
    // The media keys of a remote still step from any button.
    assert.equal(keyStep({ key: 'MediaTrackNext' }, { onOtherControl: true }), 'next');
    assert.equal(keyStep({ key: 'MediaPlayPause' }, { onOtherControl: true }), 'toggle');
});

test('left and right move the focus along the row of the other buttons (W-0628)', () => {
    // The row during a workout: Back, Next, Pause, End.
    const all = [true, true, true, true];
    assert.equal(rowTarget('ArrowRight', 0, all), 1);
    assert.equal(rowTarget('ArrowRight', 2, all), 3);
    assert.equal(rowTarget('ArrowLeft', 3, all), 2);
    // The focus stops at the two ends of the row.
    assert.equal(rowTarget('ArrowRight', 3, all), null);
    assert.equal(rowTarget('ArrowLeft', 0, all), null);
    // A button that is switched off is passed over: "Back" on the first exercise, "Next" in a free workout.
    assert.equal(rowTarget('ArrowLeft', 2, [false, true, true, true]), 1);
    assert.equal(rowTarget('ArrowLeft', 1, [false, true, true, true]), null);
    assert.equal(rowTarget('ArrowRight', 0, [true, false, true, true]), 2);
    assert.equal(rowTarget('ArrowLeft', 3, [false, false, false, true]), null);
    // In a right-to-left layout the focus moves the way the arrow points.
    assert.equal(rowTarget('ArrowRight', 1, all, true), 0);
    assert.equal(rowTarget('ArrowLeft', 1, all, true), 2);
    // Other keys are not row keys: up and down stay with the focus keys of the screen.
    for (const key of ['ArrowUp', 'ArrowDown', 'Enter', 'Tab']) assert.equal(rowTarget(key, 1, all), null, key);
    // Every button of the row is reached from the first one with the right key, and back with the left key.
    let at = 0; const seen = [0];
    for (let to = rowTarget('ArrowRight', at, all); to !== null; to = rowTarget('ArrowRight', at, all)) { at = to; seen.push(at); }
    assert.deepEqual(seen, [0, 1, 2, 3]);
    for (let to = rowTarget('ArrowLeft', at, all); to !== null; to = rowTarget('ArrowLeft', at, all)) at = to;
    assert.equal(at, 0);
});

test('workout mode binds the row keys to the row of the other buttons (W-0628)', async () => {
    const page = await readFile(new URL('../../resources/js/Pages/Personal/WorkoutMode.vue', import.meta.url), 'utf8');
    // The row of Back, Next, Pause and End is marked, and the key handler reads that mark.
    assert.match(page, /class="wm-more" data-wm-row role="group"/);
    assert.match(page, /closest\?\.\('\[data-wm-row\]'\)/);
    assert.match(page, /rowTarget\(e\.key,/);
    // The key is taken on every screen, so the TV focus engine does not move the focus a second time.
    const handler = page.slice(page.indexOf('function onKey'), page.indexOf('useChangeFeed('));
    assert.ok(handler.indexOf('rowTarget(') < handler.indexOf('keyStep(e,'), 'the row keys are read before the step keys');
    assert.match(handler, /e\.preventDefault\(\);\s*e\.stopPropagation\(\);\s*if \(to !== null\) buttons\[to\]\.focus\(\);/);
    // The line under the buttons says so, from the catalogue.
    assert.match(page, /t\('c_me_workouts\.keys_row_hint'\)/);
    const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_me_workouts.json', import.meta.url), 'utf8'));
    assert.ok(en.keys_row_hint.length > 10);
});

test('a video link opens only an http or https address (W-0626)', async () => {
    assert.equal(videoLink('https://video.example.org/watch?v=1'), 'https://video.example.org/watch?v=1');
    assert.equal(videoLink('  http://video.example.org/a  '), 'http://video.example.org/a');
    for (const bad of [null, undefined, '', 'javascript:alert(1)', 'ftp://example.org/v', 'data:text/html,x', '//example.org/v', 'https://', 'https://exa mple.org', 42]) {
        assert.equal(videoLink(bad), null, String(bad));
    }
    // The entry of the exercise list opens the link in a new tab, and only through this check.
    const page = await readFile(new URL('../../resources/js/Pages/Personal/Workouts.vue', import.meta.url), 'utf8');
    assert.match(page, /const safeLink = videoLink;/);
    assert.match(page, /<a v-if="safeLink\(x\.link\)"[^>]*:href="safeLink\(x\.link\)" target="_blank" rel="noopener noreferrer"/);
    // The entry shows the name, the muscles and the equipment, and a link field the person fills.
    assert.match(page, /\{\{ x\.name \}\}/);
    assert.match(page, /x\.muscles \|\|/);
    assert.match(page, /x\.equipment \|\|/);
    assert.match(page, /<input :id="id" type="url"[^>]*\n?[^>]*:value="linkDraft\[x\.id\] \?\? \(x\.link \|\| ''\)"/);
});

test('the workouts page follows a program change on another screen (W-0627)', async () => {
    const list = [{ id: 'p1' }, { id: 'p2' }];
    // No program is open: only the lists load again.
    assert.equal(programsAfterChange(null, { ids: ['p1'], removed: [], all: false }, list), null);
    // The open program changed: it is read again. Another program changed: nothing to do.
    assert.equal(programsAfterChange('p1', { ids: ['p1'], removed: [], all: false }, list), 'read');
    assert.equal(programsAfterChange('p1', { ids: ['p2'], removed: [], all: false }, list), null);
    assert.equal(programsAfterChange('p1', { ids: [], removed: [], all: true }, list), 'read');
    // The open program was deleted, or is no longer shared with this person: it closes.
    assert.equal(programsAfterChange('p1', { ids: ['p1'], removed: ['p1'], all: false }, list), 'close');
    assert.equal(programsAfterChange('p3', { ids: ['p3'], removed: [], all: false }, list), 'close');

    const page = await readFile(new URL('../../resources/js/Pages/Personal/Workouts.vue', import.meta.url), 'utf8');
    assert.match(page, /useChangeFeed\(\['workout'\]/);
    // The program being written is never replaced by a change from another screen.
    const follow = page.slice(page.indexOf("useChangeFeed(['workout']"), page.indexOf('onMounted(load)'));
    assert.ok(!/edit\.value\s*=/.test(follow), 'the feed handler does not touch the program being written');
    // After "Who can see this" is saved, the owner's page tells the household's screens.
    assert.match(page, /<WhoCanSee v-if="open\.own && canChange" kind="program" :id="open\.id" @saved="tellShared\(open\.id\)" \/>/);
    assert.match(page, /programs\/\$\{id\}\/shared/);
});

test('every step a key sends is a step the node accepts', async () => {
    const php = await readFile(new URL('../../app/Services/Workouts/WorkoutLive.php', import.meta.url), 'utf8');
    const list = php.match(/public const ACTS = \[([^\]]+)\]/)[1].split(',').map(s => s.trim().replace(/'/g, ''));
    assert.deepEqual(STEPS, list);
    for (const step of Object.values(KEY_STEPS)) assert.ok(STEPS.includes(step), step);
});

test('the rest counts down from the node end time, with the clock difference', () => {
    const ends = '2026-12-28T10:02:00+00:00';
    const at = Date.parse('2026-12-28T10:00:00Z');
    assert.equal(restLeft({ ends_at: ends, paused: false }, at), 120);
    // This screen's clock is 30 seconds behind the node: the offset brings it back.
    assert.equal(restLeft({ ends_at: ends, paused: false }, at - 30000, 30000), 120);
    assert.equal(restLeft({ ends_at: ends, paused: false }, at + 500000), 0);
    assert.equal(restLeft({ ends_at: null, seconds_left: 45, paused: true }, at), 45);
    assert.equal(restLeft(null, at), 0);
});

test('the chart points stay inside the box and skip empty values', () => {
    const { points, min, max } = chartPoints([40, null, 45, 50], 320, 120, 12);
    assert.deepEqual([min, max], [40, 50]);
    assert.deepEqual(points.map(p => p.i), [0, 2, 3]);
    for (const p of points) {
        assert.ok(p.x >= 12 && p.x <= 308, `x ${p.x}`);
        assert.ok(p.y >= 12 && p.y <= 108, `y ${p.y}`);
    }
    assert.equal(points[0].y, 108, 'The lowest value sits at the bottom.');
    assert.equal(points[2].y, 12, 'The highest value sits at the top.');
    assert.deepEqual(chartPoints([7], 320, 120).points, [{ x: 160, y: 60, i: 0, v: 7 }]);
    assert.deepEqual(chartPoints([], 320, 120).points, []);
});

test('the page of one exercise shows a list and a chart of weight and repetitions by date (W-0630)', async () => {
    const page = await readFile(new URL('../../resources/js/Pages/Personal/WorkoutExercise.vue', import.meta.url), 'utf8');
    // Two charts: the heaviest weight and the total repetitions of each workout, oldest first.
    assert.match(page, /key: 'weight'[^\n]*chartPoints\(points\.value\.map\(p => weightShown\(p\.top_weight_kg\)\)/);
    assert.match(page, /key: 'reps'[^\n]*chartPoints\(points\.value\.map\(p => p\.total_reps\)/);
    assert.match(page, /<section v-for="c in charts"/);
    assert.match(page, /<svg class="wx-chart"/);
    // Each point of a chart names its date and its value.
    assert.match(page, /<title>\{\{ when\(points\[p\.i\]\.date\) \}\}: \{\{ p\.v \}\} \{\{ c\.unit \}\}<\/title>/);
    // The list: one row for each workout with its date, the weight, the repetitions and every set.
    assert.match(page, /<li v-for="p in newestFirst"/);
    assert.match(page, /\{\{ when\(p\.date\) \}\}/);
    assert.match(page, /topText\(p\.top_weight_kg\)/);
    assert.match(page, /wkt_total_reps', \{ n: p\.total_reps \}/);
    assert.match(page, /<li v-for="\(s, i\) in p\.sets"/);
    // Three workouts give three points on each chart, in the order of their dates.
    const weights = chartPoints([40, 42.5, 45]).points, reps = chartPoints([16, 15, 12]).points;
    assert.equal(weights.length, 3);
    assert.ok(weights[0].x < weights[1].x && weights[1].x < weights[2].x);
    assert.ok(weights[0].y > weights[2].y, 'a heavier weight sits higher');
    assert.ok(reps[0].y < reps[2].y, 'fewer repetitions sit lower');
});

// ── Workout routines: timed steps, rounds, the count down and the spoken change ──────────────────
const T0 = Date.parse('2026-12-28T10:00:00Z');
const iso = s => new Date(T0 + s * 1000).toISOString();
const timedLive = more => ({ index: 0, set: 1, round: 1, rounds: 3, timed: true, paused: false, plan_done: false, work: null, rest: null, current: { name: 'Plank', seconds: 30 }, ...more });

test('the phase of a timed step: ready, work, rest, and the step with no time', () => {
    assert.equal(phaseOf(null, T0), 'none');
    assert.equal(phaseOf(timedLive(), T0), 'ready');
    const working = timedLive({ work: { ends_at: iso(30), paused: false, seconds: 30 } });
    assert.equal(phaseOf(working, T0), 'work');
    // At zero the phase stays "work" until the node gives the next state: the button does not jump.
    assert.equal(phaseOf(working, T0 + 31000), 'work');
    const resting = timedLive({ rest: { ends_at: iso(40), paused: false } });
    assert.equal(phaseOf(resting, T0 + 31000), 'rest');
    assert.equal(phaseOf(resting, T0 + 41000), 'rest', 'a rest before a timed step waits for the node at zero');
    // A step with no time: the rest at zero gives the screen back to "Set done".
    assert.equal(phaseOf(timedLive({ timed: false, rest: { ends_at: iso(40), paused: false } }), T0 + 41000), 'set');
    assert.equal(phaseOf(timedLive({ timed: false }), T0), 'set');
    assert.equal(phaseOf(timedLive({ paused: true, work: { ends_at: null, seconds_left: 12, paused: true } }), T0), 'paused');
    assert.equal(phaseOf(timedLive({ plan_done: true }), T0), 'done');
    // The work count down reads the node's end time with the clock difference, as the rest does.
    assert.equal(restLeft(working.work, T0 + 10000), 20);
    assert.equal(restLeft(working.work, T0 - 5000, 5000), 30);
});

test('each change of a timed workout gives one line to say, and the first view says nothing', () => {
    const ready = viewOf(timedLive(), T0);
    const work = viewOf(timedLive({ work: { ends_at: iso(30), paused: false, seconds: 30 } }), T0);
    const rest = viewOf(timedLive({ set: 2, rest: { ends_at: iso(40), paused: false } }), T0 + 30000);
    const work2 = viewOf(timedLive({ set: 2, work: { ends_at: iso(70), paused: false, seconds: 30 } }), T0 + 40000);
    assert.equal(cueFor(null, ready), null, 'the first view of a page says nothing');
    assert.equal(cueFor(viewOf(null, T0), ready), null);
    assert.deepEqual(cueFor(ready, work), { key: 'cue_work', values: { name: 'Plank', n: 30 } });
    assert.equal(cueFor(work, viewOf(timedLive({ work: { ends_at: iso(30), paused: false, seconds: 30 } }), T0 + 9000)), null, 'the same step and phase says nothing again');
    assert.deepEqual(cueFor(work, rest), { key: 'cue_rest_then', values: { n: 10, name: 'Plank' } });
    assert.deepEqual(cueFor(rest, work2), { key: 'cue_work', values: { name: 'Plank', n: 30 } });
    // A new round is named with the first step of the round.
    const round2 = viewOf(timedLive({ index: 2, round: 2, work: { ends_at: iso(100), paused: false, seconds: 30 } }), T0 + 70000);
    assert.deepEqual(cueFor(rest, round2), { key: 'cue_round_work', values: { round: 2, rounds: 3, name: 'Plank', n: 30 } });
    // After a pause the line says the seconds that are left.
    const paused = viewOf(timedLive({ paused: true, work: { ends_at: null, seconds_left: 12, paused: true } }), T0);
    assert.equal(cueFor(work, paused), null);
    assert.deepEqual(cueFor(paused, viewOf(timedLive({ work: { ends_at: iso(112), paused: false, seconds: 30 } }), T0 + 100000)), { key: 'cue_work', values: { name: 'Plank', n: 12 } });
    // A move to a timed step that waits names it. The end of the plan is said once.
    assert.deepEqual(cueFor(work, viewOf(timedLive({ index: 1, current: { name: 'Wall sit', seconds: 20 } }), T0)), { key: 'cue_ready', values: { name: 'Wall sit' } });
    const done = viewOf(timedLive({ index: 6, plan_done: true, current: null }), T0);
    assert.deepEqual(cueFor(work, done), { key: 'cue_done', values: {} });
    assert.equal(cueFor(done, done), null);
    // A step with no time says nothing: the ring of the rest timer is its sound.
    assert.equal(cueFor(work, viewOf(timedLive({ index: 1, timed: false, current: { name: 'Push-up' } }), T0)), null);
});

test('the last three seconds make one sound each, and a phone stays quiet until the person says otherwise', () => {
    assert.deepEqual([5, 4, 3, 3, 2, 1, 0].map((left, i, all) => lastSeconds(left, i ? all[i - 1] : 6)), [false, false, true, false, true, true, false]);
    assert.equal(speaksCues(null, 'phone'), false);
    for (const mode of ['tv', 'tablet', 'desktop', 'car']) assert.equal(speaksCues(null, mode), true, mode);
    assert.equal(speaksCues('on', 'phone'), true);
    assert.equal(speaksCues('off', 'tv'), false);
    assert.equal(CUES_KEY, 'cga.workoutCues');
});

test('workout mode shows the work count down and the round, starts a timed step with the main button and says each change', async () => {
    const page = await readFile(new URL('../../resources/js/Pages/Personal/WorkoutMode.vue', import.meta.url), 'utf8');
    const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_me_workouts.json', import.meta.url), 'utf8'));
    // The work count down: the same large figures as the rest, counted from the node's end time.
    assert.match(page, /if \(l\.work\) return \{ kind: 'work', [^}]*label: t\('c_me_workouts\.work_label'\), left: work\.value \};/);
    assert.match(page, /const work = computed\(\(\) => \(live\.value\?\.work \? restLeft\(live\.value\.work, now\.value, offset\.value\) : 0\)\);/);
    assert.match(page, /<p class="wm-clock-left">\{\{ formatLeft\(clock\.left\) \}\}<\/p>/);
    assert.match(page, /v-if="live\.rounds > 1 && !live\.plan_done"[^>]*>\{\{ t\('c_me_workouts\.round_of', \{ n: live\.round, of: live\.rounds \}\) \}\}/);
    // The one main action: start a timed step that waits; during the work it ends the step early.
    assert.match(page, /return \{ step: 'start', icon: 'play', label: t\('c_me_workouts\.start_step'/);
    assert.match(page, /if \(phase\.value === 'work'\) return \{ step: 'done', icon: 'check', label: t\('c_me_workouts\.done_early'\) \};/);
    // OK on the remote does what the main button says, so it starts the step.
    assert.match(page, /if \(s === 'done' && mainAct\.value && mainAct\.value\.step !== 'done'\) s = mainAct\.value\.step;/);
    // A timer that ran out is read from the node at once and again until the next state comes.
    assert.match(page, /if \(due && now\.value - askedAt >= 2000\) \{ askedAt = now\.value; load\(\)/);
    // Each change is said through the box voice first, in the language of the screens, from the catalogue.
    assert.match(page, /if \(cue && cuesOn\.value\) speak\(t\(`c_me_workouts\.\$\{cue\.key\}`, cue\.values\), \{ url: SPEAK_URL, lang: locale\.value \}\);/);
    assert.match(page, /<CheckboxField v-model="cuesOn">\{\{ t\('c_me_workouts\.speak_cues'\) \}\}<\/CheckboxField>/);
    for (const key of ['cue_done', 'cue_ready', 'cue_rest', 'cue_rest_then', 'cue_round_work', 'cue_work', 'day_rounds', 'day_rounds_hint', 'done_early', 'round_of', 'rounds_n', 'speak_cues', 'start_step', 'timed_hint', 'work', 'work_label']) {
        assert.ok(typeof en[key] === 'string' && en[key].length > 3, key);
    }
    // Every value a line names is given by cueFor.
    for (const form of en.cue_round_work.split(' | ')) assert.deepEqual(form.match(/\{\w+\}/g).sort(), ['{name}', '{n}', '{rounds}', '{round}']);
    assert.deepEqual(Object.keys(en), Object.keys(en).slice().sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b))), 'the keys are in byte order');
    // The program editor writes the rounds of a day.
    const editor = await readFile(new URL('../../resources/js/Pages/Personal/Workouts.vue', import.meta.url), 'utf8');
    assert.match(editor, /<Field :label="t\('c_me_workouts\.day_rounds'\)" :hint="t\('c_me_workouts\.day_rounds_hint'\)">/);
    assert.match(editor, /v-model="d\.rounds" type="number" min="1" max="20"/);
    assert.match(editor, /rounds: num\(d\.rounds\) \?\? 1/);
});

test('the list of the workout: done, now and coming up, with the sets of each exercise', () => {
    const plan = [{ exercise_id: 'a', name: 'Fly', sets: 2 }, { exercise_id: 'b', name: 'Curl', sets: 3 }, { exercise_id: null, name: 'Mine', sets: 1 }];
    const sets = [{ exercise_id: 'a', name: 'Fly', reps: 12, weight_kg: null }, { exercise_id: 'a', name: 'Fly', reps: 12, weight_kg: null }, { exercise_id: 'b', name: 'Curl', reps: 12, weight_kg: 10 }];
    const live = { plan, index: 1, rounds: 1, session: { sets } };
    assert.deepEqual(sessionList(live).map(e => [e.place, e.done.length]), [['done', 2], ['now', 1], ['next', 0]]);
    assert.deepEqual(sessionList({ ...live, index: 3, plan_done: true }).map(e => e.place), ['done', 'done', 'done']);
    // With rounds, an exercise is done after its last round.
    assert.deepEqual(sessionList({ ...live, index: 1, rounds: 2 }).map(e => e.place), ['next', 'now', 'next']);
    assert.deepEqual(sessionList({ ...live, index: 4, rounds: 2 }).map(e => e.place), ['done', 'now', 'next']);
    // A free workout lists what was done.
    assert.deepEqual(sessionList({ plan: [], current: { exercise_id: 'b', name: 'Curl' }, session: { sets } }).map(e => [e.name, e.place, e.done.length]), [['Fly', 'done', 2], ['Curl', 'now', 1]]);
    assert.deepEqual(groupSets(sets).map(g => g.n), [2, 1]);
});

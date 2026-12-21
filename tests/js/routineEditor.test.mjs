// node --test tests/js/routineEditor.test.mjs
//
// THE ROUTINE EDITOR PAGE (Pages/Personal/RoutineEditor.vue, W-0755). The chart of the page is
// read out of the page source and run here with the page's own code: a routine with two steps and
// one branch gives one box for each step, a "yes" line and a "no" line out of the branch, and each
// box takes the result of its own step of the last run. The server half of the same sentence is
// tests/Feature/WorkflowEditorTest.php.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const src = await readFile(new URL('../../resources/js/Pages/Personal/RoutineEditor.vue', import.meta.url), 'utf8');
const words = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));

/** The chart code of the page, from its size constants to the result words, run with stand-ins for the page state. */
function pageChart(steps, lastRunSteps, testSteps = null) {
    const from = src.indexOf('const W = 190');
    const to = src.indexOf('const outcomeWord');
    assert.ok(from > 0 && to > from, 'the chart code of the page is where this test reads it');
    const code = src.slice(from, to);
    for (const name of ['const waysOut', 'const chart = computed', 'const results = computed']) assert.ok(code.includes(name), name);
    const make = new Function('computed', 'draft', 'test', 'current', `${code}\nreturn { chart, results };`);
    const computed = f => ({ get value() { return f(); } });
    return make(computed, { value: { steps } }, { value: testSteps ? { steps: testSteps } : null }, { value: { last_run: lastRunSteps ? { steps: lastRunSteps } : null } });
}

// A routine with two steps and one branch, as the editor keeps it.
const STEPS = [
    { id: 'keep', kind: 'set', name: 'guests', value: 4 },
    { id: 'big', kind: 'condition', test: 'values.guests > 3', then: 'tell', else: 'end' },
    { id: 'tell', kind: 'say', text: 'Set the large table' },
];

test('the chart has one box for each step, each below the step that leads to it', () => {
    const { chart } = pageChart(STEPS, null);
    const boxes = chart.value.boxes;
    assert.deepEqual(boxes.map(b => b.s.id), ['keep', 'big', 'tell']);
    assert.ok(boxes[0].y < boxes[1].y && boxes[1].y < boxes[2].y);
    assert.ok(chart.value.endBox.y > boxes[2].y);
    assert.ok(chart.value.width > 0 && chart.value.height > chart.value.endBox.y);
});

test('the branch has a yes line and a no line, and each other step has one line', () => {
    const { chart } = pageChart(STEPS, null);
    const lines = chart.value.lines;
    assert.deepEqual(lines.map(l => `${l.key} ${l.label}`), ['keep-0 ', 'big-0 yes', 'big-1 no', 'tell-0 ']);
    // The two ways out of the branch leave the box at different places.
    const [yes, no] = lines.filter(l => l.label);
    assert.notEqual(yes.d.split(' ')[1], no.d.split(' ')[1]);
    for (const way of ['yes', 'no']) assert.equal(typeof words[`wfe_way_${way}`], 'string');
    assert.match(src, /t\(`c_personal\.wfe_way_\$\{l\.label\}`\)/);
});

test('each box takes the result of its own step of the last run', () => {
    const run = [{ step_id: 'keep', outcome: 'ran' }, { step_id: 'big', outcome: 'ran' }, { step_id: 'tell', outcome: 'ran', said: 'Set the large table.' }];
    const { results } = pageChart(STEPS, run);
    assert.deepEqual(Object.keys(results.value), ['keep', 'big', 'tell']);
    assert.equal(results.value.tell.said, 'Set the large table.');
    // The way not taken: its box has no result.
    const short = pageChart(STEPS, run.slice(0, 2)).results;
    assert.equal(short.value.tell, undefined);
    // With no run the boxes have no result.
    assert.deepEqual(pageChart(STEPS, null).results.value, {});
});

test('a test run shows its results in place of the last run', () => {
    const { results } = pageChart(STEPS, [{ step_id: 'keep', outcome: 'ran' }], [{ step_id: 'keep', outcome: 'dry' }, { step_id: 'big', outcome: 'ran' }]);
    assert.equal(results.value.keep.outcome, 'dry');
    assert.equal(results.value.big.outcome, 'ran');
});

test('the box shows the result as a word, and the word is read aloud with the box', () => {
    // The word on the box of the chart.
    assert.match(src, /<text v-if="results\[b\.s\.id\]"[^>]*class="wfe-box-result">\{\{ outcomeWord\(results\[b\.s\.id\]\.outcome\) \}\}<\/text>/);
    // The label of the box for a screen reader holds the same word, or says there is no result.
    assert.match(src, /result: results\[b\.s\.id\] \? outcomeWord\(results\[b\.s\.id\]\.outcome\) : t\('c_personal\.wfe_no_result'\)/);
    assert.match(src, /const outcomeWord = o => t\(`c_personal\.wfe_out_\$\{o\}`\)/);
    for (const key of ['wfe_no_result', 'wfe_box_label', 'wfe_showing_run']) assert.equal(typeof words[key], 'string', key);
    // Each result the page marks as good or bad has its word.
    const marked = [...src.matchAll(/const GOOD = \[([^\]]*)\], BAD = \[([^\]]*)\]/g)].flatMap(m => `${m[1]},${m[2]}`.split(',').map(x => x.trim().replace(/'/g, '')));
    assert.ok(marked.length >= 8);
    for (const o of [...marked, 'waiting', 'skipped', 'dry']) assert.equal(typeof words[`wfe_out_${o}`], 'string', o);
});

test('the page saves, runs and reads the run again through the routes of the editor', () => {
    assert.match(src, /csrfFetch\(`\/workspace\/routines\$\{path\}`/);
    const save = src.slice(src.indexOf('async function save()'), src.indexOf('async function save()') + 1200);
    assert.match(save, /'\/flow'|`\/flow\/\$\{/);
    assert.match(save, /'POST'/);
    assert.match(save, /'PUT'/);
    // The answer of a run holds the routine with its new last run. The page loads it, so the chart shows the new results.
    assert.match(src, /\/flow\/\$\{[^}]+\}\/run`, 'POST'\); if \(j\) \{ load\(j\.routine\)/);
    assert.match(src, /const load = routine => \{\s*current\.value = routine; test\.value = null;/);
    assert.match(src, /\/flow\/\$\{[^}]+\}\/dry`/);
});

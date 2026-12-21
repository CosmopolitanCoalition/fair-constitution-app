// node --test tests/js/flowFollow.test.mjs
//
// Lane F29-W1: one run, one position. The flow page follows a run that was moved somewhere else
// (by voice, or on another screen): flows/follow.js asks for the run, navigator.adopt takes it.
//   - a run moved elsewhere moves the page to its step, and the step's old words are cleared;
//   - an answer given elsewhere on the same step reaches the page and keeps the page's draft;
//   - the page's own move wins: no ask while it moves, and an older answer is dropped;
//   - a run finished elsewhere is finished on the page;
//   - a failed ask shows no error and the next ask works;
//   - the linter asks every own step of a flow_runs flow for its spoken form.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { createFollower } from '../../resources/js/flows/follow.js';
import { validate, SCREEN_DIRS } from '../../resources/js/flows/definition.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const DEF = json('resources/flows/add-task.json');
const IDS = DEF.steps.map((s) => s.id);
const run = (over = {}) => ({ id: 'r1', mode: 'practice', subject: '', pass: 1, at: IDS[0], answers: {}, acts: {}, finished: false, ...over });

/** A page: the navigator with a server whose run the test moves "elsewhere". */
function page(first = run()) {
    const server = { run: structuredClone(first), asks: 0, fail: false, hold: null };
    const api = {
        async state() {
            server.asks += 1;
            if (server.fail) throw new Error('offline');
            const answer = structuredClone(server.run);
            if (server.hold) await server.hold;
            return answer;
        },
        async answer(step, values) {
            server.run = { ...server.run, answers: { ...server.run.answers, [step]: values } };
            if (server.slow) await server.slow;
            return structuredClone(server.run);
        },
        async read() { return { words: 'words' }; },
    };
    const nav = createNavigator({ definition: DEF, run: structuredClone(first), api });
    const moved = [];
    const follower = createFollower({ nav, api, onMoved: (m) => moved.push(m) });
    return { server, api, nav, follower, moved };
}

test('the page follows a run moved elsewhere', async () => {
    const p = page();
    assert.equal(await p.follower.tick(), false, 'nothing moved: nothing changes');
    assert.equal(p.moved.length, 0);

    p.nav.state.words = 'old words';
    p.nav.state.lastAct = { status: 'accepted' };
    p.server.run = { ...p.server.run, at: IDS[2], answers: { [IDS[1]]: { title: 'Buy milk' } } };
    assert.equal(await p.follower.tick(), true);
    assert.equal(p.nav.state.at, IDS[2], 'the page is on the step the run is on');
    assert.deepEqual(p.nav.state.run.answers[IDS[1]], { title: 'Buy milk' }, 'the answers given elsewhere are on the page');
    assert.equal(p.nav.state.words, null, 'the words of the old step are cleared');
    assert.equal(p.nav.state.lastAct, null);
    assert.deepEqual(p.moved.map((m) => [m.from, m.to, m.finished]), [[IDS[0], IDS[2], false]]);
    assert.equal(await p.follower.tick(), false, 'the same run again changes nothing');
});

test('an answer given elsewhere on the same step keeps the draft of the page', async () => {
    const p = page(run({ at: IDS[1] }));
    p.nav.setDraft({ title: 'half typed' });
    p.server.run = { ...p.server.run, answers: { [IDS[0]]: { value: 'x' } } };
    assert.equal(await p.follower.tick(), true);
    assert.equal(p.nav.state.at, IDS[1]);
    assert.deepEqual(p.nav.state.draft, { title: 'half typed' });
    // A new pass (start again elsewhere) drops the draft.
    p.server.run = { ...p.server.run, pass: 2, answers: {} };
    assert.equal(await p.follower.tick(), true);
    assert.equal(p.nav.state.draft, null);
});

test("the page's own move wins over an older answer", async () => {
    const p = page();
    // While the page moves, nothing is asked.
    let let_go;
    p.server.slow = new Promise((r) => { let_go = r; });
    const moving = p.nav.answer({ value: 'first' });
    await Promise.resolve();
    assert.equal(p.nav.state.busy, true);
    const before = p.server.asks;
    assert.equal(await p.follower.tick(), false);
    assert.equal(p.server.asks, before, 'no ask while the page moves');
    let_go();
    p.server.slow = null;
    assert.ok(await moving);

    // An ask that started before the page's move comes back after it: it is dropped.
    let answer_now;
    p.server.hold = new Promise((r) => { answer_now = r; });
    const asked = p.follower.tick(); // holds the run as it was before the next answer
    await Promise.resolve();
    await p.nav.answer({ value: 'second' });
    answer_now();
    assert.equal(await asked, false, 'the older answer is dropped');
    assert.deepEqual(p.nav.state.run.answers[IDS[0]], { value: 'second' }, "the page's own answer stands");
    assert.equal(p.moved.length, 0);
});

test('a run finished elsewhere is finished on the page; a failed ask shows no error', async () => {
    const p = page();
    p.server.fail = true;
    assert.equal(await p.follower.tick(), false);
    assert.equal(p.nav.state.error, '', 'a failed ask is silent');
    p.server.fail = false;
    p.server.run = { ...p.server.run, at: IDS[IDS.length - 1], finished: true };
    assert.equal(await p.follower.tick(), true);
    assert.equal(p.nav.state.finished, true);
    assert.equal(p.moved[0].finished, true);
});

test('the follower asks at its pace, not while the page is hidden, and stops', async () => {
    const p = page();
    const planned = [];
    let shown = true;
    const timers = { setTimeout: (fn, ms) => { planned.push({ fn, ms }); return planned.length; }, clearTimeout: (id) => { planned[id - 1].cleared = true; } };
    const f = createFollower({ nav: p.nav, api: p.api, everyMs: 2500, visible: () => shown, timers });
    f.start();
    f.start();
    assert.equal(planned.length, 1, 'one pause at a time');
    assert.equal(planned[0].ms, 2500);
    await planned[0].fn();
    assert.equal(p.server.asks, 1);
    assert.equal(planned.length, 2, 'the next ask is planned after the answer');
    shown = false;
    await planned[1].fn();
    assert.equal(p.server.asks, 1, 'a hidden page does not ask');
    f.stop();
    assert.equal(planned[2].cleared, true);
    assert.equal(planned.length, 3);
});

test('the flow page starts the follower and stops it', () => {
    const src = read('resources/js/Pages/Flows/Run.vue');
    assert.match(src, /createFollower\(\{/);
    assert.match(src, /follower\.start\(\)/);
    assert.match(src, /follower\.stop\(\)/);
});

test('the linter: an own step of a flow page flow names its spoken form', () => {
    const base = json('resources/flows/ranked-ballot.json');
    const catalogue = json('resources/js/i18n/locales/en/' + base.catalogue + '.json');
    const dir = SCREEN_DIRS[base.screens];
    const screens = new Set(readdirSync(new URL('../../' + dir + '/', import.meta.url)).filter((f) => f.endsWith('.vue')).map((f) => f.replace(/\.vue$/, '')));
    const spoken = new Set([...read('app/Services/Flows/Spoken/SpokenScreens.php').matchAll(/^\s+'([a-z]+-[a-z-]+)' => /gm)].map((m) => m[1]));
    assert.ok(spoken.has('ballot-rank') && spoken.has('board-rank'), [...spoken].join(', '));
    const env = { catalogue, screens, file: 'ranked-ballot.json', forms: null, services: null, spoken };
    const broken = (mutate) => {
        const d = structuredClone(base);
        mutate(d);
        return validate(d, env).join('\n');
    };
    const own = base.steps.findIndex((s) => s.kind === 'own');
    const info = base.steps.findIndex((s) => s.kind === 'info');
    assert.equal(broken(() => {}), '');
    assert.match(broken((d) => { delete d.steps[own].spoken; }), /an own step names its spoken form/);
    assert.match(broken((d) => { d.steps[own].spoken = 'no-such-contract'; }), /is not a spoken contract/);
    assert.equal(broken((d) => { d.steps[own].spoken = 'screen'; }), '', 'a step may need a screen');
    assert.match(broken((d) => { d.steps[info].spoken = 'screen'; }), /spoken is for an own step/);
    assert.match(broken((d) => { d.spoken_names = ['Vote!']; }), /spoken_names is a list of short names/);
    assert.equal(broken((d) => { d.spoken_names = ['vote', 'ranked ballot']; }), '');
    // Every own step of every flow page flow in the repository is marked.
    for (const file of readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'))) {
        const def = json('resources/flows/' + file);
        // An overlay step is never a position (the opening tap): it has no spoken form.
        for (const s of def.steps.filter((x) => x.kind === 'own' && !x.overlay)) assert.ok(s.spoken === 'screen' || spoken.has(s.spoken), file + ' ' + s.id);
    }
});

/* Work rows W-0889, W-0890, W-0891: a live step. The answer of the poll carries the stamp of the event the
 * step reads (App\Services\Flows\FlowLive). A changed stamp on the same step is adopted, so the screen reads again. */
test('a changed live stamp on the same step is adopted, and the same stamp changes nothing', async () => {
    const p = page(run({ mode: 'real', live: 'aaaa000011112222' }));
    assert.equal(await p.follower.tick(), false, 'the same stamp: nothing changes');
    p.server.run = { ...p.server.run, live: 'bbbb000011112222' };
    assert.equal(await p.follower.tick(), true, 'the event changed: the page takes the run');
    assert.equal(p.nav.state.at, IDS[0], 'the same step');
    assert.equal(p.nav.state.run.live, 'bbbb000011112222');
    assert.equal(p.moved.length, 1, 'the page is told: it draws the step again');
    assert.equal(await p.follower.tick(), false, 'one change, one adoption');
    // An answer of the page's own write on the same step carries no stamp: the held stamp stays, and the next poll changes nothing.
    await p.nav.answer({ title: 'x' });
    assert.equal(p.nav.state.run.live, 'bbbb000011112222');
    assert.equal(await p.follower.tick(), false);
    // The event moves the run to another step (a member is recognized): the page follows.
    p.server.run = { ...p.server.run, at: IDS[2], live: 'cccc000011112222' };
    assert.equal(await p.follower.tick(), true);
    assert.equal(p.nav.state.at, IDS[2]);
    // The flow page draws a live step again when its stamp changes.
    const vue = read('resources/js/Pages/Flows/Run.vue');
    assert.match(vue, /state\.at \+ \(state\.run\?\.live \? ':' \+ state\.run\.live : ''\)/);
});

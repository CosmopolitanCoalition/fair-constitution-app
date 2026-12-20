// node --experimental-vm-modules --test tests/js/contentBoardDevices.test.mjs
//
// W-0639 (wave T, lane media): the content board on a phone, a desktop and a TV.
//
// The board page is mounted with no browser. Each project is a card in the column of its stage
// (recording, cut, captions, translated, published), and a card with a job shows the job in
// progress: its state, its steps and the time left. The page draws one template for every screen:
// the device mode changes only the style rules (one column on a phone, wide columns and a strong
// focus mark on a TV), and every card is a link, so the arrow keys of a TV remote reach it. The
// device analyzer finds no fault on the page.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { analyze } from './lib/civicDevices.mjs';
import { mountCivic } from './lib/civicMount.mjs';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { mwkDuration } = await import('../../resources/js/lib/mediaWorker.js');
const { detectDeviceMode, screenClassOf } = await import('../../resources/js/lib/deviceMode.js');
const { CBD_STAGES } = await import('../../resources/js/lib/contentBoard.js');

const PAGE = 'resources/js/Pages/Personal/ContentBoard.vue';
const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

/* MePage draws its slots; the parts the board does not need to show are left out. */
const slots = { setup: (_, { slots: s }) => () => h('main', {}, [s.intro?.(), s.actions?.(), s.tabs?.(), s.default?.()]) };
const nothing = { render: () => null };
const STUBS = {
    '@/Components/Me/MePage.vue': { default: slots },
    '@/Components/Ui/Field.vue': { default: nothing },
    '@/Components/Frame/EmptyState.vue': { default: nothing },
    '@/composables/useChangeFeed.js': { useChangeFeed: () => {} },
    '@/lib/mediaWorker': { mwkDuration },
};

const job = (state, done, total, left) => ({ state, label: 'Master', progress: { steps_done: done, steps_total: total, elapsed_seconds: 30, left_seconds: left } });
const BOARD = {
    owner: 'me', owner_kind: 'person', ready: true, can_manage: true, stages: CBD_STAGES,
    columns: [
        { stage: 'recording', cards: [{ id: 'p-rec', name: 'Spring talk', items: 1, job: job('running', 2, 5, 90) }] },
        { stage: 'cut', cards: [{ id: 'p-cut', name: 'Bread film', items: 3, job: job('queued', 0, 4, null) }] },
        { stage: 'captions', cards: [{ id: 'p-cap', name: 'Market day', items: 4, job: null }] },
        { stage: 'translated', cards: [{ id: 'p-tr', name: 'Choir night', items: 5, job: job('failed', 1, 3, null) }] },
        { stage: 'published', cards: [{ id: 'p-pub', name: 'Harvest', items: 6, job: null }] },
    ],
};

/* The screens of the done-when: [name, facts about the screen, the device mode, the screen class]. */
const SCREENS = [
    ['phone', { width: 390, coarse: true, fine: false }, 'phone', 'touch'],
    ['desktop', { width: 1440, coarse: false, fine: true }, 'desktop', 'monitor'],
    ['tv', { width: 1920, coarse: false, fine: false, agent: 'Mozilla/5.0 (SMART-TV; Linux; Tizen 6.0)' }, 'tv', 'tv'],
];

test('each project shows its stage and its job in progress', async () => {
    const page = await mountCivic(PAGE, { board: BOARD, owners: [{ owner: 'me' }] }, { stubs: STUBS, url: '/workspace/content/board' });
    assert.deepEqual(page.m.errors || [], []);
    const columns = page.m.find((n) => n.tag === 'section' && String(n.props['aria-labelledby'] || '').startsWith('cbd-col-'));
    assert.deepEqual(columns.map((c) => c.props['aria-labelledby'].slice('cbd-col-'.length)), CBD_STAGES, 'one column per stage, in order');
    const textOf = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textOf).join(' ')).replace(/\s+/g, ' ');
    const inColumn = (stage) => textOf(columns[CBD_STAGES.indexOf(stage)]);
    assert.match(inColumn('recording'), /Spring talk/);
    assert.match(inColumn('cut'), /Bread film/);
    assert.match(inColumn('captions'), /Market day/);
    assert.match(inColumn('translated'), /Choir night/);
    assert.match(inColumn('published'), /Harvest/);
    // The job in progress: its state, its steps and the time left.
    assert.match(inColumn('recording'), /Running/);
    assert.match(inColumn('recording'), /Step 2 of 5/);
    assert.match(inColumn('recording'), /about .+ left/);
    // A queued job has no measured step yet; a failed job shows that it failed, not a step count.
    assert.match(inColumn('cut'), /Step 0 of 4/);
    assert.match(inColumn('cut'), /time left is known after the first step/);
    assert.doesNotMatch(inColumn('translated'), /Step 1 of 3/);
    // Every card is a link to its project: a tap, a click and the arrow keys of a TV remote reach it.
    const cards = page.m.find((n) => n.tag === 'a' && /^\/workspace\/content\/p-/.test(String(n.props.href || '')));
    assert.deepEqual(cards.map((a) => a.props.href).sort(), ['p-cap', 'p-cut', 'p-pub', 'p-rec', 'p-tr'].map((id) => `/workspace/content/${id}`));
    assert.deepEqual(page.unnamed(), [], 'every control has a name a screen reader and the assistant can say');
    assert.deepEqual(page.pointerOnly(), [], 'nothing needs a pointer');
    page.m.unmount();
});

test('a phone, a desktop and a TV each get their mode, and the board draws the same cards on each', async () => {
    const src = read(PAGE);
    const script = src.slice(src.indexOf('<script'), src.indexOf('</script>'));
    assert.doesNotMatch(script, /useDeviceMode|innerWidth|matchMedia/, 'the board draws one template; only the style rules follow the screen');
    for (const [name, facts, mode, cls] of SCREENS) {
        assert.equal(detectDeviceMode(facts), mode, `${name} is detected as ${mode}`);
        assert.equal(screenClassOf(mode), cls, `${name} is a ${cls} screen`);
    }
    // The style rules: one column on a phone, wide columns and a strong focus mark on a TV.
    const style = src.slice(src.indexOf('<style'));
    assert.match(style, /@media \(max-width: 40rem\) \{ \.cbd-board \{ grid-template-columns: minmax\(0, 1fr\); \} \}/);
    assert.match(style, /\[data-screen="tv"\] \.cbd-board \{[^}]*grid-template-columns/);
    assert.match(style, /\[data-screen="tv"\] \.cbd-card:focus-visible \{[^}]*outline-width/);
    // The TV focus engine reaches a link.
    assert.match(read('resources/js/lib/tvInput.js'), /const FOCUSABLE = 'a\[href\]/);
});

test('the device analyzer finds no fault on the board for touch, mouse, keys, TV remote or a screen reader', () => {
    const result = analyze(null, 'me');
    assert.ok(result.files.includes(PAGE), 'the board is one of the pages of the Me space');
    assert.deepEqual(result.faults.filter((f) => f.file === PAGE), []);
});

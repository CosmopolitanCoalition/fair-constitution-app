// node --experimental-vm-modules --test tests/js/spacesDevices.test.mjs
//
// Lane F29-W3: the Me, Household, Organizations and Box pages on every screen and every input.
//
// The Community lane (F29-W2, tests/js/civicDevices.test.mjs) proved the Community pages. This file
// takes the same analyzer (tests/js/lib/civicDevices.mjs) over the other four spaces. A space is data
// there (SPACE_DEFS: its page files, the components it leaves out, its sheets). The parts:
//
//   1. the three fault classes this lane added: drag only, hover hint, dense form;
//   2. every space: one ceiling for each fault class (THE CEILINGS ONLY GO DOWN);
//   3. the shared parts the fixes stand on: the device sheet over every space, the one hint
//      (Ui/Hint.vue), the narrow form of a plain table (v-stack-table), the focus trap of a layer;
//   4. the car class on Today, Tasks, Calendar and Messages: few controls, no typing, no video, "Say it";
//   5. Calendar and Tasks: add, change, move, complete and delete with buttons and fields only, every
//      control named, the row editor closed by Escape (Back on a TV remote).
//
// Run `node tests/js/lib/civicDevices.mjs all` to print every fault of every space with its file and line,
// and `node tests/js/lib/civicDevices.mjs --counts` for the table of counts.
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { ref } from 'vue';
import { analyze, analyzeSource, CAR_PAGES, carCheck, cssRules, FAULT_CLASSES, SPACE_DEFS, SPACE_NAMES, spacePages } from './lib/civicDevices.mjs';
import { mountCivic } from './lib/civicMount.mjs';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { columnNames, stackTable } = await import('../../resources/js/lib/stackTable.js');
const { trapFocus } = await import('../../resources/js/lib/focusTrap.js');
const { eventDraft, eventPatch, shiftDraft, taskDraft, taskPatch } = await import('../../resources/js/lib/rowEdit.js');

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

/* The ceilings, per space and per class. Every count is zero after this lane: nothing is left that the
   analyzer can see. What it cannot see is in the list at the end of this file. */
const ZERO = Object.fromEntries(FAULT_CLASSES.map((c) => [c, 0]));
const CEILING = { me: { ...ZERO }, household: { ...ZERO }, organizations: { ...ZERO }, box: { ...ZERO } };

/* ------------------------------------------------------------ 1. the three new classes */

const fixture = (template, style = '', script = 'const x = 1;') => `<script setup>\n${script}\n</script>\n<template>\n<div>${template}</div>\n</template>\n<style scoped>\n${style}\n</style>\n`;
const kinds = (template, style, script) => analyzeSource(fixture(template, style, script)).map((f) => f.cls + '/' + f.kind);
const fields = (n) => Array.from({ length: n }, (_, i) => `<label>F${i}<input type="text" /></label>`).join('');

test('the analyzer finds a drag with no button, a hint only a mouse sees and a long form in one part', () => {
    const cases = [
        ['<li draggable="true" @dragstart="grab">row</li>', '', 'drag_only/drag_no_button'],
        ['<div class="scrub" @pointerdown="grab">bar</div>', '', 'drag_only/pointer_drag', 'function grab() { window.onpointermove = () => {}; }'],
        ['<span class="markx" title="What this mark means">M</span>', '', 'hover_hint/title_only_hint'],
        ['<span title="What this mark means">M<span class="visually-hidden">What this mark means</span></span>', '', 'hover_hint/hint_hidden_copy'],
        ['<button class="btn" aria-label="Next" title="Next"><Icon name="next" /></button>', '', 'hover_hint/icon_title_only'],
        [`<form>${fields(9)}</form>`, '', 'dense_form/ungrouped_fields'],
        [fields(9), '', 'dense_form/ungrouped_page_fields'],
    ];
    for (const [template, style, want, script] of cases) assert.ok(kinds(template, style, script).includes(want), `${want} is found in: ${template}`);
});

test('the analyzer passes the right form of each of them', () => {
    const clean = [
        ['<li draggable="true" @dragstart="grab"><button class="btn" @click="moveUp">Up</button>row</li>', ''],
        ['<Hint text="What this mark means"><span class="markx">M</span></Hint>', ''],
        ['<button class="btn" aria-label="Next" title="Next"><Icon name="next" /><span>Next</span></button>', ''],
        [`<form><fieldset><legend>A</legend>${fields(5)}</fieldset><fieldset><legend>B</legend>${fields(5)}</fieldset></form>`, ''],
        [`<form>${fields(4)}<template v-if="more">${fields(6)}</template></form>`, ''],
    ];
    for (const [template, style] of clean) assert.deepEqual(kinds(template, style), [], `no fault in: ${template}`);
});

/* ------------------------------------------------------------ 2. the four spaces */

test('each space names real pages, and the Personal pages are each in one space', () => {
    for (const space of SPACE_NAMES) {
        for (const page of spacePages(space)) assert.ok(existsSync(new URL('../../' + page, import.meta.url)), `${space}: ${page} exists`);
    }
    // Every page of Pages/Personal is in Me, Household or This box, once; a new page must be put in one.
    const listed = new Map();
    for (const space of ['me', 'household', 'box']) for (const p of spacePages(space)) if (p.includes('/Pages/Personal/')) listed.set(p, [...(listed.get(p) || []), space]);
    const personal = readdirSync(new URL('../../resources/js/Pages/Personal/', import.meta.url)).filter((f) => f.endsWith('.vue')).map((f) => 'resources/js/Pages/Personal/' + f);
    for (const p of personal) assert.equal((listed.get(p) || []).length, 1, `${p} is in exactly one space (it is in: ${(listed.get(p) || []).join(', ') || 'none'})`);
    // The pages of the flow space (tests/js/flowDevices.test.mjs) and of the map are in no list of these four.
    for (const space of SPACE_NAMES.filter((s) => s !== 'flows')) {
        for (const p of spacePages(space)) assert.doesNotMatch(p, /\/Pages\/(Flows|FirstStart|Learn)\/|Districts\.vue$|Step2_MapData|Step3_Districts|Coverage/, p);
    }
});

const results = Object.fromEntries(['me', 'household', 'organizations', 'box'].map((s) => [s, analyze(null, s)]));

test('the analyzer reads the pages of the four spaces and the components they use', () => {
    const want = { me: [70, 110], household: [18, 40], organizations: [12, 20], box: [60, 110] };
    for (const [space, [pages, files]] of Object.entries(want)) {
        assert.ok(results[space].pages.length >= pages, `${space}: pages read ${results[space].pages.length}`);
        assert.ok(results[space].files.length >= files, `${space}: files read ${results[space].files.length}`);
    }
    for (const must of ['Pages/Personal/Calendar.vue', 'Pages/Personal/Tasks.vue', 'Pages/Personal/Messages.vue', 'Pages/Personal/Home.vue', 'Components/Me/MePage.vue']) {
        assert.ok(results.me.files.some((f) => f.endsWith(must)), `${must} is read`);
    }
    assert.ok(results.household.files.some((f) => f.endsWith('Components/Display/OnScreenKeyboard.vue')), 'the on-screen keyboard of a display is read');
    assert.ok(results.box.files.some((f) => f.endsWith('Pages/Node/Health.vue')));
});

for (const space of Object.keys(CEILING)) {
    for (const cls of FAULT_CLASSES) {
        test(`ceiling: ${space} ${cls} is at most ${CEILING[space][cls]}`, () => {
            const list = results[space].faults.filter((f) => f.cls === cls);
            assert.ok(list.length <= CEILING[space][cls],
                `${space} ${cls}: ${list.length} faults, the ceiling is ${CEILING[space][cls]}. Fix the page; the ceiling only goes down.\n`
                + list.map((f) => `  ${f.kind}  ${f.file}:${f.line}  ${f.what}`).join('\n'));
            assert.equal(list.length, CEILING[space][cls], `${space} ${cls} fell to ${list.length}: lower its ceiling in this file`);
        });
    }
}

test('every field of the four spaces has a name', () => {
    for (const space of Object.keys(CEILING)) assert.equal(results[space].fields.none ?? 0, 0, space);
});

/* ------------------------------------------------------------ 3. the shared parts */

test('the device sheet covers the main part of every space, and leaves the map and the flows alone', () => {
    const css = read('resources/css/cga/civic-devices.css');
    const target = cssRules(css).filter((r) => /min-block-size: var\(--frame-target/.test(r.body) && /:is\(button/.test(r.selector));
    assert.ok(target.length >= 1);
    for (const r of target) {
        assert.match(r.selector, /\.app-shell:not\(\.app-shell--flush\) \.main-content/, 'every space of the frame');
        assert.doesNotMatch(r.selector, /app-shell--sp-/, 'no list of spaces: a new space is covered too');
    }
    for (const space of SPACE_NAMES) assert.ok(SPACE_DEFS[space].sheets.includes('civic-devices'), `${space} reads the device sheet`);
    // A player has the target size; a check box beside a link is its own target.
    assert.match(css, /:is\(video, audio\)\[controls\] \{\s*min-block-size: var\(--frame-target, 3rem\)/);
    assert.match(css, /input\.check-target \{/);
});

test('the one hint: shown on hover, on focus and on a tap, closed by Escape, read as a description', async () => {
    const page = await mountCivic('resources/js/Components/Ui/Hint.vue', { text: 'Votes after the transfer', label: 'Votes' });
    assert.equal(page.m.errors.length, 0);
    const button = page.m.find((n) => n.tag === 'button')[0];
    const tip = page.m.find((n) => n.props.role === 'tooltip')[0];
    assert.equal(button.props['aria-label'], 'Votes');
    assert.equal(button.props['aria-describedby'], tip.props.id, 'a screen reader reads the hint as the description of the button');
    assert.equal(button.props.type, 'button');
    const open = () => /is-open/.test(String(page.m.find((n) => n.props.role === 'tooltip')[0].props.class));
    assert.equal(open(), false);
    await page.press(button); // a tap
    assert.equal(open(), true);
    await page.press(button);
    assert.equal(open(), false);
    const wrap = page.m.find((n) => /\bhint\b/.test(String(n.props.class)))[0];
    wrap.props.onFocusin(); await page.settle(); // the focus of keys and of a remote
    assert.equal(open(), true);
    wrap.props.onKeydown({ key: 'Escape', stopPropagation() {}, preventDefault() {} }); await page.settle();
    assert.equal(open(), false, 'Escape (Back on a remote) closes it');
    wrap.props.onMouseenter(); await page.settle();
    assert.equal(open(), true, 'a mouse still sees it on hover');
    assert.deepEqual(page.pointerOnly(), []);
    const css = read('resources/css/cga/civic-devices.css');
    assert.match(css, /\.hint-tip\.is-open \{ display: block; \}/);
    assert.match(css, /:is\(\[data-screen="touch"\], \[data-screen="tv"\]\) \.hint-btn \{ inline-size: var\(--frame-target, 3rem\)/);
    // The hints the Community lane left now use it.
    for (const f of ['resources/js/Components/Electoral/StvBar.vue', 'resources/js/Components/Ui/Avatar.vue']) assert.match(read(f), /<Hint /, f);
});

test('v-stack-table: a plain table gets the stacked class and the column name on each cell', () => {
    const cell = (text, span = 1) => {
        const attrs = {};
        return { textContent: text, colSpan: span, getAttribute: (k) => attrs[k] ?? null, setAttribute: (k, v) => { attrs[k] = v; }, attrs };
    };
    const head = [cell('Day'), cell('Requests'), cell('Stopped')];
    const rows = [[cell('Mon'), cell('3'), cell('no')], [cell('Tue'), cell('all', 2)]];
    const classes = new Set();
    const table = { classList: { add: (c) => classes.add(c) }, tHead: { rows: [{ cells: head }] }, tBodies: [{ rows: rows.map((cells) => ({ cells })) }] };
    assert.deepEqual(columnNames(table), ['Day', 'Requests', 'Stopped']);
    stackTable(table);
    assert.ok(classes.has('table--stack'));
    assert.deepEqual(rows[0].map((c) => c.attrs['data-label']), ['Day', 'Requests', 'Stopped']);
    assert.deepEqual(rows[1].map((c) => c.attrs['data-label']), ['Day', 'Requests'], 'a cell that spans two columns takes the name of its first column');
});

test('the focus trap: Tab after the last control goes to the first, Shift+Tab before the first to the last', () => {
    const made = (name) => ({ name, focused: false, closest: () => null, focus() { this.focused = true; } });
    const a = made('a'), b = made('b');
    const doc = { activeElement: b };
    const box = { ownerDocument: doc, querySelectorAll: () => [a, b] };
    let prevented = false;
    assert.equal(trapFocus({ key: 'Tab', shiftKey: false, preventDefault: () => { prevented = true; } }, box), true);
    assert.ok(a.focused && prevented);
    doc.activeElement = a;
    assert.equal(trapFocus({ key: 'Tab', shiftKey: true, preventDefault() {} }, box), true);
    assert.ok(b.focused);
    assert.equal(trapFocus({ key: 'ArrowDown', preventDefault() {} }, box), false, 'the arrows are the remote engine\'s');
});

/* ------------------------------------------------------------ 4. the car */

test('car: Today, Tasks, Calendar and Messages show few controls, ask for no typing, play no video, offer "Say it"', () => {
    const most = { Home: 9, Tasks: 3, Calendar: 3, Messages: 11 };
    for (const page of CAR_PAGES) {
        const c = carCheck(page);
        const name = page.split('/').pop().replace('.vue', '');
        assert.ok(c.sayIt, `${name}: "Say it" is offered`);
        assert.deepEqual(c.typing, [], `${name}: no text field outside a .car-hide part`);
        assert.deepEqual(c.video, [], `${name}: no video`);
        assert.ok(c.controls <= most[name], `${name}: ${c.controls} controls in a car, at most ${most[name]} (a control in a list counts once)`);
    }
    const css = read('resources/css/cga/civic-devices.css');
    assert.match(css, /\[data-device="car"\] \{ --frame-target: var\(--target-min, 4\.5rem\); \}/, 'the car target is the car size of device-modes.css');
    assert.match(css, /\[data-device="car"\] \.car-hide \{ display: none !important; \}/);
    assert.match(css, /html:not\(\[data-device="car"\]\) \.car-only \{ display: none !important; \}/);
    assert.match(css, /\[data-device="car"\] :is\(\.civ-page, \.app-shell \.main-content\) video \{ display: none !important; \}/);
    assert.match(read('resources/css/cga/device-modes.css'), /\[data-device="car"\] \{\s*--target-min: 4\.5rem;/);
    // A car shows one day of the calendar.
    assert.match(read('resources/js/Pages/Personal/Calendar.vue'), /const view = ref\(mode\.value === 'car' \? 'day' : 'week'\);/);
});

test('car: "Say it" starts the voice button of the frame, and shows in a car only', async () => {
    let pressed = 0;
    const voice = { click: () => { pressed++; } };
    const car = await mountCivic('resources/js/Components/Ui/CarSayIt.vue', { example: 'add a task: buy milk' }, {
        stubs: { '@/lib/deviceMode.js': { useDeviceMode: () => ({ mode: ref('car') }) } },
        globals: { document: { querySelector: (sel) => (sel === '.shell-menu-voice' ? voice : null) } },
    });
    assert.equal(car.m.errors.length, 0);
    assert.match(car.m.text(), /Say it/);
    assert.match(car.m.text(), /add a task: buy milk/);
    await car.press('Say it');
    assert.equal(pressed, 1, 'the frame\'s own voice entry, no new voice path');
    const desk = await mountCivic('resources/js/Components/Ui/CarSayIt.vue', {}, { stubs: { '@/lib/deviceMode.js': { useDeviceMode: () => ({ mode: ref('desktop') }) } } });
    assert.equal(desk.controls().length, 0);
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /class="shell-menu-item shell-menu-voice"/, 'the frame still draws the voice button "Say it" presses');
});

/* ------------------------------------------------------------ 5. Calendar and Tasks */

test('the row editor helpers: a move keeps the length, a save sends the same shape as before', () => {
    const d = eventDraft({ title: 'Dentist', location: 'Main St', starts_at: '2026-12-19T14:00:00', ends_at: '2026-12-19T15:30:00' });
    const later = shiftDraft(d, 60), earlier = shiftDraft(d, -1440);
    const len = (x) => new Date(eventPatch(x).ends_at) - new Date(eventPatch(x).starts_at);
    assert.equal(len(later), len(d));
    assert.equal(len(earlier), len(d));
    assert.equal(new Date(eventPatch(later).starts_at) - new Date(eventPatch(d).starts_at), 3600000);
    assert.deepEqual(Object.keys(eventPatch(d)).sort(), ['ends_at', 'location', 'starts_at', 'title']);
    const t = taskDraft({ title: 'Milk', priority: 2, due_at: null, project_id: 'p1' });
    assert.deepEqual(taskPatch(t), { title: 'Milk', priority: 2, due_at: null, project_id: 'p1' });
});

function fakeApi(state) {
    const calls = [];
    const wapi = async (path, method = 'GET', data = null) => {
        calls.push({ path, method, data });
        if (method !== 'GET') return { data: {} };
        if (path.startsWith('/tasks')) return { data: state.tasks };
        if (path.startsWith('/projects')) return { data: state.projects || [] };
        if (path.startsWith('/events')) return { data: state.events || [] };
        if (path.startsWith('/availability')) return { data: [] };
        if (path.startsWith('/calendars')) return { data: [] };
        return { data: [] };
    };
    return { calls, wapi };
}
const nothing = { default: { render: () => null } };
const pageStubs = (wapi) => ({
    '@/lib/workspaceApi': { wapi, parseTs: (v) => new Date(v), isoDate: (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`, weekStart: (d) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x; } },
    '@/lib/spokenAct': { useSpoken: () => {} },
    '@/lib/deviceMode': { useDeviceMode: () => ({ mode: ref('desktop') }) },
    '@/lib/deviceMode.js': { useDeviceMode: () => ({ mode: ref('desktop') }) },
    '@/composables/useChangeFeed.js': { useChangeFeed: () => {} },
    '@/composables/useAccountNames.js': { useAccountNames: () => ({ accountName: String }) },
    '@/lib/orgAssetOwners.js': { useOrgOwners: () => ({ name: () => '' }) },
    '@/composables/useAssistant.js': { assistantItem: () => '' },
    '@/Components/Sharing/WhoCanSee.vue': nothing,
    '@/Components/Sharing/LinkedShares.vue': nothing,
    '@/Components/Labels/LabelFilter.vue': nothing,
    '@/Components/Labels/ItemLabels.vue': nothing,
    '@/Components/Me/MePage.vue': { default: { setup: (_, { slots }) => () => [slots.actions?.(), slots.tabs?.(), slots.default?.()] } },
});
const doc = { querySelector: () => null };
const names = (page) => page.controls().filter((c) => !c.disabled).map((c) => c.name);
/* "Save the change" is the submit button of the row editor: OK on it submits the form. */
async function save(page, id) {
    assert.ok(names(page).includes('Save the change'));
    const form = page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === id)[0];
    await form.props.onSubmit({ preventDefault() {} });
    await page.settle();
}

test('tasks: add, change, move to another list, complete and remove, with buttons and fields only', async () => {
    const state = { tasks: [{ id: 't1', title: 'Buy milk', status: 'open', priority: 3, due_at: null, project_id: null, user_id: 'u1' }], projects: [{ id: 'p1', name: 'House', user_id: 'u1' }] };
    const { calls, wapi } = fakeApi(state);
    const page = await mountCivic('resources/js/Pages/Personal/Tasks.vue', {}, { stubs: pageStubs(wapi), page: { auth: { user: { id: 'u1' } } }, globals: { document: doc, URLSearchParams } });
    assert.equal(page.m.errors.length, 0, String(page.m.errors[0]?.stack));
    assert.deepEqual(page.unnamed(), []);
    assert.deepEqual(page.pointerOnly(), [], 'nothing needs a hover, a drag or a double click');
    // Change and remove name the task, so a screen reader and the spoken assistant tell the rows apart.
    assert.ok(names(page).includes('Change or move Buy milk') && names(page).includes('Remove Buy milk'));

    await page.press('Change or move Buy milk');
    const form = page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 't1')[0];
    assert.ok(form, 'the row editor opens in the row');
    assert.ok('data-tv-layer' in form.props, 'the arrows of a remote stay in the editor');
    for (const c of page.controls()) assert.notEqual(String(c.node.props.tabindex), '-1', `${c.name} is in the focus order`);
    // Move to another list, then save: one PATCH with the same fields the add form sends.
    const list = page.m.find((n) => n.tag === 'select' && page.controls().find((c) => c.node === n)?.name === 'List (move the task)')[0];
    assert.ok(list, 'the list is a choice, not a drag');
    await save(page, 't1');
    const patch = calls.find((c) => c.method === 'PATCH');
    assert.equal(patch.path, '/tasks/t1');
    assert.deepEqual(Object.keys(patch.data).sort(), ['due_at', 'priority', 'project_id', 'title']);

    // Escape (Back on a remote) closes the editor without a change.
    await page.press('Change or move Buy milk');
    const again = page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 't1')[0];
    again.props.onKeydown({ key: 'Escape', stopPropagation() {}, preventDefault() {} });
    await page.settle();
    assert.equal(page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 't1').length, 0, 'Escape closes the editor');
    assert.equal(calls.filter((c) => c.method === 'PATCH').length, 1, 'and sends nothing');

    // Complete: the check box of the row. Remove: a button.
    const box = page.m.find((n) => n.tag === 'input' && n.props.type === 'checkbox')[0];
    box.props.onChange({ target: { checked: true } });
    await page.settle();
    assert.equal(JSON.stringify(calls.filter((c) => c.method === 'PATCH').at(-1)), JSON.stringify({ path: '/tasks/t1', method: 'PATCH', data: { status: 'done' } }));
    await page.press('Remove Buy milk');
    assert.ok(calls.some((c) => c.method === 'DELETE' && c.path === '/tasks/t1'));
});

test('calendar: add, change, move by an hour or a day, and cancel, with buttons and fields only', async () => {
    const start = new Date(); start.setHours(10, 0, 0, 0);
    const end = new Date(start); end.setHours(11);
    const state = { events: [{ id: 'e1', title: 'Dentist', starts_at: start.toISOString(), ends_at: end.toISOString(), status: 'confirmed', user_id: 'u1', calendar_id: null }] };
    const { calls, wapi } = fakeApi(state);
    const page = await mountCivic('resources/js/Pages/Personal/Calendar.vue', {}, { stubs: pageStubs(wapi), page: { auth: { user: { id: 'u1' } } }, globals: { document: doc, URLSearchParams } });
    assert.equal(page.m.errors.length, 0, String(page.m.errors[0]?.stack));
    assert.deepEqual(page.unnamed(), []);
    assert.deepEqual(page.pointerOnly(), []);
    assert.ok(names(page).includes('Change or move Dentist') && names(page).includes('Cancel Dentist'));

    await page.press('Change or move Dentist');
    const form = page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 'e1')[0];
    assert.ok(form && 'data-tv-layer' in form.props);
    for (const words of ['A day earlier', 'An hour earlier', 'An hour later', 'A day later']) assert.ok(names(page).includes(words), `the move button "${words}"`);
    await page.press('An hour later');
    await page.press('A day later');
    await save(page, 'e1');
    const patch = calls.find((c) => c.method === 'PATCH');
    assert.equal(patch.path, '/events/e1');
    assert.equal(new Date(patch.data.starts_at) - start, (24 + 1) * 3600000, 'moved a day and an hour later');
    assert.equal(new Date(patch.data.ends_at) - new Date(patch.data.starts_at), 3600000, 'the same length');

    await page.press('Change or move Dentist');
    page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 'e1')[0].props.onKeydown({ key: 'Escape', stopPropagation() {}, preventDefault() {} });
    await page.settle();
    assert.equal(page.m.find((n) => n.tag === 'form' && n.props['data-edit'] === 'e1').length, 0, 'Escape closes the editor');

    await page.press('Cancel Dentist');
    assert.ok(calls.some((c) => c.method === 'POST' && c.path === '/events/e1/cancel'));
    // Add is the form below the days: named fields and a submit button.
    assert.ok(names(page).includes('Add event'), names(page).join(' | '));
});

test('calendar and tasks at 360 pixels: the rows wrap, the move buttons wrap, every target is the touch size', () => {
    const css = read('resources/css/cga/civic-devices.css');
    assert.match(css, /\.row-moves \{ display: flex; flex-wrap: wrap; gap: var\(--space-2\); \}/);
    assert.match(css, /\.row-moves > \.btn \{ flex: 1 1 8rem; \}/);
    assert.match(read('resources/js/Pages/Personal/Calendar.vue'), /\.ws-event \.row-edit \{ flex-basis: 100%; \}/);
    assert.match(read('resources/js/Pages/Personal/Tasks.vue'), /\.ws-task \.row-edit \{ flex-basis: 100%; \}/);
    assert.match(read('resources/css/cga/frame.css'), /\[data-screen="touch"\] \{ --frame-target: 3rem;/);
});

/* What this file cannot prove. A person checks these on a real device, at 360, 768, 1280 and 1920 wide:
     - the real size of a control after the cascade in the Me, Household and Box pages;
     - the native date and time pickers on a TV browser (OK opens them; each TV draws its own);
     - the order the arrows of a remote take through the Calendar week and the Tasks list;
     - the hint box near the right edge of a 360 pixel screen (it may need to open to the left);
     - the car: the frame's voice button heard the words and the page changed. */

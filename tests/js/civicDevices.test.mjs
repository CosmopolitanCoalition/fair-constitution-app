// node --experimental-vm-modules --test tests/js/civicDevices.test.mjs
//
// Lane F29-W2: the community pages on every screen and every input.
//
// The Community toolset was made before the node pivot. It was drawn again in the new design kit,
// but nobody had proven that each page works on each screen class (phone, tablet, tv, desktop, car)
// and with each input (touch, mouse, keys, TV remote, screen reader, the spoken assistant). This file
// is the standing proof. It has four parts:
//
//   1. the analyzer finds each kind of fault in a small page made for the purpose (the detector works);
//   2. the analyzer over the real pages: one ceiling for each fault class;
//   3. the shared rules the fixes stand on are in place (cga/civic-devices.css, the stacked table,
//      the remote's memory of the last place);
//   4. the two most important real acts, drawn and pressed with no pointer: the ranked ballot and
//      the chamber vote.
//
// THE CEILINGS ONLY GO DOWN. A ceiling is the count left after the fixes of this lane. A new page
// or component that adds a fault fails here: fix the page, do not raise the number. When a count
// falls, lower its ceiling in the same change.
//
// Run `node tests/js/lib/civicDevices.mjs` to print every fault with its file and line.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { analyze, analyzeSource, communityPages, cssRules, FAULT_CLASSES } from './lib/civicDevices.mjs';
import { mountCivic } from './lib/civicMount.mjs';
import { spaceOfUrl } from '../../resources/js/lib/spaces.js';
import { nearestTo, tvKeydown } from '../../resources/js/lib/tvInput.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

/* What is left, and why. Every class is at zero: nothing is left that the analyzer can see.
   What the analyzer cannot see is in the list at the end of this file. */
const CEILING = {
    pointer_only: 0,
    small_target: 0,
    table_narrow: 0,
    fixed_size: 0,
    unlabeled_field: 0,
    remote_reach: 0,
    modal: 0,
    unnamed: 0,
    // Lane F29-W3 added these three classes and fixed the Community pages to zero in each.
    drag_only: 0,
    hover_hint: 0,
    dense_form: 0,
};

/* ------------------------------------------------------------ 1. the detector */

const fixture = (template, style = '') => `<script setup>\nconst x = 1;\n</script>\n<template>\n<div>${template}</div>\n</template>\n<style scoped>\n${style}\n</style>\n`;
const kinds = (template, style) => analyzeSource(fixture(template, style)).map((f) => f.cls + '/' + f.kind);

test('the analyzer finds each kind of fault', () => {
    const cases = [
        ['<span @dblclick="go">open</span>', '', 'pointer_only/double_click'],
        ['<div @mouseenter="show = true">menu</div>', '', 'pointer_only/hover_handler'],
        ['<li draggable="true" @dragstart="grab">row</li>', '', 'drag_only/drag_no_button'],
        ['<div class="rowx" @click="open">row</div>', '', 'pointer_only/click_not_a_control'],
        ['<span class="markx" title="What this mark means"></span>', '', 'hover_hint/title_only_hint'],
        ['<span title="What this mark means">M<span class="visually-hidden">What this mark means</span></span>', '', 'hover_hint/hint_hidden_copy'],
        ['<div class="mx"><span class="tip">x</span></div>', '.mx:hover .tip { display: block; }', 'pointer_only/hover_reveal'],
        ['<button class="tinyx" @click="go">Go</button>', '.tinyx { max-block-size: 1.5rem; }', 'small_target/control_small'],
        ['<input type="checkbox" aria-label="Agree" />', '', 'small_target/check_small'],
        ['<table><tbody><tr><td>1</td></tr></tbody></table>', '', 'table_narrow/no_wrapper'],
        ['<p class="px">a</p>', '.px { font-size: 11px; }', 'fixed_size/px_font'],
        ['<p class="wx">a</p>', '.wx { min-inline-size: 30rem; }', 'fixed_size/fixed_width'],
        ['<p class="gx">a</p>', '.gx { grid-template-columns: repeat(3, 12rem); }', 'fixed_size/fixed_columns'],
        ['<span class="text-[10px]">a</span>', '', 'fixed_size/px_font'],
        ['<input type="text" placeholder="Name" />', '', 'unlabeled_field/placeholder_only'],
        ['<select><option>a</option></select>', '', 'unlabeled_field/no_label'],
        ['<button class="btn" tabindex="3">Go</button>', '', 'remote_reach/positive_tabindex'],
        ['<button class="btn" tabindex="-1" @click="go">Go</button>', '', 'remote_reach/control_out_of_order'],
        ['<div aria-hidden="true"><button class="btn">Go</button></div>', '', 'remote_reach/control_in_hidden_part'],
        ['<div class="boxx"><p>long text</p></div>', '.boxx { overflow: auto; max-block-size: 10rem; }', 'remote_reach/scroll_box_no_stop'],
        ['<div role="dialog"><button class="btn">Close</button></div>', '', 'modal/no_escape'],
        ['<div role="dialog"><button class="btn">Close</button></div>', '', 'modal/no_focus_trap'],
        ['<button class="btn"><Icon name="x" /></button>', '', 'unnamed/control_no_name'],
        ['<img src="/a.png" />', '', 'unnamed/img_no_alt'],
        ['<div role="progressbar"></div>', '', 'unnamed/role_no_name'],
    ];
    for (const [template, style, want] of cases) {
        assert.ok(kinds(template, style).includes(want), `${want} is found in: ${template} ${style}`);
    }
});

test('the analyzer passes the right form of each thing', () => {
    const clean = [
        ['<button class="btn" @click="go">Go</button>', ''],
        ['<div role="button" tabindex="0" class="btn" @click="go" @keydown.enter="go">Go</div>', ''],
        ['<label class="checkbox"><input type="checkbox" /> Agree</label>', ''],
        ['<label for="n">Name</label><input id="n" type="text" class="field-input" />', ''],
        ['<div class="table-wrap" tabindex="0"><table><tbody><tr><td>1</td></tr></tbody></table></div>', ''],
        ['<table class="table table--stack"><tbody><tr><td data-label="A">1</td></tr></tbody></table>', ''],
        ['<Hint text="What this mark means"><span>M</span></Hint>', ''],
        ['<div class="boxx" tabindex="0" role="region" aria-label="Text"><p>long</p></div>', '.boxx { overflow: auto; }'],
        ['<button class="btn" aria-label="Close"><Icon name="x" /></button>', ''],
        ['<p class="wx">a</p>', '@media (min-width: 48rem) { .wx { min-inline-size: 30rem; } }'],
    ];
    for (const [template, style] of clean) assert.deepEqual(kinds(template, style), [], `no fault in: ${template}`);
});

/* ------------------------------------------------------------ 2. the real pages */

const result = analyze();

test('the analyzer reads the community pages and the components they use', () => {
    // W-0579: the former Civic/Home is a part of the start page (Personal/Home) and is read with the Me space.
    assert.ok(result.pages.length >= 58, `pages read: ${result.pages.length}`);
    assert.ok(result.files.length >= 150, `files read: ${result.files.length}`);
    for (const dir of ['Civic', 'Legislature', 'Judiciary', 'Elections', 'Executive', 'Organizations']) {
        assert.ok(result.pages.some((p) => p.includes(`/Pages/${dir}/`)), `${dir} pages are read`);
    }
    for (const must of ['Pages/Elections/RankedBallot.vue', 'Components/Electoral/RankList.vue', 'Components/Legislature/VoteTally.vue', 'Components/Ui/DataTable.vue']) {
        assert.ok(result.files.some((f) => f.endsWith(must)), `${must} is read`);
    }
    // The map and district pages belong to another lane.
    assert.ok(!result.files.some((f) => /\/(Districts|TypeBDistricts)\.vue$/.test(f)));
});

for (const cls of FAULT_CLASSES) {
    test(`ceiling: ${cls} is at most ${CEILING[cls]}`, () => {
        const list = result.faults.filter((f) => f.cls === cls);
        assert.ok(list.length <= CEILING[cls],
            `${cls}: ${list.length} faults, the ceiling is ${CEILING[cls]}. Fix the page; the ceiling only goes down.\n`
            + list.map((f) => `  ${f.kind}  ${f.file}:${f.line}  ${f.what}`).join('\n'));
        assert.equal(list.length, CEILING[cls], `${cls} fell to ${list.length}: lower its ceiling in this file`);
    });
}

test('every field of the community pages has a name by one of the four ways', () => {
    const total = Object.values(result.fields).reduce((a, b) => a + b, 0);
    assert.ok(total >= 250, `fields read: ${total}`);
    assert.equal(result.fields.none ?? 0, 0);
});

/* ------------------------------------------------------------ 3. the shared rules */

test('the pages are inside the scope of the device rules', () => {
    // The rules of cga/civic-devices.css apply in a CivicPage and in the main part of the two spaces.
    for (const url of ['/civic', '/civic/residency', '/legislatures/x', '/legislatures/x/bills/1', '/judiciary/docket', '/elections/1/races/2/ballot', '/executive/x', '/committees/1', '/sessions/1']) {
        assert.equal(spaceOfUrl(url), 'community', url);
    }
    assert.equal(spaceOfUrl('/organizations/x'), 'organizations');
    // No community page outside the map lane uses the flush shell, which the rules leave alone.
    for (const page of communityPages()) assert.doesNotMatch(read(page), /variant:\s*'flush'/, page);
    assert.match(read('resources/css/app.css'), /@import '\.\/cga\/civic-devices\.css' layer\(components\);/);
});

test('cga/civic-devices.css gives every control the target size on touch and tv', () => {
    const css = read('resources/css/cga/civic-devices.css');
    const rules = cssRules(css);
    const target = rules.filter((r) => /min-block-size: var\(--frame-target/.test(r.body));
    const all = target.map((r) => r.selector).join('\n');
    for (const part of ['button', '[role="button"]', 'summary', 'select', 'textarea', 'input:not(', 'label:has(> input:is([type="checkbox"], [type="radio"]))']) {
        assert.ok(all.includes(part), `a target rule lands on ${part}`);
    }
    // The car rules (lane F29-W3) set the car size; every other target rule is for touch and tv.
    for (const r of target.filter((x) => !x.selector.startsWith('[data-device="car"]'))) assert.match(r.selector, /\[data-screen="touch"\], \[data-screen="tv"\]/, 'the rule is for touch and tv: ' + r.selector.slice(0, 60));
    assert.match(all, /:not\(\.app-shell--flush\)/, 'the map pages are left alone');
    assert.match(all, /:not\(\.leaflet-container \*\)/, 'the map controls are left alone');
    // The frame sets the target: 3rem on touch, 3.5rem on tv.
    const frame = read('resources/css/cga/frame.css');
    assert.match(frame, /\[data-screen="touch"\] \{ --frame-target: 3rem;/);
    assert.match(frame, /\[data-screen="tv"\] \{ --frame-target: 3\.5rem;/);
    // No literal colour and no px font in the sheet.
    assert.doesNotMatch(css.replace(/\/\*[\s\S]*?\*\//g, ''), /#[0-9a-f]{3,8}\b|font-size:\s*\d+px/i);
});

test('a button with no class has the shared look in a CivicPage and on an organization page', () => {
    const css = read('resources/css/cga/surface.css');
    assert.match(css, /:where\(\.page-scaffold, \.civ-page, \.app-shell--sp-organizations \.frame-page\) :where\(button:not\(\[class\]\)/);
});

test('the stacked table: cards below 40rem, the column name before each value', async () => {
    const css = read('resources/css/cga/civic-devices.css');
    const stack = cssRules(css).filter((r) => /table--stack/.test(r.selector));
    assert.ok(stack.length >= 5);
    for (const r of stack) assert.match(r.media, /max-width: 40rem/, 'the stacked form is for the narrow screen only');
    assert.match(css, /content: attr\(data-label\)/);

    const columns = [{ key: 'when', label: 'When' }, { key: 'who', label: 'Who' }, { key: 'act', label: '' }];
    const rows = [{ when: 'Monday', who: 'Ada', act: 'x' }, { when: 'Tuesday', who: 'Ben', act: 'y' }];
    const page = await mountCivic('resources/js/Components/Ui/DataTable.vue', { columns, rows, caption: 'Log' });
    assert.equal(page.m.errors.length, 0);
    const table = page.m.find((n) => n.tag === 'table')[0];
    assert.match(String(table.props.class), /table--stack/);
    const cells = page.m.find((n) => n.tag === 'td');
    assert.deepEqual(cells.map((c) => c.props['data-label']), ['When', 'Who', '', 'When', 'Who', '']);
    assert.equal(page.m.find((n) => n.tag === 'th').length, 3, 'the head row stays for a screen reader');

    const wide = await mountCivic('resources/js/Components/Ui/DataTable.vue', { columns, rows, stack: false });
    assert.match(String(wide.m.find((n) => n.tag === 'table')[0].props.class), /table--wide/);
});

test('tv remote: after the focused control goes away, the arrow goes on from its place', () => {
    const box = (left, top) => ({ left, top, right: left + 100, bottom: top + 40 });
    assert.equal(nearestTo(box(500, 500), [box(0, 0), box(480, 560), box(900, 900)]), 1);
    assert.equal(nearestTo(null, [box(0, 0)]), -1);

    const made = (name, rect) => ({
        name, tagName: 'BUTTON', type: 'button', disabled: false, focused: false,
        getAttribute: () => null, closest: () => null, getBoundingClientRect: () => rect,
        focus() { this.focused = true; }, scrollIntoView() {},
    });
    const first = made('first', box(10, 10)), add = made('add', box(600, 500)), next = made('next', box(600, 560)), far = made('far', box(10, 900));
    let list = [first, add, next, far];
    const body = {};
    const doc = { body, documentElement: {}, activeElement: add, querySelector: () => null, querySelectorAll: (sel) => (sel.startsWith('a[href]') ? list : []) };
    const win = { innerWidth: 1920, innerHeight: 1080, scrollX: 0, scrollY: 0, location: { pathname: '/elections/1/ballot' }, getComputedStyle: () => ({ visibility: 'visible', display: 'block' }) };
    const key = (name) => ({ key: name, preventDefault() {} });
    // OK on Add: a button acts by itself, the engine only notes the place.
    assert.equal(tvKeydown(key('Enter'), { mode: 'tv', doc, win }), null);
    // The page removed the pressed button. The focus fell to the body.
    list = [first, next, far];
    doc.activeElement = body;
    assert.equal(tvKeydown(key('ArrowDown'), { mode: 'tv', doc, win }), 'move');
    assert.equal(next.focused, true, 'the nearest control to the lost place takes the focus');
    assert.equal(first.focused, false, 'not the first control of the page');
    // On another page the memory does not apply: the first control takes the focus.
    next.focused = false;
    win.location = { pathname: '/elections/1/results' };
    assert.equal(tvKeydown(key('ArrowDown'), { mode: 'tv', doc, win }), 'move');
    assert.equal(first.focused, true);
});

/* ------------------------------------------------------------ 4. the two acts */

const race = { id: 'r1', election_id: 'e1', label: 'Council', phase: 'ranked', seats: 2, finalist_count: 3, ranked_closes_at: null };
const finalists = ['Ada', 'Ben', 'Cy'].map((name, i) => ({ candidacy_id: 'c' + i, name, profile_href: '/people/' + i }));
const names = (page) => page.controls().filter((c) => !c.disabled).map((c) => c.name);

test('ranked ballot: the whole act with buttons only, every control named', async () => {
    const page = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists });
    assert.equal(page.m.errors.length, 0);
    assert.deepEqual(page.unnamed(), []);
    assert.deepEqual(page.pointerOnly(), [], 'nothing needs a hover, a drag or a double click');
    // Each Add button says whom it adds, so "Add" three times is three different names.
    for (const f of finalists) assert.ok(names(page).includes('Add: ' + f.name));

    await page.press('Add: Ada');
    await page.press('Add: Cy');
    await page.press('Add: Ben');
    assert.ok(!names(page).some((n) => n.startsWith('Add:')), 'a ranked name has no Add button');
    // Up, down and remove are buttons on each row; the first has no "up", the last no "down".
    assert.ok(names(page).includes('Move Cy up') && names(page).includes('Move Cy down') && names(page).includes('Remove Cy'));
    assert.ok(!names(page).includes('Move Ada up') && !names(page).includes('Move Ben down'));
    await page.press('Move Ben up');
    await page.press('Remove Ada');
    assert.ok(names(page).includes('Add: Ada'), 'a removed name can be added again');
    assert.deepEqual(page.unnamed(), []);
    assert.deepEqual(page.pointerOnly(), []);

    // Review, then commit. The act itself is unchanged: one post with the ranking in order.
    assert.ok(!names(page).includes('Commit ballot'), 'no commit before the review');
    await page.press('Review ballot');
    assert.ok(names(page).includes('Commit ballot') && names(page).includes('Keep editing'));
    const card = page.m.find((n) => n.props['data-rb'] === 'review-card')[0];
    assert.equal(String(card.props.tabindex), '-1', 'the review card can take the focus, so OK twice does not commit');
    await page.press('Commit ballot');
    const post = page.posts.find((p) => p.kind === 'post');
    assert.equal(post.url, '/elections/e1/races/r1/ballots');
    assert.equal(JSON.stringify(post.data), JSON.stringify({ rankings: ['c1', 'c2'] }));
    // Every change was said aloud.
    assert.ok(page.posts.filter((p) => p.kind === 'announce').length >= 5);
});

test('ranked ballot: a press that removes its own button names where the focus goes', () => {
    const src = read('resources/js/Pages/Elections/RankedBallot.vue');
    for (const mark of ['data-rb="add"', 'data-rb="review"', 'data-rb="writein"', 'data-rb="add-writein"', 'data-rb="review-card"', 'data-rb="receipt"']) {
        assert.ok(src.includes(mark), mark);
    }
    assert.match(src, /focusOn\('\[data-rb="add"\]', '\[data-rb="review"\]:not\(\[disabled\]\)'\)/, 'after Add: the next name, else Review');
    assert.match(src, /focusOn\('\[data-rb="review-card"\]'\)/, 'Review moves the focus to the card, not to Commit');
    assert.match(src, /focusOn\('\[data-rb="receipt"\]'\)/, 'after the commit the receipt has the focus');
    // The rank rows wrap, so three 3rem buttons and a long name fit a 360 pixel screen.
    const css = read('resources/css/cga/civic-devices.css');
    assert.match(css, /\.rank-item \{ flex-wrap: wrap; \}/);
    assert.match(css, /\.rank-controls \.btn \{ min-inline-size: var\(--frame-target, 3rem\); min-block-size: var\(--frame-target, 3rem\); \}/);
});

test('chamber vote: Yes, No and Abstain are three named buttons with space between them', async () => {
    const cast = [];
    const page = await mountCivic('resources/js/Components/Legislature/VoteTally.vue', {
        mode: 'unicameral', thresholdClass: 'majority', serving: 9, requiredYes: 5, tallies: { yes: 2, no: 1, abstain: 0 }, outcome: 'pending', canCast: true, onCast: (v) => cast.push(v),
    });
    assert.equal(page.m.errors.length, 0);
    const row = page.m.find((n) => /\bvote-cast\b/.test(String(n.props.class || '')))[0];
    assert.ok(row, 'the vote row has its own class');
    const buttons = row.children.filter((n) => n.tag === 'button');
    assert.equal(buttons.length, 3);
    assert.deepEqual(page.unnamed(), []);
    assert.deepEqual(page.pointerOnly(), []);
    await page.press('Vote yes');
    await page.press('Abstain');
    assert.deepEqual(cast.map((c) => c.value), ['yes', 'abstain'], 'the act is unchanged: one press casts');
    const css = read('resources/css/cga/civic-devices.css');
    assert.match(css, /\.vote-cast \{ display: flex; flex-wrap: wrap; gap: var\(--space-3\); \}/);
    assert.match(css, /\.vote-cast > \.btn \{ flex: 1 1 6rem; min-block-size: var\(--frame-target, 3rem\); \}/);
});

/* What this file cannot prove. A person checks these in a browser, at 360, 768, 1280 and 1920 wide
   (the desk's list in the lane report):
     - the real size of a control after the cascade (a scoped page style can still win over a shared rule);
     - text that is cut off or that runs out of its box at 360 pixels;
     - the order the arrows of a remote take through a real page, and the look of the focus ring;
     - a control that a click removes on pages other than the ranked ballot (the remote goes on
       from the lost place; a keyboard and a screen reader start again from the top of the page);
     - the receipt of a ballot on a TV or in a car: there is no clipboard to copy it to. */

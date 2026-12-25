// node --experimental-vm-modules --test tests/js/guidesReach.test.mjs
//
// Row W-1110: the guides, the first start and the pages of the menu with a keyboard, a screen reader and the
// arrows of a TV remote. The faults a real browser showed (tests/browser/guides.test.mjs), one pin for each:
//   1. a list of choices kept the arrows of a remote: a person could not leave it to Back or Next. On a
//      television the one engine (lib/tvInput.js) moves the focus, in the list and out of it;
//   2. the choices that are not the Tab stop (tabindex -1) could not be reached by the engine;
//   3. the text after the last control of a page could not be read with a remote: the arrow jumped over it;
//   4. a long step with no control could not be scrolled with the keyboard;
//   5. a screen that draws its own heading was a step with no name;
//   6. the words of a filled button that is pressed (the chosen view of the calendar) had a contrast of 1.35.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import test from 'node:test';
import { canFocus, tvKeydown } from '../../resources/js/lib/tvInput.js';
import { onChoiceKey } from '../../resources/js/Components/FirstStart/choiceKeys.js';

const ROOT = new URL('../../', import.meta.url);
const read = (rel) => readFileSync(new URL(rel, ROOT), 'utf8');

/* ---------------------------------------------------------------- 1. a list never keeps the arrows of a remote */

const files = [];
(function walk(rel) {
    for (const name of readdirSync(new URL(rel, ROOT))) {
        const p = rel + '/' + name;
        if (statSync(new URL(p, ROOT)).isDirectory()) { if (name !== 'i18n') walk(p); } else if (/\.(vue|js)$/.test(name)) files.push(p);
    }
})('resources/js');

/* Files that take an arrow key on purpose, and how a remote leaves them. */
const OWN_ARROWS = {
    'Components/Electoral/RankList.vue': 'Alt with an arrow only',
    'Components/Flows/FlowFinder.vue': 'Down from the field to the first result, where the engine goes on',
    'Components/Jarvis/JarvisOverlay.vue': 'the question card (data-jarvis-card): Back puts it away',
    'Components/Jarvis/Player.vue': 'the full-screen player: Back closes it',
    'Components/Music/MusicPlayer.vue': 'the full-screen player: Back closes it',
    'Components/Posts/PostKindViews.vue': 'an open picture or video: Back closes it',
    'Components/Reach/ReachCheckStep.vue': 'Left and Right in the row of buttons; Up and Down leave it',
    'Pages/Civic/MyRecord.vue': 'Left and Right in the row of tabs; Up and Down leave it',
    'Pages/Social/PersonProfile.vue': 'Left and Right in the row of tabs; Up and Down leave it',
    'Pages/Personal/DeckPresent.vue': 'the full-screen slides: Back closes them',
    'Pages/Personal/WorkoutMode.vue': 'the full-screen workout: Back closes it',
};

test('every part that takes the arrow keys gives them to the remote engine on a television, or says how a remote leaves it', () => {
    const seen = [];
    for (const file of files) {
        const src = read(file);
        const rel = file.slice('resources/js/'.length);
        // The engine itself, the maps and the key tables of lib/ and flows/ hold rules, not a list on a page.
        if (/^(lib|flows)\//.test(rel) || /^Components\/(Legislature\/mapTools|Ui\/Icon)/.test(rel)) continue;
        if (!/Arrow(Down|Up|Left|Right)/.test(src.replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->|^\s*\/\/.*$/gm, '')) || !/preventDefault/.test(src)) continue;
        seen.push(rel);
        assert.ok(/tvFocusOn\(\)|dataset\.screen === 'tv'/.test(src) || OWN_ARROWS[rel],
            rel + ' keeps the arrow keys. A remote has no other way out: return early on a television (tvFocusOn), or name here how a remote leaves it.');
    }
    for (const rel of Object.keys(OWN_ARROWS)) assert.ok(seen.includes(rel), rel + ' takes no arrow key now: take it off the list');
});

test('the arrows of a one-choice list: the list moves on a monitor and a touch screen, the engine on a television', () => {
    const before = globalThis.document, css = globalThis.CSS;
    const at = (screen) => {
        globalThis.document = { documentElement: { dataset: { screen } } };
        const picked = [];
        let taken = 0;
        onChoiceKey({ key: 'ArrowDown', preventDefault() { taken++; }, currentTarget: null }, ['a', 'b'], 'b', (id) => picked.push(id));
        return { picked, taken };
    };
    try {
        globalThis.CSS = { escape: String };
        assert.deepEqual(at('monitor'), { picked: ['a'], taken: 1 }, 'the end goes to the start, as in a native radio group');
        assert.deepEqual(at('tv'), { picked: [], taken: 0 }, 'the key is left to the engine');
    } finally { globalThis.document = before; globalThis.CSS = css; }
});

test('Enter on a start point that is not the chosen one chooses it; it never goes on with the other', () => {
    assert.match(read('resources/js/Components/FirstStart/StartPointStep.vue'), /e\.key === 'Enter' && chosen\.value && \(e\.target\?\.closest\?\.\('\[data-choice\]'\)\?\.dataset\.choice \?\? chosen\.value\) === chosen\.value/);
});

/* ---------------------------------------------------------------- 2. the choices beside the Tab stop */

const box = (left, top, width = 200, height = 50) => ({ left, top, right: left + width, bottom: top + height });

test('the arrows reach a choice, a check and a tab that is not the Tab stop, and no other control that is out of the order', () => {
    const el = (tagName, role) => ({ tagName, getAttribute: (k) => ({ tabindex: '-1', role }[k] ?? null), closest: () => null, getBoundingClientRect: () => box(0, 0) });
    for (const role of ['radio', 'checkbox', 'tab']) assert.equal(canFocus(el('BUTTON', role)), true, role);
    assert.equal(canFocus(el('BUTTON', null)), false);
    assert.equal(canFocus(el('H1', null)), false);
    assert.equal(canFocus(el('DIV', 'radio')), false, 'a plain box is no control');
});

/* ---------------------------------------------------------------- 3. text is never jumped over */

function page({ scrollTop = 0, scrollHeight = 2000, targetTop = 800, calm = false } = {}) {
    const scrolled = [];
    const main = { tagName: 'MAIN', parentElement: null, scrollTop, scrollHeight, clientHeight: 600, kids: [], contains: (n) => main.kids.includes(n),
        getBoundingClientRect: () => box(0, 0, 1000, 600), scrollBy: (o) => scrolled.push(o) };
    const made = (rect, parent) => ({ tagName: 'BUTTON', type: 'button', parentElement: parent, getAttribute: () => null, closest: () => null, contains: () => false,
        getBoundingClientRect: () => rect, focus() { doc.activeElement = this; }, scrollIntoView() {} });
    const last = made(box(100, 300), main), more = made(box(100, targetTop), main), menu = made(box(100, 650), null);
    const doc = { body: {}, documentElement: {}, activeElement: last, querySelector: () => null, querySelectorAll: (s) => (s.startsWith('a[href]') ? doc.all : []) };
    const win = { innerWidth: 1000, innerHeight: 720, getComputedStyle: (n) => ({ visibility: 'visible', display: 'block', overflowY: n === main ? 'auto' : 'visible' }), matchMedia: () => ({ matches: calm }) };
    const press = (key) => tvKeydown({ key, preventDefault() {} }, { mode: 'tv', doc, win });
    return { main, last, more, menu, doc, press, scrolled };
}

test('Down on the last control of a page scrolls the words below it first; the menu comes after them', () => {
    const p = page();
    p.main.kids = [p.last];
    p.doc.all = [p.last, p.menu];
    assert.equal(p.press('ArrowDown'), 'scroll');
    assert.equal(p.doc.activeElement, p.last, 'the focus stays');
    assert.ok(p.scrolled[0].top > 0 && p.scrolled[0].top < p.main.clientHeight, 'less than one screen, so no line is missed');
    p.main.scrollTop = 1400; // the end
    assert.equal(p.press('ArrowDown'), 'move');
    assert.equal(p.doc.activeElement, p.menu);
});

test('a control near the edge takes the focus at once; one far below the words is not jumped to', () => {
    const near = page({ targetTop: 700 });
    near.main.kids = [near.last, near.more]; near.doc.all = [near.last, near.more];
    assert.equal(near.press('ArrowDown'), 'move');
    const far = page({ targetTop: 1500 });
    far.main.kids = [far.last, far.more]; far.doc.all = [far.last, far.more];
    assert.equal(far.press('ArrowDown'), 'scroll');
});

test('Right from Back goes to Next, never to a choice that is scrolled out of sight behind the button bar', () => {
    const p = page();
    const view = { getComputedStyle: () => ({ overflowY: 'auto' }) };
    p.main.ownerDocument = { defaultView: view };
    const made = (rect, parent) => ({ ...p.menu, parentElement: parent, getBoundingClientRect: () => rect, focus() { p.doc.activeElement = this; } });
    const back = made(box(100, 650), null), next = made(box(700, 650), null), choice = made(box(100, 640, 850, 80), p.main);
    p.main.kids = [choice];
    p.doc.all = [back, next, choice];
    p.doc.activeElement = back;
    assert.equal(p.press('ArrowRight'), 'move');
    assert.equal(p.doc.activeElement, next);
});

test('Left from Back reaches Say it again, also when a long line of the assistant pushed it out of sight', () => {
    const p = page();
    const view = { getComputedStyle: () => ({ overflowY: 'auto' }) };
    const made = (rect, parent) => ({ ...p.menu, parentElement: parent, getBoundingClientRect: () => rect, focus() { p.doc.activeElement = this; } });
    const column = { tagName: 'ASIDE', parentElement: null, ownerDocument: { defaultView: view }, scrollHeight: 900, clientHeight: 640, contains: (n) => n === again, getBoundingClientRect: () => box(0, 80, 380, 640) };
    const back = made(box(440, 620), null), again = made(box(90, 760), column);
    // A choice behind the button bar is in the part above, not beside: Right from Back still goes nowhere here.
    p.main.ownerDocument = { defaultView: view };
    const choice = made(box(500, 640, 600, 80), p.main);
    p.main.kids = [choice];
    p.doc.all = [back, again, choice];
    p.doc.activeElement = back;
    p.press('ArrowRight');
    assert.equal(p.doc.activeElement, back);
    assert.equal(p.press('ArrowLeft'), 'move');
    assert.equal(p.doc.activeElement, again);
});

test('low screens: the opening page of a car leaves room for the step, the ball of a small television for the words', () => {
    const css = read('resources/css/cga/first-start.css');
    assert.match(css, /@media \(max-height: 50rem\) \{\s*:root\[data-device='car'\] \.fs\.fs-hero \.fs-asst \{ flex-direction: row/);
    assert.match(css, /@media \(max-height: 50rem\) \{\s*:root\[data-screen='tv'\] \.fs-orb \{ width: 4\.5rem/);
});

test('a person who asked for less motion gets no glide', () => {
    for (const calm of [true, false]) {
        const p = page({ calm });
        p.main.kids = [p.last]; p.doc.all = [p.last, p.menu];
        p.press('ArrowDown');
        assert.equal(p.scrolled[0].behavior, calm ? 'auto' : 'smooth');
    }
});

/* ---------------------------------------------------------------- 4 and 5. the flow page */

test('a long step with no control is a stop for the focus, with its name and a ring', () => {
    const run = read('resources/js/Pages/Flows/Run.vue');
    assert.match(run, /class="fs-stage" :tabindex="scrollStop \? 0 : undefined" :aria-labelledby="scrollStop \? titleId : undefined"/);
    assert.match(run, /new MutationObserver\(readStep\)/, 'it follows what the step draws');
    assert.match(run, /class="fs-screen"[^>]*:aria-labelledby="titleId"/, 'the step is named by the heading on screen');
    assert.match(read('resources/css/cga/first-start.css'), /\.fs-stage:focus-visible[^{]*\{ outline: 3px solid/);
});

test('every screen of the first start has one main heading', () => {
    const step = read('resources/js/Pages/FirstStart/steps/Reach.vue');
    assert.match(step, /:heading-level="1"/, 'the check of the ways in is the whole screen here');
});

/* ---------------------------------------------------------------- every step has its text and its spoken line */

test('every step of every guide has its title, its spoken line and its chapter in the word list', () => {
    const cat = (name) => JSON.parse(read('resources/js/i18n/locales/en/' + name + '.json'));
    const shared = cat('c_flow');
    let steps = 0;
    for (const f of readdirSync(new URL('resources/flows/', ROOT)).filter((x) => x.endsWith('.json'))) {
        const def = JSON.parse(read('resources/flows/' + f));
        const own = cat(def.catalogue);
        const word = (k) => String(own[k] ?? shared[k] ?? '').trim();
        for (const s of def.steps) {
            if (s.overlay) continue; // the opening tap: no sound before the first touch
            steps++;
            const at = def.id + ' ' + s.id;
            assert.ok(word(s.say), at + ' has no spoken line');
            if (s.kind !== 'own') assert.ok(word(s.title), at + ' has no title');
            if (s.chapter) assert.ok(word('ch_' + s.chapter), at + ' has no chapter name');
        }
    }
    assert.ok(steps > 800, 'steps read ' + steps);
});

test('a pressed button that is filled keeps the words of its fill', () => {
    const css = read('resources/css/cga/components.css');
    assert.match(css, /\.btn--primary\[aria-pressed="true"\] \{ color: var\(--gov-primary-fg\); \}/);
    assert.ok(css.indexOf('.btn--primary[aria-pressed') > css.indexOf('.btn[aria-pressed'), 'the rule of the fill comes last');
});

test('a scrolling box of words alone is a stop for the keyboard; a box with a control is not', async () => {
    const { needsScrollStop } = await import('../../resources/js/lib/scrollStop.js');
    const control = (over = {}) => ({ getClientRects: () => [1], matches: () => false, closest: () => null, ...over });
    const box = (kids, tall = 900) => ({ scrollHeight: tall, clientHeight: 500, querySelectorAll: () => kids });
    assert.equal(needsScrollStop(null), false);
    assert.equal(needsScrollStop(box([])), true);
    assert.equal(needsScrollStop(box([], 500)), false, 'nothing to scroll');
    assert.equal(needsScrollStop(box([control()])), false);
    assert.equal(needsScrollStop(box([control({ getClientRects: () => [] })])), true, 'a hidden control does not count');
    assert.equal(needsScrollStop(box([control({ matches: () => true })]), '[data-fs-next]'), true, 'Next stands in its own bar');
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /<main id="main" ref="mainEl"[^>]*:tabindex="mainStop \? 0 : undefined"/);
});

test('Up from a choice that the words pushed behind the button bar goes up, never down to Back', () => {
    const p = page({ scrollTop: 0 });
    const made = (rect, parent) => ({ ...p.menu, parentElement: parent, getBoundingClientRect: () => rect, focus() { p.doc.activeElement = this; } });
    const sound = made(box(900, -70), null), back = made(box(100, 612, 200, 40), null), choice = made(box(100, 605, 900, 120), p.main);
    p.main.kids = [choice];
    p.doc.all = [sound, choice, back];
    p.doc.activeElement = choice;
    p.press('ArrowUp');
    assert.equal(p.doc.activeElement, sound);
});

// node --test tests/js/shortcuts.test.mjs
//
// THE KEYBOARD SHORTCUTS OF THE FRAME (work row W-0929): lib/shortcuts.js,
// Components/Frame/ShortcutsCard.vue, Layouts/AppShellV2.vue.
// Pins: the documented shortcuts open the assistant, move between the five spaces and put the
// focus in the search field; they are off inside text fields; the help card lists every one.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { SHORTCUTS, SHORTCUTS_EVENT, SHORTCUTS_KEY, inTextField, runShortcut, setShortcuts, shortcutFor, shortcutsOn } from '../../resources/js/lib/shortcuts.js';
import { SPACE_IDS, SPACES } from '../../resources/js/lib/spaces.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
/* A made-up element: `is` lists what it matches, `inside` what it sits in. */
const el = (is = [], inside = []) => ({
    matches: sel => sel.split(',').map(s => s.trim()).some(s => is.includes(s)),
    closest: sel => (sel.split(',').map(s => s.trim()).some(s => is.includes(s) || inside.includes(s)) ? {} : null),
});
const doc = (active = el(), open = false) => ({ activeElement: active, querySelector: () => (open ? {} : null) });
const press = (key, over = {}, d = doc()) => shortcutFor({ key, target: d.activeElement, ...over }, { doc: d });

test('the shortcuts are pinned: the assistant, the search field, the five spaces and the help card', () => {
    assert.deepEqual(SHORTCUTS.map(s => [s.key, s.id]), [
        ['a', 'assistant'], ['/', 'search'],
        ['1', 'space-me'], ['2', 'space-household'], ['3', 'space-organizations'], ['4', 'space-community'], ['5', 'space-box'],
        ['?', 'help'],
    ]);
    assert.deepEqual(SHORTCUTS.filter(s => s.space).map(s => s.space), SPACE_IDS, 'one shortcut for each of the five spaces, in the order of the navigation');
    assert.equal(new Set(SHORTCUTS.map(s => s.key)).size, SHORTCUTS.length, 'no key is used twice');
    assert.equal(SHORTCUTS_EVENT, 'cga:shortcuts-help');
});

test('each key gives its shortcut, and each shortcut runs its act', () => {
    const did = [];
    const how = { assistant: () => did.push('assistant'), search: () => did.push('search'), space: id => did.push('space:' + id), help: () => did.push('help') };
    for (const s of SHORTCUTS) {
        const found = press(s.key);
        assert.equal(found?.id, s.id, s.key);
        assert.equal(runShortcut(found, how), true);
    }
    assert.deepEqual(did, ['assistant', 'search', 'space:me', 'space:household', 'space:organizations', 'space:community', 'space:box', 'help']);
    assert.equal(press('A')?.id, 'assistant', 'a capital letter is the same key');
    assert.equal(press('?', { shiftKey: true })?.id, 'help', 'the question mark needs Shift on most keyboards');
    assert.equal(press('z'), null);
    assert.equal(press('Enter'), null);
    assert.equal(runShortcut(null, how), false);
    // Each space shortcut has a home to go to.
    for (const id of SPACE_IDS) assert.match(SPACES.find(s => s.id === id).pages[0][1], /^\//);
});

test('the shortcuts are off inside text fields', () => {
    for (const kind of ['input', 'textarea', 'select', '[contenteditable="true"]', '[role="textbox"]', '[role="searchbox"]', '[role="combobox"]']) {
        const field = el([kind]);
        assert.equal(inTextField(field), true, kind);
        for (const s of SHORTCUTS) assert.equal(press(s.key, {}, doc(field)), null, `${s.key} in ${kind}`);
    }
    // A part inside an editable part, and an element the browser marks as editable.
    assert.equal(press('a', {}, doc(el([], ['[contenteditable="true"]']))), null);
    assert.equal(inTextField({ isContentEditable: true }), true);
    // The focus is in a field and the key message names another target: still off.
    assert.equal(shortcutFor({ key: 'a', target: el() }, { doc: doc(el(['input'])) }), null);
    // A button, a link and the page itself are not text fields.
    assert.equal(inTextField(el(['button'])), false);
    assert.equal(inTextField(null), false);
    assert.equal(press('a', {}, doc(el(['button'])))?.id, 'assistant');
});

test('a shortcut needs a plain single press and leaves other keys alone', () => {
    for (const over of [{ ctrlKey: true }, { altKey: true }, { metaKey: true }, { repeat: true }, { defaultPrevented: true }, { isComposing: true }]) {
        assert.equal(press('a', over), null, JSON.stringify(over));
    }
    // A part that keeps its own keys: the question card, an open window, a map.
    assert.equal(press('1', {}, doc(el(), true)), null, 'a card or a window is open');
    assert.equal(press('1', {}, doc(el([], ['.leaflet-container']))), null, 'the focus is in a map');
    assert.equal(press('1', {}, doc(el([], ['[data-shortcuts="off"]']))), null);
    assert.equal(shortcutFor(null), null);
});

test('a person can switch the shortcuts off, and the choice is kept', () => {
    const kept = new Map();
    const store = { getItem: k => (kept.has(k) ? kept.get(k) : null), setItem: (k, v) => kept.set(k, v), removeItem: k => kept.delete(k) };
    assert.equal(shortcutsOn(store), true, 'on until a person switches them off');
    assert.equal(setShortcuts(false, store), false);
    assert.equal(kept.get(SHORTCUTS_KEY), 'off');
    assert.equal(shortcutsOn(store), false);
    assert.equal(shortcutFor({ key: 'a', target: el() }, { doc: doc(), on: shortcutsOn(store) }), null);
    assert.equal(setShortcuts(true, store), true);
    assert.equal(shortcutsOn(store), true);
    // A browser that blocks its store keeps the shortcuts on.
    assert.equal(shortcutsOn({ getItem() { throw new Error('blocked'); } }), true);
});

test('the help card lists every shortcut with its words, and the frame mounts it', async () => {
    const card = await read('resources/js/Components/Frame/ShortcutsCard.vue');
    assert.match(card, /<div v-for="s in SHORTCUTS" :key="s\.id" class="frame-shortcuts-row" :data-shortcut="s\.id">/);
    assert.match(card, /<dt><kbd>\{\{ s\.key \}\}<\/kbd><\/dt>\s*<dd>\{\{ t\(s\.labelKey\) \}\}<\/dd>/);
    assert.match(card, /document\.addEventListener\('keydown', onKey\)/);
    assert.match(card, /const shortcut = shortcutFor\(e, \{ doc: document, on: on\.value \}\);/);
    assert.match(card, /assistant: \(\) => openAssistant\(\)/);
    assert.match(card, /new CustomEvent\(SEARCH_EVENT, \{ cancelable: true \}\)/);
    assert.match(card, /space\.pages\[0\]\[1\]/);
    assert.match(card, /<dialog ref="card" class="frame-shortcuts" aria-labelledby="frame-shortcuts-title"/);
    assert.match(card, /<CheckboxField :model-value="on" @update:model-value="onSwitch">/);
    // Every shortcut has plain English words in the catalogue.
    const en = JSON.parse(await read('resources/js/i18n/locales/en/c_frame.json'));
    for (const s of SHORTCUTS) {
        const key = s.labelKey.replace(/^c_frame\./, '');
        assert.equal(typeof en[key], 'string', 'missing ' + s.labelKey);
        assert.ok(en[key].length > 4);
    }
    for (const key of ['sc_title', 'sc_lead', 'sc_on', 'sc_note', 'sc_close', 'sc_menu']) assert.equal(typeof en[key], 'string', key);
    const shell = await read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<ShortcutsCard v-if="user" :setup-incomplete="setupIncomplete" \/>/);
    assert.match(shell, /data-shortcuts-help @click="openShortcutsFromMenu"/, 'the person menu opens the card for a person with no keyboard');
    // The search field of the frame takes the search shortcut.
    const search = await read('resources/js/Components/Frame/FrameSearch.vue');
    assert.match(search, /window\.addEventListener\(SEARCH_EVENT, onAsk\)/);
    assert.match(search, /function onAsk\(e\) \{ e\.preventDefault\(\); focusField\(\); \}/);
});

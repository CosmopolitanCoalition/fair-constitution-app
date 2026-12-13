// node --test tests/js/displayShell.test.mjs
//
// THE DISPLAY SHELL (lib/displayShell.js, W-0555). Behavioural pins: the on-screen keyboard is off
// outside kiosk mode and on for text fields only, each enabled language gets its own layout where
// one exists and the plain default otherwise, a key writes at the caret, tab groups reorder and
// keep one tab for each page, and the alert queue shows the most urgent full-screen alert first.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { KEYBOARDS, groupOfPath, keyboardFor, keyboardKind, keyboardRows, keyboardWanted, moveId, pressKey, sortAlerts, splitAlerts, withTab, withoutTab } from '../../resources/js/lib/displayShell.js';

const input = (over = {}) => ({ tagName: 'INPUT', type: 'text', disabled: false, readOnly: false, dataset: {}, inputMode: '', ...over });

test('the keyboard is off outside kiosk mode', () => {
    assert.equal(keyboardWanted(false, input()), false);
    assert.equal(keyboardWanted(undefined, input()), false);
    assert.equal(keyboardWanted(false, { tagName: 'TEXTAREA', dataset: {} }), false);
});

test('in kiosk mode the keyboard shows on text fields only', () => {
    assert.equal(keyboardWanted(true, input()), true);
    assert.equal(keyboardWanted(true, input({ type: 'search' })), true);
    assert.equal(keyboardWanted(true, { tagName: 'TEXTAREA', dataset: {} }), true);
    assert.equal(keyboardWanted(true, input({ type: 'checkbox' })), false);
    assert.equal(keyboardWanted(true, input({ type: 'range' })), false);
    assert.equal(keyboardWanted(true, input({ type: 'date' })), false);
    assert.equal(keyboardWanted(true, { tagName: 'BUTTON', dataset: {} }), false);
    assert.equal(keyboardWanted(true, { tagName: 'SELECT', dataset: {} }), false);
    assert.equal(keyboardWanted(true, null), false);
});

test('a field that is read only, disabled or opted out gets no keyboard', () => {
    assert.equal(keyboardWanted(true, input({ readOnly: true })), false);
    assert.equal(keyboardWanted(true, input({ disabled: true })), false);
    assert.equal(keyboardWanted(true, input({ dataset: { osk: 'off' } })), false);
    assert.equal(keyboardWanted(true, input({ inputMode: 'none' })), false);
});

test('a language with its own layout gets it when it is enabled, else the plain default', () => {
    assert.equal(keyboardFor('de'), 'de');
    assert.equal(keyboardFor('de-AT', ['en', 'de']), 'de');
    assert.equal(keyboardFor('fr', ['en', 'de']), 'default', 'French is not enabled on this node');
    assert.equal(keyboardFor('en', ['en']), 'default');
    assert.equal(keyboardFor('ja', ['ja']), 'default', 'no layout of its own');
    assert.equal(keyboardFor('default'), 'default');
    assert.equal(keyboardFor(''), 'default');
    for (const [name, rows] of Object.entries(KEYBOARDS)) {
        assert.equal(rows.length, 3, `${name} has three letter rows`);
        const keys = rows.flat();
        assert.equal(new Set(keys).size, keys.length, `${name} has no key twice`);
    }
});

test('the rows follow shift, the symbol page and the kind of field', () => {
    assert.deepEqual(keyboardRows('default')[1].slice(0, 6), ['q', 'w', 'e', 'r', 't', 'y']);
    assert.deepEqual(keyboardRows('de', { shift: true })[1].slice(0, 6), ['Q', 'W', 'E', 'R', 'T', 'Z']);
    assert.deepEqual(keyboardRows('nope')[1], keyboardRows('default')[1]);
    assert.ok(keyboardRows('default', { symbols: true }).flat().includes('@'));
    assert.equal(keyboardKind(input({ type: 'tel' })), 'digits');
    assert.equal(keyboardKind(input({ inputMode: 'numeric' })), 'digits');
    assert.equal(keyboardKind(input()), 'text');
    const digits = keyboardRows('de', { kind: 'digits' }).flat();
    assert.ok(digits.includes('7') && !digits.includes('q'));
});

test('a key writes at the caret and Delete removes one character', () => {
    assert.deepEqual(pressKey({ value: 'helo', start: 3, end: 3 }, 'l'), { value: 'hello', caret: 4, action: null });
    assert.deepEqual(pressKey({ value: 'hello', start: 1, end: 4 }, 'a'), { value: 'hao', caret: 2, action: null });
    assert.deepEqual(pressKey({ value: 'ab' }, 'c'), { value: 'abc', caret: 3, action: null }, 'with no caret the key goes to the end');
    assert.deepEqual(pressKey({ value: 'abc', start: 3, end: 3 }, 'Backspace'), { value: 'ab', caret: 2, action: null });
    assert.deepEqual(pressKey({ value: 'abc', start: 0, end: 0 }, 'Backspace'), { value: 'abc', caret: 0, action: null });
    assert.deepEqual(pressKey({ value: 'abc', start: 0, end: 2 }, 'Backspace'), { value: 'c', caret: 0, action: null });
    assert.equal(pressKey({ value: 'a😀', start: 3, end: 3 }, 'Backspace').value, 'a', 'one whole character goes');
    assert.deepEqual(pressKey({ value: 'a', start: 1, end: 1 }, 'Space'), { value: 'a ', caret: 2, action: null });
    assert.equal(pressKey({ value: 'abc', max: 3 }, 'd').value, 'abc', 'the length limit of the field holds');
});

test('Enter sends a one-line field and adds a line in a long one', () => {
    assert.equal(pressKey({ value: 'hi', start: 2, end: 2 }, 'Enter').action, 'submit');
    assert.equal(pressKey({ value: 'hi', start: 2, end: 2 }, 'Enter').value, 'hi');
    assert.deepEqual(pressKey({ value: 'hi', start: 2, end: 2, multiline: true }, 'Enter'), { value: 'hi\n', caret: 3, action: null });
});

test('tab groups reorder, and a page is one tab at most', () => {
    assert.deepEqual(moveId(['a', 'b', 'c'], 'c', -1), ['a', 'c', 'b']);
    assert.deepEqual(moveId(['a', 'b', 'c'], 'a', -1), ['a', 'b', 'c'], 'the first stays first');
    assert.deepEqual(moveId(['a', 'b', 'c'], 'c', 1), ['a', 'b', 'c']);
    assert.deepEqual(moveId(['a', 'b'], 'x', 1), ['a', 'b']);
    const tabs = withTab([], { label: 'Calendar', href: '/workspace/calendar' });
    assert.deepEqual(tabs, [{ label: 'Calendar', href: '/workspace/calendar' }]);
    assert.equal(withTab(tabs, { label: 'Again', href: '/workspace/calendar' }).length, 1);
    assert.equal(withTab(tabs, { label: 'Out', href: 'https://example.test/' }).length, 1, 'only a path on this node');
    assert.equal(withTab(tabs, { label: 'Out', href: '//example.test/' }).length, 1);
    assert.equal(withTab(tabs, { label: 'Tasks', href: '/workspace/tasks' }, 1).length, 1, 'the list stops at its limit');
    assert.deepEqual(withoutTab(tabs, '/workspace/calendar'), []);
    const groups = [{ id: 'g1', tabs: [{ href: '/workspace/tasks' }] }, { id: 'g2', tabs: tabs }];
    assert.equal(groupOfPath(groups, '/workspace/calendar?week=2'), 'g2');
    assert.equal(groupOfPath(groups, '/node'), null);
});

test('the alert queue shows the most urgent first, one full-screen alert at a time', () => {
    const alerts = [
        { id: 'a', level: 'info', presentation: 'banner', at: '2026-12-19 10:00:00' },
        { id: 'b', level: 'urgent', presentation: 'full', at: '2026-12-19 09:00:00' },
        { id: 'c', level: 'warning', presentation: 'full', at: '2026-12-19 11:00:00' },
        { id: 'd', level: 'info', presentation: 'banner', at: '2026-12-19 12:00:00' },
    ];
    assert.deepEqual(sortAlerts(alerts).map(a => a.id), ['b', 'c', 'd', 'a']);
    const view = splitAlerts(alerts);
    assert.equal(view.full.id, 'b');
    assert.deepEqual(view.banners.map(a => a.id), ['d', 'a']);
    assert.equal(view.waiting, 1);
    const after = splitAlerts(alerts, ['b']);
    assert.equal(after.full.id, 'c', 'the next full-screen alert comes up after a dismissal');
    assert.equal(splitAlerts(alerts, ['a', 'b', 'c', 'd']).full, null);
    assert.equal(splitAlerts(alerts, [], 1).banners.length, 1);
});

test('the keyboard is mounted for kiosk sessions only, and asks the shared rule', async () => {
    const shell = await readFile(new URL('../../resources/js/Layouts/AppShellV2.vue', import.meta.url), 'utf8');
    assert.match(shell, /<OnScreenKeyboard v-if="page\.props\.kiosk" \/>/);
    const kb = await readFile(new URL('../../resources/js/Components/Display/OnScreenKeyboard.vue', import.meta.url), 'utf8');
    assert.match(kb, /keyboardWanted\(!!page\.props\.kiosk, e\.target\)/);
    assert.doesNotMatch(kb, /type="password"/);
});

// node --experimental-vm-modules --test tests/js/a11yRun1SharedFrame.test.mjs
//
// Accessibility run 1 (row W-1110), the shared frame. Each test holds one repair that every page takes.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { cssRules } from './lib/civicDevices.mjs';
import { emptyTitleLevel } from '../../resources/js/lib/headingLevel.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const css = (name) => read('resources/css/cga/' + name + '.css');
const body = (rules, selector) => rules.filter((r) => r.selector.trim() === selector).map((r) => r.body).join(';');

/* A page as a flat list in reading order: 'H1', 'H2', ... or '*' for the title of another empty state. */
function levelIn(before, after = []) {
    const el = { contains: () => false };
    const head = (tag, follows) => ({
        tagName: tag === '*' ? 'H2' : tag, closest: (s) => (s === '.frame-empty' && tag === '*' ? {} : null),
        compareDocumentPosition: () => (follows ? 4 : 2),
    });
    const all = [...before.map((h) => head(h, true)), ...after.map((h) => head(h, false))];
    el.closest = (s) => (s === 'main' ? { querySelectorAll: () => all } : null);
    return emptyTitleLevel(el);
}

test('the title of an empty state takes the level its place asks for', () => {
    assert.equal(levelIn(['H1']), 2, 'directly below the h1 of the page');
    assert.equal(levelIn([]), 2, 'before every heading');
    assert.equal(levelIn(['H1', 'H2']), 3, 'inside a section');
    assert.equal(levelIn(['H1', 'H2', 'H3']), 3);
    assert.equal(levelIn(['H1', '*']), 2, 'a second empty state below the h1');
    assert.equal(levelIn(['H1'], ['H2']), 2, 'a later section does not count');
    assert.equal(emptyTitleLevel(null), 3);
    assert.match(read('resources/js/Components/Frame/EmptyState.vue'), /<component :is="tag" class="frame-empty-title">/);
});

test('the command bar has a role with its name: a group in the header, a region on the sign-in pages', () => {
    assert.match(read('resources/js/Components/ShellV2/CmdBar.vue'), /class="cmdbar" :role="learnOnly \? 'region' : 'group'" :aria-label=/);
});

test('the skip link stands above the header while it has the focus', () => {
    const z = (text) => Number(/z-index:\s*(\d+)/.exec(text)[1]);
    const header = body(cssRules(css('components-v2')), '.app-shell.app-shell--v2 > .app-header');
    assert.ok(z(body(cssRules(css('components')), '.skip-link')) > z(header));
});

test('a current or pressed control keeps a focus mark that its state cannot hide', () => {
    const rule = cssRules(css('components')).find((r) => r.selector.includes('[aria-current]') && r.selector.endsWith(':focus-visible'));
    assert.match(rule.body, /outline:[^;]*solid var\(--gov-focus\)/);
    for (const state of ['[aria-current]', '[aria-pressed="true"]', '[aria-selected="true"]']) assert.ok(rule.selector.includes(state), state);
});

test('a pressed button with a ground of its own keeps the text that is read on it', () => {
    const rules = cssRules(css('components'));
    assert.doesNotMatch(body(rules, '.btn[aria-pressed="true"]'), /(^|[;\s])color:/);
    assert.match(body(rules, '.btn[aria-pressed="true"]:not(.btn--primary, .btn--gold, .btn--danger)'), /color: var\(--gov-gold-fg\)/);
});

test('the sort buttons of an unseen table head take no focus', () => {
    const rule = cssRules(css('components')).find((r) => r.selector.trim() === '.table--stack > thead .table-sort');
    assert.match(rule.media, /max-width: 40rem/);
    assert.match(rule.body, /visibility: hidden/);
    assert.match(read('resources/js/Components/Me/MePage.vue'), /\.me-table thead \.table-sort \{ visibility: hidden; \}/);
});

test('the shared texts are never cut: the menu entries and the intro of a short head', () => {
    for (const r of cssRules(css('device-modes')).filter((x) => x.selector.includes('.shell-menu-lbl'))) assert.doesNotMatch(r.body, /ellipsis|line-clamp|overflow: hidden/, r.selector);
    assert.doesNotMatch(read('resources/js/Components/Me/MePage.vue'), /line-clamp/);
});

test('the notification list shows no source id', () => {
    assert.doesNotMatch(read('resources/js/Layouts/AppShellV2.vue'), /\{\{ item\.source \}\}/);
});

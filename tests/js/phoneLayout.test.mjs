// node --test tests/js/phoneLayout.test.mjs
//
// Faults a guest saw on a phone (390 pixels, Spanish), and one of the organization accounts page:
//   - the top bar of a guest was wider than the screen, so the whole page stood on a wider screen;
//   - the menu brought its current entry into sight and moved the page sideways with it;
//   - the action of a page head squeezed the text to a third of the line;
//   - a space stood before a punctuation mark after a link;
//   - a wide entry of a list, or a file field, made the main area scroll sideways;
//   - one short word served nouns of different gender.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { tail } from '../../resources/js/lib/joinText.js';
import { cssRules } from './lib/civicDevices.mjs';
import { spaceBeforeMark } from './lib/spaceBeforeMark.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const css = (name) => cssRules(read(`resources/css/cga/${name}.css`));
const LOCALES = path.join(root, 'resources/js/i18n/locales');
const catalogue = (code, ns) => JSON.parse(readFileSync(path.join(LOCALES, code, ns + '.json'), 'utf8'));

/* The value a property has at a width, for one written selector. */
function valueAt(rules, selector, prop, width) {
    let value = null;
    for (const r of rules) {
        const max = /max-width:\s*([\d.]+)rem/.exec(r.media || '');
        if (/print|reduced/.test(r.media || '') || (max && width > Number(max[1]) * 16)) continue;
        if (!r.selector.split(',').map((s) => s.trim()).includes(selector)) continue;
        const d = (r.body.match(new RegExp('(?:^|;|\\s)' + prop + ':\\s*([^;]+)')) || [])[1];
        if (d) value = d.trim();
    }
    return value;
}
const frame = css('frame');

test('the top bar of a guest breaks to a second row when it is full', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<div class="hdr-row" :class="\{ 'hdr-row--guest': !user \}">/);
    assert.match(shell, /v-else class="frame-guest"/);
    for (const width of [320, 390, 768]) {
        assert.equal(valueAt(frame, '.frame-head .hdr-row--guest', 'flex-wrap', width), 'wrap', String(width));
        assert.equal(valueAt(frame, '.hdr-row--guest .frame-tools', 'max-inline-size', width), '100%', String(width));
    }
    assert.equal(valueAt(frame, '.frame-head .hdr-row--guest', 'flex-wrap', 1366), null, 'a wide screen keeps its one row');
    assert.equal(valueAt(frame, '.frame-guest', 'flex-wrap', 320), 'wrap');
});

test('on a phone the language of a guest is a round button, and the field stays under the finger', () => {
    for (const width of [320, 390]) {
        assert.equal(valueAt(frame, '.frame-guest-lang', 'inline-size', width), 'var(--frame-target)');
        assert.equal(valueAt(frame, '.frame-guest-lang .select', 'inset', width), '0');
        assert.equal(valueAt(frame, '.frame-guest-lang .select', 'opacity', width), '0');
    }
    assert.equal(valueAt(frame, '.frame-guest-lang .select', 'opacity', 768), null);
    assert.match(valueAt(frame, '.frame-guest-lang:focus-within', 'outline', 390), /solid/);
    // Unseen is not hidden: the field keeps its name.
    const label = read('resources/js/Layouts/AppShellV2.vue').match(/<label class="frame-guest-lang"[\s\S]*?<\/label>/)[0];
    assert.match(label, /visually-hidden|aria-label/);
});

test('the menu moves its own row to the current entry, never the page', () => {
    const src = read('resources/js/Components/ShellV2/MenuNav.vue');
    assert.doesNotMatch(src.replace(/\/\*[\s\S]*?\*\//g, ''), /scrollIntoView/);
    const body = src.match(/function showCurrent\(\) \{[\s\S]*?\n\}/)[0];
    const run = (form, box, entry) => {
        const el = { getBoundingClientRect: () => entry };
        const menu = { scrollLeft: 0, scrollTop: 0, ...box.scroll, getBoundingClientRect: () => box, querySelector: () => el };
        new Function('menuEl', 'form', body + '; showCurrent();')({ value: menu }, { value: form });
        return [menu.scrollLeft, menu.scrollTop];
    };
    const bar = { left: 0, width: 390, top: 780, bottom: 844 };
    assert.deepEqual(run('bottom-bar', bar, { left: 400, width: 80, top: 785, bottom: 840 }), [245, 0]);
    // Right to left the row scrolls to negative numbers. The same sum holds.
    assert.deepEqual(run('bottom-bar', bar, { left: -90, width: 80, top: 785, bottom: 840 }), [-245, 0]);
    const rail = { left: 0, width: 88, top: 0, bottom: 600 };
    assert.deepEqual(run('side-rail', rail, { left: 0, width: 88, top: 640, bottom: 700 }), [0, 100]);
    assert.deepEqual(run('side-rail', rail, { left: 0, width: 88, top: 40, bottom: 100 }), [0, 0], 'an entry in sight does not move');
});

test('on a phone the actions of a page head stand under its text', () => {
    for (const width of [320, 390]) assert.equal(valueAt(frame, '.frame-page-head .frame-ph-text', 'flex-basis', width), '100%');
    assert.notEqual(valueAt(frame, '.frame-page-head .frame-ph-text', 'flex-basis', 768), '100%');
});

test('no space stands before a punctuation mark, in any page and any language', () => {
    const codes = readdirSync(LOCALES);
    const kept = new Map();
    const file = (code, ns) => {
        const k = code + '/' + ns;
        if (!kept.has(k)) { try { kept.set(k, catalogue(code, ns)); } catch { kept.set(k, {}); } }
        return kept.get(k);
    };
    const values = (key) => {
        const dot = key.indexOf('.');
        const out = {};
        for (const code of codes) { const v = file(code, key.slice(0, dot))[key.slice(dot + 1)]; if (typeof v === 'string') out[code] = v; }
        return out;
    };
    const found = [];
    for (const f of readdirSync(path.join(root, 'resources/js'), { recursive: true }).filter((n) => n.endsWith('.vue'))) {
        const rel = 'resources/js/' + f.split(path.sep).join('/');
        for (const x of spaceBeforeMark(read(rel), values)) found.push(`${rel}:${x.line} "${x.text}" ${x.codes.slice(0, 5).join(' ')}`);
    }
    assert.deepEqual(found, []);
    // The check sees the fault it is for, in one language as in all.
    const page = (gap) => `<template><p><a href="/r">{{ t('a.b') }}</a>${gap}{{ t('a.c') }}</p></template>`;
    const words = () => ({ es: ': hablar', de: '— sprechen' });
    assert.deepEqual(spaceBeforeMark(page('\n   '), words).map((x) => x.codes), [['es']]);
    assert.deepEqual(spaceBeforeMark(page(''), words), []);
});

test('the text after a link brings its own space, or its own mark', () => {
    assert.equal(tail(': hablar'), ': hablar');
    assert.equal(tail(' — sprechen'), ' — sprechen');
    assert.equal(tail('und mehr', '.'), '. und mehr');
    assert.equal(tail('، ثم'), '، ثم');
    assert.equal(tail('', '.'), '.');
});

test('a list gives its entries the width of the card, and a file field stops at the row', () => {
    const lists = css('surface').filter((r) => /\.settings-list\)?$/.test(r.selector.trim()) && /display: grid/.test(r.body));
    assert.ok(lists.length >= 2, String(lists.length));
    for (const r of lists) assert.match(r.body, /grid-template-columns: minmax\(0, 1fr\)/, r.selector);
    const all = css('components');
    assert.equal(valueAt(all, 'input[type="file"]', 'max-inline-size', 390), '100%');
    assert.equal(valueAt(all, '.cluster > label', 'max-inline-size', 390), '100%');
    const accounts = read('resources/js/Components/Organizations/OrgAccountsSection.vue');
    for (const cls of ['.oac-list', '.oac-account', '.oac-add', '.oac-services, .oac-service-list']) {
        const at = accounts.indexOf('\n' + cls + ' {');
        assert.match(accounts.slice(at, accounts.indexOf('}', at)), /minmax\(0, 1fr\)/, cls);
    }
});

test('one short word does not serve nouns of different gender', () => {
    const me = catalogue('es', 'c_me');
    // Today: tasks (feminine), mails and questions (masculine) share the badge.
    assert.doesNotMatch(me.none_now, /ningun|algun/i);
    assert.doesNotMatch(catalogue('es', 'c_plainwords').none, /ningun/i);
    const uses = { 'Personal/Tasks': 'c_me.tasks_projects_all', 'Personal/Notes': 'c_me.note_shared', 'Economy/Market': 'c_economy.work.posting_' };
    for (const [page, key] of Object.entries(uses)) assert.ok(read(`resources/js/Pages/${page}.vue`).includes(key), page);
    const project = read('resources/js/Pages/Personal/Project.vue');
    assert.match(project, /c_me\.task_done/);
    assert.match(project, /c_me\.task_open/);
    // A state of an account is a word about the account, not a leftover of another text.
    const f = catalogue('es', 'c_frame');
    assert.notEqual(f.state_needs, f.state_off);
});

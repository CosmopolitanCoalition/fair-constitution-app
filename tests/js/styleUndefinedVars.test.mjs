// node --test tests/js/styleUndefinedVars.test.mjs
//
// THE STYLE FOUNDATION. Pins: every CSS variable that is read is defined somewhere, the card, form,
// list, pill and notice rules work with no Settings frame around them, the Settings frame still
// switches the same rules on, and a plain control inside PageScaffold gets the shared look from
// rules that carry no weight.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { PER_ELEMENT, scanUndefinedVars } from '../../scripts/style/undefined-css-vars.mjs';

const root = new URL('../../', import.meta.url);
const read = (path) => readFile(new URL(path, root), 'utf8');

test('no CSS variable is read without a definition', () => {
    const missing = scanUndefinedVars();
    const lines = missing.map((row) => `${row.name} (${row.files.join(', ')})`);
    assert.deepEqual(lines, [], 'define the name in resources/css/cga/tokens.css or use an existing token');
});

test('the per-element list stays short and each name is still read', async () => {
    assert.deepEqual(PER_ELEMENT, ['--klass', '--d'], 'a new per-element name is added on purpose, with a reason beside it');
    const sheet = await read('resources/css/cga/components-v2.css');
    for (const name of PER_ELEMENT) assert.ok(sheet.includes(`var(${name},`), `${name} is read with a fallback`);
});

test('the size, scale and breakpoint tokens exist', async () => {
    const tokens = await read('resources/css/cga/tokens.css');
    for (const name of ['--target-min', '--ui-scale', '--bp-sm', '--bp-md', '--bp-lg', '--bp-xl', '--bp-2xl', '--bp-tv', '--space-7']) {
        assert.match(tokens, new RegExp(`\\n\\s*${name}:\\s*[^;]+;`), `${name} is defined`);
    }
});

test('an alias points at a token and never at a fixed colour', async () => {
    const tokens = await read('resources/css/cga/tokens.css');
    const start = tokens.indexOf('ALIASES');
    const block = tokens.slice(start, tokens.indexOf('--ease-standard', start));
    const rows = [...block.matchAll(/\n\s*(--[a-z0-9-]+):\s*([^;]+);/g)];
    assert.ok(rows.length >= 20, 'the alias block is present');
    for (const [, name, value] of rows) {
        assert.match(value, /var\(--/, `${name} reads a token`);
        assert.doesNotMatch(value, /#[0-9a-f]{3,8}\b|rgba?\(/i, `${name} holds no fixed colour`);
    }
});

test('the shared rules load before the Settings frame rules', async () => {
    const app = await read('resources/css/app.css');
    const shared = app.indexOf("@import './cga/surface.css' layer(components);");
    const frame = app.indexOf("@import './cga/settings.css' layer(components);");
    assert.ok(shared > 0 && frame > shared);
});

test('a card looks the same with or without the Settings frame', async () => {
    const shared = await read('resources/css/cga/surface.css');
    const frame = await read('resources/css/cga/settings.css');
    assert.match(shared, /\n\.app-setting-card, \.settings-card \{ padding:/, 'the card rule needs no ancestor');
    assert.match(shared, /\n\.app-setting-actions \{/);
    assert.match(shared, /\n\.settings-pill \{/);
    assert.match(shared, /\n\.settings-notice \{/);
    assert.match(shared, /\n\.settings-list \{/);
    // The field, label, button and list rules name all three scopes, so one rule serves every page.
    for (const tail of ['label', 'select', 'textarea', '.btn', 'table', 'fieldset']) {
        for (const scope of ['.settings', '.app-setting-card', '.settings-card']) {
            assert.ok(new RegExp(`(^|[,\\n]\\s*)${(scope + ' ' + tail).replace(/[.>]/g, '\\$&')}\\s*[,{]`, 'm').test(shared), `${scope} ${tail} is in the shared sheet`);
        }
    }
    // Lists: every list inside the Settings frame is a row list. In a card on another page only a
    // list with no class, or .settings-list, takes the row look, so a page's own tile grid keeps its design.
    const own = ':where(:not([class]), .settings-list)';
    for (const tail of ['', ' > li']) {
        assert.ok(shared.includes(`\n.settings ul${tail}, .app-setting-card ul${own}${tail}, .settings-card ul${own}${tail} {`), `the list rule ul${tail} covers the three scopes`);
    }
    assert.doesNotMatch(shared, /\.(app-setting-card|settings-card) ul( > li)?\s*[,{>]/, 'no card rule restyles a list that has its own class');
    // The Settings frame sheet keeps only the frame: no card, field or list rule is left in it.
    assert.doesNotMatch(frame, /\.app-setting-card\s*[,{]/);
    assert.doesNotMatch(frame, /\.settings (label|select|textarea|ul|table|form)\b/);
    assert.doesNotMatch(frame, /\.settings-(pill|notice|list)\b/);
});

test('a plain control inside PageScaffold gets the shared look from weightless rules', async () => {
    const scaffold = await read('resources/js/Components/Surface/PageScaffold.vue');
    assert.match(scaffold, /<div class="stack page-scaffold">/);
    const shared = await read('resources/css/cga/surface.css');
    const rules = shared.split('\n').filter((line) => line.includes('.page-scaffold') && line.includes('{'));
    assert.ok(rules.length >= 5);
    // Every selector part sits inside :where(), so a class or a scoped style always wins.
    // Lane F29-W2: the same defaults reach a CivicPage and an organization page, where a plain button had no look.
    for (const line of rules) assert.ok(line.startsWith(':where(.page-scaffold, .civ-page, .app-shell--sp-organizations .frame-page) :where('), line);
    for (const tag of ['button:not([class])', 'select:not([class])', 'textarea:not([class])', 'input:not([class])']) {
        assert.ok(shared.includes(tag), `${tag} has a default`);
    }
});

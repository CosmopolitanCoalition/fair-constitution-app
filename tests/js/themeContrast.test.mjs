// node --test tests/js/themeContrast.test.mjs
//
// W-0583 pin: the dark and the light theme. Every text and surface pair of both themes meets
// its contrast limit, the light set has a value for every themed token, the two copies of the
// light set are the same, no component rule reads a raw gold step or sets a theme token, and
// the page side of the theme (the root attribute, the settings card) is wired.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { LIMITS, THEMED, failures, measure, pairs, readThemes, shapeFaults } from '../../scripts/style/theme-contrast.mjs';
import { THEME_BAR_COLOURS, THEME_CHOICES, applyTheme, normalTheme, pageTheme, rootThemeValue } from '../../resources/js/lib/theme.js';

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (rel) => readFileSync(root + rel, 'utf8');

test('no text and surface pair is below its limit in either theme', () => {
    const rows = failures();
    assert.ok(rows.length >= 2 * pairs().length);
    const low = rows.filter((r) => !r.ok).map((r) => `${r.theme}: ${r.label} = ${r.ratio.toFixed(2)} (limit ${r.limit})`);
    assert.deepEqual(low, []);
});

test('the limits are the agreed ones', () => {
    assert.equal(LIMITS.body, 7);
    assert.equal(LIMITS.secondary, 4.5);
    assert.equal(LIMITS.edgeStrongLight, 3);
    // Body copy is held to the body limit on every token surface, in both themes.
    const body = pairs().filter(([, , kind]) => kind === 'body').map(([, , , label]) => label);
    for (const surface of ['--gov-bg', '--gov-surface', '--gov-surface-2', '--gov-surface-subtle']) {
        for (const text of ['--gov-fg', '--gov-fg-strong', '--gov-fg-muted']) assert.ok(body.includes(`${text} on ${surface}`), `${text} on ${surface}`);
    }
});

test('the theme file has the agreed shape and a light value for every themed token', () => {
    assert.deepEqual(shapeFaults(), []);
    const { chosenSet, followSet } = readThemes();
    assert.equal(chosenSet.size, followSet.size);
    for (const name of THEMED) assert.ok(chosenSet.has(name), `${name} has a light value`);
});

test('the light page is light and the dark page is dark', () => {
    const { dark, light } = readThemes();
    const white = '#ffffff', black = '#000000';
    const withEnds = (set) => new Map([...set, ['--t-white', white], ['--t-black', black]]);
    // A light ground is far from black and close to white. The dark ground is the reverse.
    assert.ok(measure('var(--t-black)', 'var(--gov-bg)', withEnds(light)) > 15);
    assert.ok(measure('var(--t-white)', 'var(--gov-bg)', withEnds(light)) < 1.3);
    assert.ok(measure('var(--t-white)', 'var(--gov-bg)', withEnds(dark)) > 15);
    // The light neutrals lean toward the accent: each has a little chroma at the purple hue.
    for (const name of ['--gov-bg', '--gov-surface', '--gov-surface-2', '--gov-border', '--gov-fg', '--gov-fg-muted']) {
        const m = light.get(name).match(/^oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)$/);
        assert.ok(m, `${name} is an oklch value`);
        assert.ok(Number(m[2]) > 0 && Number(m[2]) <= 0.04, `${name} has a slight hue`);
        assert.equal(Number(m[3]), 325, `${name} leans to the accent hue`);
    }
});

test('the dark set is on the bare root and the theme file is loaded after it', () => {
    const tokens = read('resources/css/cga/tokens.css');
    assert.match(tokens, /\n:root \{/);
    assert.doesNotMatch(tokens, /data-theme=/, 'tokens.css holds the dark set only');
    const app = read('resources/css/app.css');
    const base = app.indexOf("@import './cga/tokens.css' layer(base);");
    const light = app.indexOf("@import './cga/theme-light.css' layer(base);");
    assert.ok(base > 0 && light > base);
});

test('no component sheet sets a theme token, reads a raw gold step as a theme colour, or names a theme', () => {
    for (const rel of ['resources/css/cga/components.css', 'resources/css/cga/components-v2.css', 'resources/css/cga/surface.css', 'resources/css/cga/settings.css']) {
        const sheet = read(rel).replace(/\/\*[\s\S]*?\*\//g, '');
        assert.doesNotMatch(sheet, /(^|[;{\s])--(gov|status|adm|rank|xp|shadow)-[a-z0-9-]+\s*:/, `${rel} sets no theme token`);
        assert.doesNotMatch(sheet, /data-theme|prefers-color-scheme/, `${rel} holds no theme block`);
        assert.doesNotMatch(sheet, /var\(--cc-gold-(300|600)\)/, `${rel} reads gold through the --gov-gold tokens`);
        assert.doesNotMatch(sheet, /#[0-9a-fA-F]{3,8}\b|rgba?\(/, `${rel} holds no fixed colour`);
        assert.doesNotMatch(sheet, /[\s(,](white|black)[\s),;]/, `${rel} names no colour by word`);
    }
    // The gold button is the one fixed-gold surface: dark ink on gold reads in both themes.
    const components = read('resources/css/cga/components.css');
    const gold = [...components.matchAll(/var\(--cc-gold-400\)/g)].length;
    assert.equal(gold, 1, 'only .btn--gold:hover reads gold-400 directly');
});

test('a choice becomes the right root attribute', () => {
    assert.deepEqual(THEME_CHOICES, ['light', 'dark', 'device']);
    assert.equal(rootThemeValue('light'), 'light');
    assert.equal(rootThemeValue('dark'), 'dark');
    assert.equal(rootThemeValue('device'), null);
    // A guest has no choice. An unknown value is read as follow the device.
    assert.equal(rootThemeValue(null), null);
    assert.equal(normalTheme('blue'), 'device');

    const attrs = new Map();
    const tag = (bar) => { const own = new Map([['data-theme-bar', bar]]); return { getAttribute: (k) => own.get(k) ?? null, setAttribute: (k, v) => own.set(k, v) }; };
    const tags = [tag('dark'), tag('light')];
    const doc = {
        documentElement: { setAttribute: (k, v) => attrs.set(k, v), removeAttribute: (k) => attrs.delete(k), getAttribute: (k) => attrs.get(k) ?? null },
        querySelectorAll: () => tags,
    };
    assert.equal(applyTheme('light', doc), 'light');
    assert.equal(attrs.get('data-theme'), 'light');
    assert.equal(pageTheme(doc), 'light');
    assert.deepEqual(tags.map((t) => t.getAttribute('content')), [THEME_BAR_COLOURS.light, THEME_BAR_COLOURS.light]);
    assert.equal(applyTheme('device', doc), 'device');
    assert.equal(attrs.has('data-theme'), false);
    assert.deepEqual(tags.map((t) => t.getAttribute('content')), [THEME_BAR_COLOURS.dark, THEME_BAR_COLOURS.light]);
    assert.equal(applyTheme(null, doc), 'device');
    assert.equal(applyTheme('dark', doc), 'dark');
    assert.deepEqual(tags.map((t) => t.getAttribute('content')), [THEME_BAR_COLOURS.dark, THEME_BAR_COLOURS.dark]);
});

test('the server writes the theme on the root before the first paint and the app keeps it right', () => {
    const blade = read('resources/views/app.blade.php');
    assert.match(blade, /ThemeChoice::stamp\(data_get\(\$page \?\? \[\], 'props\.theme'\)\)/);
    assert.match(blade, /<html lang="\{\{ \$locale \}\}" dir="\{\{ \$dir \}\}"@if \(\$themeStamp\) data-theme="\{\{ \$themeStamp \}\}"@endif @foreach \(\$lookAttributes as \$name => \$value\)/);
    assert.equal([...blade.matchAll(/<meta name="theme-color" data-theme-bar="(dark|light)"/g)].length, 2);
    for (const colour of Object.values(THEME_BAR_COLOURS)) assert.ok(blade.includes(`'${colour}'`), `${colour} is the same in the page template`);
    // Lane A0: the theme is one of the look values. useAppearance applies it with the others (through applyTheme).
    const app = read('resources/js/app.js');
    assert.match(app, /startAppearance\(props\.initialPage\?\.props\)/);
    assert.match(app, /router\.on\('success', \(event\) => syncAppearance\(event\.detail\.page\?\.props\)\)/);
    assert.match(read('resources/js/composables/useAppearance.js'), /applyTheme\(/);
    assert.match(read('app/Http/Middleware/HandleInertiaRequests.php'), /'theme' => fn \(\) => \\App\\Support\\Appearance::sharedTheme\(/);
});

test('the settings card offers the three choices in plain words', () => {
    const card = read('resources/js/Components/Settings/ThemeChoice.vue');
    const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const used = new Set([...card.matchAll(/c_personal\.(lth_[a-z_]+)/g)].map((m) => m[1]));
    assert.ok(used.size >= 6);
    for (const key of used) {
        assert.equal(typeof catalogue[key], 'string', `c_personal.${key} is missing`);
        assert.doesNotMatch(catalogue[key], /—/, `c_personal.${key} holds an em-dash`);
    }
    for (const value of THEME_CHOICES) assert.ok(card.includes(`value: '${value}'`), `the card offers ${value}`);
    assert.match(card, /csrfFetch\('\/settings\/theme', \{ method: 'PUT'/);
    assert.doesNotMatch(card, /<style/, 'the card uses the shared card and radio rules');
    assert.match(read('routes/web.php'), /throttle:30,1,lth-save/);
});

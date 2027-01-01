// node --test tests/js/appearance.test.mjs
//
// Lane A0, the appearance foundation. Pins: the one owner (composables/useAppearance.js) works out
// the values in the agreed order and writes the agreed root attributes; the screen class follows
// the device mode; TV focus acts on a TV screen only; the token sheet holds every scheme with a
// light copy that covers its dark keys; the server, the inline boot script and the composable hold
// the same lists; the settings section uses catalogue keys that exist.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    APPEARANCE_DEFAULTS, APPEARANCE_OPTIONS, applyAppearance, cleanLook, resolveAppearance, rootAttributes,
} from '../../resources/js/composables/useAppearance.js';
import { SCREEN_CLASSES, detectDeviceMode, screenClassOf } from '../../resources/js/lib/deviceMode.js';
import { tvFocusKey, tvFocusOn } from '../../resources/js/lib/tvFocus.js';

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (rel) => readFileSync(root + rel, 'utf8');

test('the lists are the agreed ones', () => {
    assert.deepEqual(APPEARANCE_OPTIONS, {
        theme: ['light', 'dark', 'device'],
        contrast: ['normal', 'high'],
        scheme: ['standard', 'blue-orange', 'magenta-teal', 'shades'],
        text: ['normal', 'large', 'largest'],
        clock: ['language', 'iso'],
        units: ['metric', 'imperial'],
    });
    assert.deepEqual(APPEARANCE_DEFAULTS, { theme: 'device', contrast: 'normal', scheme: 'standard', text: 'normal', clock: 'language', units: 'metric' });
    assert.deepEqual(SCREEN_CLASSES, ['touch', 'monitor', 'tv']);
    assert.deepEqual(cleanLook({ theme: 'blue', scheme: 'shades', other: 1, text: 'largest' }), { scheme: 'shades', text: 'largest' });
    assert.deepEqual(cleanLook(null), {});
});

test('the person\'s choice wins, then the browser copy, then the box default', () => {
    const prop = { values: { theme: 'light', contrast: 'high', scheme: 'standard', text: 'large' }, chosen: { theme: 'light' }, box: { text: 'large', contrast: 'high' } };
    const kept = { theme: 'dark', scheme: 'shades', text: 'largest' };
    assert.deepEqual(resolveAppearance(prop, kept), { theme: 'light', contrast: 'high', scheme: 'shades', text: 'largest', clock: 'language', units: 'metric' });
    // No server prop: the browser copy over the defaults (a guest before the first answer).
    assert.deepEqual(resolveAppearance(null, { contrast: 'high' }), { ...APPEARANCE_DEFAULTS, contrast: 'high' });
    // A shared display keeps no copy of its own.
    assert.deepEqual(resolveAppearance({ ...prop, display: true }, kept), { ...prop.values, clock: 'language', units: 'metric' });
});

test('the values become the root attributes', () => {
    assert.deepEqual(rootAttributes({ theme: 'device', contrast: 'high', scheme: 'magenta-teal', text: 'large' }),
        { 'data-theme': null, 'data-contrast': 'high', 'data-scheme': 'magenta-teal', 'data-text': 'large' });
    assert.equal(rootAttributes({ theme: 'dark' })['data-theme'], 'dark');
    assert.equal(rootAttributes({ scheme: 'neon' })['data-scheme'], 'standard');

    const attrs = new Map();
    const doc = {
        documentElement: { setAttribute: (k, v) => attrs.set(k, v), removeAttribute: (k) => attrs.delete(k), getAttribute: (k) => attrs.get(k) ?? null },
        querySelectorAll: () => [],
    };
    applyAppearance({ theme: 'light', contrast: 'high', scheme: 'shades', text: 'largest' }, doc);
    assert.deepEqual(Object.fromEntries(attrs), { 'data-theme': 'light', 'data-contrast': 'high', 'data-scheme': 'shades', 'data-text': 'largest' });
    applyAppearance({ theme: 'device' }, doc);
    assert.equal(attrs.has('data-theme'), false);
    assert.equal(attrs.get('data-scheme'), 'standard');
});

test('the screen class follows the device mode; a paired display follows its real screen', () => {
    assert.equal(screenClassOf('phone'), 'touch');
    assert.equal(screenClassOf('tablet'), 'touch');
    assert.equal(screenClassOf('car'), 'touch');
    assert.equal(screenClassOf('desktop'), 'monitor');
    assert.equal(screenClassOf('tv'), 'tv');
    assert.equal(screenClassOf('unknown'), 'monitor');
    assert.equal(detectDeviceMode({ width: 1024, height: 600, coarse: true, fine: false }), 'tablet');
    assert.equal(detectDeviceMode({ width: 1920, coarse: false, fine: true, tv: true }), 'tv');
    assert.equal(detectDeviceMode({ width: 1920, coarse: false, fine: true }), 'desktop');
    // A laptop paired as a display is a monitor; a 7-inch touch screen is touch; a remote-driven screen is a TV.
    assert.equal(screenClassOf(detectDeviceMode({ width: 1366, coarse: false, fine: true, display: true })), 'monitor');
    assert.equal(screenClassOf(detectDeviceMode({ width: 1024, height: 600, coarse: true, fine: false, display: true })), 'touch');
    assert.equal(detectDeviceMode({ width: 1920, coarse: false, fine: false, display: true }), 'tv');
    assert.equal(detectDeviceMode({ width: 1024, coarse: false, fine: false, display: true }), 'tv');
    assert.equal(detectDeviceMode({ width: 1920, coarse: false, fine: true, display: true, agent: 'Mozilla/5.0 (SMART-TV; Tizen 6.0)' }), 'tv');
});

test('TV focus acts on a TV screen only', () => {
    const doc = (screen) => ({ documentElement: { dataset: { screen } }, activeElement: null, querySelector: () => null, querySelectorAll: () => [], body: {} });
    const key = { key: 'ArrowRight', defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    assert.equal(tvFocusOn(doc('tv')), true);
    assert.equal(tvFocusOn(doc('monitor')), false);
    assert.equal(tvFocusKey({ ...key }, doc('monitor'), {}), null);
    assert.equal(tvFocusKey({ ...key }, doc('touch'), {}), null);
    // A key already handled is left alone, so the shell's host and this helper never move twice.
    assert.equal(tvFocusKey({ ...key, defaultPrevented: true }, doc('tv'), {}), null);
});

test('the token sheet holds every scheme and contrast, with light copies that cover the dark keys', () => {
    const css = read('resources/css/cga/appearance.css').replace(/\/\*[\s\S]*?\*\//g, '');
    const blockOf = (selector) => {
        const at = css.indexOf(selector + ' {');
        assert.ok(at >= 0, `${selector} is in appearance.css`);
        const body = css.slice(at, css.indexOf('}', at));
        return new Map([...body.matchAll(/(--[a-z0-9-]+):\s*([^;]+);/g)].map((m) => [m[1], m[2].trim()]));
    };
    for (const [attr, value] of [['data-scheme', 'blue-orange'], ['data-scheme', 'magenta-teal'], ['data-scheme', 'shades'], ['data-contrast', 'high']]) {
        const sel = `[${attr}='${value}']`;
        const dark = blockOf(`:root${sel}`);
        const follow = blockOf(`:root:not([data-theme='dark'])${sel}`);
        const light = blockOf(`:root[data-theme='light']${sel}`);
        assert.deepEqual([...follow], [...light], `${value}: the two light copies are the same`);
        for (const key of dark.keys()) {
            if (key.startsWith('--adm-')) continue;
            assert.ok(light.has(key), `${value}: ${key} has a light value`);
        }
    }
    assert.match(css, /:root\[data-text='large'\] \{ --text-scale: 1\.15; \}/);
    assert.match(css, /:root\[data-text='largest'\] \{ --text-scale: 1\.3; \}/);
    assert.match(css, /:root\[data-screen='tv'\] \{ --focus-ring-width: 5px;/);
    assert.match(read('resources/css/cga/device-modes.css'), /font-size: calc\(100% \* var\(--ui-scale\) \* var\(--text-scale, 1\)\);/);

    const app = read('resources/css/app.css');
    const order = ['theme-light.css', 'appearance.css', 'device-modes.css', 'appearance-shapes.css'].map((f) => app.indexOf(`@import './cga/${f}'`));
    assert.ok(order.every((at, i) => at > 0 && (i === 0 || at > order[i - 1])), 'appearance sheets load after the theme and the device modes');
});

test('in shades every shared state shows a shape, and the shapes sheet sets no colour', () => {
    const css = read('resources/css/cga/appearance-shapes.css').replace(/\/\*[\s\S]*?\*\//g, '');
    for (const cls of ['badge--success', 'badge--warning', 'badge--danger', 'badge--info', 'pill--live', 'pill--wait', 'pill--vote']) {
        assert.match(css, new RegExp(`\\[data-scheme='shades'\\][^{]*\\.${cls}[^{]*::before`), `${cls} gets a mark`);
    }
    assert.doesNotMatch(css, /#[0-9a-fA-F]{3,8}\b|rgba?\(/);
    assert.doesNotMatch(css, /(^|[;{\s])--(gov|status)-[a-z0-9-]+\s*:/);
});

test('the server, the boot script and the composable hold the same lists', () => {
    const php = read('app/Support/Appearance.php');
    const list = (name) => [...php.match(new RegExp(`'${name}' => \\[([^\\]]*)\\]`))[1].matchAll(/'([a-z-]+)'/g)].map((m) => m[1]);
    assert.deepEqual(list('contrast'), APPEARANCE_OPTIONS.contrast);
    assert.deepEqual(list('scheme'), APPEARANCE_OPTIONS.scheme);
    assert.deepEqual(list('text'), APPEARANCE_OPTIONS.text);
    assert.deepEqual(list('clock'), APPEARANCE_OPTIONS.clock);
    assert.deepEqual(list('units'), APPEARANCE_OPTIONS.units);
    const blade = read('resources/views/app.blade.php');
    for (const [field, values] of Object.entries(APPEARANCE_OPTIONS)) {
        assert.ok(blade.includes(`${field}: [${values.map((v) => `'${v}'`).join(', ')}]`), `the boot script lists ${field}`);
    }
    assert.match(blade, /cga\.appearance/);
    assert.match(blade, /cga\.deviceMode/);
    assert.match(read('resources/js/composables/useAppearance.js'), /APPEARANCE_KEY = 'cga\.appearance'/);
    assert.match(read('routes/web.php'), /prefix\('settings\/appearance'\)/);
});

test('the Seeing and hearing section uses catalogue keys that exist, in plain words', () => {
    const card = read('resources/js/Components/Settings/AppearanceSettings.vue');
    const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const used = new Set([...card.matchAll(/c_personal\.(apc_[a-z_]+)/g)].map((m) => m[1]).filter((k) => !k.endsWith('_')));
    for (const cls of SCREEN_CLASSES) used.add(`apc_screen_${cls}`);
    assert.ok(used.size >= 40);
    for (const key of used) {
        assert.equal(typeof catalogue[key], 'string', `c_personal.${key} is missing`);
        assert.doesNotMatch(catalogue[key], /—/, `c_personal.${key} holds an em-dash`);
    }
    assert.match(card, /role="radiogroup"/);
    assert.match(card, /role="radio"/);
    assert.match(read('resources/js/Pages/Personal/Settings.vue'), /<AppearanceSettings \/>/);
});

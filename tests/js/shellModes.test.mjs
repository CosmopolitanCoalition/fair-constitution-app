// node --test tests/js/shellModes.test.mjs
//
// ONE SHELL, FIVE DEVICE MODES (W-0580, W-0581). Pins:
//   - each mode gives the right form of the shell menu,
//   - the entries and the mark of the current page are the same in all five,
//   - a mode set by hand is kept on the device, and a paired car screen stays a car,
//   - one shell draws every mode, and one component draws the menu,
//   - the sizes per mode are set in device-modes.css and the shared classes read them.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { DEVICE_MODES, DEVICE_MODE_KEY } from '../../resources/js/lib/deviceMode.js';
import {
    MENU_FORMS, MODE_CHOICES, choiceToMode, choiceValue, currentEntryId, isBarForm, menuEntries, menuForm,
} from '../../resources/js/Layouts/shellMenu.js';
import { PLAYER_NAV } from '../../resources/js/registry/surfaces.js';

const read = (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');

test('each mode gives the right menu form', () => {
    assert.equal(menuForm('phone'), 'bottom-bar');
    assert.equal(menuForm('tablet'), 'side-rail');
    assert.equal(menuForm('desktop'), 'side-rail');
    assert.equal(menuForm('tv'), 'large-bar');
    assert.equal(menuForm('car'), 'very-large-bar');
    // Every mode has a form, and there is no form for a mode that does not exist.
    assert.deepEqual(Object.keys(MENU_FORMS).sort(), [...DEVICE_MODES].sort());
    assert.equal(menuForm('watch'), 'side-rail');
    assert.deepEqual(DEVICE_MODES.filter((m) => isBarForm(menuForm(m))), ['phone', 'tv', 'car']);
});

test('the entries come from the page registry and are the same in all five modes', async () => {
    const entries = menuEntries({ offPaths: [] });
    assert.deepEqual(entries.map((e) => e.id), PLAYER_NAV.map((e) => e.id));
    assert.deepEqual(entries.map((e) => e.href), PLAYER_NAV.map((e) => e.href));
    // The list has no mode input: the function takes the session only.
    assert.equal(menuEntries.length <= 1, true);
    // The component draws that one list once, whatever the form, and the form is only a class.
    const menu = await read('resources/js/Components/ShellV2/MenuNav.vue');
    assert.equal((menu.match(/v-for="item in shellEntries"/g) || []).length, 1);
    assert.match(menu, /const shellEntries = computed\(\(\) => menuEntries\(\{ offPaths: page\.props\.nodeKits\?\.off_paths, carPages: page\.props\.car\?\.pages \}\)\)/);
    assert.match(menu, /:class="'shell-menu--' \+ form"/);
    assert.match(menu, /const form = computed\(\(\) => menuForm\(mode\.value\)\)/);
    const shellPart = menu.slice(menu.indexOf('<nav v-if="placement === \'shell\'"'), menu.indexOf('<nav v-else'));
    assert.doesNotMatch(shellPart, /v-if="[^"]*\b(mode|form|isPhone|isCar|isTenFoot)\b/, 'no entry is shown or hidden by the mode');
});

test('a kit that is switched off has no entry', () => {
    const gone = PLAYER_NAV.find((e) => e.href && e.href !== '/');
    const left = menuEntries({ offPaths: [gone.href.split('?')[0]] }).map((e) => e.id);
    assert.equal(left.includes(gone.id), false);
    assert.ok(left.length >= 1 && left.length < PLAYER_NAV.length);
});

test('a paired car screen keeps its short set of pages', () => {
    const car = menuEntries({ carPages: [{ id: 'assistant', href: '/car' }, { id: 'media', href: '/media' }] });
    assert.deepEqual(car.map((e) => [e.id, e.href, e.labelKey]), [
        ['assistant', '/car', 'c_personal.dvs_car_assistant'],
        ['media', '/media', 'c_personal.dvs_car_media'],
    ]);
    assert.equal(currentEntryId(car, { navId: 'home', path: '/media/albums?x=1' }), 'media');
    // An empty set is not a car set: the registry entries are used.
    assert.equal(menuEntries({ carPages: [] }).length, PLAYER_NAV.length);
});

test('the current page has one mark, by one rule', async () => {
    const entries = menuEntries();
    const first = entries[0];
    assert.equal(currentEntryId(entries, { navId: first.id, path: '/elsewhere' }), first.id);
    assert.equal(currentEntryId(entries, { navId: 'no-such-entry', path: first.href + '?a=1' }), first.id);
    assert.equal(currentEntryId(entries, { navId: null, path: '/no/such/page' }), null);
    const menu = await read('resources/js/Components/ShellV2/MenuNav.vue');
    assert.match(menu, /:aria-current="currentId === item\.id \? 'page' : undefined"/);
    const css = await read('resources/css/cga/device-modes.css');
    // One rule marks the current entry. It names no mode and no form.
    const marks = css.match(/[^{}]*\.shell-menu-item\[aria-current="page"\][^{}]*\{/g) || [];
    assert.equal(marks.length, 1);
    assert.doesNotMatch(marks[0], /data-device|app-shell--/);
});

test('the control offers automatic and the five modes', async () => {
    assert.deepEqual(MODE_CHOICES, ['auto', 'phone', 'tablet', 'desktop', 'tv', 'car']);
    assert.equal(choiceValue(null), 'auto');
    assert.equal(choiceValue('tv'), 'tv');
    assert.equal(choiceToMode('auto'), null);
    assert.equal(choiceToMode('car'), 'car');
    assert.equal(choiceToMode('fridge'), null);
    const menu = await read('resources/js/Components/ShellV2/MenuNav.vue');
    assert.match(menu, /v-for="choice in MODE_CHOICES"/);
    assert.match(menu, /setDeviceMode\(choiceToMode\(event\.target\.value\)\)/);
    const words = JSON.parse(await read('resources/js/i18n/locales/en/c_personal.json'));
    for (const choice of MODE_CHOICES) assert.ok(words['shm_mode_' + choice], choice);
    for (const key of ['shm_menu', 'shm_mode_label', 'shm_mode_hint', 'shm_reply']) assert.ok(words[key], key);
});

test('a mode set by hand is kept on the device, and a paired car screen stays a car', async () => {
    const kept = new Map();
    const root = { dataset: {} };
    globalThis.window = {
        innerWidth: 1440,
        innerHeight: 900,
        navigator: { userAgent: 'Mozilla/5.0 (X11; Linux x86_64)' },
        matchMedia: (query) => ({ matches: /any-pointer: fine|any-hover: hover/.test(query) }),
        addEventListener() {},
        localStorage: {
            getItem: (k) => (kept.has(k) ? kept.get(k) : null),
            setItem: (k, v) => kept.set(k, String(v)),
            removeItem: (k) => kept.delete(k),
        },
    };
    globalThis.document = { documentElement: root };
    try {
        // A fresh copy of the module stands for a page load.
        const load = (n) => import('../../resources/js/lib/deviceMode.js?load=' + n);
        const first = await load(1);
        first.startDeviceMode();
        assert.equal(root.dataset.device, 'desktop');
        first.setDeviceMode('tv');
        assert.equal(root.dataset.device, 'tv');
        assert.equal(kept.get(DEVICE_MODE_KEY), 'tv');

        const second = await load(2);
        second.startDeviceMode();
        assert.equal(second.useDeviceMode().mode.value, 'tv', 'the choice is read again on the next page load');
        assert.equal(second.useDeviceMode().detected.value, 'desktop');
        assert.equal(root.dataset.device, 'tv');

        // A paired car screen is a car, whatever was chosen by hand.
        second.startDeviceMode({ car: true });
        assert.equal(root.dataset.device, 'car');
        assert.equal(second.useDeviceMode().carSession.value, true);
        second.startDeviceMode({ car: false });
        assert.equal(root.dataset.device, 'tv');

        // Automatic removes the kept choice.
        second.setDeviceMode(null);
        assert.equal(kept.has(DEVICE_MODE_KEY), false);
        assert.equal(root.dataset.device, 'desktop');
        const third = await load(3);
        third.startDeviceMode();
        assert.equal(third.useDeviceMode().mode.value, 'desktop');
    } finally {
        delete globalThis.window;
        delete globalThis.document;
    }
});

test('one shell draws every mode and starts the device mode', async () => {
    const shell = await read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /startDeviceMode\(\{ car: carSession\.value \}\)/);
    assert.match(shell, /const carSession = computed\(\(\) => !!page\.props\.car\)/);
    assert.match(shell, /<MenuNav placement="shell"/);
    assert.match(shell, /'app-shell--bar': menuIsBar, 'app-shell--rail': !menuIsBar/);
    // The default frame and the car frame are the same shell.
    for (const name of ['DeviceShell', 'CarShell']) {
        const src = await read(`resources/js/Layouts/${name}.vue`);
        assert.match(src, /<AppShellV2 v-bind="\$attrs"><slot \/><\/AppShellV2>/, name);
        assert.doesNotMatch(src, /<style/, `${name} has no look of its own`);
    }
    // No layout reads the window size itself.
    for (const name of ['AppShellV2', 'DeviceShell', 'CarShell']) {
        assert.doesNotMatch(await read(`resources/js/Layouts/${name}.vue`), /innerWidth|matchMedia/, name);
    }
});

test('sizes are set per mode and the shared classes read them', async () => {
    const css = await read('resources/css/cga/device-modes.css');
    const block = (mode) => css.match(new RegExp(`\\n\\[data-device="${mode}"\\] \\{([^}]*)\\}`))?.[1] ?? '';
    const rem = (mode, name) => Number(block(mode).match(new RegExp(`${name}:\\s*([0-9.]+)`))?.[1]);
    for (const mode of ['phone', 'tablet', 'tv', 'car']) {
        assert.ok(rem(mode, '--target-min') > 0, `${mode} sets --target-min`);
        assert.ok(rem(mode, '--ui-scale') > 0, `${mode} sets --ui-scale`);
    }
    // The size on the screen is the target times the scale. Touch is 48 pixels or more at 16.
    const shown = (mode) => rem(mode, '--target-min') * rem(mode, '--ui-scale') * 16;
    assert.ok(shown('phone') >= 48 && shown('tablet') >= 48);
    assert.ok(rem('tv', '--ui-scale') >= 1.5, 'television text is read from three metres');
    assert.ok(shown('car') > shown('tv') && shown('tv') > shown('phone'), 'the car has the largest targets');
    // Lane A0: the person's text size (--text-scale) multiplies the screen scale.
    assert.match(css, /html\[data-device\] \{\s*font-size: calc\(100% \* var\(--ui-scale\) \* var\(--text-scale, 1\)\);/);
    for (const name of ['.btn', '.field-input', '.select', '.settings-list > li']) {
        const at = css.indexOf(name);
        assert.ok(at > 0, `${name} is named`);
    }
    assert.ok((css.match(/min-block-size: var\(--target-min\)/g) || []).length >= 4);
    assert.doesNotMatch(css, /#[0-9a-fA-F]{3,8}\b|rgb\(|oklch\(\s*[0-9]/, 'colours come from tokens only');
    const app = await read('resources/css/app.css');
    assert.match(app, /@import '\.\/cga\/device-modes\.css' layer\(components\);/);
});

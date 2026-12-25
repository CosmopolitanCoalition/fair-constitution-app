// node --experimental-vm-modules --test tests/js/a11ySetupGuides.test.mjs
//
// The accessibility of the setup, rehearsal, first start and guide pages (W-1110, the sweep of 2026-12-24):
// a page title, one heading, readable fields, no focus behind a bar, no text cut, no sideways scroll at 320.
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const at = (rel) => new URL('../../' + rel, import.meta.url);
const read = (rel) => readFileSync(at(rel), 'utf8');
const PAGES = '/resources/js/Pages/';
// The sheet imports these two with no file ending, which the loader does not resolve.
const LIBS = {
    '@/lib/rehearsalClock': { ...(await import('../../resources/js/lib/rehearsalClock.js')) },
    '@/lib/setupRehearsal': { ...(await import('../../resources/js/lib/setupRehearsal.js')) },
};
const SHEET = 'resources/js/Pages/Setup/RehearsalSheet.vue';

/** This Head keeps its title, so a test can read it. */
const titles = [];
const Head = { props: ['title'], setup: (p) => () => { titles.push(p.title); return null; } };

test('the rehearsal finds the page of every step that has one', async () => {
    const asked = [];
    const loader = createLoader({ stubs: LIBS, globals: { __glob: (p) => { asked.push(p); return {}; } } });
    mount(await loader.load(SHEET), { entries: [] });
    // A relative pattern names the pages of the folder of the file './...', so the key would not match.
    assert.deepEqual(asked, [PAGES + '**/*.vue']);
    const names = new Set();
    for (const f of readdirSync(at('app/Services/Setup/Steps')).filter((x) => x.endsWith('.php'))) {
        for (const m of read('app/Services/Setup/Steps/' + f).matchAll(/'((?:Setup|Node|Personal)\/[A-Za-z0-9/]+)'/g)) names.add(m[1]);
    }
    assert.ok(names.has('Setup/Steps/CommunityData') && names.size > 4, [...names].join());
    for (const n of names) assert.ok(existsSync(at('resources/js/Pages/' + n + '.vue')), n);
});

test('a rehearsal step shows its page, and a step that waits or has no page has the one h1', async () => {
    const page = { render: () => null };
    const loader = createLoader({ stubs: LIBS, globals: { __glob: () => ({ [PAGES + 'Setup/Steps/CommunityData.vue']: async () => page }) } });
    const sheet = await loader.load(SHEET);
    const draw = async (entries, task = null) => { const m = mount(sheet, { entries, task }); await settle(); return m; };
    const of = (id, component) => ({ id, target: { component, props: {} } });
    const h1 = (m) => m.find((n) => n.tag === 'h1').length;

    const found = await draw([of('S3.4', 'Setup/Steps/CommunityData')]);
    assert.doesNotMatch(found.text(), /was not found/);
    const missing = await draw([of('S3.4', 'Setup/Nothing')]);
    assert.match(missing.text(), /Where the community tools run/);
    assert.equal(h1(missing), 1);
    const waits = await draw([of('S8.1', 'Setup/Steps/Stage8')], { state: 'running', label: 'c_rehearsal.dl_title', percent: 0, done: 0, total: 1 });
    assert.equal(waits.find((n) => n.props['data-stage-waits'] !== undefined).length, 1);
    assert.equal(h1(waits), 1);
    // The sheet of all steps has its own h1 (Rehearsal.vue).
    assert.equal(h1(await draw([of('S3.4', 'Setup/Nothing'), of('S4.1', 'Setup/Nothing')])), 0);
});

test('the pages give the browser page a title', async () => {
    const loader = createLoader({
        stubs: { '@inertiajs/vue3': { Head } },
        globals: { document: { documentElement: { classList: { add() {}, remove() {} } }, visibilityState: 'hidden' }, window: {}, setInterval: () => 0, clearInterval() {} },
    });
    const held = mount(await loader.load('resources/js/Pages/Flows/Held.vue'), {});
    assert.deepEqual(titles, ['This box is being set up on another screen']);
    held.unmount();
    for (const rel of ['Flows/Run', 'Setup/Rehearsal', 'Setup/Steps/CommunityData']) {
        assert.match(read(`resources/js/Pages/${rel}.vue`), /<template>\s*<Head :title="pageTitle" \/>/, rel);
    }
    // The first start says what it is; every other guide gives its own name.
    assert.match(read('resources/js/Pages/Flows/Run.vue'), /pageTitle = computed\(\(\) => \(welcome \? tt\('c_firststart\.page_title'\) : t\(props\.definition\.title\)\)\)/);
    assert.equal(JSON.parse(read('resources/js/i18n/locales/en/c_firststart.json')).page_title, 'Welcome and first start');
});

test('a field, a chip or a text never stands on the colour of an edge', () => {
    for (const rel of ['Components/Setup/RehearsalBar', 'Components/Setup/RehearsalNotes']) assert.doesNotMatch(read(`resources/js/${rel}.vue`), /bg-gov-border/, rel);
    assert.doesNotMatch(read('resources/js/Pages/Setup/SetupFlow.vue'), /bg-gov-border text-/);
    assert.doesNotMatch(read('resources/js/Pages/Setup/Steps/CommunityData.vue'), /bg-emerald-600/);
    assert.doesNotMatch(read('resources/js/Components/CosmicAddressPicker.vue'), /(text|bg|border)-gray-/);
});

test('no bar and no long line covers the control that has the focus', () => {
    const bar = read('resources/js/Components/Setup/RehearsalBar.vue');
    assert.match(bar, /class="srh-bar [^"]*lg:sticky lg:top-0/);
    assert.doesNotMatch(bar, /"[^"]*(?<!lg:)\bsticky\b/);
    assert.match(read('resources/js/Pages/Setup/Rehearsal.vue'), /html:has\(\.srh-bar\) \{ scroll-padding-block-start/);
    const run = read('resources/js/Pages/Flows/Run.vue');
    assert.match(run, /\.fs-flow \.fs-asst \{[^}]*max-height: 34dvh;/);
    // A step with no control that is taller than its room is a Tab stop, so the keys scroll it.
    assert.match(run, /:tabindex="scrollStop \? 0 : undefined"/);
});

test('the step card is no second landmark with the name of the heading', () => {
    assert.match(read('resources/js/Components/Setup/StepFrame.vue'), /<section class="wz-card is-now st-card">/);
});

test('a long word wraps: it is not cut and does not widen the page', () => {
    const css = read('resources/css/cga/first-start.css');
    assert.match(css, /\n\.fs-prog-ch \{ min-width: 0; overflow-wrap: anywhere;/);
    assert.doesNotMatch(read('resources/js/Components/SetupStepper.vue'), /truncate/);
    assert.doesNotMatch(read('resources/js/Pages/Setup/Step0_CosmicAddress.vue'), /truncate/);
    assert.match(read('resources/js/Components/Flows/FlowFinder.vue'), /\.flow-find \{[^}]*minmax\(0, 1fr\)/);
    assert.match(read('resources/js/Pages/Learn/Flows.vue'), /\.flow-find-card \{[^}]*minmax\(0, 1fr\)/);
});

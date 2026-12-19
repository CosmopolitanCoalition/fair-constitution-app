// node --test tests/js/learnCoverage.test.mjs
//
// Lane learn-text (W-0708, W-0520). THE LEARN TEXT PIN. Checks that:
//   - the list of pages without Learn text is exactly the pinned list below. A new page needs
//     Learn text. When a page gets Learn text, take it out of the list, so the number only goes down;
//   - every row of registry/pageLearn.js is a registry page with an address, and its pages to go
//     to and its set-up guide exist;
//   - every Learn and guide key exists in the English catalogue, is not empty, and holds no dash
//     and no character vue-i18n reads as code;
//   - every how-to step names a control label that the page itself uses: the control key is in the
//     page component or in a component it imports, and the step text holds its English words;
//   - the set-up documents under docs/guides/assistant/ match the text of the app;
//   - the Learn drawer finds a page row by its address, and the Learn page opens a set-up guide.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { PAGES, pageById } from '../../resources/js/registry/surfaces.js';
import { PAGE_LEARN, pageForUrl, pageLearnCatalogueKeys, pageLearnKeys } from '../../resources/js/registry/pageLearn.js';
import {
    SETUP_GUIDES, SETUP_PAGE_KEYS, setupGuideBySlug, setupGuideForUrl, setupGuideKeys, setupGuidePages,
} from '../../resources/js/lib/assistantSetup.js';
import { learnCoverage, pagesWithoutLearn } from '../../scripts/learn/learn_coverage.mjs';
import { setupDoc, setupDocPath } from '../../scripts/learn/write_setup_docs.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const personal = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));

/* The pages that have no Learn text yet. The list may only get shorter. */
const PINNED_WITHOUT_LEARN = [
    'bills', 'commons-halls', 'commons-square', 'committees', 'department-reporting', 'departments',
    'emergency-powers', 'executive-actions', 'executive-home', 'federation-console', 'first-start', 'front-door',
    'judiciary-home', 'jurisdiction-browser', 'juror-view', 'launchpad', 'operator-node',
    'operator-operations', 'org-mine', 'oversight', 'referendums', 'role-explorer', 'room-new', 'rooms',
    'session-console', 'settings',
    'setup-wizard', 'sign-in-forgot', 'sign-in-verify', 'simworld', 'speaker-tools',
    'support-report', 'tour-index', 'video-manager',
].sort();

/* The areas this lane wrote Learn text for. Every page of them has text. */
const WRITTEN_AREAS = ['workspace', 'settings', 'mynode', 'screens'];

/** Plain text: no dash, no character vue-i18n reads as code. */
function assertPlain(key, value) {
    assert.equal(typeof value, 'string', 'missing key c_personal.' + key);
    assert.ok(value.trim().length > 0, 'empty key c_personal.' + key);
    assert.ok(!/[—–]/.test(value), 'dash in c_personal.' + key);
    assert.ok(!/[@|{}]/.test(value), 'vue-i18n code character in c_personal.' + key);
}

/** The English catalogue of every namespace, flat. */
function englishCatalogue() {
    const dir = path.join(root, 'resources/js/i18n/locales/en');
    const out = {};
    const flat = (obj, prefix) => {
        for (const [k, v] of Object.entries(obj)) {
            if (v && typeof v === 'object') flat(v, prefix + k + '.');
            else out[prefix + k] = v;
        }
    };
    for (const ns of ['c_personal', 'c_app', 'c_node', 'c_loading', 'c_setup', 'c_setupcard', 'c_setupstage8', 'c_setuppersonal', 'c_guestcall', 'c_frame']) {
        const file = path.join(dir, ns + '.json');
        if (existsSync(file)) flat(JSON.parse(readFileSync(file, 'utf8')), ns + '.');
    }
    return out;
}

/** The source of a page component and of the components it imports from @/Components. */
function pageSources(component) {
    const main = read(`resources/js/Pages/${component}.vue`);
    const parts = [main];
    for (const m of main.matchAll(/from\s+'@\/Components\/([^']+\.vue)'/g)) {
        const rel = 'resources/js/Components/' + m[1];
        if (existsSync(path.join(root, rel))) parts.push(read(rel));
    }
    return parts.join('\n');
}

/** The English words of a control key: the catalogue, else the fallback the source gives. */
function controlWords(key, source, catalogue) {
    if (typeof catalogue[key] === 'string') return catalogue[key];
    const esc = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return source.match(new RegExp("t\\(\\s*'" + esc + "'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'"))?.[1] ?? null;
}

test('the pages without Learn text are exactly the pinned list', () => {
    const missing = pagesWithoutLearn();
    const added = missing.filter((id) => !PINNED_WITHOUT_LEARN.includes(id));
    assert.deepEqual(added, [], 'These pages have no Learn text. Write it in registry/pageLearn.js: ' + added.join(', '));
    const done = PINNED_WITHOUT_LEARN.filter((id) => !missing.includes(id));
    assert.deepEqual(done, [], 'These pages have Learn text now. Take them out of PINNED_WITHOUT_LEARN: ' + done.join(', '));
});

test('every page of the personal, settings, node and device areas has Learn text', () => {
    const rows = learnCoverage().filter((row) => WRITTEN_AREAS.includes(row.area));
    assert.ok(rows.length >= 80, 'the coverage reader found only ' + rows.length + ' pages in these areas');
    const bare = rows.filter((row) => !row.covered).map((row) => row.id);
    assert.deepEqual(bare, []);
    for (const id of ['workspace-calendar', 'household', 'node-home', 'settings-sharing', 'device-settings']) {
        assert.ok(rows.find((row) => row.id === id)?.covered, 'no Learn text for ' + id);
    }
});

test('the coverage reader follows routes to their controllers', () => {
    const byId = Object.fromEntries(learnCoverage().map((row) => [row.id, row]));
    assert.equal(byId['workspace-calendar'].component, 'Personal/Calendar');
    assert.equal(byId['node-home'].component, 'Node/Home');
    assert.equal(byId['operator-dns'].surface, 'operator/dns');
    assert.equal(byId['operator-dns'].covered, true);
});

test('every Learn row names a registry page, its pages to go to and its guide', () => {
    for (const [id, row] of Object.entries(PAGE_LEARN)) {
        const page = pageById(id);
        assert.ok(page.href && page.href.startsWith('/'), id + ' has no page address');
        assert.ok(row.controls.length >= 1 && row.controls.length <= 3, id + ' must have one to three steps');
        assert.ok(row.go.length >= 1, id + ' names no page to go to instead');
        for (const go of row.go) assert.ok(pageById(go).href, `${id} goes to ${go}, which has no address`);
        if (row.guide) assert.ok(setupGuideBySlug(row.guide), `${id} names the unknown guide ${row.guide}`);
    }
});

test('every Learn and guide key exists as plain English text', () => {
    const keys = [
        ...pageLearnCatalogueKeys(),
        ...SETUP_GUIDES.flatMap(setupGuideKeys),
        ...SETUP_PAGE_KEYS,
        'lrn_not_title', 'lrn_go_title',
    ];
    assert.ok(keys.length > 600, 'only ' + keys.length + ' keys');
    for (const key of keys) assertPlain(key, personal[key]);
    // Every lrn_ key of the catalogue is used by a row or a guide.
    const used = new Set(keys);
    const unused = Object.keys(personal).filter((k) => k.startsWith('lrn_') && !used.has(k));
    assert.deepEqual(unused, [], 'lrn_ keys no row uses: ' + unused.join(', '));
});

test('every how-to step names a control label of its own page', () => {
    const catalogue = englishCatalogue();
    const components = Object.fromEntries(learnCoverage().map((row) => [row.id, row.component]));
    for (const id of Object.keys(PAGE_LEARN)) {
        const component = components[id];
        assert.ok(component, 'no page component found for ' + id);
        const source = pageSources(component);
        for (const [i, step] of pageLearnKeys(id).steps.entries()) {
            const n = i + 1;
            assert.ok(source.includes(`'${step.control}'`), `${id} step ${n}: the page does not use ${step.control}`);
            const words = controlWords(step.control, source, catalogue);
            assert.ok(words, `${id} step ${n}: ${step.control} has no English words`);
            const text = (personal[step.do.slice(11)] + ' ' + personal[step.detail.slice(11)]).toLowerCase();
            const label = words.toLowerCase().replace(/[.?:]+$/, '');
            assert.ok(text.includes(label), `${id} step ${n}: the text does not name "${words}"`);
        }
    }
});

test('the set-up guides cover the four surfaces and Docker, and their pages exist', () => {
    assert.deepEqual(SETUP_GUIDES.map((g) => g.id), ['app', 'tv', 'speaker', 'phone', 'docker']);
    // W-0770: the installer prints this address for a box with no Docker.
    assert.equal(setupGuideForUrl('/learn?guide=docker')?.id, 'docker');
    assert.equal(setupDocPath(setupGuideBySlug('docker')), 'docs/guides/setup/docker.md');
    for (const guide of SETUP_GUIDES) {
        for (const part of ['need', 'steps', 'check', 'may', 'maynot']) assert.ok(guide[part] >= 2, `${guide.id} ${part} is too short`);
        for (const link of setupGuidePages(guide)) assert.ok(link.href.startsWith('/'), `${guide.id} page ${link.id} has no address`);
        assert.equal(setupGuideForUrl('/learn?guide=' + guide.slug), guide);
    }
    assert.equal(setupGuideForUrl('/learn'), null);
    assert.equal(setupGuideForUrl('/learn?guide=new-owner'), null);
});

test('the set-up documents match the text of the app', () => {
    for (const guide of SETUP_GUIDES) {
        const rel = setupDocPath(guide);
        assert.ok(existsSync(path.join(root, rel)), rel + ' is missing. Run node scripts/learn/write_setup_docs.mjs');
        assert.equal(read(rel), setupDoc(guide), rel + ' is stale. Run node scripts/learn/write_setup_docs.mjs');
    }
    assert.ok(read('docs/README.md').includes('guides/assistant/'), 'docs/README.md does not list the set-up guides');
    // W-0770: every written guide has its own line in the document index.
    for (const guide of SETUP_GUIDES) {
        const rel = setupDocPath(guide).replace(/^docs\//, '');
        if (!rel.startsWith('guides/assistant/')) assert.ok(read('docs/README.md').includes('(' + rel + ')'), 'docs/README.md does not list ' + rel);
    }
});

test('the drawer finds the page row by its address', () => {
    assert.equal(pageForUrl('/workspace/calendar', PAGES)?.id, 'workspace-calendar');
    assert.equal(pageForUrl('/workspace/calendar?week=2', PAGES)?.id, 'workspace-calendar');
    assert.equal(pageForUrl('/household/', PAGES)?.id, 'household');
    assert.equal(pageForUrl('/civic/record?tab=settings', PAGES)?.id, 'profile-settings');
    assert.equal(pageForUrl('/civic/record', PAGES)?.id, 'my-record');
    assert.equal(pageForUrl('/no/such/page', PAGES), null);
});

test('the drawer and the Learn page use the Learn text and the guides', () => {
    const flyout = read('resources/js/Components/ShellV2/LearnFlyout.vue');
    assert.ok(flyout.includes("from '@/registry/pageLearn.js'"));
    assert.ok(flyout.includes('pageLearn.not'));
    const learn = read('resources/js/Pages/Learn/LearnHome.vue');
    assert.ok(learn.includes('<AssistantSetupGuide :guide="setupGuide" />'));
});

test('the setup flow pages have a registry id and Learn text (W-0790)', () => {
    for (const id of ['setup-rehearsal', 'setup-stage', 'setup-walk', 'setup-home', 'setup-bootstrap', 'setup-flow', 'setup-personal']) {
        assert.ok(pageById(id).href.startsWith('/'), id + ' has no address');
        assert.ok(PAGE_LEARN[id], id + ' has no Learn row');
    }
    assert.equal(pageForUrl('/setup/walk/S8.6?page=2', PAGES)?.id, 'setup-walk');
    assert.equal(pageForUrl('/setup/walk/S8.4', PAGES)?.id, 'setup-home');
    assert.equal(pageForUrl('/setup/stage/all', PAGES)?.id, 'setup-stage');
    const rows = Object.fromEntries(learnCoverage().map((row) => [row.id, row]));
    assert.equal(rows['setup-walk'].component, 'Setup/Steps/Stage8');
    assert.equal(rows['setup-stage'].component, 'Setup/StageCard');
});

test('the stage 8 host steps, the money part, the stage pages and the guest pages have Learn text (W-0790)', () => {
    const ids = ['setup-data', 'setup-rules', 'setup-roles', 'setup-host', 'setup-money', 'setup-stage-step',
        'setup-mode', 'setup-operator', 'setup-join', 'guest-call', 'guest-call-after'];
    for (const id of ids) {
        assert.ok(pageById(id).href.startsWith('/'), id + ' has no address');
        assert.ok(PAGE_LEARN[id], id + ' has no Learn row');
    }
    for (const [url, id] of [['/setup/walk/S8.1', 'setup-data'], ['/setup/walk/S8.2', 'setup-rules'], ['/setup/walk/S8.3', 'setup-roles'],
        ['/setup/walk/S8.5', 'setup-host'], ['/setup/walk/S8.4a', 'setup-money'], ['/guest-call', 'guest-call'], ['/guest-call/after', 'guest-call-after']]) {
        assert.equal(pageForUrl(url, PAGES)?.id, id, url);
    }
    // Every stage and step address finds the row of one stage. The overview keeps its own row.
    for (const url of ['/setup/stage/S1', '/setup/stage/S1.1', '/setup/stage/S8.4a', '/setup/stage/G3']) {
        assert.equal(pageForUrl(url, PAGES)?.id, 'setup-stage-step', url);
    }
    assert.equal(pageForUrl('/setup/stage/all', PAGES)?.id, 'setup-stage');
    const rows = Object.fromEntries(learnCoverage().map((row) => [row.id, row]));
    assert.equal(rows['setup-data'].component, 'Setup/Steps/Stage8');
    assert.equal(rows['setup-money'].component, 'Personal/Payments');
    assert.equal(rows['guest-call'].component, 'Invite/GuestJoin');
    assert.equal(rows['guest-call-after'].component, 'Invite/GuestAfter');
});

test('a link on a page opens the Learn drawer (W-0788)', () => {
    const bar = read('resources/js/Components/ShellV2/CmdBar.vue');
    assert.ok(bar.includes('document.addEventListener(LEARN_OPEN_EVENT, onLearnOpen)'));
    assert.ok(bar.includes('document.removeEventListener(LEARN_OPEN_EVENT, onLearnOpen)'));
    const link = read('resources/js/Components/ShellV2/LearnLink.vue');
    assert.ok(link.includes('openLearnDrawer()'));
    assert.ok(read('resources/js/Pages/Setup/Steps/Stage8.vue').includes('<LearnLink'));
});

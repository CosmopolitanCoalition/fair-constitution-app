// node --test tests/js/learnCoverage.test.mjs
//
// Lane learn-text (W-0708, W-0520). THE LEARN TEXT PIN. Checks that:
//   - no page of the page registry is without Learn text. The pinned list below is empty since
//     wave W. A new page row needs Learn text, or this file fails;
//   - every row of registry/pageLearn.js is a registry page with an address, and its pages to go
//     to and its set-up guide exist;
//   - every Learn and guide key exists in the English catalogue, is not empty, and holds no dash
//     and no character vue-i18n reads as code;
//   - every how-to step names a control label that the page itself uses: the control key is in the
//     page component or in a component it imports, and the step text holds its English words;
//   - the set-up documents under docs/guides/assistant/ match the text of the app;
//   - the Learn drawer finds a page row by its address, and the Learn page opens a set-up guide.
import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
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

/* The pages that have no Learn text. Wave W (W-0708) wrote the last ones: the list is empty and stays
   empty. A new page row in registry/surfaces.js with no Learn text fails the first test below. */
const PINNED_WITHOUT_LEARN = [];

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
    // Every namespace: the community, operator and sign-in pages keep their labels in their own files.
    for (const name of readdirSync(dir).filter((f) => f.endsWith('.json')).sort()) {
        flat(JSON.parse(readFileSync(path.join(dir, name), 'utf8')), name.slice(0, -5) + '.');
    }
    return out;
}

/** The source of a page component and of the components it imports from @/Components. */
function pageSources(component) {
    const main = read(`resources/js/Pages/${component}.vue`);
    const parts = [main];
    const imported = (source) => [...source.matchAll(/from\s+'@\/Components\/([^']+\.vue)'/g)]
        .map((m) => 'resources/js/Components/' + m[1]).filter((rel) => existsSync(path.join(root, rel)));
    for (const rel of imported(main)) {
        const source = read(rel);
        parts.push(source);
        // W-0579: a merged page holds each former page as a part, so the components of a part count too.
        if (/^resources\/js\/Components\/(Home|Sharing)\//.test(rel)) parts.push(...imported(source).map(read));
    }
    return parts.join('\n');
}

/** The English words of a control key: the catalogue, else the fallback the source gives. */
function controlWords(key, source, catalogue) {
    if (typeof catalogue[key] === 'string') return catalogue[key];
    const esc = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return source.match(new RegExp("t\\(\\s*'" + esc + "'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'"))?.[1] ?? null;
}

/**
 * True when the page uses the control key. Either the whole key stands in the source, or the page
 * builds it from a prefix it names and the rest: t('c_arrival.arrival_hub.' + key) with 'register',
 * or tt('c_flow' + '.' + key) with 'btn_next'.
 */
function usesControl(source, key) {
    if (source.includes(`'${key}'`)) return true;
    const parts = key.split('.');
    for (let i = 1; i < parts.length; i++) {
        const prefix = parts.slice(0, i).join('.');
        const rest = parts.slice(i).join('.');
        if ((source.includes(`'${prefix}.'`) || source.includes(`'${prefix}'`)) && source.includes(`'${rest}'`)) return true;
    }
    return false;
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
            assert.ok(usesControl(source, step.control), `${id} step ${n}: the page does not use ${step.control}`);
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

// Wave W (W-0708): the check lists every page row and fails when one has no Learn entry.
test('the check lists every page row with an address, and a page with no Learn text is named', () => {
    const withAddress = PAGES.filter((page) => page.href && page.href.startsWith('/'));
    const rows = learnCoverage();
    assert.deepEqual(rows.map((row) => row.id), withAddress.map((page) => page.id));
    assert.ok(rows.length >= 240, 'the registry has only ' + rows.length + ' pages with an address');
    assert.deepEqual(rows.filter((row) => !row.covered).map((row) => row.id), []);
    // A page row somebody adds tomorrow with no Learn text: the check names it, so the first test of this file fails.
    const added = [...PAGES, { id: 'made-up-page', label: 'Made up', href: '/made-up/page', area: 'workspace' }];
    assert.deepEqual(pagesWithoutLearn(added), ['made-up-page']);
    // A new page on a route the reader knows, still with no text of its own and no authored surface text.
    const second = [...PAGES, { id: 'made-up-two', label: 'Made up two', href: '/', area: 'me' }];
    assert.deepEqual(pagesWithoutLearn(second), ['made-up-two']);
});

test('the five named pages show text written for the page, with how-to steps (W-0708)', () => {
    for (const id of ['workspace-calendar', 'household', 'node-home', 'settings-sharing', 'device-settings']) {
        const keys = pageLearnKeys(id);
        assert.ok(keys, id + ' has no Learn row');
        assertPlain(keys.learn.slice(11), personal[keys.learn.slice(11)]);
        assertPlain(keys.not.slice(11), personal[keys.not.slice(11)]);
        assert.ok(keys.steps.length >= 1, id + ' has no how-to step');
        for (const step of keys.steps) {
            assertPlain(step.do.slice(11), personal[step.do.slice(11)]);
            assertPlain(step.detail.slice(11), personal[step.detail.slice(11)]);
        }
        // The drawer finds the row by the address of the page.
        assert.equal(pageForUrl(pageById(id).href, PAGES)?.id, id);
    }
});

test('the reader follows a resolver address, a helper, a closure route and a redirect (W-0708)', () => {
    const rows = Object.fromEntries(learnCoverage().map((row) => [row.id, row]));
    // /legislature/bills is the resolver; the page is the bills page of one chamber.
    assert.deepEqual([rows.bills.component, rows.bills.source], ['Legislature/Bills', 'surface:legislature/bills']);
    assert.deepEqual([rows['speaker-tools'].component, rows['speaker-tools'].source], ['Legislature/SpeakerTools', 'surface:legislature/speaker-tools']);
    assert.deepEqual([rows['executive-home'].component, rows['executive-home'].source], ['Executive/Home', 'surface:executive/executive-home']);
    assert.deepEqual([rows['department-reporting'].component, rows['department-reporting'].source], ['Executive/DepartmentReporting', 'surface:executive/department-reporting']);
    assert.deepEqual([rows['judiciary-home'].component, rows['judiciary-home'].source], ['Judiciary/Home', 'surface:judiciary/judiciary-home']);
    assert.deepEqual([rows['juror-view'].component, rows['juror-view'].source], ['Judiciary/JurorView', 'surface:judiciary/juror-view']);
    assert.equal(rows['legislature-home'].source, 'surface:legislature/legislature-home');
    // The live square and the halls hand their surface id to one helper.
    assert.equal(rows['commons-square'].source, 'surface:civic/commons-square');
    assert.equal(rows['commons-halls'].source, 'surface:civic/commons-halls');
    // Closure routes, a method with a guard page before its real page, and /setup.
    assert.equal(rows['front-door'].component, 'Home');
    // Work row W-0579: the community part and the screen part of the one start page.
    assert.deepEqual([rows.home.component, rows.home.source], ['Personal/Home', 'surface:civic/home']);
    assert.equal(rows['display-home'].component, 'Personal/Home');
    assert.equal(rows['node-sharing'].component, 'Personal/Consent');
    assert.equal(rows['tour-index'].component, 'Tour/Index');
    assert.equal(rows['first-start'].component, 'Flows/Run');
    assert.equal(rows['setup-wizard'].component, 'Setup/Bootstrap');
});

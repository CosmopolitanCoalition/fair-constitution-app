// node --test tests/js/ownerGuide.test.mjs
//
// THE GUIDE FOR A NEW NODE OWNER (W-0616, lib/ownerGuide.js). Checks that:
//   - the steps are the eight the guide promises, in order;
//   - every page a step links to has a row in the page registry with a real address;
//   - the guide's own address is the Learn page row;
//   - every text key the guide and its pages use exists in the English catalogue,
//     with plain text (no em-dash, no character vue-i18n reads as code);
//   - the Learn page and the first-run page link to the guide.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { PAGES, pageById } from '../../resources/js/registry/surfaces.js';
import {
    OWNER_GUIDE_COMMANDS, OWNER_GUIDE_HREF, OWNER_GUIDE_STEPS, isOwnerGuideUrl, ownerGuideKeys, stepPages,
} from '../../resources/js/lib/ownerGuide.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const personal = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const navigation = JSON.parse(read('resources/js/i18n/locales/en/c_navigation.json'));
const pathOf = (href) => href.split(/[?#]/)[0];

test('the guide has the eight steps in order', () => {
    assert.deepEqual(OWNER_GUIDE_STEPS.map((s) => s.id),
        ['need', 'install', 'signin', 'name', 'outside', 'connect', 'household', 'help']);
});

test('every page a step names has a registry row with an address', () => {
    for (const step of OWNER_GUIDE_STEPS) {
        assert.ok(step.pages.length > 0, `step ${step.id} names no page`);
        for (const link of stepPages(step)) {
            const row = pageById(link.id);
            assert.ok(row.href, `page ${link.id} of step ${step.id} has no address`);
            assert.ok(row.href.startsWith('/'), `page ${link.id} of step ${step.id} is not a page address`);
            assert.equal(link.href, row.href);
        }
    }
});

test('the guide address is the Learn page row', () => {
    const learn = PAGES.find((p) => p.href === pathOf(OWNER_GUIDE_HREF));
    assert.ok(learn, 'no registry row serves ' + pathOf(OWNER_GUIDE_HREF));
    assert.equal(learn.id, 'learn');
    assert.ok(isOwnerGuideUrl(OWNER_GUIDE_HREF));
    assert.ok(isOwnerGuideUrl(OWNER_GUIDE_HREF + '#ogd-connect'));
    assert.ok(!isOwnerGuideUrl('/learn'));
    assert.ok(!isOwnerGuideUrl('/learn?guide=other'));
});

test('every guide key exists in the English catalogue as plain text', () => {
    for (const key of ownerGuideKeys()) {
        const text = personal[key];
        assert.equal(typeof text, 'string', 'missing key c_personal.' + key);
        assert.ok(text.trim().length > 0, 'empty key c_personal.' + key);
        assert.ok(!/[—–]/.test(text), 'dash in c_personal.' + key);
        assert.ok(!/[@|{}]/.test(text), 'vue-i18n code character in c_personal.' + key);
    }
    for (const cmd of OWNER_GUIDE_COMMANDS) {
        assert.equal(typeof personal['ogd_command_' + cmd.id], 'string', 'no label for the command ' + cmd.id);
    }
});

test('every ogd_ key in the catalogue is used by the guide', () => {
    const used = new Set(ownerGuideKeys());
    const extra = Object.keys(personal).filter((k) => k.startsWith('ogd_') && !used.has(k));
    assert.deepEqual(extra, []);
});

test('every page name the guide shows has text', () => {
    for (const step of OWNER_GUIDE_STEPS) {
        for (const link of stepPages(step)) {
            const [ns, key] = link.labelKey.split('.');
            const catalogue = ns === 'c_personal' ? personal : (ns === 'c_navigation' ? navigation : null);
            assert.ok(catalogue, 'unknown namespace for ' + link.labelKey);
            assert.equal(typeof catalogue[key], 'string', 'missing page name ' + link.labelKey);
        }
    }
});

test('the install commands are the lines in the installer headers', () => {
    const sh = read('get-started.sh');
    const ps = read('get-started.ps1');
    // The headers download the installer, show it, then run it: one command per line.
    const header = (text) => text.split(/\r?\n/).filter((l) => l.startsWith('#')).map((l) => l.replace(/^#\s*/, '').trim());
    for (const [id, text] of [['unix', sh], ['windows', ps]]) {
        const lines = OWNER_GUIDE_COMMANDS.find((c) => c.id === id).command.split('\n');
        assert.ok(lines.length > 1, 'one line only for ' + id);
        for (const line of lines) {
            assert.ok(header(text).includes(line), 'not in the installer header: ' + line);
            assert.ok(!/\|\s*(bash|sh|iex)\b/.test(line), 'piped into a shell: ' + line);
        }
    }
});

test('the Learn page and the first-run page link to the guide', () => {
    const learn = read('resources/js/Pages/Learn/LearnHome.vue');
    assert.match(learn, /OWNER_GUIDE_HREF/);
    assert.match(learn, /<OwnerGuide \/>/);
    const firstRun = read('resources/js/Pages/Setup/PersonalFirstRun.vue');
    assert.match(firstRun, /:href="OWNER_GUIDE_HREF"/);
    const guide = read('resources/js/Components/Learn/OwnerGuide.vue');
    for (const key of guide.match(/c_personal\.ogd_[a-z_]+(?=')/g) || []) {
        assert.equal(typeof personal[key.slice('c_personal.'.length)], 'string', 'missing key ' + key);
    }
});

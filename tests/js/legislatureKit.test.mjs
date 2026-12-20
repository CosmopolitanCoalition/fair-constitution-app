// node --experimental-vm-modules --test tests/js/legislatureKit.test.mjs
//
// W-0833: every page of the chamber (resources/js/Pages/Legislature) is in the community page kit
// (Components/Community/CivicPage.vue), or is a named exception with a reason. The session archive
// and the session record are mounted with no browser and read the way a device reads them.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { mountCivic } from './lib/civicMount.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const DIR = 'resources/js/Pages/Legislature';

// The pages that stay outside the kit, each with its reason.
const EXCEPTIONS = {
    'Districts.vue': 'The district map editor fills the window with the map and its own tool panel. The map and geometry code is not redrawn by the design lanes.',
    'TypeBDistricts.vue': 'The panel map editor (Type B) is the same full-window map editor as the district map.',
};

test('every chamber page is in the community page kit, or is a named exception', () => {
    const files = readdirSync(new URL('../../' + DIR, import.meta.url)).filter((f) => f.endsWith('.vue')).sort();
    assert.ok(files.length >= 21, `pages read: ${files.length}`);
    // A page head comes from CivicPage, or from Surface/PageScaffold (the same head for a page with a workspace bar).
    const inKit = (src) => /import (CivicPage|PageScaffold) from '@\/Components\/(Community\/CivicPage|Surface\/PageScaffold)\.vue';/.test(src) && /<(CivicPage|PageScaffold)[\s>]/.test(src);
    const outside = files.filter((f) => !inKit(read(`${DIR}/${f}`)));
    for (const f of ['SessionArchive.vue', 'SessionRecord.vue']) assert.match(read(`${DIR}/${f}`), /<CivicPage[\s>]/, `${f} is in CivicPage`);
    assert.deepEqual(outside, Object.keys(EXCEPTIONS).sort(), 'put a new chamber page in CivicPage or PageScaffold, or name it in EXCEPTIONS with a reason');
    for (const [file, reason] of Object.entries(EXCEPTIONS)) assert.ok(reason.length > 40, `${file} has a reason`);
});

const stubs = {
    '@/Components/Legislature/LegislatureWorkspaceNav.vue': { default: { render: () => null } },
    '@/Components/Legislature/VoteTally.vue': { default: { render: () => null } },
    '@/lib/emptyValue.js': { noneWord: () => 'none' },
    '@/lib/areaWords.js': { areaWord: () => 'Chamber' },
};
const page0 = { data: [], current_page: 1, last_page: 1, links: [] };

test('the session archive: one head, each session a row that opens its record', async () => {
    const sessions = { ...page0, data: [{ id: 's1', number: 7, href: '/legislatures/l1/sessions/s1', date: '2026-12-01T10:00:00Z', status: 'adjourned' }] };
    const page = await mountCivic(`${DIR}/SessionArchive.vue`, { legislature: { id: 'l1', name: 'Test Council' }, workspace: { session: '/legislatures/l1/session' }, sessions }, { stubs });
    assert.deepEqual(page.m.errors, []);
    assert.equal(page.m.find((n) => n.tag === 'h1').length, 1, 'one h1');
    assert.ok(page.m.find((n) => n.props?.class && String(n.props.class).includes('civ-page')).length === 1, 'the page is a CivicPage');
    assert.match(page.m.text(), /Test Council/);
    assert.match(page.m.text(), /Session\s+7/);
    const links = page.controls().filter((c) => c.tag === 'a').map((c) => c.node.props.href);
    assert.ok(links.includes('/legislatures/l1/sessions/s1'));
    assert.ok(links.includes('/legislatures/l1/session'), 'the current session workspace is one press away');
    assert.equal(page.unnamed().length, 0);
    assert.deepEqual(page.pointerOnly(), []);

    const empty = await mountCivic(`${DIR}/SessionArchive.vue`, { legislature: { id: 'l1', name: 'Test Council' }, workspace: { session: '/x' }, sessions: page0 }, { stubs });
    assert.deepEqual(empty.m.errors, []);
    assert.equal(empty.m.find((n) => n.tag === 'li').length, 0, 'no made-up session');
});

test('the session record: one head, every part a card with its anchor', async () => {
    const props = {
        legislature: { id: 'l1', name: 'Test Council' }, workspace: { session: '/legislatures/l1/session' },
        session: { session_no: 7, status: 'adjourned', opened_at: null, adjourned_at: null, agenda: [{ title: 'Budget', status: 'done' }], quorum_met: true, quorum_required: 3, serving_at_open: 5 },
        attendance: { ...page0, data: [{ id: 'a1', name: 'Ada Test', seat: 1, status: 'present' }] },
        motions: { ...page0, data: [{ id: 'm1', text: 'Adopt the budget', kind: 'main', status: 'carried', name: 'Ada Test' }] },
        records: page0, selectedMotion: null, casts: null,
    };
    const page = await mountCivic(`${DIR}/SessionRecord.vue`, props, { stubs });
    assert.deepEqual(page.m.errors, []);
    assert.equal(page.m.find((n) => n.tag === 'h1').length, 1, 'one h1');
    const ids = page.m.find((n) => n.tag === 'section' && n.props?.id).map((n) => n.props.id);
    assert.deepEqual(ids, ['agenda', 'attendance', 'motions', 'records']);
    for (const id of ids) assert.ok(page.controls().some((c) => c.node.props.href === '#' + id), `a link jumps to #${id}`);
    for (const words of ['Budget', 'Ada Test', 'Adopt the budget']) assert.match(page.m.text(), new RegExp(words));
    assert.equal(page.unnamed().length, 0);
    assert.deepEqual(page.pointerOnly(), []);
});

test('the two pages hold no layout of their own and no hand-written head', () => {
    for (const file of ['SessionArchive.vue', 'SessionRecord.vue']) {
        const src = read(`${DIR}/${file}`);
        assert.doesNotMatch(src, /<Head\b/, `${file}: the window title comes from CivicPage`);
        assert.doesNotMatch(src, /<h1\b/, `${file}: the h1 comes from CivicPage`);
        assert.doesNotMatch(src, /max-inline-size|margin-inline: auto/, `${file}: the page width comes from the frame`);
    }
});

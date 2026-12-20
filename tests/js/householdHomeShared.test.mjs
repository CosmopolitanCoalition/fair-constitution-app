// node --experimental-vm-modules --test tests/js/householdHomeShared.test.mjs
//
// W-0831: the Household space home (Pages/Frame/HouseholdHome.vue, GET /spaces/household) shows the
// calendar and the tasks of the household and links its files. The page is mounted with no browser.
// The events and tasks come from the read the household page uses (/household/<id>/home).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { mountCivic } from './lib/civicMount.mjs';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_frame.json', import.meta.url), 'utf8'));
const HOME = 'resources/js/Pages/Frame/HouseholdHome.vue';
const household = { id: 'h1', name: 'Test household', role: 'head' };
const agenda = {
    calendars: [{ id: 'c1', name: 'Family calendar', items: [{ id: 'e1', title: 'Dentist', starts_at: '2026-12-21T09:00:00Z' }] }],
    task_lists: [{ id: 'l1', name: 'Chores', items: [{ id: 'k1', title: 'Water the plants' }] }],
    notes: [],
};

async function mountHome(props) {
    const reads = [];
    const page = await mountCivic(HOME, props, {
        stubs: {
            '@/lib/csrf': { csrfFetch: async (url) => { reads.push(url); return { ok: true, json: async () => agenda }; } },
            '@/lib/workspaceApi': { parseTs: (v) => v },
            '@/Components/Frame/SpacePages.vue': { default: { render: () => null } },
        },
    });
    await page.settle();
    return { page, reads };
}

test('the Household home shows the calendar and tasks of the household and links its files', async () => {
    const { page, reads } = await mountHome({ households: [household], current: household, people: [{ id: 'u1', name: 'Ada Test', role: 'head', status: 'active' }] });
    assert.deepEqual(page.m.errors, []);
    assert.deepEqual(reads, ['/household/h1/home'], 'one read, of this household');
    const text = page.m.text();
    assert.match(text, new RegExp(en.hh_shared));
    for (const words of ['Family calendar', 'Dentist', 'Chores', 'Water the plants']) assert.match(text, new RegExp(words));
    const links = page.controls().filter((c) => c.tag === 'a').map((c) => c.node.props.href);
    assert.ok(links.includes('/household#shared'), 'the files link opens the shared part of the household page');
    const files = page.m.find((n) => n.props?.['data-row'] === 'household-files')[0];
    assert.ok(files, 'the files row is drawn');
    assert.equal(files.props.href, '/household#shared');
    assert.equal(page.unnamed().length, 0, 'every control has a name');
});

test('a person with no household gets the step that makes one, and no read', async () => {
    const { page, reads } = await mountHome({ households: [], current: null });
    assert.deepEqual(page.m.errors, []);
    assert.deepEqual(reads, []);
    assert.match(page.m.text(), new RegExp(en.hh_none));
    assert.equal(page.m.find((n) => n.props?.['data-row'] === 'household-files').length, 0);
});

test('the shared part of the household page opens from its address', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/Personal/Household.vue', import.meta.url), 'utf8');
    assert.match(src, /const TABS = \[[^\]]*'shared'/);
    assert.match(src, /window\.location\.hash[^\n]*TABS\.includes\(h\)/);
    for (const key of ['hh_shared', 'hh_files', 'hh_files_note']) assert.ok(en[key], `c_frame.${key} is in the catalogue`);
});

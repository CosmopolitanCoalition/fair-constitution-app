// node --test tests/js/frameSearch.test.mjs
//
// THE SEARCH OF THE FRAME (work row W-0930): lib/frameSearch.js, Components/Frame/FrameSearch.vue,
// Components/Frame/SearchResults.vue, Pages/Frame/Search.vue. The node side is pinned in
// tests/Feature/Frame/FrameSearchTest.php.
// Pins: one field in the frame; pages and items in one list of links; it works with the keyboard,
// with the on-screen keyboard of a TV, and the spoken "search for" opens the same page.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { ITEM_KINDS, KIND_KEYS, SEARCH_DATA, SEARCH_EVENT, SEARCH_MAX, SEARCH_MIN, SEARCH_PAGE, canSearch, liveSearch, loadSearch, resultGroups, resultRows, searchHref, searchWords } from '../../resources/js/lib/frameSearch.js';
import { keyboardWanted, pressKey } from '../../resources/js/lib/displayShell.js';
import { safeAddress } from '../../resources/js/lib/screenActs.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const answer = {
    q: 'park', short: false,
    pages: [{ id: 'workspace-tasks', href: '/workspace/tasks', name: 'Tasks' }],
    items: [
        { kind: 'place', name: 'Parkville', href: '/jurisdictions/parkville' },
        { kind: 'bill', name: 'Park Act', href: '/bills/b1' },
        { kind: 'organization', name: 'Park Club', href: '/organizations/o1' },
        { kind: 'case', name: 'Park v. City', href: '/cases/c1' },
    ],
};

test('the limits and the addresses are pinned, the same as on the node', async () => {
    assert.deepEqual([SEARCH_PAGE, SEARCH_DATA, SEARCH_MIN, SEARCH_MAX, SEARCH_EVENT], ['/search', '/search/data', 2, 80, 'cga:frame-search']);
    assert.deepEqual(ITEM_KINDS, ['bill', 'case', 'organization', 'place']);
    const php = await read('app/Services/Search/FrameSearch.php');
    assert.match(php, /public const MIN = 2;/);
    assert.match(php, /public const MAX = 80;/);
    assert.match(php, /public const KINDS = \['bill', 'case', 'organization', 'place'\];/);
});

test('the words of a search are one clean line', () => {
    assert.equal(searchWords('  park   act \n'), 'park act');
    assert.equal(searchWords('x'.repeat(200)).length, SEARCH_MAX);
    assert.equal(searchWords(null), '');
    assert.equal(canSearch('p'), false);
    assert.equal(canSearch(' pa '), true);
    assert.equal(searchHref('park act'), '/search?q=park%20act');
    assert.equal(searchHref('a&b=c', SEARCH_DATA), '/search/data?q=a%26b%3Dc');
    assert.equal(searchHref(''), '/search');
    // The address of a search is one a screen may be sent to (the spoken "search for" sends it).
    assert.equal(safeAddress(searchHref('housing bill')), true);
});

test('pages and items make one list of links, the pages first and the items by kind', () => {
    const rows = resultRows(answer, (id, name) => name.toUpperCase());
    assert.deepEqual(rows.map(r => [r.group, r.name, r.href]), [
        ['page', 'TASKS', '/workspace/tasks'],
        ['bill', 'Park Act', '/bills/b1'],
        ['case', 'Park v. City', '/cases/c1'],
        ['organization', 'Park Club', '/organizations/o1'],
        ['place', 'Parkville', '/jurisdictions/parkville'],
    ]);
    assert.equal(new Set(rows.map(r => r.key)).size, rows.length);
    const groups = resultGroups(rows);
    assert.deepEqual(groups.map(g => [g.group, g.titleKey, g.items.length]), [
        ['page', 'c_frame.search_kind_page', 1], ['bill', KIND_KEYS.bill, 1], ['case', KIND_KEYS.case, 1], ['organization', KIND_KEYS.organization, 1], ['place', KIND_KEYS.place, 1],
    ]);
    // An address outside this node, an item of an unknown kind and an empty answer give no row.
    assert.deepEqual(resultRows({ pages: [{ id: 'x', href: 'https://example.org/', name: 'X' }, { id: 'y', href: '//example.org', name: 'Y' }], items: [{ kind: 'ballot', name: 'B', href: '/b' }] }), []);
    assert.deepEqual(resultRows(null), []);
    assert.deepEqual(resultGroups([]), []);
});

test('the field reads the node a short time after the last key, and an old answer never shows', async () => {
    const shown = [], waits = [];
    const loads = [];
    const live = liveSearch({
        load: q => new Promise(done => loads.push({ q, done })),
        show: (r, s) => shown.push([s, r?.q ?? null]),
        schedule: (fn, ms) => { waits.push({ fn, ms, on: true }); return waits.length; },
        cancel: id => { if (waits[id - 1]) waits[id - 1].on = false; },
    });
    const tick = async () => { for (const w of waits.splice(0)) if (w.on) w.fn(); await Promise.resolve(); await Promise.resolve(); };
    live.ask('p');
    assert.deepEqual(shown.pop(), ['short', null], 'one letter is too short: the node is not asked');
    live.ask('pa');
    live.ask('par');
    assert.equal(waits.filter(w => w.on).length, 1, 'only the last key waits');
    assert.deepEqual(waits.map(w => w.ms), [250, 250]);
    await tick();
    assert.deepEqual(loads.map(l => l.q), ['par']);
    // A newer search starts before the first answer comes. The old answer is dropped.
    live.ask('park');
    await tick();
    loads[0].done({ q: 'par' });
    await Promise.resolve(); await Promise.resolve();
    assert.deepEqual(shown[shown.length - 1], ['loading', null]);
    loads[1].done({ q: 'park' });
    await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
    assert.deepEqual(shown[shown.length - 1], ['done', 'park']);
    // The node did not answer.
    const failed = [];
    const broken = liveSearch({ load: async () => { throw new Error('offline'); }, show: (r, s) => failed.push(s), schedule: fn => { fn(); return 1; }, cancel() {} });
    broken.ask('park');
    await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
    assert.deepEqual(failed, ['loading', 'failed']);
    // The read itself.
    const calls = [];
    assert.deepEqual(await loadSearch('park act', async (url, init) => { calls.push([url, init.credentials]); return { ok: true, json: async () => answer }; }), answer);
    assert.deepEqual(calls, [['/search/data?q=park%20act', 'same-origin']]);
    assert.equal(await loadSearch('park', async () => ({ ok: false })), null);
});

test('one search field is in the frame, and it works with the keyboard', async () => {
    const shell = await read('resources/js/Layouts/AppShellV2.vue');
    assert.equal(shell.match(/<FrameSearch \/>/g)?.length, 1);
    const field = await read('resources/js/Components/Frame/FrameSearch.vue');
    assert.match(field, /<form role="search" class="frame-search-form" @submit\.prevent="go">/);
    assert.match(field, /<label class="frame-search-label" for="frame-search-input">/);
    assert.match(field, /<input id="frame-search-input" ref="field" v-model="q" type="search" class="field-input"/);
    assert.match(field, /router\.visit\(searchHref\(q\.value\)\)/, 'Enter opens the search page with the words');
    assert.match(field, /<summary class="frame-icon-btn" :aria-label="t\('c_frame\.search_open'\)"/);
    assert.match(field, /role="status" aria-live="polite"/);
    // Each result is a link: Tab, a finger and the arrows of a remote reach it.
    const list = await read('resources/js/Components/Frame/SearchResults.vue');
    assert.match(list, /<Link :href="row\.href" class="frame-search-hit"/);
    assert.match(list, /resultGroups\(resultRows\(props\.results, pageName\)\)/);
    const page = await read('resources/js/Pages/Frame/Search.vue');
    assert.match(page, /<form role="search" class="frame-search-form" @submit\.prevent="go">/);
    assert.match(page, /<input :id="id" v-model="q" type="search" class="field-input"/);
    assert.match(page, /<SearchResults :results="results" \/>/);
});

test('it works with the on-screen keyboard of a TV', () => {
    // The field is a text field the on-screen keyboard opens for, in the frame and on the search page.
    const field = { tagName: 'INPUT', type: 'search', disabled: false, readOnly: false, dataset: {}, getAttribute: () => null };
    assert.equal(keyboardWanted(true, field), true);
    // The keys of the on-screen keyboard write the words, and its Enter sends the form of a one-line field.
    let value = '';
    for (const key of ['p', 'a', 'r', 'k']) value = pressKey({ value, start: value.length, end: value.length, multiline: false, max: SEARCH_MAX }, key).value;
    assert.equal(value, 'park');
    assert.equal(pressKey({ value, start: 4, end: 4, multiline: false, max: SEARCH_MAX }, 'Enter').action, 'submit');
    assert.equal(canSearch(value), true);
});

test('a spoken "search for" opens the search page with the words', async () => {
    const acts = await read('app/Services/Devices/ScreenActs.php');
    assert.match(acts, /match\('page_search', trim\(\$norm\)\)\['name'\]/);
    // The words are a list of the person's language (CommandWords). English says "search for" and "look for".
    const words = JSON.parse(await read('resources/js/i18n/locales/en/c_spoken.json'));
    assert.equal(words.spoken_words_page_search, '[please] (search|look) for {name}');
    assert.match(acts, /return \['page' => self::SEARCH_PAGE, 'query' => \$query\];/);
    assert.match(acts, /\$page\['href'\] \.= '\?q='\.rawurlencode\(\$query\);/);
    const router = await read('app/Services/Assistant/AssistantService.php');
    assert.match(router, /ScreenActs::searchWords\(\$norm\) !== null\) \{\s*\$best = \['tool' => 'show_page', 'p' => ''\];/);
    // The search page is a row of the page registry, so the page tool knows it by its id.
    const { pageById } = await import('../../resources/js/registry/surfaces.js');
    assert.equal(pageById('search')?.href, SEARCH_PAGE);
});

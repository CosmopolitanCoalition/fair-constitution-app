// node --test tests/js/pageList.test.mjs
//
// THE PAGE LIST FOR THE NODE (W-0597). resources/registry/pages.json is the copy of the page
// registry that PHP reads (App\Services\Devices\ScreenPages). These pins fail when the copy is
// stale, when a spoken name means two pages, and when a spoken name could not be heard.
// To renew the copy: node scripts/registry/build_page_list.mjs
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { COMMON_WORDS, PAGE_LIST_URL, buildPageList, normalizeName, pageListText } from '../../scripts/registry/build_page_list.mjs';
import { HOST_NAV, PAGES, SETTINGS_NAV } from '../../resources/js/registry/surfaces.js';
import { safeAddress } from '../../resources/js/lib/screenActs.js';

const text = (await readFile(PAGE_LIST_URL, 'utf8')).replace(/\r\n/g, '\n');
const copy = JSON.parse(text).pages;
const byId = Object.fromEntries(copy.map(row => [row.id, row]));
/* The page each spoken name means. */
const owner = new Map();
for (const row of copy) for (const name of row.spoken) owner.set(name, [...(owner.get(name) ?? []), row.id]);

test('the copy is current with the page registry', () => {
    assert.equal(text, pageListText(), 'resources/registry/pages.json is stale. Run: node scripts/registry/build_page_list.mjs');
    assert.deepEqual(copy, buildPageList());
});

test('every page with an address on this node has one row, with its address and its kit', () => {
    const pages = PAGES.filter(page => typeof page.href === 'string' && safeAddress(page.href));
    assert.ok(pages.length >= 150, 'the registry was read');
    assert.deepEqual(copy.map(row => row.id), pages.map(page => page.id));
    for (const page of pages) {
        assert.equal(byId[page.id].href, page.href, page.id);
        assert.equal(byId[page.id].kit, page.kit, page.id);
        assert.equal(byId[page.id].label, page.label, page.id);
    }
    // A planned page and the tour starter have no address, so they have no row.
    assert.equal(byId.styleguide, undefined);
    assert.equal(byId.tour, undefined);
    assert.deepEqual([byId.household.kit, byId['org-registry'].kit, byId['workspace-tasks'].kit], ['household', 'organization', 'individual']);
});

test('a spoken name means one page, and never the id of another page', () => {
    for (const [name, ids] of owner) {
        assert.equal(ids.length, 1, `"${name}" means ${ids.join(' and ')}`);
        assert.ok(byId[name] === undefined || name === ids[0], `"${name}" is the id of another page`);
        assert.equal(normalizeName(name), name, `"${name}" is not in the form a heard name has`);
    }
});

test('a page is named by its label, by the words of its id and by common words', () => {
    const means = name => owner.get(name)?.[0];
    for (const word of ['to-do', 'to do', 'todo', 'to-do list', 'tasks', 'workspace tasks']) assert.equal(means(word), 'workspace-tasks', word);
    assert.equal(means('schedule'), 'workspace-calendar');
    assert.equal(means('who sees what'), 'settings-audience');
    assert.equal(means('memory settings'), 'settings-memory');
    assert.equal(means('ethics and removals'), 'oversight');
    assert.equal(means('election'), 'elections');
    assert.equal(means('guest'), 'display-guest');
    // Every common word reached its page.
    for (const [id, words] of Object.entries(COMMON_WORDS)) {
        for (const word of words) assert.equal(means(normalizeName(word)), id, word);
    }
});

test('the pages the menus show to an operator only are marked', () => {
    const marked = copy.filter(row => row.operator).map(row => row.id).sort();
    const menus = [...new Set([...SETTINGS_NAV.filter(item => item.operator).map(item => item.page), ...HOST_NAV.map(item => item.page)])].sort();
    assert.deepEqual(marked, menus);
    assert.equal(byId['operator-home'].operator, true);
    assert.equal(byId['node-backups'].operator, true);
    // A page whose actions need a role is not an operator page: a role never hides a page.
    for (const id of ['speaker-tools', 'election-board-console', 'juror-view', 'workspace-tasks']) assert.equal(byId[id].operator, false, id);
});

test('the node reads the copy, and hears a name the way the build wrote it', async () => {
    const php = await readFile(new URL('../../app/Services/Devices/ScreenPages.php', import.meta.url), 'utf8');
    assert.match(php, /resource_path\('registry\/pages\.json'\)/);
    // The same steps as normalizeName: the characters kept, the first words dropped, the last word dropped.
    assert.ok(php.includes("'/[^\\p{L}\\p{M}\\p{N}\\- ]+/u'"));
    // The words are lists (CommandWords). The names of the registry are English, so the English lists always count.
    assert.ok(php.includes("withoutTail('page_noun', $of->withoutLead('page_article', $s))"));
    assert.ok(php.includes("CommandWords::for('en')] as $of"));
    const words = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_spoken.json', import.meta.url), 'utf8'));
    assert.deepEqual(words.spoken_words_page_article.split('; '), ['my', 'the', 'our', 'a', 'an']);
    assert.deepEqual(words.spoken_words_page_noun.split('; '), ['page', 'screen', 'tab']);
    // Every word that means a page is a key of ScreenPages::SPOKEN, and every key is said in English.
    const keys = [...php.slice(php.indexOf('const SPOKEN = ['), php.indexOf('];', php.indexOf('const SPOKEN = ['))).matchAll(/'([a-z ]+)' => \[/g)].map((m) => m[1]);
    assert.deepEqual(words.spoken_words_page_words.split('; ').sort(), keys.map((k) => `${k}=${k}`).sort());
    assert.equal(normalizeName('The Elections page'), 'elections');
    assert.equal(normalizeName('my To-Do list'), 'to-do list');
});

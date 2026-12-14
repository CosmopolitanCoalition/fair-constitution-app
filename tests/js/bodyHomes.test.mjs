// node --test tests/js/bodyHomes.test.mjs
//
// Lane body-homes (W-0624): the menu entries of a person's households and organizations.
// The entries come from the shared page data `bodies` and take their addresses from the page registry.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { bodyEntries } from '../../resources/js/Layouts/shellMenu.js';
import { bodyHref, pageById } from '../../resources/js/registry/surfaces.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const id = (n) => '00000000-0000-4000-8000-00000000000' + n;

test('two households and three organizations give five entries that open their homes', () => {
    const bodies = {
        households: [{ id: id(1), name: 'Home' }, { id: id(2), name: 'Cabin' }], households_more: false,
        organizations: [{ id: id(3), name: 'Choir' }, { id: id(4), name: 'Club' }, { id: id(5), name: 'Shop' }], organizations_more: false,
    };
    const entries = bodyEntries(bodies, []);
    assert.deepEqual(entries.map((e) => e.label), ['Home', 'Cabin', 'Choir', 'Club', 'Shop']);
    assert.equal(entries[0].href, pageById('household').href + '?id=' + id(1));
    assert.equal(entries[2].href, pageById('org-registry').href + '/' + id(3));
    assert.equal(new Set(entries.map((e) => e.id)).size, 5);
});

test('a guest has no entries, and a person with no household gets one entry that starts one', () => {
    assert.deepEqual(bodyEntries(null), []);
    assert.deepEqual(bodyEntries(undefined), []);
    const none = bodyEntries({ households: [], organizations: [] });
    assert.deepEqual(none.map((e) => [e.id, e.href, e.labelKey]), [['household:start', pageById('household').href, 'c_personal.bhm_start_household']]);
});

test('a kind with more than the menu shows ends with a more entry', () => {
    const entries = bodyEntries({ households: [{ id: id(1), name: 'Home' }], households_more: true, organizations: [{ id: id(3), name: 'Choir' }], organizations_more: true });
    assert.deepEqual(entries.map((e) => e.id), ['household:' + id(1), 'household:more', 'organization:' + id(3), 'organization:more']);
    assert.equal(entries[3].href, pageById('org-mine').href);
});

test('a kit that is off on this node has no entries', () => {
    const bodies = { households: [{ id: id(1), name: 'Home' }], organizations: [{ id: id(3), name: 'Choir' }] };
    assert.deepEqual(bodyEntries(bodies, ['/organizations']).map((e) => e.kind), ['household']);
    assert.deepEqual(bodyEntries(bodies, ['/household']).map((e) => e.kind), ['organization']);
});

test('the address of a home is built from the rows', () => {
    assert.equal(bodyHref('household', 'a b'), '/household?id=a%20b');
    assert.equal(bodyHref('organization', id(3)), '/organizations/' + id(3));
    assert.equal(bodyHref('nothing', id(3)), null);
});

test('the menu draws the entries and the shell shares them', () => {
    const menu = read('resources/js/Components/ShellV2/MenuNav.vue');
    assert.match(menu, /bodyEntries\(page\.props\.bodies, page\.props\.nodeKits\?\.off_paths\)/);
    assert.match(read('app/Http/Middleware/HandleInertiaRequests.php'), /'bodies' => function \(\) use \(\$user\)/);
    // Every label key the entries and the pages use is in the English catalog.
    const catalog = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    for (const key of ['bhm_menu_title', 'bhm_more_household', 'bhm_more_organization', 'bhm_start_household', 'bhm_org_mine', 'bhm_kind_member', 'bhm_kind_shareholder', 'bhm_kind_partner']) {
        assert.ok(catalog[key], key);
    }
});

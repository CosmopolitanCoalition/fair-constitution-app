// node --test tests/js/nodeKits.test.mjs
//
// THE KIT MENU FILTER (lib/nodeKits.js, W-0533). The node sends the paths of the kits that are
// switched off. These pins hold the rule the menu and the settings list use: a link under one of
// those paths is hidden, every other link stays, and the real menu registry loses exactly the
// entries of the kit that is off.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { kitAllows, kitFilter } from '../../resources/js/lib/nodeKits.js';
import { PLAYER_NAV, SITEMAP } from '../../resources/js/registry/surfaces.js';

const all = [...PLAYER_NAV, ...SITEMAP.flatMap(s => s.items)].filter(i => i.href);

test('with no kit off every link is shown', () => {
    assert.equal(kitAllows('/household', []), true);
    assert.equal(kitAllows('/household', undefined), true);
    assert.equal(kitFilter(all, []).length, all.length);
});

test('a link under a path of a kit that is off is hidden', () => {
    const off = ['/household'];
    assert.equal(kitAllows('/household', off), false);
    assert.equal(kitAllows('/household/', off), false);
    assert.equal(kitAllows('/household/abc/files', off), false);
    assert.equal(kitAllows('/household?tab=members', off), false);
    // A path that only starts with the same letters belongs to another page.
    assert.equal(kitAllows('/households-guide', off), true);
    assert.equal(kitAllows('/workspace/calendar', off), true);
    assert.equal(kitAllows(null, off), true);
});

test('the chamber path and the maps path are told apart', () => {
    assert.equal(kitAllows('/legislatures', ['/legislature']), true);
    assert.equal(kitAllows('/legislature/bills', ['/legislature']), false);
});

test('the organization kit off removes the organization entries of the real menu and nothing else', () => {
    const shown = kitFilter(all, ['/organizations']);
    assert.equal(shown.some(i => i.href.startsWith('/organizations')), false);
    assert.equal(all.length - shown.length, all.filter(i => i.href.split('?')[0] === '/organizations' || i.href.startsWith('/organizations/')).length);
    assert.ok(all.length - shown.length > 0);
    assert.ok(shown.some(i => i.href === '/workspace/calendar'));
    assert.ok(shown.some(i => i.href === '/node'));
});

test('the community kit off removes the square from the main destinations', () => {
    const off = ['/elections', '/legislature', '/legislatures', '/executive', '/judiciary', '/civic/square', '/civic/halls', '/civic/commons', '/civic/petitions'];
    const ids = kitFilter(PLAYER_NAV, off).map(i => i.id);
    assert.equal(ids.includes('public-square'), false);
    // The person's own places stay: the one start page (W-0579: its community part has no menu entry of its own), the node page and the profile.
    for (const id of ['workspace', 'my-node', 'my-record']) assert.ok(ids.includes(id), id);
});

test('the menu and the settings list both use the filter', async () => {
    const menu = await readFile(new URL('../../resources/js/Components/ShellV2/MenuNav.vue', import.meta.url), 'utf8');
    // The settings list is the Settings page (the side list beside each setting is gone).
    const settings = await readFile(new URL('../../resources/js/Pages/Personal/Settings.vue', import.meta.url), 'utf8');
    assert.match(menu, /kitAllows\(item\.href, page\.props\.nodeKits\?\.off_paths\)/);
    assert.match(menu, /v-for="item in playerNav"/);
    // The settings list comes from the page registry and passes through the same filter.
    assert.match(settings, /kitFilter\(SETTINGS_NAV/);
    assert.match(settings, /page\.props\.nodeKits\?\.off_paths\)/);
});

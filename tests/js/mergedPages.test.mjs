// node --experimental-vm-modules --test tests/js/mergedPages.test.mjs
//
// PAGES THAT DID THE SAME JOB ARE ONE PAGE (work row W-0579, operator ruling 2026-12-20).
// The start page has three parts, the sharing page has two. The old addresses redirect. No menu
// and no page of the app links to an old address, and no feature of an old page is lost.
import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { HOME_PARTS, SHARING_PARTS } from '../../resources/js/lib/pageParts.js';
import { SPACES, spaceOfUrl } from '../../resources/js/lib/spaces.js';
import { FIRST_VISIT, pageById, PAGES, PLAYER_NAV, TOUR } from '../../resources/js/registry/surfaces.js';

const at = (rel) => new URL('../../' + rel, import.meta.url);
const read = (rel) => readFileSync(at(rel), 'utf8');
const personal = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const OLD = ['/launchpad', '/civic', '/display/home', '/node/sharing', '/node/assistant'];

test('each part has an address on the one page, a name and a space', () => {
    assert.deepEqual(HOME_PARTS.map((p) => p.href), ['/workspace', '/workspace?part=community', '/workspace?part=display']);
    assert.deepEqual(SHARING_PARTS.map((p) => p.href), ['/settings/sharing', '/settings/sharing?part=links']);
    for (const p of [...HOME_PARTS, ...SHARING_PARTS]) assert.ok(personal[p.labelKey.replace('c_personal.', '')], p.labelKey);
    assert.deepEqual(HOME_PARTS.map((p) => spaceOfUrl(p.href)), ['me', 'community', 'household']);
});

test('no page row, menu or tour stop has an old address', () => {
    const menus = Object.values(SPACES).flatMap((s) => JSON.stringify(s).match(/"href":"([^"]+)"/g) ?? []).map((m) => m.slice(8, -1));
    const hrefs = [...PAGES, ...PLAYER_NAV, ...TOUR].map((r) => r.href).concat(FIRST_VISIT, menus).filter(Boolean);
    for (const old of OLD) assert.equal(hrefs.includes(old), false, old);
    assert.equal(PAGES.some((p) => ['launchpad', 'node-assistant'].includes(p.id)), false);
});

test('no page or component links to an old address', () => {
    const found = [];
    const walk = (dir) => {
        for (const e of readdirSync(at(dir + '/'), { withFileTypes: true })) {
            if (e.isDirectory()) walk(dir + '/' + e.name);
            else if (e.name.endsWith('.vue')) {
                const src = read(dir + '/' + e.name);
                for (const old of OLD) if (new RegExp(`href(=|: ?)["']${old}["']`).test(src)) found.push(`${dir}/${e.name} ${old}`);
            }
        }
    };
    walk('resources/js');
    assert.deepEqual(found, []);
});

test('the old page files are gone and each old address redirects', () => {
    for (const f of ['Launchpad', 'Node/Assistant', 'Node/Sharing', 'Civic/Home', 'Personal/DisplayHome']) {
        assert.equal(existsSync(at(`resources/js/Pages/${f}.vue`)), false, f);
    }
    assert.match(read('routes/web.php'), /Route::get\('\/launchpad', fn \(Request \$request\) => redirect\(/);
    assert.match(read('app/Http/Controllers/Civic/HomeController.php'), /HomePage::toPart\(\$request, 'community'\)/);
    assert.match(read('app/Http/Controllers/Personal/DisplayShellController.php'), /HomePage::toPart\(\$r, 'display'\)/);
    const node = read('app/Http/Controllers/Node/NodeController.php');
    assert.match(node, /function sharing\(Request \$request\)\s*\{\s*return redirect\('\/settings\/sharing\?'/);
    assert.match(node, /function assistant\(Request \$request\)\s*\{\s*return redirect\(\)->route\('settings\.tools'\)/);
});

test('the start page shows the parts, and a car shows the day only', () => {
    const home = read('resources/js/Pages/Personal/Home.vue');
    assert.match(home, /<CommunityToday v-if="part === 'community'"/);
    assert.match(home, /<DisplayToday v-else-if="part === 'display'"/);
    assert.match(home, /v-if="mode !== 'car'" #tabs/);
    for (const f of ['CommunityToday', 'DisplayToday']) assert.match(read(`resources/js/Components/Home/${f}.vue`), /<slot name="parts" \/>/);
});

test('what the former pages did is still on a page', () => {
    // The links page: the box guide, connect, join links and lent resources.
    const links = read('resources/js/Components/Sharing/BoxLinks.vue');
    for (const c of ['FlowLaunchCards', 'ConnectNode', 'JoinLinks', 'ResourceOffers', 'ResourceOfferWire']) assert.match(links, new RegExp('<' + c + '\\b'), c);
    // The display home: the launcher, the tab groups, the devices and the alerts.
    const display = read('resources/js/Components/Home/DisplayToday.vue');
    for (const word of ['launcher', 'groups', 'DevicePanel', '/display/shell/alerts/history']) assert.ok(display.includes(word), word);
    // The assistant page led to the model, the rights, the first start and the assistant for everyone.
    const tools = read('resources/js/Pages/Personal/AssistantTools.vue');
    for (const id of ['assistant-keys', 'node-data', 'node-assistant-start', 'node-assistant-shared']) {
        assert.ok(tools.includes(`pageHref('${id}')`), id);
        assert.ok(pageById(id).href);
    }
});

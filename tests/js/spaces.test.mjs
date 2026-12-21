// node --test tests/js/spaces.test.mjs
//
// THE ROUTE-TO-SPACE PIN (lane F1, the one frame). resources/js/lib/spaces.js owns the map of
// every address to one of the five spaces (or 'none' for an address outside the signed-in frame).
// These checks fail when:
//   - a GET route in routes/web.php, routes/auth.php or routes/setup_v2/*.php has no space;
//   - a page of the page registry has no space, or a page the navigation names sits in another space;
//   - a rule line is not in the one-line form the PHP pin reads.
// The PHP pin tests/Feature/Frame/SpaceMapPinTest.php checks every NAMED GET route of the router.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { SPACES, SPACE_IDS, SPACE_RULES, currentSpacePage, registryPagesOf, spaceOfPath, spaceOfUrl } from '../../resources/js/lib/spaces.js';
import { AREAS, PAGES } from '../../resources/js/registry/surfaces.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

/* The GET routes of a route file, with group prefixes (same reader as pageRegistry.test.mjs). */
function getRoutes(rel) {
    const lines = read(rel).split('\n');
    const noStrings = (line) => line.replace(/'(?:[^'\\]|\\.)*'/g, "''");
    const groups = [];
    const found = [];
    let depth = 0;
    for (const raw of lines) {
        const line = raw.replace(/^\s*\/\/.*$/, '');
        if (/->group\(\s*(static\s+)?function/.test(line)) {
            const prefix = line.match(/prefix\('([^']*)'\)/);
            groups.push({ depth, prefix: prefix ? prefix[1] : '' });
        }
        const get = line.match(/Route::get\(\s*'([^']*)'/);
        if (get) {
            const parts = [...groups.map((g) => g.prefix), get[1]].filter(Boolean);
            found.push(('/' + parts.join('/')).replace(/\/+/g, '/').replace(/(.)\/$/, '$1'));
        }
        for (const ch of noStrings(line)) {
            if (ch === '{') depth++;
            else if (ch === '}') {
                depth--;
                while (groups.length && groups[groups.length - 1].depth === depth) groups.pop();
            }
        }
    }
    return found;
}

const ROUTE_FILES = ['routes/web.php', 'routes/auth.php', ...readdirSync(path.join(root, 'routes/setup_v2')).filter((f) => f.endsWith('.php')).map((f) => 'routes/setup_v2/' + f)];

test('every GET route of the route files belongs to a space', () => {
    const missing = [];
    for (const rel of ROUTE_FILES) {
        for (const route of getRoutes(rel)) {
            if (spaceOfPath(route) === null) missing.push(rel + ': ' + route);
        }
    }
    assert.deepEqual(missing, [], 'add a rule to SPACE_RULES in resources/js/lib/spaces.js');
});

test('every page of the page registry belongs to one of the five spaces', () => {
    const missing = PAGES.filter((p) => p.href && !p.href.startsWith('tour:') && !p.href.startsWith('/login') && !p.href.startsWith('/register') && !p.href.startsWith('/forgot')
        && p.href !== '/' && p.href !== '/guest-call' && p.href !== '/guest-call/after')
        .filter((p) => !SPACE_IDS.includes(spaceOfUrl(p.href)))
        .map((p) => p.id + ' ' + p.href);
    assert.deepEqual(missing, []);
});

test('every page of the registry is listed on exactly one space home', () => {
    const listed = new Map();
    for (const id of SPACE_IDS) {
        for (const group of registryPagesOf(id, PAGES, AREAS)) {
            for (const item of group.items) listed.set(item.id, [...(listed.get(item.id) ?? []), id]);
        }
    }
    for (const [pageId, spaces] of listed) assert.equal(spaces.length, 1, pageId + ' is listed in ' + spaces.join(', '));
    const shown = PAGES.filter((p) => p.href && !p.href.startsWith('tour:') && p.sitemap !== false && SPACE_IDS.includes(spaceOfUrl(p.href)));
    // The Learn page has one entry, the Learn button of the header (operator 2026-12-18), so no home lists it.
    for (const p of shown) {
        if (p.href === '/learn') assert.equal(listed.has(p.id), false, 'Learn is listed only in the header');
        else assert.ok(listed.has(p.id), p.id + ' is on no space home');
    }
});

test('the pages the navigation names sit in their own space, and the first page is the home', () => {
    assert.deepEqual(SPACES.map((s) => s.id), SPACE_IDS);
    for (const space of SPACES) {
        for (const [key, href] of space.pages) {
            assert.equal(spaceOfUrl(href), space.id, `${space.id}/${key} ${href}`);
        }
        assert.equal(space.pages[0][0], 'home');
        assert.equal(currentSpacePage(space.id, space.pages[0][1]), 'home', space.id + ' home is current at its address');
    }
    assert.equal(currentSpacePage('me', '/keys?owner=me'), 'keys');
    // W-0545: the person's own room is reached from the Me menu, so a remote reaches it on a box display.
    assert.ok(SPACES[0].pages.some(([key, href]) => key === 'room' && href === '/civic/rooms/mine'), 'My room is in the Me menu');
    assert.equal(spaceOfUrl('/civic/rooms/mine'), 'me');
    assert.equal(spaceOfUrl('/civic/rooms'), 'community');
    assert.equal(currentSpacePage('me', '/workspace/tasks'), 'tasks');
    assert.equal(spaceOfUrl('/keys?owner=household'), 'household');
    assert.equal(spaceOfUrl('/keys'), 'me');
    assert.equal(spaceOfUrl('/settings/sound'), 'household');
    assert.equal(spaceOfUrl('/settings/domains'), 'box');
    assert.equal(spaceOfUrl('/bills/abc'), 'community');
    assert.equal(spaceOfUrl('/'), 'none');
});

test('each rule is one line in the form the PHP pin reads, and no prefix repeats', () => {
    const source = read('resources/js/lib/spaces.js');
    const lines = [...source.matchAll(/^\s*\['(\/[^']*)', '(me|household|organizations|community|box|none)'\],$/gm)];
    assert.equal(lines.length, SPACE_RULES.length, 'every rule on one line');
    const prefixes = SPACE_RULES.map(([p]) => p);
    assert.equal(new Set(prefixes).size, prefixes.length, 'a prefix repeats');
});

test('every settings item stands in one of the seven groups', async () => {
    const { SETTINGS_GROUPS, SETTINGS_NAV, settingsByGroup } = await import('../../resources/js/registry/surfaces.js');
    assert.deepEqual(SETTINGS_GROUPS.map((g) => g.id), ['you', 'look', 'assist', 'screens', 'share', 'posts', 'box']);
    const ids = new Set(SETTINGS_GROUPS.map((g) => g.id));
    for (const item of SETTINGS_NAV) assert.ok(ids.has(item.group), item.id + ' has no group');
    assert.equal(settingsByGroup().reduce((n, g) => n + g.items.length, 0), SETTINGS_NAV.length);
    // Every owner-only item sits in the This box group.
    for (const item of SETTINGS_NAV.filter((i) => i.operator)) assert.equal(item.group, 'box', item.id);
});

test('the header shows the person and never a role', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.doesNotMatch(shell, /highestRole|role-badge|role\.label/);
    assert.match(shell, /page\.props\.frame\?\.person/);
    assert.match(shell, /<SpaceNav v-if="!lean && user"/);
    assert.doesNotMatch(shell, /<JarvisBar/);
});

test('the frame shows the real logo from one owner, the same shapes as the approved design', () => {
    const logo = readFileSync('resources/js/Components/Brand/StatecraftLogo.vue', 'utf8');
    const design = readFileSync('public/design/first-start/index.html', 'utf8');
    // Lane F2: the artwork (the olive branches, the rotunda, its rings and rays) is copied from the
    // design's sc-olive symbol and sc-art group, shape for shape.
    const olive = design.match(/<symbol id="sc-olive".*?<\/symbol>/s)[0];
    const art = design.match(/<g id="sc-art">.*?<\/g>(?=<clipPath)/s)[0];
    const shapes = [...olive.matchAll(/<path [^>]*><\/path>/g), ...art.matchAll(/<(?:ellipse|path)[^>]*><\/(?:ellipse|path)>/g)].map((m) => m[0]);
    assert.ok(shapes.length > 30, 'the design has the artwork');
    for (const shape of shapes) assert.ok(logo.includes(shape), 'the logo keeps ' + shape.slice(0, 40));
    assert.equal(logo.includes('<rect'), false, 'no square ground');
    // The design's emblem: a purple circle, the clipped artwork at the design's scale, a gold ring.
    assert.match(logo, /<circle cx="24" cy="24" r="21" fill="#643264"\/>/);
    assert.match(logo, /transform="translate\(24 24\) scale\(0\.1696\) translate\(-148 -142\)"/);
    assert.match(logo, /stroke="var\(--gov-gold\)"/);
    assert.match(logo, /useId\(\)/, 'ids are made per instance');
    const shell = readFileSync('resources/js/Layouts/AppShellV2.vue', 'utf8');
    assert.match(shell, /import StatecraftLogo from '@\/Components\/Brand\/StatecraftLogo\.vue'/);
    assert.match(shell, /<StatecraftLogo /);
});

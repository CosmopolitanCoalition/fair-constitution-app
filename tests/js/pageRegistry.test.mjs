// node --test tests/js/pageRegistry.test.mjs
//
// THE PAGE REGISTRY PIN. resources/js/registry/surfaces.js owns every page address.
// These checks fail when:
//   - a GET page route in routes/web.php or routes/auth.php has no row in the registry;
//   - two rows share an address, or two rows share an id;
//   - a row points at an address no route serves;
//   - a menu list file holds an address of its own;
//   - a row's kit differs from the kit that owns its path on the server.
//
// A new page route needs a row in PAGE_ROWS. A new GET route that is not a page
// (a data read, a file, a redirect) goes in NOT_PAGES below, with its reason.
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    AREAS, BODY_NAV, HOST_NAV, JARVIS_GROUPS, NODE_NAV, PAGES, PLAYER_NAV, SETTINGS_NAV, SITEMAP, WORKSPACE_TILES, pageById,
} from '../../resources/js/registry/surfaces.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

/* ---------------------------------------------------------------- routes
   Reads the GET routes of a route file as text. A group's prefix is added to
   the routes inside it. Route::redirect lines are not read: a redirect is not
   a page. */
function getRoutes(rel) {
    const lines = read(rel).split('\n');
    // Braces inside a quoted string ('/household/{id}') do not open or close a group.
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

/** A route pattern as a test: {x} is one part of the path, a last {x?} may be absent. */
function matcher(pattern) {
    const parts = pattern.split('/').filter(Boolean).map((part) => {
        if (/^\{[^}]+\?\}$/.test(part)) return '(?:/[^/]+)?';
        if (part.includes('{')) return '/[^/]+';
        return '/' + part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    });
    return new RegExp('^' + (parts.join('') || '/') + '$');
}

const webRoutes = getRoutes('routes/web.php');
const authRoutes = getRoutes('routes/auth.php');
/* The lane files of the setup flow (routes/setup_v2/*.php). routes/web.php loads them, so a row
   may point at their addresses (the guest call pages, W-0790). */
const laneRoutes = readdirSync(path.join(root, 'routes/setup_v2')).filter((f) => f.endsWith('.php')).sort()
    .flatMap((f) => getRoutes('routes/setup_v2/' + f));

/* GET routes of routes/web.php that are NOT pages. Keep this list short and
   exact: every entry is one full address with the reason for its group. */
const NOT_PAGES = new Set([
    // The time zone of the person and of the box, read by the settings card.
    '/settings/appearance/clock',
    // The film as a stream for the player, not a page.
    '/workspace/media/play/live', '/workspace/media/play/look', '/workspace/media/picture',
    // A data read of the waiting screen of a setup: may this screen connect now?
    '/pair/screen',
    // W-1114: data reads of the archive of own posts: the posts, the export files on their way in, the connected accounts, and the preview of a repost.
    '/posts/archive', '/posts/archive/uploads', '/posts/archive/accounts', '/posts/repost',
    // W-1114: data reads of the paid ads of own posts, and of the figures of each post in each place.
    '/posts/ads', '/posts/figures',
    // W-1114: data reads of the open profile (outside social networks): its state and its followers.
    '/settings/open-social/data', '/settings/open-social/followers',
    // W-0548: data reads of the phone page and the messages page: the recent calls, and the ways to reach somebody outside.
    '/outside/calls', '/outside/ways',
    // W-1118: data reads of the bridged chats, of the links that need the person, and of the servers of a Discord bot.
    '/bridge-chats', '/connections/chats/needs', '/connections/chats/servers',
    // Sign-in steps, redirects and one-time links. They send the person on and show no page of their own.
    '/oauth/authorize', '/continue', '/kiosk/enter', '/learn/guides', '/operator/console',
    // W-0666 (one sign-in): the old operator sign-in address. It sends a guest to /login and a signed-in person to /operator.
    '/operator/login',
    // Work row W-1108: the step a phone opens by the code on a screen. A page with no shell and no menu, reached only by that one-time link.
    '/phone-step', '/phone-step/over',
    // Work row W-1115: the one-time door to DocuSeal, and what the web server asks at the name of DocuSeal. Redirects, yes-or-no answers and two notices with no shell.
    '/node/signing/open', '/signing/door', '/signing/pass', '/signing/closed', '/signing/off',
    // Work row W-1115: the state of a document that is out for signature (JSON), its PDF files, and the empty signature sheet. The pages of the agreements show them.
    '/signatures/waiting', '/signatures/sheet.pdf',
    // Work row W-0545: the person's own personal room. The address makes the room on the first open and sends the person to its page.
    '/civic/rooms/mine',
    // Merged pages. The old address sends the person to the page that now does the job.
    '/node/assistant/tools', '/node/assistant/surfaces', '/node/assistant', '/node/sharing', '/launchpad', '/civic', '/display/home',
    // Data reads of fleet 3: the person's one conversation and the change feed. No page of their own.
    '/assistant-conversation', '/workspace/changes',
    // Data reads of wave U: the membership offers of a person and the hand-off link of a shared screen. No page of their own.
    '/membership-offers', '/handoff/link',
    // Data read of fleet 5: the organization assets a person may see. No page of its own.
    '/organizations/assets/mine',
    // Data read of fleet 6: the join approval settings. No page of its own.
    '/settings/join-approval/data',
    // Data reads of fleet 7. Each feeds a section of an existing page.
    '/household/across', '/posts/linked', '/settings/linked-shares', '/workspace/linked-shares',
    '/node/offers/wire', '/settings/copies/restores', '/settings/mesh-health/data', '/settings/mesh-health/brief', '/node/kind/data',
    '/settings/two-node-check/data', '/settings/two-node-check/export',
    // Data reads of fleet 8.
    '/settings/interfaces/devices', '/display/place', '/display/speaker', '/settings/voice-print/data', '/settings/relationships/data',
    // A file sent as it is, not a page of the app.
    '/workspace/rubric', '/node/lab/export',
    // Lane network-voice (W-0738): the last graph of the person as JSON. The page itself is /machines/graph.
    '/machines/graph/data',
    // Data reads a page makes in the background. Each answers with data, not with a page.
    '/settings/boxes/find', '/settings/audience/fields', '/settings/audience/item', '/settings/domains/find',
    '/settings/sound/now', '/settings/runs-where/communities',
    // map-sources lane (W-0610): the map data section of the "What runs where" page reads these.
    '/settings/map-sources/data', '/settings/map-sources/linked',
    // Work row W-1116: the map entries of one part of the map, as JSON. The Atlas page reads it.
    '/atlas/entries',
    // Lane atlas-boot (W-0693): the state of the Map settings page as JSON.
    '/settings/map/data',
    '/people/card', '/settings/profile-card/data', '/settings/post-copies/data', '/connections/homes/data', '/economy/linked/data', // fleet 17: data reads
    '/settings/mail/data', '/node/update/data', // fleet 16: data reads of the mail and update pages
    // Lane node-watch-copies (W-0742, W-0668): the state of the Watch and copies page as JSON.
    '/settings/node-care/data',
    // Data reads: the appearance state as JSON (AppearanceController::show, read by the Settings page) and
    // the main box's media list for a satellite (MainBoxMediaController::browse).
    '/settings/appearance', '/workspace/media/main/browse', '/workspace/media/main/open',
    // Lane two-node-check (W-0620): /data is the state of the page as JSON, and /export is the export block as plain text.
    '/settings/two-node-check/data', '/settings/two-node-check/export',
    // Data reads of fleet 8.
    '/settings/interfaces/devices', '/display/place', '/display/speaker', '/settings/voice-print/data', '/settings/relationships/data',
    '/drafts', '/drafts/list',
    // room-behaviour lane (W-0560): the rooms section of the household page, and the room state a screen reads.
    '/household/rooms', '/household/rooms/screen',
    // W-0607: the state of the locked area. It says only that the area exists and whether it is open.
    '/locked-area/state',
    // Lane timers (W-0623): the timers of the person, read by the strip on every page and by the timers page.
    '/workspace/timers/data',
    '/household/places', '/posts/feed', '/posts/audiences', '/posts/reports', '/posts/circles',
    '/display/people', '/display/idle', '/display/shell', '/display/shell/alerts', '/display/shell/alerts/history', '/display/shell/devices',
    '/broadcasts', '/broadcasts/mine', '/broadcasts/cohosts', '/broadcasts/scenes', '/broadcasts/scenes/picture',
    '/connections/services/home_assistant/entities',
    '/messenger/state', '/messenger/conversations', '/messenger/public-options',
    '/workspace/device', '/workspace/overlay',
    '/workspace/media/browse', '/workspace/media/stream', '/workspace/media/subtitles', '/workspace/media/tracks',
    // W-0594: the kept position of one item and the continue list are data reads of the player.
    '/workspace/media/position', '/workspace/media/continue',
    // Lane music-library (W-0621): the state, the search and the room queue are data reads of the music page.
    '/workspace/music/state', '/workspace/music/search', '/workspace/music/queue',
    // Lane workout-model (W-0627): the state is a data read of the workouts page.
    '/workspace/workouts/state',
    // Fleet 9: data reads of the connections page and of the assistant drawer.
    '/connections/scopes', '/assistant-conversation/upkeep',
    '/workspace/media/details/state', '/broadcasts/schedules',
    '/settings/watches/data', '/settings/voice-sounds/data', '/settings/assistant-voices/data', '/settings/assistant-modes/data', '/settings/assistant-modes/rooms', '/workspace/routines/pack/templates', '/settings/record-translation/data', '/message-translation/status',
    '/settings/sites/list', '/settings/articles/data', '/posts/sources',
    // Lane workout-mode (W-0628): the state of the live workout is a data read of the workout mode page.
    '/workspace/workouts/live/state',
    // Lane layouts-undo (W-0734): the layout of the screens page is a data read of that page.
    '/display/layout',
    // Lane text-translation (W-0637): the terms of one glossary, a data read of the glossary page.
    '/workspace/content/glossary/terms',
    '/node/health/measure', '/node/choices', '/node/links', '/node/connect', '/node/offers', '/reach-check', '/tls-ask',
    '/federation/cluster/sync-progress', '/civic/jurisdictions/search',
    '/system/translations/progress', '/system/translations/packages',
    '/operator/operations/apply-status',
    '/dev/users', '/dev/playtest/state', '/dev/scenario/state',
    // Lane monitoring (W-0724, W-0739): the state of the Machines and network page, as data.
    '/machines/data',
    // Lane body-homes (W-0624): the menu entries of households and organizations, as data.
    '/homes/menu',
    // Lane post-queue (W-0642): the content project files an outside post can carry, a data read of the outside posts page.
    '/workspace/posts/files',
    // Lane long-posts (W-0749): the followers of a writer and the articles of followed writers, data reads of the articles page.
    '/settings/articles/followers', '/settings/articles/following',
    // Lane pay-connections (W-0750): the state of the Payments section for one holder, as data.
    '/connections/payments/data', '/connections/mailboxes',
    '/connections/outside-money/approved', // W-1117: a person comes back here from the bank, and it sends them to the page
    // Lane follower-counts: the numbers of a person's own accounts. "My reach" on /connections/services shows them.
    '/connections/reach',
    // Lane display-box (W-0740, W-0741): the touch settings, the drive list, a drive's folder and the Bluetooth list. Data reads of the display box page.
    '/display/box/touch', '/display/box/drives', '/display/box/drives/files', '/display/box/bluetooth',
    // Lane box-files (W-0741): a page of a drive's folder, the byte stream of one file, the copies and a PIN pairing. Data reads of the display box page.
    '/display/box/drives/page', '/display/box/drives/stream', '/display/box/copies', '/display/box/bluetooth/pin',
    // Lane node-block-receipts (W-0695): the person's filings carried to another node, a data read of the Record tab of /civic/record.
    '/civic/carried-filings',
    // Lane home-shares (W-0729, W-0723): data reads of the home folders page and of the own-sync page, and one file of the own folder.
    // W-1037: the moves of the sites of the person as JSON. The page itself is /settings/sites.
    '/settings/sites/moves',
    '/settings/folders/data', '/settings/folders/file', '/settings/own-sync/data',
    // Lane F1 (the one frame): the notice and the notification list of the frame, as data.
    '/frame/notices',
]);

/* Two kinds of address are data by their place, so they need no line above:
   everything under /api/ and /.well-known/. */
const DATA_PREFIXES = ['/api/', '/.well-known/'];

const live = PAGES.filter((page) => page.href && !page.href.startsWith('tour:'));
const pathOf = (href) => href.split(/[?#]/)[0];
const registered = new Set(live.map((page) => pathOf(page.href)));

/* A page's own data read is named <page address>/list or <page address>/data.
   It is data only when the page above it has a row, so the rule cannot hide a page. */
function isDataReadOfAPage(address) {
    const cut = address.match(/^(.+)\/(list|data)$/);
    return !!cut && registered.has(cut[1]);
}

/** The addresses in routes/web.php and routes/auth.php that must each have a row. */
function pageAddresses() {
    const out = new Set();
    for (const route of [...webRoutes, ...authRoutes]) {
        // /legislature/{sub?} is also the page /legislature.
        const address = route.replace(/\/\{[^}]+\?\}$/, '') || '/';
        // A route with a record in its address has no row. See the header of surfaces.js.
        if (address.includes('{')) continue;
        if (DATA_PREFIXES.some((prefix) => address.startsWith(prefix))) continue;
        if (NOT_PAGES.has(address) || isDataReadOfAPage(address)) continue;
        out.add(address);
    }
    return out;
}

test('the route reader finds the routes', () => {
    assert.ok(webRoutes.length > 300, 'the reader found only ' + webRoutes.length + ' GET routes in routes/web.php');
    for (const known of ['/login', '/login/verify', '/register']) assert.ok(authRoutes.includes(known), 'the reader lost the route ' + known);
    for (const known of ['/', '/settings/tools', '/household/{id}/files', '/node/reach', '/civic/record', '/system/audit-chain', '/operator/dns', '/dev/electoral-kit']) {
        assert.ok(webRoutes.includes(known), 'the reader lost the route ' + known);
    }
});

test('every GET page route in routes/web.php and routes/auth.php has a row', () => {
    const missing = [...pageAddresses()].filter((address) => !registered.has(address));
    assert.deepEqual(missing, [], 'These page routes have no row in registry/surfaces.js. Add a row, or add the address to NOT_PAGES when it is not a page: ' + missing.join(', '));
});

test('the list of routes that are not pages holds no dead line', () => {
    const served = new Set(webRoutes);
    const gone = [...NOT_PAGES].filter((address) => !served.has(address));
    assert.deepEqual(gone, [], 'NOT_PAGES names routes that no longer exist: ' + gone.join(', '));
    const both = [...NOT_PAGES].filter((address) => registered.has(address));
    assert.deepEqual(both, [], 'An address is both a row and in NOT_PAGES: ' + both.join(', '));
});

test('no two rows share an address and no two rows share an id', () => {
    const byHref = new Map();
    for (const page of live) byHref.set(page.href, [...(byHref.get(page.href) ?? []), page.id]);
    const shared = [...byHref].filter(([, ids]) => ids.length > 1).map(([href, ids]) => href + ' (' + ids.join(', ') + ')');
    assert.deepEqual(shared, [], 'Rows share an address: ' + shared.join('; '));
    const ids = PAGES.map((page) => page.id);
    assert.equal(new Set(ids).size, ids.length, 'Two rows share an id');
});

test('every row address is served by a route', () => {
    const tests = [...webRoutes, ...authRoutes, ...laneRoutes].map(matcher);
    const dead = live.filter((page) => !tests.some((re) => re.test(pathOf(page.href)))).map((page) => page.id + ' ' + page.href);
    assert.deepEqual(dead, [], 'Rows point at addresses no route serves: ' + dead.join(', '));
});

test('every row has an id, a label, a label key, an area, a kit and its menus', () => {
    const areas = new Set(AREAS.map((area) => area.key));
    const kits = new Set(['individual', 'household', 'organization', 'community']);
    const menus = new Set(['sitemap', 'player', 'settings', 'node', 'host', 'jarvis', 'tiles']);
    for (const page of PAGES) {
        assert.match(page.id, /^[a-z0-9_-]+$/, 'id ' + page.id);
        assert.ok(typeof page.label === 'string' && page.label.length > 0, 'label of ' + page.id);
        assert.match(page.labelKey, /^c_[a-z_]+\..+/, 'label key of ' + page.id);
        assert.ok(areas.has(page.area), 'area of ' + page.id);
        assert.ok(kits.has(page.kit), 'kit of ' + page.id);
        assert.ok(Array.isArray(page.menus) && page.menus.every((menu) => menus.has(menu)), 'menus of ' + page.id);
        assert.ok(page.href === null || typeof page.href === 'string', 'address of ' + page.id);
    }
    assert.equal(new Set(AREAS.map((area) => area.key)).size, AREAS.length, 'Two areas share a key');
});

test('the label keys in the catalogs this app ships hold the English label', () => {
    const catalogs = new Map();
    const catalog = (name) => {
        if (!catalogs.has(name)) {
            const file = path.join(root, 'resources/js/i18n/locales/en', name + '.json');
            catalogs.set(name, existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : null);
        }
        return catalogs.get(name);
    };
    const value = (key) => {
        const dot = key.indexOf('.');
        const cat = catalog(key.slice(0, dot));
        return cat === null ? null : cat[key.slice(dot + 1)];
    };
    const bad = [];
    for (const page of PAGES) {
        const found = value(page.labelKey);
        if (found !== null && found !== page.label) bad.push(page.labelKey + ' is "' + found + '", the row says "' + page.label + '"');
    }
    for (const item of SETTINGS_NAV) {
        for (const key of [item.labelKey, item.hintKey]) if (!value(key)) bad.push('missing ' + key);
    }
    for (const section of SITEMAP) if (value(section.titleKey) !== section.title) bad.push('area title ' + section.titleKey);
    assert.deepEqual(bad, []);
});

test('the kit of a row is the kit that owns its path on the server', () => {
    // App\Services\Node\NodeKits::PATHS, read as text: 'kit' => ['/path', ...].
    const php = read('app/Services/Node/NodeKits.php');
    const block = php.slice(php.indexOf('public const PATHS = ['), php.indexOf('];', php.indexOf('public const PATHS = [')));
    const owned = [];
    for (const [, kit, list] of block.matchAll(/'(\w+)'\s*=>\s*\[([^\]]*)\]/g)) {
        for (const [, prefix] of list.matchAll(/'([^']+)'/g)) owned.push([kit, prefix]);
    }
    assert.ok(owned.length > 0, 'the kit path map was not read');
    for (const page of live) {
        const address = pathOf(page.href);
        const owner = owned.find(([, prefix]) => address === prefix || address.startsWith(prefix + '/'))?.[0];
        if (owner) assert.equal(page.kit, owner, page.id + ' sits under a path of the ' + owner + ' kit');
        else assert.ok(!['household', 'organization'].includes(page.kit), page.id + ' names a kit that does not own its path');
    }
});

test('each menu is made from the rows', () => {
    const hrefOf = (id) => pageById(id).href;
    for (const item of PLAYER_NAV) assert.equal(item.href, hrefOf(item.page));
    for (const item of SETTINGS_NAV) assert.equal(item.href, hrefOf(item.page));
    for (const item of NODE_NAV) assert.equal(item.href, hrefOf(item.page));
    for (const item of HOST_NAV) assert.equal(item.href, hrefOf(item.page));
    for (const group of JARVIS_GROUPS) for (const tab of group.tabs) assert.equal(tab.href, hrefOf(tab.id));
    for (const tile of WORKSPACE_TILES) assert.equal(tile.href, hrefOf(tile.id));
    // The key a page passes as `current` names one item only.
    for (const list of [SETTINGS_NAV.map((i) => i.id), NODE_NAV.map((i) => i.key), HOST_NAV.map((i) => i.key), PLAYER_NAV.map((i) => i.id)]) {
        assert.equal(new Set(list).size, list.length);
    }
    // The node page routes have a row (four merged pages only redirect), and the Settings list keeps its 30 items.
    assert.equal(PAGES.filter((page) => page.href?.startsWith('/node')).length, 26); // the box controls added /node/controls; row W-1115 added /node/signing; work row W-1112 added /node/exposed, /node/network and /node/my-devices; lane names-mail (W-0673) added /node/local-names; lane media-worker (W-0633) added /node/media-worker; lane satellite-node added /node/kind; work row W-1111 added /node/code
    // Desk, fleet 14 merge: Map, Economy achievements and Record translation make forty-seven items.
    // Lane account-close-export (W-0651): My data makes forty-eight.
    // Lane home-shares (W-0729, W-0723): Home folders and Your other nodes make forty-nine.
    assert.equal(SETTINGS_NAV.length, 68); // the sound of the box got its own page; the box controls added Remote login and sound; W-1120 added Sign-up credits; W-1118 added Outside chats; W-1117 added Outside money; row W-1115 added Signing program; W-1114 added the open profile; work row W-1112 added What is open, Private network and My phones and computers; lane names-mail added Names at home; fleet 16 added mail; fleet 17 added six; W-1050 added Toolkits; W-1108 added Connections to offer
    assert.equal(SETTINGS_NAV.filter((item) => item.operator).length, 15);
});

test('the menu list files hold no address of their own', () => {
    // A quoted string that starts with a slash and a letter is an address.
    const address = /['"`]\/[a-z]/;
    for (const rel of ['resources/js/Components/Operator/hostNavigation.js']) {
        const source = read(rel);
        assert.doesNotMatch(source, address, rel + ' holds an address');
        assert.match(source, /registry\/surfaces\.js/, rel + ' does not read the registry');
    }
    // The screen bar and the workspace home page keep a few fixed links (the switch of the bar
    // itself), so the check here is for a page list: an address inside a list in the script.
    for (const [rel, name] of [['resources/js/Components/Jarvis/JarvisBar.vue', 'JARVIS_GROUPS'], ['resources/js/Pages/Personal/Home.vue', 'WORKSPACE_TILES']]) {
        const source = read(rel);
        const script = source.slice(0, source.indexOf('</script>'));
        assert.match(script, new RegExp(name), rel + ' does not read ' + name);
        assert.doesNotMatch(script, /\[\s*['"]\/(workspace|node|connections|settings)/, rel + ' holds a page list of its own');
        assert.doesNotMatch(script, /['"]\/(workspace|node|connections|settings)\/[a-z-]+['"]/, rel + ' holds a page address of its own');
    }
});

test('rows that pointed at another row are gone, and My workspace opens the workspace', () => {
    const ids = new Set(PAGES.map((page) => page.id));
    for (const gone of ['board-elections', 'org-settings', 'operator-console', 'vacancy-countback']) assert.equal(ids.has(gone), false, gone);
    assert.equal(pageById('election-board-console').href, '/board');
    assert.equal(PLAYER_NAV.find((item) => item.id === 'workspace').href, '/workspace');
    assert.equal(PLAYER_NAV.find((item) => item.id === 'my-node').href, '/node');
    // Lane body-homes (W-0624): the bodies menu reads its addresses from the rows.
    assert.equal(pageById('org-mine').href, '/organizations/mine');
    assert.equal(pageById('org-mine').kit, 'organization');
    assert.deepEqual(BODY_NAV.map((b) => [b.kind, b.href, b.moreHref, b.startHref]), [
        ['household', pageById('household').href, pageById('household').href, pageById('household').href],
        ['organization', pageById('org-registry').href, pageById('org-mine').href, null],
    ]);
    // The two old election addresses still answer: they redirect to the board.
    const web = read('routes/web.php');
    assert.match(web, /Route::redirect\('\/elections\/board', '\/board'\)/);
    assert.match(web, /Route::redirect\('\/elections\/countback', '\/board'\)/);
});

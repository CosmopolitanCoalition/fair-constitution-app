/* ============================================================================
   CGA — lib/spaces.js

   THE ROUTE-TO-SPACE MAP. The one frame (Layouts/AppShellV2.vue) has one
   navigation with five spaces: Me, Household, Organizations, Community and
   This box. Every address of the app belongs to exactly one space, and this
   file is the one place that says which.

   SPACE_RULES is a list of [address prefix, space]. The longest prefix that
   matches an address wins. A prefix matches the address itself and every
   address under it ('/settings' matches '/settings/sound'). The prefix '/'
   matches the front page only.

   The space 'none' marks addresses outside the signed-in frame: sign-in
   pages, invitation links, public sites, files and machine reads (/api).

   Keep each rule on ONE line in the form ['/prefix', 'space'],
   Two pins read the rules as text:
     tests/js/spaces.test.mjs              every GET route in the route files
     tests/Feature/Frame/SpaceMapPinTest.php  every named GET route of the router
   A new route with no rule fails both. Add a rule here, never a default.

   SPACES holds the five spaces: their home, their mark and the short list of
   pages the navigation shows under the space. Every other page of a space is
   listed on the space home ("All pages in this space"), from the page
   registry (registry/surfaces.js) and this map, so no page is lost.

   This file holds data and plain functions only, so a test runs it with no browser.
   ============================================================================ */

import { pageLanguage, personInitials } from './textFormats.js';
/**
 * Lane F2: the page that sets a person's home place, opened from "Set your home" on the Community
 * home. Today it is the residency page. Lane build/wn-who-where adds the place step of first start
 * (Components/FirstStart/WhereStep.vue, /first-start/where/...); when that lane is on main, change
 * this one value to its address.
 */
export const SET_HOME_HREF = '/civic/residency';

/** The pages (Inertia component names) that draw their own place row: the frame leaves its
    Community place row (Components/Community/PlaceRow.vue) out of them, so a page has one. */
export const OWN_PLACE_ROW_PAGES = ['Jurisdictions/Browse'];

/** The five spaces, in the order the navigation shows them. */
export const SPACE_IDS = ['me', 'household', 'organizations', 'community', 'box'];

/* [address prefix, space]. One rule per line. */
export const SPACE_RULES = [
    ['/', 'none'],
    /* ---- outside the signed-in frame */
    ['/api', 'none'],
    ['/internal', 'none'],
    ['/.well-known', 'none'],
    // W-1114: the open social protocol, read by other servers.
    ['/ap', 'none'],
    ['/_matrix', 'none'],
    ['/dav', 'none'],
    ['/oauth', 'none'],
    // Work row W-1108: the one step a phone does for the screen. The phone is signed in for that step only.
    ['/phone-step', 'none'],
    ['/auth', 'none'],
    ['/up', 'none'],
    ['/storage', 'none'],
    ['/login', 'none'],
    ['/register', 'none'],
    ['/forgot', 'none'],
    ['/reset', 'none'],
    ['/i', 'none'],
    ['/mail-confirm', 'none'],
    ['/article-mail', 'none'],
    ['/articles', 'none'],
    ['/site', 'none'],
    ['/pay', 'none'],
    ['/ping', 'none'],
    ['/continue', 'none'],
    ['/guest-call', 'none'],
    ['/sound', 'none'],
    ['/voice-sounds', 'none'],
    ['/post-media', 'none'],
    ['/post-reach', 'none'],
    ['/outside-posts', 'none'],
    ['/message-translation', 'none'],
    ['/transcript-services', 'none'],
    ['/assistant-conversation', 'none'],
    ['/frame', 'none'],
    ['/locked-area', 'none'],
    // Work row W-0922: the address of the page in front for the QR hand-off. A JSON answer of the frame, no page.
    ['/handoff', 'none'],
    // Work row W-1115: what the web server asks at the name of DocuSeal, and its two notices. No page of the frame.
    ['/signing', 'none'],
    // W-0779: the map data files this box offers to other boxes. Files, no page.
    ['/map-bundle', 'none'],
    ['/svc', 'none'],
    /* ---- Me: the person's own day, tools, accounts and settings */
    ['/workspace', 'me'],
    // The person's own personal room (W-0545). The address forwards to the room page.
    ['/civic/rooms/mine', 'me'],
    // Lane GF1: the guided flows (/flows/<id>). A person runs them as themself; each flow file names its own space too.
    ['/flows', 'me'],
    ['/jarvis', 'me'],
    ['/keys', 'me'],
    ['/calendars', 'me'],
    ['/contacts', 'me'],
    ['/group-contacts', 'me'],
    ['/conversations', 'me'],
    ['/drafts', 'me'],
    ['/followups', 'me'],
    ['/projects', 'me'],
    ['/questions', 'me'],
    ['/tasks', 'me'],
    ['/labels', 'me'],
    ['/messages', 'me'],
    ['/messenger', 'me'],
    ['/mail', 'me'],
    ['/receptionist', 'me'],
    ['/outside', 'me'],
    ['/bridge-chats', 'me'],
    ['/posts', 'me'],
    ['/share-in', 'me'],
    ['/approvals', 'me'],
    ['/linked-shares', 'me'],
    ['/connections', 'me'],
    ['/assistant-keys', 'me'],
    ['/settings', 'me'],
    ['/search', 'me'],
    ['/system/app', 'me'],
    ['/videos', 'me'],
    ['/achievements', 'me'],
    ['/economy/wallet', 'me'],
    ['/signatures', 'me'],
    /* ---- Household: the people you live with, rooms, screens and sound */
    ['/spaces/household', 'household'],
    ['/household', 'household'],
    ['/household/cutover', 'household'],
    ['/homes', 'household'],
    ['/workspace/devices', 'household'],
    ['/display', 'household'],
    ['/broadcasts', 'household'],
    ['/live', 'household'],
    ['/pair', 'household'],
    ['/device', 'household'],
    ['/kiosk', 'household'],
    ['/car', 'household'],
    ['/remote', 'household'],
    ['/settings/join-approval', 'household'],
    ['/settings/folders', 'household'],
    ['/settings/interfaces', 'household'],
    ['/settings/sound', 'household'],
    ['/settings/voice-sounds', 'household'],
    ['/settings/assistant-modes', 'household'],
    /* ---- Organizations: the groups you belong to, work and trade */
    ['/spaces/organizations', 'organizations'],
    ['/organizations', 'organizations'],
    ['/membership-offers', 'organizations'],
    ['/economy', 'organizations'],
    ['/shared-ledger', 'organizations'],
    ['/learn/manage', 'organizations'],
    ['/videos/manage', 'organizations'],
    /* ---- Community: places, elections, chambers, courts and the public record */
    ['/spaces/community', 'community'],
    ['/civic', 'community'],
    ['/civic-endorsements', 'community'],
    ['/explore', 'community'],
    ['/journeys', 'community'],
    // Merged into the front page (W-0579). The address redirects.
    ['/launchpad', 'community'],
    ['/tour', 'community'],
    ['/learn', 'community'],
    // W-0527: the help documents of the services a box connects to.
    ['/help/setup', 'me'],
    ['/support', 'community'],
    ['/people', 'community'],
    ['/jurisdictions', 'community'],
    ['/legislatures', 'community'],
    ['/legislature', 'community'],
    ['/rooms', 'community'],
    ['/elections', 'community'],
    ['/candidates', 'community'],
    ['/board', 'community'],
    ['/bills', 'community'],
    ['/laws', 'community'],
    ['/institution-maps', 'community'],
    ['/institution-maps/organization', 'organizations'],
    ['/committees', 'community'],
    ['/sessions', 'community'],
    ['/vacancies', 'community'],
    ['/nominations', 'community'],
    ['/executive', 'community'],
    ['/executives', 'community'],
    ['/demo', 'community'],
    ['/departments', 'community'],
    ['/judiciary', 'community'],
    ['/judiciaries', 'community'],
    ['/cases', 'community'],
    ['/constitutional-challenges', 'community'],
    ['/records', 'community'],
    ['/transcripts', 'community'],
    ['/recordings', 'community'],
    ['/system', 'community'],
    ['/public-finance', 'community'],
    ['/economy/units', 'community'],
    ['/economy/stipend', 'community'],
    ['/economy/help', 'community'],
    ['/economy/treasury', 'community'],
    ['/atlas', 'community'],
    ['/reach', 'community'],
    ['/federation', 'community'],
    /* ---- This box: the box itself, its setup, its links and its owner's tools */
    ['/spaces/box', 'box'],
    ['/node', 'box'],
    ['/node-read', 'box'],
    ['/node-watch', 'box'],
    ['/reach-check', 'box'],
    ['/tls-ask', 'box'],
    ['/machines', 'box'],
    ['/setup', 'box'],
    ['/first-start', 'box'],
    ['/operator', 'box'],
    ['/horizon', 'box'],
    ['/assistant', 'box'],
    ['/baseline', 'box'],
    ['/geodata', 'box'],
    ['/foundation', 'box'],
    ['/coverage', 'box'],
    ['/coverage-ops', 'box'],
    ['/building', 'box'],
    ['/dev', 'box'],
    ['/simworld', 'box'],
    ['/workspace/rubric', 'box'],
    ['/system/translations', 'box'],
    ['/settings/boxes', 'box'],
    ['/settings/domains', 'box'],
    ['/settings/copies', 'box'],
    ['/settings/own-sync', 'box'],
    ['/settings/runs-where', 'box'],
    ['/settings/mesh-health', 'box'],
    ['/settings/node-care', 'box'],
    ['/settings/two-node-check', 'box'],
    ['/settings/import', 'box'],
    ['/settings/record-translation', 'box'],
];

/* The owner filter of Accounts and keys names a space: /keys?owner=household is in Household. */
/* A part of the start page belongs to the space it shows (W-0579): /workspace?part=community is in Community. */
const HOME_PART_SPACE = { community: 'community', display: 'household' };
const CONNECTION_OWNER_SPACE = { organization: 'organizations', household: 'household', community: 'community' };
const KEYS_OWNER_SPACE = { me: 'me', household: 'household', organization: 'organizations', box: 'box' };

/** The address part of a url: no query, no hash, no trailing slash. */
export function pathOf(url) {
    const path = String(url || '/').split(/[?#]/)[0] || '/';
    return path.length > 1 ? path.replace(/\/+$/, '') : path;
}

/**
 * The space of one address, or null when no rule matches (a fault the pins catch).
 * A route pattern ('/bills/{bill}') resolves too: its fixed first part decides.
 */
export function spaceOfPath(path) {
    const here = pathOf(path);
    let best = null;
    let bestLen = -1;
    for (const [prefix, space] of SPACE_RULES) {
        const hit = prefix === '/' ? here === '/' : here === prefix || here.startsWith(prefix + '/');
        if (hit && prefix.length > bestLen) {
            best = space;
            bestLen = prefix.length;
        }
    }
    return best;
}

/** The space of a full url. Accounts and keys follows its owner filter; a guided setup follows its owner; Settings opened at its box group is in This box. */
export function spaceOfUrl(url) {
    const path = pathOf(url);
    const query = new URLSearchParams(String(url).split('?')[1]?.split('#')[0] || '');
    if (path === '/keys' && KEYS_OWNER_SPACE[query.get('owner')]) return KEYS_OWNER_SPACE[query.get('owner')];
    /* The guided setup and the payments name the holder they are for: ?owner=organization or ?owner_type=organization. */
    if (path.startsWith('/connections/')) {
        const space = CONNECTION_OWNER_SPACE[query.get('owner') || query.get('owner_type')];
        if (space) return space;
    }
    if (path === '/workspace' && HOME_PART_SPACE[query.get('part')]) return HOME_PART_SPACE[query.get('part')];
    /* The box group of Settings is the Box settings page of This box. */
    if (path === '/settings' && query.get('group') === 'box') return 'box';
    return spaceOfPath(path);
}

/*
 * The spaces. `pages` is the short list the navigation shows under the space:
 * [id, href, label key, English label]. The first page is the space home.
 * `owner` marks a space whose changes need the owner of the box; every
 * person may still read it (a role gates actions, never a page).
 */
export const SPACES = [
    {
        id: 'me', icon: 'user', labelKey: 'c_frame.space_me', label: 'Me', shortKey: 'c_frame.space_me_short',
        pages: [
            ['home', '/workspace', 'c_frame.pg_me_home', 'Today'],
            ['calendar', '/workspace/calendar', 'c_frame.pg_me_calendar', 'Calendar'],
            ['tasks', '/workspace/tasks', 'c_frame.pg_me_tasks', 'Tasks'],
            // Work row W-0557: the routines and the dashboards of the person have their menu entry.
            ['routines', '/workspace/routines', 'c_frame.pg_me_routines', 'Routines'],
            ['dashboards', '/workspace/dashboards', 'c_frame.pg_me_dashboards', 'Dashboards'],
            ['messages', '/messages', 'c_frame.pg_me_messages', 'Messages'],
            // The person's own personal room (W-0545). On a box display the remote reaches it from this menu.
            ['room', '/civic/rooms/mine', 'c_frame.pg_me_room', 'My room'],
            ['media', '/workspace/media', 'c_frame.pg_me_media', 'Media'],
            ['assistant', '/workspace/jarvis', 'c_frame.pg_me_assistant', 'Assistants'],
            ['keys', '/keys?owner=me', 'c_frame.pg_keys', 'Accounts and keys'],
            ['settings', '/settings', 'c_frame.pg_settings', 'Settings'],
        ],
    },
    {
        id: 'household', icon: 'home', labelKey: 'c_frame.space_household', label: 'Household', shortKey: 'c_frame.space_household_short',
        pages: [
            ['home', '/spaces/household', 'c_frame.pg_hh_home', 'Home'],
            ['people', '/household', 'c_frame.pg_hh_people', 'People and rules'],
            ['devices', '/workspace/devices', 'c_frame.pg_hh_devices', 'Home and TV'],
            ['screens', '/display/screens', 'c_frame.pg_hh_screens', 'Screens'],
            ['sound', '/settings/sound', 'c_frame.pg_hh_sound', 'Sound and speakers'],
            ['keys', '/keys?owner=household', 'c_frame.pg_keys', 'Accounts and keys'],
        ],
    },
    {
        id: 'organizations', icon: 'building', labelKey: 'c_frame.space_organizations', label: 'Organizations', shortKey: 'c_frame.space_organizations_short',
        pages: [
            ['home', '/spaces/organizations', 'c_frame.pg_org_home', 'My organizations'],
            ['registry', '/organizations', 'c_frame.pg_org_registry', 'All organizations'],
            ['work', '/economy', 'c_frame.pg_org_work', 'Work and trade'],
            ['keys', '/keys?owner=organization', 'c_frame.pg_keys', 'Accounts and keys'],
        ],
    },
    {
        id: 'community', icon: 'landmark', labelKey: 'c_frame.space_community', label: 'Community', shortKey: 'c_frame.space_community_short',
        pages: [
            ['home', '/spaces/community', 'c_frame.pg_civ_home', 'Home'],
            ['places', '/jurisdictions', 'c_frame.pg_civ_places', 'Places'],
            ['elections', '/elections', 'c_frame.pg_civ_elections', 'Elections'],
            ['chambers', '/legislatures', 'c_frame.pg_civ_chambers', 'Chambers'],
            ['courts', '/judiciary/docket', 'c_frame.pg_civ_courts', 'Courts'],
            ['square', '/civic/square', 'c_frame.pg_civ_square', 'The square'],
            ['records', '/system/public-records', 'c_frame.pg_civ_records', 'Records'],
        ],
    },
    {
        id: 'box', icon: 'box', labelKey: 'c_frame.space_box', label: 'This box', shortKey: 'c_frame.space_box_short', owner: true,
        pages: [
            ['home', '/spaces/box', 'c_frame.pg_box_home', 'Box home'],
            ['setup', '/spaces/box/setup', 'c_frame.pg_box_setup', 'Box setup'],
            ['settings', '/settings?group=box', 'c_frame.pg_box_settings', 'Box settings'],
            ['health', '/node/health', 'c_frame.pg_box_health', 'Health'],
            ['keys', '/keys?owner=box', 'c_frame.pg_keys', 'Accounts and keys'],
        ],
    },
];

const SPACE_BY_ID = Object.fromEntries(SPACES.map((s) => [s.id, s]));

/** One space by id, or null. */
export function spaceById(id) {
    return SPACE_BY_ID[id] ?? null;
}

/** The home address of a space. */
export function spaceHome(id) {
    return spaceById(id)?.pages[0][1] ?? '/workspace';
}

/** The pages the navigation shows under one space, as objects. */
export function spacePages(id) {
    return (spaceById(id)?.pages ?? []).map(([key, href, labelKey, label]) => ({ key, href, labelKey, label }));
}

/**
 * The short page of a space that is the current page, or null. The longest href that
 * matches the address wins; a query in the href ('/keys?owner=me') must match too.
 */
export function currentSpacePage(id, url) {
    const here = pathOf(url);
    const query = new URLSearchParams(String(url || '').split('?')[1]?.split('#')[0] || '');
    let best = null;
    let bestLen = -1;
    for (const page of spacePages(id)) {
        const [hrefPath, hrefQuery] = page.href.split('?');
        const want = new URLSearchParams(hrefQuery || '');
        const queryOk = [...want.entries()].every(([k, v]) => query.get(k) === v);
        const hit = here === hrefPath || (hrefPath !== '/workspace' && here.startsWith(hrefPath + '/'));
        if (hit && queryOk && hrefPath.length > bestLen) {
            best = page.key;
            bestLen = hrefPath.length;
        }
    }
    return best;
}

/**
 * Every registry page of one space (registry/surfaces.js PAGES), grouped by area, for the
 * "All pages in this space" list on a space home. Planned pages (href null) and the tour
 * button are left out.
 * @param {string} id
 * @param {Array} pages   the PAGES of the registry
 * @param {Array} areas   the AREAS of the registry
 */
export function registryPagesOf(id, pages, areas) {
    const groups = [];
    for (const area of areas) {
        // The Learn button of the header is the one Learn entry of the frame, so its page is not listed again here.
        const items = pages.filter((p) => p.area === area.key && p.href && !p.href.startsWith('tour:') && p.sitemap !== false
            && p.href !== '/learn' && spaceOfUrl(p.href) === id);
        if (items.length) groups.push({ key: area.key, title: area.title, titleKey: area.titleKey ?? 'c_navigation.section_' + area.key, items });
    }
    return groups;
}

/** The two letters of a name, for a picture when there is none. The one owner is personInitials (textFormats). */
export function initialsOf(name) {
    return personInitials(name, pageLanguage());
}

/* The states a linked box can be in (App\Models\FederationPeer::STATUS_*). Each one has plain words
 * (c_frame.box_link_<state>), a shape (an icon) and a tone, so the state never rests on colour alone. */
export const PEER_STATES = Object.freeze({
    discovered: { icon: 'search', tone: 'muted' },
    handshake: { icon: 'clock', tone: 'info' },
    trust_established: { icon: 'check', tone: 'ok' },
    syncing: { icon: 'refresh-cw', tone: 'info' },
    conflict_resolution: { icon: 'alert-triangle', tone: 'warn' },
    border_settled: { icon: 'flag', tone: 'ok' },
    merged: { icon: 'box', tone: 'muted' },
    departed: { icon: 'log-out', tone: 'muted' },
});

/** The words key, icon and tone of a linked box's state. An unknown state reads "not known", never the code. */
export function peerState(status) {
    const known = Object.prototype.hasOwnProperty.call(PEER_STATES, status);
    const s = known ? PEER_STATES[status] : { icon: 'info', tone: 'muted' };
    return { key: 'c_frame.box_link_' + (known ? status : 'unknown'), icon: s.icon, tone: s.tone };
}

/* The schedule words the box reads ('hourly', 'daily', 'dailyAt 02:40', 'six_hours', 'weekly', 'monthly', or cron words) as a key and
 * its named arguments (c_frame.box_backup_*). */
export function backupWhen(v) {
    if (v === 'hourly') return ['c_frame.box_backup_hourly', {}];
    if (v === 'daily') return ['c_frame.box_backup_daily', {}];
    if (['six_hours', 'weekly', 'monthly'].includes(v)) return ['c_frame.box_backup_' + v, {}];
    const at = /^dailyAt (\d{1,2}:\d{2})$/.exec(String(v));
    if (at) return ['c_frame.box_backup_daily_at', { time: at[1] }];
    return ['c_frame.box_backup_cron', { cron: String(v) }];
}

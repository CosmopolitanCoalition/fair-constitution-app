// node scripts/registry/build_page_list.mjs          writes resources/registry/pages.json
// node scripts/registry/build_page_list.mjs --check  exits 1 when the file is stale
//
// THE PAGE LIST FOR THE NODE (W-0597). The page registry (resources/js/registry/surfaces.js) is
// JavaScript, so PHP cannot read what it works out (the kit of a page, the menus). This step
// writes a copy PHP can read: one row for each page that has an address on this node.
//
// One row holds:
//   id        the id of the page in the registry
//   href      its address
//   label     its English name
//   area      the part of the app it belongs to
//   kit       the node kit it belongs to
//   operator  true when the menus show the page to a node operator only
//   sandbox   true when the page exists only on a test world
//   spoken    the names a person can say for the page
//
// The spoken names of a page are, in this order of rank: the common words below, the label, and
// the words of the id. A name belongs to one page only. When two pages want the same name, the
// higher rank gets it, then the page that comes first in the registry.
//
// Run this step after every change to the page rows. tests/js/pageList.test.mjs fails when the
// file is stale.
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { HOST_NAV, PAGES, SETTINGS_NAV } from '../../resources/js/registry/surfaces.js';

/** Where the copy is written. App\Services\Devices\ScreenPages reads it. */
export const PAGE_LIST_URL = new URL('../../resources/registry/pages.json', import.meta.url);

/** An address a screen may be sent to. The same rule as ScreenPages::ADDRESS and lib/screenActs.js. */
const ADDRESS = /^\/(?!\/)[A-Za-z0-9/_\-.?=&%]{0,190}$/;

/**
 * Common words people say for a page, by page id. The label and the id of a page are added by
 * the build, so they are not written here.
 */
export const COMMON_WORDS = {
    'workspace-tasks': ['to-do', 'to-dos', 'to do', 'to dos', 'todo', 'todos', 'to-do list', 'todo list', 'reminders', 'chores'],
    'workspace-task-lists': ['work lists', 'my task lists', 'numbered lists'],
    'workspace-calendar': ['schedule', 'diary', 'events', 'appointments'],
    'workspace-post-archive': ['post archive', 'old posts', 'imported posts'],
    'workspace-ads': ['ads', 'advertising'],
    'workspace-post-figures': ['post numbers', 'post figures', 'social media numbers'],
    'settings-open-profile': ['mastodon profile', 'followers from outside'],
    'workspace-signatures': ['signatures', 'papers to sign', 'my signatures'],
    'workspace-contacts': ['address book', 'phone book'],
    'workspace-inbox': ['emails', 'e-mail', 'e mail'],
    'workspace-messages': ['direct messages'],
    'workspace-texts': ['text messages', 'sms'],
    'workspace-phone': ['calls', 'phone calls', 'dialer'],
    'workspace-media': ['shows', 'songs'],
    'workspace-notes': ['notebook', 'journal'],
    'workspace-pipelines': ['automations'],
    'workspace-devices': ['smart home', 'lights'],
    'workspace-jarvis': ['assistant', 'my assistants', 'chat with the assistant'],
    'workspace-security': ['security', 'passkeys'],
    'workspace-outside-money': ['bank accounts', 'my bank accounts', 'bank balances'],
    'workspace-services': ['services', 'connected accounts'],
    'settings-home': ['preferences', 'options'],
    'household': ['family', 'household members'],
    'settings-interfaces': ['paired devices', 'devices and apps'],
    'settings-notifications': ['alerts'],
    'settings-sound': ['speakers', 'sound'],
    'settings-audience': ['privacy', 'audience'],
    'settings-domains': ['domains', 'addresses'],
    'node-home': ['node', 'box', 'this box'],
    'node-health': ['system', 'health', 'system health'],
    'node-backups': ['backup'],
    'node-code-work': ['code change', 'coding agents'],
    'node-exposed': ['open ports', 'firewall'],
    'node-controls': ['remote login', 'sound output', 'volume of the box'],
    'node-network': ['meeting point', 'network of my boxes'],
    'node-my-devices': ['devices on the private network', 'phone away from home'],
    'node-signing': ['docuseal'],
    'node-people': ['accounts', 'people on this node'],
    'elections': ['voting', 'vote'],
    'ranked-ballot': ['ballot'],
    'results': ['election results'],
    'legislatures': ['legislatures and districts', 'legislatures districts'],
    'legislature-home': ['legislature', 'parliament', 'council'],
    'bills': ['laws', 'legislation'],
    'judiciary-home': ['judiciary', 'court'],
    'public-docket': ['docket', 'cases', 'court cases'],
    'executive-home': ['executive', 'government'],
    'org-registry': ['orgs', 'organisations', 'companies'],
    'atlas': ['map', 'world map'],
    'jurisdiction-browser': ['jurisdictions'],
    'market': ['economy', 'work and trade'],
    'wallet': ['money'],
    'learn': ['help', 'lessons'],
    'videos': ['help videos'],
    'support-report': ['report a problem', 'report a bug', 'feedback'],
    'public-square': ['square', 'public square'],
    'live-rooms': ['meetings'],
    'audit-chain': ['audit', 'audit log'],
    'operator-home': ['host', 'operator', 'operator console'],
    'display-picker': ['person picker', 'picker', 'switch person'],
    'display-guest': ['guest', 'guest mode'],
};

/** The first words of an id that say where a page sits. The rest of the id is a name of its own. */
const ID_PREFIXES = ['workspace', 'settings', 'node', 'operator'];

/**
 * What a person said, in lower case, without "my", "the" and the word "page".
 * The same steps as ScreenPages::normalize, so a name made here matches a name heard there.
 */
export function normalizeName(said) {
    let s = String(said).toLowerCase().replace(/[^\p{L}\p{N}\- ]+/gu, ' ').replace(/\s+/g, ' ').trim();
    s = s.replace(/^(?:my|the|our|a|an) /, '');
    return s.replace(/ (?:page|screen|tab)$/, '').trim();
}

/** The names a page wants, as three lists by rank: common words, label names, id names. */
function wanted(page) {
    const label = String(page.label);
    const idWords = page.id.split('-');
    const names = [page.id.replace(/-/g, ' ')];
    if (idWords.length > 1 && ID_PREFIXES.includes(idWords[0])) {
        const rest = idWords.slice(1).join(' ');
        names.push(rest);
        // "memory settings" is a second way to say the settings page named "memory".
        if (idWords[0] === 'settings' && rest !== 'home') names.push(rest + ' settings');
    }
    return [
        COMMON_WORDS[page.id] ?? [],
        // "Ethics & removals" is said "ethics and removals".
        [label, label.replace(/&/g, ' and ')],
        names,
    ].map((list) => [...new Set(list.map(normalizeName).filter((name) => name.length > 1))]);
}

/** The rows of the copy, from the page registry. */
export function buildPageList() {
    const operatorIds = new Set([...SETTINGS_NAV.filter((item) => item.operator).map((item) => item.page), ...HOST_NAV.map((item) => item.page)]);
    const seen = new Set();
    const pages = PAGES.filter((page) => {
        // A row with no address is a planned page. 'tour:start' is not an address. Two rows never share an id.
        if (typeof page.href !== 'string' || !ADDRESS.test(page.href) || seen.has(page.id)) return false;
        seen.add(page.id);
        return true;
    });
    for (const id of Object.keys(COMMON_WORDS)) {
        if (!seen.has(id)) throw new Error('COMMON_WORDS names the page ' + id + ', which has no address in the page registry');
    }

    // An id always means its own page, so no other page takes an id as a spoken name.
    const owner = new Map(pages.map((page) => [page.id, page.id]));
    const spoken = new Map(pages.map((page) => [page.id, []]));
    const wants = new Map(pages.map((page) => [page.id, wanted(page)]));
    for (const rank of [0, 1, 2]) {
        for (const page of pages) {
            for (const name of wants.get(page.id)[rank]) {
                const has = owner.get(name);
                if (has === undefined) {
                    owner.set(name, page.id);
                    spoken.get(page.id).push(name);
                } else if (rank === 0 && has !== page.id) {
                    throw new Error('The common word "' + name + '" of ' + page.id + ' already means ' + has);
                }
            }
        }
    }

    return pages.map((page) => ({
        id: page.id,
        href: page.href,
        label: String(page.label),
        area: page.area,
        kit: page.kit,
        operator: operatorIds.has(page.id),
        sandbox: page.sandbox === true,
        spoken: spoken.get(page.id),
    }));
}

/** The text of the file: one row on one line, so a change to one page is one changed line. */
export function pageListText() {
    const rows = buildPageList().map((row) => '    ' + JSON.stringify(row));
    return '{\n  "note": "Made by scripts/registry/build_page_list.mjs from resources/js/registry/surfaces.js. Do not edit by hand.",\n  "pages": [\n' + rows.join(',\n') + '\n  ]\n}\n';
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const text = pageListText();
    if (process.argv.includes('--check')) {
        const now = await readFile(PAGE_LIST_URL, 'utf8').catch(() => '');
        if (now.replace(/\r\n/g, '\n') !== text) {
            console.error('resources/registry/pages.json is stale. Run: node scripts/registry/build_page_list.mjs');
            process.exit(1);
        }
        console.log('resources/registry/pages.json is current.');
    } else {
        await mkdir(new URL('./', PAGE_LIST_URL), { recursive: true });
        await writeFile(PAGE_LIST_URL, text);
        console.log('Wrote ' + buildPageList().length + ' pages to resources/registry/pages.json');
    }
}

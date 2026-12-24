// node --experimental-vm-modules --test tests/js/siteMoves.test.mjs
//
// W-1037: sites of any size and the move of a site to another box, on the pages. The cards are
// mounted with a stub network that holds the shapes of SiteMovesController and SitesController.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { LEFT_HREF, percent, secondsLeft, sendPieces, unfinished } from '../../resources/js/lib/siteMoves.js';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const CAT = englishCatalogue();
const noop = () => {};

const file = (n) => ({ size: n, slice: (a, b) => ({ from: a, size: b - a }) });

test('the file goes in pieces from the byte the box has, and a dropped piece is sent again', async () => {
    let have = 40, calls = 0;
    const seen = [];
    const all = await sendPieces({ file: file(100), have, pieceBytes: 25, onProgress: (n) => seen.push(n), sendPiece: async (at, blob) => {
        calls++;
        if (calls === 2) return have; // the box did not get this one
        assert.equal(at, have); assert.equal(blob.from, have);
        have += blob.size;
        return have;
    } });
    assert.equal(all, true);
    assert.deepEqual(seen, [40, 65, 65, 90, 100]);
    await assert.rejects(sendPieces({ file: file(10), have: 0, pieceBytes: 5, sendPiece: async () => 0 }));
    assert.equal(await sendPieces({ file: file(10), have: 0, pieceBytes: 5, stopped: () => true, sendPiece: async () => 5 }), false);
});

test('the bar never says 100 before the end, and the time left comes from the work done', () => {
    assert.deepEqual([percent(0, 0), percent(1, 3), percent(999, 1000), percent(5, 5)], [0, 33, 99, 100]);
    assert.equal(secondsLeft(0, 10000, 0, 25, 100), 30);
    assert.equal(secondsLeft(0, 10000, 25, 25, 100), null);
    const o = { type: 'user', id: 'a' };
    assert.equal(unfinished([{ state: 'uploading', owner: o, bytes: 9, id: 'm' }], o, 9).id, 'm');
    assert.equal(unfinished([{ state: 'uploading', owner: o, bytes: 9, id: 'm' }], o, 8), null);
});

function loaderFor(answer) {
    const log = [];
    const respond = async (url, opts = {}) => {
        log.push(`${opts.method || 'GET'} ${url}`);
        const body = answer(url, opts);
        return { ok: body !== null, status: body === null ? 422 : 200, json: async () => body ?? { message: 'Refused in plain words.' } };
    };
    const Link = { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) };
    const Frame = { default: { setup: (_, { slots }) => () => h('main', [slots.intro?.(), slots.actions?.(), slots.default?.()]) } };
    const loader = createLoader({
        stubs: { '@/Components/Me/MePage.vue': Frame, '@/lib/csrf': { csrfFetch: respond, csrfHeaders: () => ({}) }, '@/lib/csrf.js': { csrfFetch: respond, csrfHeaders: () => ({}) },
            '@inertiajs/vue3': { Link, usePage: () => ({ props: {}, url: '/' }), router: {}, Head: Link } },
        globals: { FormData, URLSearchParams, fetch: respond, window: { confirm: () => true, location: {}, addEventListener: noop, removeEventListener: noop }, document: { addEventListener: noop, removeEventListener: noop }, setTimeout: () => 0, clearTimeout: noop },
    });
    return { loader, log };
}
const rawKeys = (text) => [...text.matchAll(/\bc_[a-z0-9_]+\.[a-z0-9_]+/g)].map((m) => m[0]);

const MOVE = { id: 'm1', direction: 'out', state: 'done', site_id: 's1', title: 'Garden Club', owner: { type: 'user', id: 'u1', label: 'Ann' }, done: 9, total: 9, have: 900, bytes: 900, message: '', file: true, days: 7, stopped: false,
    report: { left: { keys: [{ code: 'payment', name: 'Stripe' }, { code: 'domain', name: '' }, { code: 'certificate', name: '' }, { code: 'analytics', name: '' }, { code: 'search', name: '' }, { code: 'edge', name: '' }], stays: [{ code: 'articles', count: 3 }, { code: 'toolkits', count: 2 }] } } };

test('the old box offers the file, names every key that stays behind, and asks nothing about a key', async () => {
    const { loader, log } = loaderFor((url) => (url.includes('?site=') ? { moves: [MOVE] } : MOVE));
    const m = mount(await loader.load('resources/js/Components/Sites/SiteMoveOut.vue'), { siteId: 's1' });
    await settle(12);
    assert.deepEqual(m.errors, []);
    const text = m.text();
    for (const w of ['The file is ready. This box keeps it for 7 days.', 'Payment account: Stripe', 'Certificates', 'Visitor figures', 'Search figures', 'Articles of the blog: 3', 'Toolkit requests: 2']) assert.ok(text.includes(w), w);
    assert.deepEqual(rawKeys(text), []);
    assert.ok(m.find((n) => n.props.href === '/settings/sites/moves/m1/file').length);
    assert.deepEqual(log, ['GET /settings/sites/moves?site=s1']);
    m.unmount();
});

test('the new box shows the report: what came, the names to check, the products and what did not come', async () => {
    const report = { ...MOVE.report, counts: { files: 4, pages: 3, redirects: 5, entries: 1, blocks_left: 1, old_box: 2 }, hosts: ['garden.example.org'], hosts_left: [{ name: 'old.example.org', why: 'Taken.' }], main_host: 'garden.example.org',
        products: [{ name: 'Seed box', made: true, why: '' }, { name: 'Seeds', made: false, why: 'Connect the payment account first.' }], pages_left: [{ page: 'Home', what: 'heading', why: 'Too long.' }], files_left: [] };
    const { loader, log } = loaderFor(() => ({ ...MOVE, direction: 'in', report }));
    const m = mount(await loader.load('resources/js/Components/Sites/SiteMoveIn.vue'), { owner: MOVE.owner, last: { ...MOVE, direction: 'in', report } });
    await settle(8);
    assert.deepEqual(m.errors, []);
    const text = m.text();
    for (const w of ['Pages: 3', 'Pictures: 4', 'garden.example.org (main name)', 'Seed box: ready', 'Seeds: waits. Connect the payment account first.', 'Home, Heading: Too long.', 'old.example.org: Taken.']) assert.ok(text.includes(w), w);
    assert.deepEqual(rawKeys(text), []);
    m.find((n) => n.tag === 'button' && n.children.some((c) => c.text.includes('Make the products now')))[0].props.onClick({});
    await settle(8);
    assert.ok(log.includes('POST /settings/sites/moves/m1/products'));
    m.unmount();
});

test('a move that stopped says why and goes on, and an owner with no move gets the form', async () => {
    const { loader } = loaderFor(() => MOVE);
    const C = await loader.load('resources/js/Components/Sites/SiteMoveIn.vue');
    let m = mount(C, { owner: MOVE.owner, last: { ...MOVE, direction: 'in', state: 'failed', message: 'This file is not whole.', report: null } });
    await settle(6);
    assert.ok(m.text().includes('This file is not whole.') && m.text().includes('Go on'));
    m.unmount();
    m = mount(C, { owner: MOVE.owner });
    await settle(6);
    assert.ok(m.find((n) => n.tag === 'input' && n.props.type === 'file').length === 1);
    assert.deepEqual(m.errors, []);
    m.unmount();
});

test('an import shows again after the person left the page, and one that stopped has "Go on"', async () => {
    let answer = { id: 'i1', kind: 'wordpress', state: 'running', stopped: true, done: 3, total: 9, message: '', report: {} };
    const { loader, log } = loaderFor((url, opts) => (opts.method === 'POST' ? { ...answer, stopped: false } : answer));
    const owner = { type: 'organization', id: 'o1', label: 'Garden Club' };
    const view = { ready: true, move_ready: false, moves: [], owners: [{ owner, site: null }], imports: [{ id: 'i1', kind: 'wordpress', state: 'running', owner: { type: 'organization', id: 'o1' } }] };
    let m = mount(await loader.load('resources/js/Pages/Personal/Sites.vue'), { view });
    await settle(12);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    assert.deepEqual(log, ['GET /settings/sites/imports/i1']);
    assert.ok(m.text().includes('The work stopped. It can go on from the last finished part.'));
    m.find((n) => n.tag === 'button' && n.children.some((c) => c.text.includes('Go on')))[0].props.onClick({});
    await settle(12);
    assert.ok(log.includes('POST /settings/sites/imports/i1/run'));
    assert.ok(m.text().includes('33 % done.') && !m.text().includes('The work stopped.'));
    m.unmount();
    // The number is outside the announced words.
    assert.match(read('resources/js/Components/Sites/SiteMoveProgress.vue'), /<span role="status">\{\{ label \}\}<\/span>/);
});

test('every key that stays behind has its words, and a page of this box where a page is needed', () => {
    for (const code of ['analytics', 'search', 'edge', 'payment', 'domain', 'certificate']) {
        assert.ok(CAT[`c_zo_sites.mv_key_${code}`] && CAT[`c_zo_sites.mv_key_${code}_do`], code);
        assert.match(read('app/Services/Sites/Move/SiteMoveOut.php'), new RegExp(`'${code}'`));
    }
    const routes = read('routes/web.php');
    assert.ok(routes.includes("prefix('connections/payments')"));
    for (const href of Object.values(LEFT_HREF)) assert.ok(href.startsWith('/connections/'), href);
});

test('the editor opens a page of a large site when it is chosen, and finds pictures by their name', async () => {
    const site = { id: 's1', title: 'Garden', description: '', slug: 'garden', theme: 'light', accent: 'purple', address: '/site/garden', menu: ['p1'], front_page_id: 'p1', owner: { type: 'user', label: 'Ann' }, published: false, changed: false, large: true, move_ready: false,
        pages: Array.from({ length: 120 }, (_, i) => ({ id: `p${i + 1}`, slug: `bed-${i + 1}`, title: `Bed ${i + 1}`, blocks: null, seo: null, members_only: '' })), files: [{ id: 'f1', name: 'one.jpg', url: '/x', in_media: true }], files_total: 300, redirects: [], redirects_total: 0,
        kinds: ['heading'], themes: ['light'], accents: ['purple'], limits: { blocks: 60, picture_max_mb: 10 }, analytics: { choices: [], current: null }, hosts: [], search_ready: true, page_kinds: [], form_entries_new: 0 };
    const { loader, log } = loaderFor((url) => {
        if (url.includes('/pages/')) { const id = url.split('/').pop(); return { page: { ...site.pages.find((p) => p.id === id), blocks: [{ id: 'b1', kind: 'heading', data: { text: `Words of ${id}`, level: 2 } }] }, files: [{ id: 'f9', name: 'nine.jpg', url: '/y', in_media: false }] }; }
        if (url.includes('/find?')) return { rows: [{ id: 'f77', name: 'rose.jpg', url: '/z', in_media: false }], more: false };
        return site;
    });
    const m = mount(await loader.load('resources/js/Pages/Personal/SiteEditor.vue'), { site });
    await settle(20);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    assert.ok(log.includes('GET /settings/sites/s1/pages/p1'));
    const text = m.text();
    assert.ok(text.includes('This site has 300 pictures.'));
    // Only a part of the 119 pages outside the menu is listed at once.
    assert.ok(text.includes('Show more'));
    const search = m.find((n) => n.tag === 'form' && n.props.role === 'search')[0];
    search.props.onSubmit?.({ preventDefault: noop });
    await settle(8);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    m.unmount();
});

test('the pages have no key field, no left or right, and one place for each act', () => {
    for (const f of ['SiteMoveIn', 'SiteMoveOut', 'SiteMoveLeft', 'SiteMoveProgress', 'SiteImport']) {
        const src = read(`resources/js/Components/Sites/${f}.vue`);
        assert.ok(!/type=["']password["']/.test(src), f);
        assert.ok(!/(margin|padding|border)-(left|right)|text-align:\s*(left|right)/.test(src), f);
    }
    assert.ok(!read('resources/js/Pages/Personal/SiteEditor.vue').includes('limits.pages'));
    assert.ok(read('resources/js/Pages/Personal/ImportTools.vue').includes('state.media_owners'));
});

test('the list of sites, the WordPress card and the import page draw their new parts', async () => {
    const { loader, log } = loaderFor((url) => (url.includes('/lines?') ? { rows: [{ id: 9, type: 'page', title: 'Bed nine', new: '/bed-9', mapped: {}, not_mapped: [] }], more: false } : {}));
    const owner = { type: 'organization', id: 'o1', label: 'Garden Club' };
    let m = mount(await loader.load('resources/js/Pages/Personal/Sites.vue'), { view: { ready: true, move_ready: true, moves: [], owners: [{ owner, site: null }, { owner: { ...owner, id: 'o2', label: 'Other' }, site: { id: 's2', title: 'Other site', slug: 'other', published: false, address: '/site/other' } }] } });
    await settle(8);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    // Only the owner with no site takes a moved one.
    assert.equal(m.text().split('First make the file on the old box').length, 2);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/flows/move-site').length === 1);
    assert.deepEqual(rawKeys(m.text()), []);
    m.unmount();

    m = mount(await loader.load('resources/js/Pages/Personal/ImportTools.vue'), { initial: { ready: true, commands: [{ kind: 'media', endings: [], line: 'php artisan import:media a@example.org /x', dry_line: 'y' }], runs: [{ id: 'r', kind: 'media', state: 'done', written: 1, skipped: 0, refused: 0, source: '/x', organization: 'Garden Club' }], media_owners: [{ id: 'o1', label: 'Garden Club', line: 'l', dry_line: 'd' }] } });
    await settle(8);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    assert.ok(m.text().includes('For Garden Club') && m.text().includes('For an organization'));
    m.unmount();

    m = mount(await loader.load('resources/js/Components/Sites/SiteImport.vue'), { owner, kind: 'wordpress' });
    await settle(4);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    m.unmount();
    void log;
});

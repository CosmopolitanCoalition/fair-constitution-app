// node --test tests/js/screenActs.test.mjs
//
// SEND TO SCREEN, THE SCREEN SIDE (lib/screenActs.js, W-0591). Behavioural pins: a screen reads one
// act and runs it once, an address outside this node is refused, a screen that already shows the
// page stays, the drawer asks for its act only after a "show a page" reply that was not refused,
// and the spoken page words of the node (ScreenPages.php) name rows of the page registry.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { RAN_KEY, SCREEN_TOOL, TAKE_URL, replyHasAct, runScreenAct, safeAddress, startScreenActs, takeScreenAct } from '../../resources/js/lib/screenActs.js';

/* A browser store the test can read. */
function memory() {
    const kept = new Map();
    return { getItem: k => (kept.has(k) ? kept.get(k) : null), setItem: (k, v) => kept.set(k, String(v)), kept };
}
const act = (over = {}) => ({ n: 'act-1', kind: 'navigate', href: '/workspace/calendar', page: 'workspace-calendar', ...over });

test('a screen runs one act once', () => {
    const store = memory(), went = [];
    const how = { visit: h => went.push(h), here: () => '/workspace', store };
    assert.equal(runScreenAct(act(), how), true);
    assert.deepEqual(went, ['/workspace/calendar']);
    assert.equal(store.kept.get(RAN_KEY), 'act-1');
    // The same act arrives again on the next poll. It does not run again.
    assert.equal(runScreenAct(act(), how), false);
    assert.deepEqual(went, ['/workspace/calendar']);
    // A new act runs.
    assert.equal(runScreenAct(act({ n: 'act-2', href: '/workspace/tasks' }), how), true);
    assert.deepEqual(went, ['/workspace/calendar', '/workspace/tasks']);
});

test('no act, or an act of another kind, does nothing', () => {
    const went = [];
    const how = { visit: h => went.push(h), store: memory() };
    for (const bad of [null, undefined, {}, act({ kind: 'delete' }), act({ n: '' }), act({ n: 7 }), act({ href: null })]) {
        assert.equal(runScreenAct(bad, how), false);
    }
    assert.deepEqual(went, []);
});

test('an address outside this node is refused', () => {
    for (const bad of ['https://example.test/x', '//example.test/x', 'javascript:alert(1)', 'workspace', '/a b', '/x<script>', '']) {
        assert.equal(safeAddress(bad), false, bad);
    }
    for (const good of ['/workspace', '/workspace/calendar', '/civic/record?tab=settings', '/']) {
        assert.equal(safeAddress(good), true, good);
    }
    const went = [];
    assert.equal(runScreenAct(act({ href: 'https://example.test/x' }), { visit: h => went.push(h), store: memory() }), false);
    assert.deepEqual(went, []);
});

test('a screen that already shows the page stays where it is', () => {
    const went = [];
    assert.equal(runScreenAct(act(), { visit: h => went.push(h), here: () => '/workspace/calendar?week=2', store: memory() }), true);
    assert.deepEqual(went, []);
});

test('a screen with no browser store still runs the act', () => {
    const went = [];
    const blocked = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } };
    assert.equal(runScreenAct(act(), { visit: h => went.push(h), store: blocked }), true);
    assert.deepEqual(went, ['/workspace/calendar']);
});

test('taking asks the node once and runs what it gives', async () => {
    const asked = [], went = [];
    const how = { post: async url => { asked.push(url); return { data: { act: act() } }; }, visit: h => went.push(h), here: () => '/', store: memory() };
    assert.equal(await takeScreenAct(how), true);
    assert.deepEqual(asked, [TAKE_URL]);
    assert.deepEqual(went, ['/workspace/calendar']);
    // The node has nothing more, and a failed call changes nothing.
    assert.equal(await takeScreenAct({ ...how, post: async () => ({ data: { act: null } }) }), false);
    assert.equal(await takeScreenAct({ ...how, post: async () => { throw new Error('offline'); } }), false);
    assert.deepEqual(went, ['/workspace/calendar']);
});

test('the drawer asks for its act only after a show-a-page reply that was not refused', () => {
    assert.equal(SCREEN_TOOL, 'show_page');
    assert.equal(replyHasAct('/node/assistant/chat', { tool: 'show_page', denied: null }), true);
    assert.equal(replyHasAct('https://box.example.test/node/assistant/chat?x=1', { tool: 'show_page' }), true);
    assert.equal(replyHasAct('/node/assistant/chat', { tool: 'agenda', denied: null }), false);
    assert.equal(replyHasAct('/node/assistant/chat', { tool: 'show_page', denied: 'switched-off' }), false);
    assert.equal(replyHasAct('/workspace/overlay', { tool: 'show_page' }), false);
    assert.equal(replyHasAct('/node/assistant/chat', null), false);
});

test('started on the page, a show-a-page reply opens the page once', async () => {
    const went = [], posts = [];
    let handler = null;
    const axios = {
        interceptors: { response: { use: fn => { handler = fn; return 3; }, eject: id => { handler = id === 3 ? null : handler; } } },
        post: async url => { posts.push(url); return { data: { act: posts.length === 1 ? act() : null } }; },
    };
    const stop = startScreenActs({ axios, router: { visit: h => went.push(h) }, here: () => '/workspace', store: memory() });
    const reply = { config: { url: '/node/assistant/chat' }, data: { tool: 'show_page', denied: null, text: 'Opening Calendar.' } };
    assert.equal(handler(reply), reply, 'the reply reaches the drawer unchanged');
    await new Promise(r => setTimeout(r, 0));
    assert.deepEqual(posts, [TAKE_URL]);
    assert.deepEqual(went, ['/workspace/calendar']);
    // Another kind of reply asks nothing.
    handler({ config: { url: '/node/assistant/chat' }, data: { tool: 'agenda' } });
    await new Promise(r => setTimeout(r, 0));
    assert.deepEqual(posts, [TAKE_URL]);
    stop();
    assert.equal(handler, null);
});

test('the room display reads the act on the poll it already makes, and the app starts the drawer side', async () => {
    const overlay = await readFile(new URL('../../resources/js/Components/Jarvis/JarvisOverlay.vue', import.meta.url), 'utf8');
    assert.match(overlay, /runScreenAct\(j\.screen_act,/);
    assert.equal((overlay.match(/setTimeout\(poll,/g) || []).length, 1, 'the overlay keeps one poll');
    const app = await readFile(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
    assert.match(app, /startScreenActs\(\{ axios: window\.axios, router \}\)/);
    const node = await readFile(new URL('../../app/Http/Controllers/Personal/OverlayController.php', import.meta.url), 'utf8');
    assert.match(node, /'screen_act' => /);
});

test('every spoken page word of the node names a row of the page registry', async () => {
    const php = await readFile(new URL('../../app/Services/Devices/ScreenPages.php', import.meta.url), 'utf8');
    const registry = await readFile(new URL('../../resources/js/registry/surfaces.js', import.meta.url), 'utf8');
    const pairs = [...php.matchAll(/'([a-z ]+)' => \['([a-z\-]+)', '([^']+)'\]/g)];
    assert.ok(pairs.length >= 20, 'the spoken words were read');
    for (const [, word, id, href] of pairs) {
        const row = registry.split('\n').find(line => line.includes(`{ id: '${id}',`));
        assert.ok(row, `"${word}" names the page ${id}, which is not in the registry`);
        assert.ok(row.includes(`href: '${href}'`), `"${word}": the address of ${id} is not ${href} in the registry`);
        assert.equal(safeAddress(href), true, href);
    }
    // Work row W-0912: the community pages a person names most are in the list.
    for (const word of ['calendar', 'tasks', 'notes', 'messages', 'home', 'film', 'bills', 'ballot', 'court docket', 'petitions']) {
        assert.ok(pairs.some(p => p[1] === word), `the word "${word}" is known`);
    }
});

test('an answer for a guest carries its act, and a refused answer carries none', async () => {
    const { replyAct } = await import('../../resources/js/lib/screenActs.js');
    const guestAct = act({ href: '/display', page: 'display-picker' });
    assert.deepEqual(replyAct({ tool: 'show_page', denied: null, screen_act: guestAct }), guestAct);
    assert.equal(replyAct({ tool: 'show_page', denied: 'guest-page', screen_act: guestAct }), null);
    assert.equal(replyAct({ tool: 'agenda', denied: null, screen_act: guestAct }), null);
    assert.equal(replyAct({ tool: 'show_page', denied: null }), null);
    assert.equal(replyAct(null), null);
    // The guest page runs the act with the same once-only rule as every other screen.
    const went = [];
    assert.equal(runScreenAct(replyAct({ tool: 'show_page', screen_act: guestAct }), { visit: h => went.push(h), here: () => '/display/guest', store: memory() }), true);
    assert.deepEqual(went, ['/display']);
    const page = await readFile(new URL('../../resources/js/Pages/Personal/DisplayGuest.vue', import.meta.url), 'utf8');
    assert.match(page, /runScreenAct\(replyAct\(reply\),/);
});

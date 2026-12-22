// node --experimental-vm-modules --test tests/js/touchGestureHost.test.mjs
//
// W-0740: the swipes act on the bars the frame draws now. The real run on a touch screen box found
// that the rules still named the bar of the old frame, that the page scrolled under the finger, and
// that no page drew an open app any more.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = p => readFileSync(new URL('../../' + p, import.meta.url), 'utf8');
const host = read('resources/js/Components/Display/TouchGestureHost.vue');
const shell = read('resources/js/Layouts/AppShellV2.vue');

async function screen() {
    const on = {}, removed = [];
    const root = { dataset: {} };
    const win = {
        innerWidth: 1024, innerHeight: 600,
        addEventListener: (n, fn) => { (on[n] ??= []).push(fn); }, removeEventListener: () => {},
    };
    const group = { id: 'g1', tabs: [{ href: '/a', label: 'A' }] };
    const loader = createLoader({
        stubs: { '@/composables/useDisplayShell': { useDisplayShell: () => ({ groups: { value: [group] }, load() {}, removeTab: async (g, href) => removed.push([g.id, href]) }) } },
        globals: {
            window: win, document: { documentElement: root, activeElement: null },
            sessionStorage: { getItem: () => null, setItem() {} }, fetch: async () => ({ ok: true, json: async () => ({ edge_pct: 4, long_press_ms: 300 }) }),
        },
    });
    const m = mount(await loader.load('resources/js/Components/Display/TouchGestureHost.vue'));
    await settle(6);
    const fire = (n, e) => (on[n] || []).forEach(fn => fn(e));
    const at = (x, y, target = { tagName: 'DIV' }) => ({ pointerId: 4, pointerType: 'touch', isPrimary: true, clientX: x, clientY: y, target });
    return { m, root, fire, at, removed };
}

test('a swipe from an edge hides and shows its bar, and the page does not scroll under it', async () => {
    const { root, fire, at } = await screen();
    const swipe = (from, to) => {
        let stopped = 0;
        fire('pointerdown', at(500, from));
        fire('pointermove', at(500, (from + to) / 2));
        fire('touchmove', { cancelable: true, preventDefault: () => { stopped++; } });
        fire('pointerup', at(500, to));
        return stopped;
    };
    assert.equal(swipe(2, 240), 1, 'the scroll is stopped during an edge swipe');
    assert.equal(root.dataset.dbxQuick, 'hidden');
    swipe(2, 240);
    assert.equal(root.dataset.dbxQuick, 'shown');
    swipe(598, 360);
    assert.equal(root.dataset.dbxNav, 'hidden');
    swipe(598, 360);
    assert.equal(root.dataset.dbxNav, 'shown');
    assert.equal(swipe(300, 100), 0, 'a drag in the middle scrolls the page as before');
});

test('the rules name the bars the frame draws', () => {
    const css = host.split('<style>')[1];
    assert.match(shell, /<header v-if="!lean" class="app-header frame-head">/);
    assert.match(shell, /<div class="shell-dock">/);
    assert.match(css, /\[data-dbx-quick="hidden"\] \.app-shell--frame > \.app-header \{ display: none; \}/);
    assert.match(css, /\[data-dbx-nav="hidden"\] \.app-shell--frame > \.shell-dock \{ display: none; \}/);
    assert.doesNotMatch(css, /\.jbar/);
    // The header is a column: the row of open apps takes its own height and never a second column beside it.
    assert.match(read('resources/js/Components/Display/TabGroupBar.vue'), /\.tgb \{[^}]*flex: 0 0 auto;/);
});

test('a long press on an open app of the header gives Close, and Close closes it', async () => {
    assert.match(shell.split('<header')[1].split('</header>')[0], /<TabGroupBar v-if="page\.props\.kiosk && user" \/>/);
    assert.match(read('resources/js/Components/Display/TabGroupBar.vue'), /:data-open-app="tab\.href" :data-open-app-group="group\.id"/);
    const { m, fire, at, removed } = await screen();
    const attrs = { 'data-open-app': '/a', 'data-open-app-group': 'g1' };
    const tab = { tagName: 'A', textContent: 'A', getAttribute: n => attrs[n] ?? null };
    tab.closest = s => (s === '[data-open-app]' ? tab : null);
    fire('pointerdown', at(300, 200, tab));
    await new Promise(r => setTimeout(r, 380));
    await settle(4);
    const [close] = m.find(n => n.props?.role === 'menuitem');
    assert.ok(close, 'the menu shows');
    await close.props.onClick();
    await settle(4);
    assert.deepEqual(removed, [['g1', '/a']]);
});

test('a long press that the browser takes over still gives Close; a scroll that starts on an open app does not', async () => {
    const attrs = { 'data-open-app': '/a', 'data-open-app-group': 'g1' };
    const tab = { tagName: 'A', textContent: 'A', getAttribute: n => attrs[n] ?? null };
    tab.closest = s => (s === '[data-open-app]' ? tab : null);
    const one = await screen();
    let stopped = 0;
    one.fire('pointerdown', one.at(300, 200, tab));
    one.fire('contextmenu', { target: tab, pointerType: 'touch', clientX: 300, clientY: 200, preventDefault: () => { stopped++; } });
    one.fire('pointercancel', one.at(300, 200, tab));
    await settle(4);
    assert.equal(stopped, 1);
    assert.equal(one.m.find(n => n.props?.role === 'menuitem').length, 2);
    const two = await screen();
    two.fire('pointerdown', two.at(300, 200, tab));
    two.fire('pointercancel', two.at(300, 200, tab));
    await settle(4);
    assert.equal(two.m.find(n => n.props?.role === 'menuitem').length, 0);
});

// node --experimental-vm-modules --test tests/js/pageHeads.test.mjs
//
// PIN (redesign polish): the page heads of the new patterns, read from source.
//
// - Every page that uses a page head of the new patterns (MePage, CivicPage, NodeFrame,
//   SettingsShell, SpaceHead) passes the head a title, or the name of the page the title comes
//   from. A FrameCard always has a title. /workspace/tasks lost its h1 because MePage read the
//   title from a `surface` prop that its controller never sends.
// - No page file draws two page heads.
// - Each head component renders one h1 and falls back to the page name of the frame.
// - The place chain is in the page, not in the header. Button text is never below body size.
// - The Me home leads with today; setup is one row (lib/setupRow.js).
//
// DB-free. Reads the templates with @vue/compiler-sfc.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import { parse } from '@vue/compiler-sfc';
import { setupRowTotals, setupRowHidden, rememberSetupRowHidden } from '../../resources/js/lib/setupRow.js';

const ROOT = new URL('../../', import.meta.url);
const read = (rel) => readFileSync(new URL(rel, ROOT), 'utf8');
const walk = (rel) => readdirSync(new URL(rel + '/', ROOT), { withFileTypes: true })
    .flatMap((e) => (e.isDirectory() ? walk(rel + '/' + e.name) : e.name.endsWith('.vue') ? [rel + '/' + e.name] : []));
const PAGES = walk('resources/js/Pages');

/* The head components, and the attributes that give each its title. */
const HEADS = {
    MePage: ['title', 'page', 'surface'],
    CivicPage: ['title', 'surface'],
    NodeFrame: ['title', 'page'],
    SettingsShell: ['title', 'current'],
    SpaceHead: ['title'],
};
const ALL_HEADS = [...Object.keys(HEADS), 'PageScaffold'];

function elements(rel) {
    const { descriptor } = parse(read(rel), { filename: rel });
    const out = [];
    const visit = (node) => {
        if (node.type === 1) out.push(node);
        for (const child of node.children ?? []) visit(child);
        for (const branch of node.branches ?? []) visit(branch);
    };
    if (descriptor.template) visit(descriptor.template.ast);
    return out;
}
/* The names of the attributes of a node: `title="…"`, `:title="…"` and `v-bind:title` all give 'title'. */
const attrs = (node) => node.props.map((p) => (p.type === 6 ? p.name : p.arg?.content ?? p.name)).filter(Boolean);

test('every page that uses a page head of the new patterns passes it a title', () => {
    const missing = [];
    let seen = 0;
    for (const rel of PAGES) {
        for (const node of elements(rel)) {
            const allowed = HEADS[node.tag] ?? (node.tag === 'FrameCard' ? ['title'] : null);
            if (!allowed) continue;
            seen++;
            const have = attrs(node);
            const ok = allowed.some((a) => have.includes(a) && (a !== 'title' || node.props.some((p) => (p.type === 6 ? p.name === 'title' && p.value?.content : p.arg?.content === 'title'))));
            if (!ok) missing.push(`${rel}:${node.loc.start.line} <${node.tag}>`);
        }
    }
    assert.ok(seen > 100, 'the scan finds the heads (' + seen + ')');
    assert.deepEqual(missing, [], 'a head without a title:\n' + missing.join('\n'));
});

test('no page file draws two page heads', () => {
    const doubles = [];
    for (const rel of PAGES) {
        const heads = elements(rel).filter((n) => ALL_HEADS.includes(n.tag));
        if (heads.length > 1) doubles.push(rel + ': ' + heads.map((n) => n.tag + ':' + n.loc.start.line).join(', '));
    }
    assert.deepEqual(doubles, [], 'two page heads in one page:\n' + doubles.join('\n'));
});

test('each head component renders one h1 and falls back to the page name of the frame', () => {
    const files = {
        MePage: 'resources/js/Components/Me/MePage.vue',
        CivicPage: 'resources/js/Components/Community/CivicPage.vue',
        NodeFrame: 'resources/js/Components/Node/NodeFrame.vue',
        SettingsShell: 'resources/js/Components/Settings/SettingsShell.vue',
    };
    for (const [name, rel] of Object.entries(files)) {
        const h1 = elements(rel).filter((n) => n.tag === 'h1');
        assert.equal(h1.length, 1, name + ' renders one h1');
        assert.match(read(rel), /inject\('cga:page-title', null\)/, name + ' reads the page name of the frame');
    }
    assert.equal(elements('resources/js/Components/Frame/SpaceHead.vue').filter((n) => n.tag === 'h1').length, 1);
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /provide\('cga:page-title', pageTitle\)/);
    assert.match(read('resources/js/Components/Me/MePage.vue'), /page: \{ type: String, default: '' \}/, 'MePage takes the registry id of its page');
});

test('the header holds no place chain; the page holds one place row', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    const header = shell.slice(shell.indexOf('<header v-if="!lean"'), shell.indexOf('</header>'));
    assert.doesNotMatch(header, /<JurisdictionSwitcher|<PlaceRow|cosmic-prefix|cosmicPrefix/, 'the header holds only the space mark, the title and the buttons');
    const main = shell.slice(shell.indexOf('<main id="main"'), shell.indexOf('</main>'));
    assert.match(main, /<PlaceRow v-if="showPlaceRow"/);
    assert.match(shell, /OWN_PLACE_ROW_PAGES\.includes\(page\.component\)/, 'a page with its own place row gets no second one');
    const row = read('resources/js/Components/Community/PlaceRow.vue');
    assert.match(row, /<details v-if="cosmicPrefix" class="place-row-more">/, 'the levels above the planet are behind More');
});

test('button and field text is never below body size; a small button is small by its padding', () => {
    const css = read('resources/css/cga/components.css');
    const rule = (sel) => css.match(new RegExp('\\n' + sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ' \\{([^}]*)\\}'))?.[1] ?? '';
    assert.match(rule('.btn'), /font-size: max\(var\(--text-base\), 1em\)/);
    assert.doesNotMatch(rule('.btn--sm'), /font-size/);
    assert.match(rule('.field-input, .select, textarea.field-input'), /font-size: max\(var\(--text-base\), 1em\)/);
});

test('the Me home leads with today and shows setup as one row', () => {
    const home = read('resources/js/Pages/Personal/Home.vue');
    assert.ok(home.indexOf('ohm-now') < home.indexOf('<SetupRow'));
    const row = read('resources/js/Components/Setup/SetupRow.vue');
    assert.match(row, /!aboutYou\.value/, 'the row and the About you notice never show together');
    assert.deepEqual(setupRowTotals({ built: true, progress: { box: { closed: 6, total: 25 }, person: { closed: 5, total: 22 } } }), { done: 11, total: 47 });
    assert.deepEqual(setupRowTotals({ built: false, progress: { box: { closed: 1, total: 2 } } }), { done: 0, total: 0 });
    assert.deepEqual(setupRowTotals(null), { done: 0, total: 0 });
    const m = new Map();
    const storage = { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v) };
    assert.equal(setupRowHidden('p1', storage), false);
    rememberSetupRowHidden('p1', storage);
    assert.equal(setupRowHidden('p1', storage), true);
    assert.equal(setupRowHidden('p2', storage), false, 'Hide is kept per person');
});

test('the wizard step row: numbers in one row, the open step named on its own line', () => {
    const steps = read('resources/js/Components/Wizard/WizardSteps.vue');
    assert.match(steps, /class="wz-now-name"/);
    const css = read('resources/css/cga/box-space.css');
    assert.match(css, /\.wz-now-name \{ display: block; \}/);
    assert.match(read('resources/css/cga/surface.css'), /\.settings :is\(\.wz-owners, \.wz-steps, \.wz-copy-list, \.me-tiles\) > li \{/, 'one card level in a settings page');
});

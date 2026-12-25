/* ============================================================================
   Accessibility run 2 (W-1110): the faults that were repaired stay repaired.
   ============================================================================ */
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { parse } from '@vue/compiler-sfc';
import { levelName } from '../../resources/js/lib/levelNames.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => readFileSync(path.join(root, p), 'utf8');
const pages = readdirSync(path.join(root, 'resources/js'), { recursive: true }).map((p) => String(p).replaceAll('\\', '/')).filter((p) => p.endsWith('.vue'));
const words = JSON.parse(read('resources/js/i18n/locales/en/c_setup.json'));

test('a name is given only to an element that can have one', () => {
    // ARIA 1.2: a plain div, span or p has no role, so a screen reader may leave its aria-label out.
    const PLAIN = new Set(['div', 'span', 'p', 'strong', 'em', 'b', 'i', 'small']);
    const found = [];
    for (const file of pages) {
        const ast = parse(read(`resources/js/${file}`)).descriptor.template?.ast;
        const walk = (n) => {
            if (n.type === 1 && PLAIN.has(n.tag)) {
                const has = (name) => n.props.some((p) => (p.type === 6 ? p.name === name : p.name === 'bind' && p.arg?.content === name));
                const spread = n.props.some((p) => p.type === 7 && p.name === 'bind' && !p.arg);
                if ((has('aria-label') || has('aria-labelledby')) && !has('role') && !spread) found.push(`${file}:${n.loc.start.line}`);
            }
            (n.children ?? []).forEach(walk);
            (n.branches ?? []).forEach(walk);
        };
        if (ast) walk(ast);
    }
    assert.deepEqual(found, [], 'give it a role, or write the words as hidden text');
});

test('the level names of the setup come from the word lists', () => {
    const t = (key, at = {}) => String(words[key.replace('c_setup.', '')]).replace('{n}', at.n);
    assert.deepEqual([0, 1, 6, 99, 8].map((n) => levelName(t, n)), ['Planet', 'Countries', 'Neighborhoods', 'Work that belongs to no level', 'Level 8']);
    for (const file of ['app/Http/Controllers/SetupController.php', 'app/Services/Setup/SetupProgressRollup.php', 'app/Services/Demo/SimSnapshot.php', 'app/Services/Autoscale/MapQualityStats.php']) {
        assert.doesNotMatch(read(file), /'(Planet|Countries|Counties|Townships|Neighborhoods)'/, `${file} gives a number, never an English name`);
    }
});

test('each kind of simulation work has its words', () => {
    const kinds = [...read('app/Services/Demo/SimSnapshot.php').match(/const LABELS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z_]+)' =>/g)].map((m) => m[1]);
    assert.ok(kinds.length > 10);
    assert.deepEqual(kinds.filter((k) => !words[`step5_simulate.stage_${k}`]), []);
});

test('the name of the box is whole or absent, and the brand link holds it', () => {
    const css = read('resources/css/cga/frame.css');
    assert.doesNotMatch(css.match(/\.frame-boxname \{[^}]*\}/)[0], /ellipsis|overflow|max-inline-size/);
    assert.match(css, /\.frame-head \.wordmark \{ flex-wrap: wrap; align-content: flex-start; block-size: 2rem; \}/);
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /<a class="wordmark" href="\/workspace" :aria-label="headerName"/);
});

test('the start of a message in a list is marked as a preview', () => {
    for (const file of ['Components/Shell/DockWindow.vue', 'Pages/Personal/Texts.vue']) assert.match(read(`resources/js/${file}`), /preview" data-preview>/, file);
});

test('a guide card that stands first under the page title has a heading of level 2', () => {
    for (const file of ['Personal/OpenProfile', 'Personal/PaidAds', 'Personal/PostArchive', 'Personal/Jarvis', 'Organizations/DiscordSetup', 'Organizations/GroupsRooms', 'Node/People', 'Node/Backups', 'Personal/TaskLists']) {
        assert.match(read(`resources/js/Pages/${file}.vue`), /<FlowLaunchCards [^\n]*:level="2" \/>/, file);
    }
});

test('a list keeps its own role, so its items stay items', () => {
    // axe listitem: role="status", "log", "region" or "alert" stands on a box around the list.
    const KEEPS = new Set(['list', 'listbox', 'menu', 'menubar', 'tree', 'tablist', 'group', 'radiogroup', 'presentation', 'none']);
    const found = [];
    for (const file of pages) {
        for (const [tag, role] of read(`resources/js/${file}`).matchAll(/<(?:ul|ol)\b(?:"[^"]*"|[^">])*?\srole="([a-z]+)"/g)) if (!KEEPS.has(role)) found.push(`${file} ${tag.slice(0, 60)}`);
    }
    assert.deepEqual(found, []);
});

test('each map with zoom buttons names them in the language of the reader', () => {
    for (const file of pages) {
        const s = read(`resources/js/${file}`);
        if (/zoomControl:\s*true/.test(s)) assert.match(s, /nameZoomButtons\(/, file);
    }
});

test('the header holds in the view of a car with the largest text', () => {
    // 16 px x 1.25 (car) x 1.3 (largest text) = 26 px for one rem, so 1024 px hold 39.4 rem.
    const css = read('resources/css/cga/frame.css');
    const block = css.match(/@container frame-head \(max-width: 40rem\) \{([\s\S]*?)\n\}/)[1];
    assert.match(block, /\.hdr-row--guest \{ flex-wrap: wrap; \}/);
    assert.match(block, /\.frame-space-name \{ position: absolute;/);
    assert.ok(1024 / (16 * 1.25 * 1.3) < 40);
});

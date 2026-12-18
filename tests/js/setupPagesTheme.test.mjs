// node --test tests/js/setupPagesTheme.test.mjs
//
// The first-run and guided-walk setup pages read in the dark and the light theme.
// Text and surface colours come from the token utilities (text-gov-fg, bg-gov-surface,
// border-gov-border, text-status-success and the like, mapped in resources/css/app.css).
// A dark-only Tailwind literal for text or surface fails this test.
//
// Allowed cases:
//   1. A line that sets a solid coloured ground (for example bg-emerald-600 or bg-gray-700).
//      That ground is the same in both themes, so its light text stays.
//   2. A disabled: variant. The disabled button ground is the same in both themes.
//   3. The mode_fork.footer fallback text in ModeFork.vue. It must match the catalogues.
//   4. A coloured edge (border-emerald-600 and its hover form). It shows on both grounds.
//
// The operator community setup pages (Step0 to Step6, OperatorSetup, Bootstrap, Rehearsal,
// RehearsalSheet and the Setup components they use) follow the same rules. Their allowed cases:
//   5. A solid ground also covers the lines inside it. A dark tooltip (bg-gray-700) keeps its
//      pale text, and so do its child lines.
//   6. A solid badge (bg-red-900 text-red-200) and a dark log panel (bg-black) stay dark in both themes.
//   7. Violet text (text-violet-200, text-violet-300) has no token. It stays and is listed in the report.
//   8. Map, bar and dot colours (bg-blue-500, bg-emerald-400 and the like) are solid grounds. They stay.
//   9. A class list that runs over two lines of one tag (a class line and a :class line, or a
//      wrapped class string) counts as one. A solid ground on the next or previous line keeps text-white.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

const PAGES = [
    'resources/js/Pages/Setup/PersonalFirstRun.vue',
    'resources/js/Pages/Setup/SetupFlow.vue',
    'resources/js/Pages/Setup/StageCard.vue',
    'resources/js/Pages/Setup/ModeFork.vue',
    'resources/js/Pages/Setup/JoinHost.vue',
    'resources/js/Pages/Setup/Steps/CommunityData.vue',
    'resources/js/Pages/Setup/Steps/ConnectStep.vue',
    'resources/js/Pages/Setup/Steps/FirstCall.vue',
    'resources/js/Pages/Setup/Steps/JoinSteps.vue',
    'resources/js/Pages/Setup/Steps/Stage8.vue',
];

const OPERATOR_PAGES = [
    'resources/js/Pages/Setup/Step0_CosmicAddress.vue',
    'resources/js/Pages/Setup/Step1_Constants.vue',
    'resources/js/Pages/Setup/Step2_MapData.vue',
    'resources/js/Pages/Setup/Step3_Districts.vue',
    'resources/js/Pages/Setup/Step4_ScaleUp.vue',
    'resources/js/Pages/Setup/Step5_Simulate.vue',
    'resources/js/Pages/Setup/Step6_Confirm.vue',
    'resources/js/Pages/Setup/OperatorSetup.vue',
    'resources/js/Pages/Setup/Bootstrap.vue',
    'resources/js/Pages/Setup/Rehearsal.vue',
    'resources/js/Pages/Setup/RehearsalSheet.vue',
    'resources/js/Components/Setup/ImportBackupPanel.vue',
    'resources/js/Components/Setup/ExportBackupPanel.vue',
    'resources/js/Components/Setup/ReviewIssuesSection.vue',
    'resources/js/Components/Setup/RowDetailPanel.vue',
    'resources/js/Components/Setup/StackedProgressBars.vue',
    'resources/js/Components/Setup/RehearsalBar.vue',
    'resources/js/Components/Setup/RehearsalNotes.vue',
];

// Dark-only literals for text or surface. A prefix such as hover: counts too, disabled: does not.
const DARK_ONLY = /(?<![\w:\/-])(?!disabled:)(?:[a-z]+:)?(?:text-white|text-gray-[1-6]00|bg-gray-(?:800|900|950)|border-gray-[6-8]00|text-(?:emerald|amber|sky|red|blue)-[1-4]00|bg-(?:emerald|amber|sky|red|blue)-9[05]0\/\d+)(?![\w-])/g;
const SOLID = /(?<![\w:-])(?:bg-(?:emerald|sky|blue|amber|red)-[6-8]00|bg-gray-[67]00)(?![\/\w-])/;

function offending(src) {
    const out = [];
    src.split('\n').forEach((line, i) => {
        if (SOLID.test(line)) return;
        if (line.includes("'c_setup.mode_fork.footer'")) {
            line = line.replace(/<code class=&quot;text-gray-400&quot;>/, '');
        }
        for (const m of line.matchAll(DARK_ONLY)) out.push(`${i + 1}: ${m[0]}`);
    });
    return out;
}

// The operator pages hold more colour families, translucent grounds and script class maps.
const HUES = 'emerald|green|teal|amber|yellow|orange|red|rose|sky|blue|cyan|indigo';
const WIDE_DARK_ONLY = new RegExp(String.raw`(?<![\w:\/-])(?!disabled:|focus:)(?:[a-z]+:)*(?:text-white|text-(?:gray|slate)-[1-6]00|bg-(?:gray|slate)-(?:800|900|950)|border-(?:gray|slate)-[6-9]00|divide-(?:gray|slate)-[6-9]00|text-(?:${HUES})-[1-4]00|bg-(?:${HUES})-(?:800|900|950)\/\d+|bg-black\/\d+)(?:\/\d+)?(?![\w-])`, 'g');
const WIDE_SOLID = /(?<![\w:\/-])bg-(?:(?:gray|slate)-[67]00|black|[a-z]+-[4-9]00|[a-z]+-950)(?![\/\w-])/;

function wideOffending(src) {
    const out = [];
    let inside = -1;
    const lines = src.split('\n');
    const tagLine = (l) => /^\s*</.test(l);
    const solidNear = (i) => [i - 1, i + 1].some((j) => lines[j] !== undefined && WIDE_SOLID.test(lines[j])
        && !(tagLine(lines[i]) && tagLine(lines[j])) && !(j < i ? tagLine(lines[i]) : tagLine(lines[j])));
    lines.forEach((line, i) => {
        const indent = line.search(/\S/);
        if (inside >= 0) {
            if (indent > inside) return;
            inside = -1;
        }
        if (WIDE_SOLID.test(line)) {
            if (/<(div|span)\b/.test(line) && !/<\/(div|span)>/.test(line)) inside = indent;
            return;
        }
        if (solidNear(i)) return;
        for (const m of line.matchAll(WIDE_DARK_ONLY)) out.push(`${i + 1}: ${m[0]}`);
    });
    return out;
}

for (const rel of OPERATOR_PAGES) {
    test(`${rel} sets text and surface colour from the theme tokens`, () => {
        assert.deepEqual(wideOffending(read(rel)), []);
    });
}

test('the wide check finds a dark-only literal and keeps the allowed cases', () => {
    assert.deepEqual(wideOffending('<p class="text-slate-400 bg-amber-900/20">'), ['1: text-slate-400', '1: bg-amber-900/20']);
    assert.deepEqual(wideOffending("const c = { label: 'text-gray-200' }"), ['1: text-gray-200']);
    assert.deepEqual(wideOffending('<span class="bg-red-900 text-red-200">x</span>'), []);
    assert.deepEqual(wideOffending('  <div class="bg-gray-700 text-gray-300">\n    <div class="text-gray-200">x</div>\n  </div>\n  <p class="text-white">'), ['4: text-white']);
    assert.deepEqual(wideOffending('<b class="text-violet-200 disabled:text-gray-600">'), []);
    assert.deepEqual(wideOffending('<button\n  class="px-5 text-white"\n  :class="ok ? \'bg-blue-600\' : \'bg-emerald-700\'">'), []);
    assert.deepEqual(wideOffending('<i class="bg-blue-600"></i>\n<p class="text-white">'), ['2: text-white']);
});

for (const rel of PAGES) {
    test(`${rel} sets text and surface colour from the theme tokens`, () => {
        assert.deepEqual(offending(read(rel)), []);
    });
}

test('the check finds a dark-only literal', () => {
    assert.deepEqual(offending('<h1 class="text-white">x</h1>'), ['1: text-white']);
    assert.deepEqual(offending('<div class="bg-gray-900 text-gray-400">'), ['1: bg-gray-900', '1: text-gray-400']);
    assert.deepEqual(offending('<a class="text-emerald-300 hover:text-white">'), ['1: text-emerald-300', '1: hover:text-white']);
    assert.deepEqual(offending('<b class="bg-emerald-600 text-white disabled:text-gray-500">'), []);
});

test('the token utilities the pages use are mapped in app.css', () => {
    const css = read('resources/css/app.css');
    for (const t of ['gov-bg', 'gov-surface', 'gov-surface-2', 'gov-border', 'gov-border-strong', 'gov-fg', 'gov-fg-strong',
        'gov-fg-muted', 'gov-fg-subtle', 'gov-link', 'status-success', 'status-warning', 'status-danger', 'status-info']) {
        assert.ok(css.includes(`--color-${t}: var(--${t});`), t);
    }
});

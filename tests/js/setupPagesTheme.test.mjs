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

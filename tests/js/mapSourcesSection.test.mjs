// node --test tests/js/mapSourcesSection.test.mjs
//
// W-0610 (map-sources lane). The map data section sits on the "What runs where" page. It shows
// the three sources in order (this box, a linked node, the official public sources), it compiles,
// and every word it shows has an English line in the c_personal catalog.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { parse, compileScript } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const SECTION = 'resources/js/Components/MapSources/MapSourcesSection.vue';

test('the What runs where page shows the map data section', () => {
    const page = read('resources/js/Pages/Personal/RunsWhere.vue');
    assert.match(page, /import MapSourcesSection from '@\/Components\/MapSources\/MapSourcesSection\.vue'/);
    assert.match(page, /<MapSourcesSection \/>/);
});

test('the section compiles and lists the three sources in order', () => {
    const src = read(SECTION);
    const { descriptor, errors } = parse(src, { filename: SECTION });
    assert.equal(errors.length, 0);
    assert.doesNotThrow(() => compileScript(descriptor, { id: 'msr', inlineTemplate: true }));
    const here = src.indexOf('msr_step_here');
    const linked = src.indexOf('msr_step_linked');
    const official = src.indexOf('msr_step_official');
    assert.ok(here > 0 && here < linked && linked < official, 'the sources are not in the order: this box, a linked node, the official sources');
    // The section reads two data routes and starts nothing when it opens.
    assert.match(src, /onMounted\(\(\) => \{ loadState\(\); loadNodes\(\); \}\)/);
});

test('every fixed word of the section has an English line', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const src = read(SECTION);
    const fixed = [...src.matchAll(/'c_personal\.(msr_[a-z_]+)'/g)].map((m) => m[1]);
    assert.ok(fixed.length > 20);
    for (const key of fixed) assert.equal(typeof words[key], 'string', `missing c_personal.${key}`);
    // The keys built from a state name.
    const built = {
        msr_here_: ['present', 'partial', 'files', 'absent'],
        msr_node_: ['holds', 'empty', 'silent'],
        msr_request_: ['requested', 'copying', 'done', 'failed', 'stopped'],
        msr_table_state_: ['open', 'complete', 'aborted', 'waiting'],
        msr_table_: ['cosmic_addresses', 'jurisdictions', 'worldpop_rasters', 'geoboundary_metadata', 'constitutional_settings'],
        msr_gives_: ['boundaries', 'population', 'basemap'],
        msr_reason_: ['not_operator', 'not_ready', 'busy', 'already_here', 'not_linked', 'no_map', 'silent', 'not_found', 'not_running',
            'stopped_by_operator', 'not_trusted', 'page_invalid', 'step_failed', 'not_accepted', 'other'],
    };
    for (const [prefix, names] of Object.entries(built)) {
        for (const name of names) assert.equal(typeof words[prefix + name], 'string', `missing c_personal.${prefix}${name}`);
    }
});

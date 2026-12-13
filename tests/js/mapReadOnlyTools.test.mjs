// node --test tests/js/mapReadOnlyTools.test.mjs
//
// W-0587. Map pages show their editors in the desktop mode only. Every other mode gets a
// read-only map with a list. The pages ask one helper (Components/Legislature/mapTools.js).
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { EDITOR_MODES, mapToolsFor, nextListIndex, showsMapEditors } from '../../resources/js/Components/Legislature/mapTools.js';

const MODES = ['phone', 'tablet', 'desktop', 'tv', 'car'];

test('the editors show for the desktop mode only', () => {
    assert.deepEqual(EDITOR_MODES, ['desktop']);
    assert.deepEqual(MODES.filter((mode) => mapToolsFor(mode).editors), ['desktop']);
    assert.deepEqual(MODES.filter((mode) => showsMapEditors(mode)), ['desktop']);
});

test('every mode without the editors gets the read-only list', () => {
    for (const mode of MODES) {
        const tools = mapToolsFor(mode);
        assert.equal(tools.readOnlyList, !tools.editors, mode);
    }
    assert.equal(mapToolsFor('desktop').listPlace, null);
    assert.equal(mapToolsFor('phone').listPlace, 'below');
    assert.equal(mapToolsFor('tablet').listPlace, 'beside');
    assert.equal(mapToolsFor('tv').listPlace, 'beside');
});

test('a made-up or missing mode never gets the editors', () => {
    for (const mode of ['watch', 'fridge', '', null, undefined, 'DESKTOP', 42]) {
        const tools = mapToolsFor(mode);
        assert.equal(tools.editors, false, String(mode));
        assert.equal(tools.readOnlyList, true, String(mode));
        assert.equal(tools.listPlace, 'below', String(mode));
    }
});

test('the television list takes the arrow keys and the other modes keep touch on the map', () => {
    assert.deepEqual(MODES.filter((mode) => mapToolsFor(mode).arrowKeyList), ['tv']);
    assert.deepEqual(MODES.filter((mode) => mapToolsFor(mode).touchMap), ['phone', 'tablet', 'desktop', 'car']);
});

test('arrow keys move one row and stop at both ends', () => {
    assert.equal(nextListIndex(-1, 'ArrowDown', 3), 0);
    assert.equal(nextListIndex(0, 'ArrowDown', 3), 1);
    assert.equal(nextListIndex(2, 'ArrowDown', 3), 2);
    assert.equal(nextListIndex(0, 'ArrowUp', 3), 0);
    assert.equal(nextListIndex(2, 'ArrowUp', 3), 1);
    assert.equal(nextListIndex(1, 'Home', 3), 0);
    assert.equal(nextListIndex(1, 'End', 3), 2);
    assert.equal(nextListIndex(1, 'Enter', 3), 1);
    assert.equal(nextListIndex(0, 'ArrowDown', 0), -1);
});

test('the three map pages read the mode from the shared module and ask the helper', async () => {
    const pages = [
        'resources/js/Pages/Legislature/Districts.vue',
        'resources/js/Pages/Legislature/TypeBDistricts.vue',
        'resources/js/Pages/Jurisdictions/Show.vue',
    ];
    for (const path of pages) {
        const source = await readFile(new URL(`../../${path}`, import.meta.url), 'utf8');
        assert.ok(/from '@\/lib\/deviceMode'/.test(source), `${path}: reads the shared device mode`);
        assert.ok(/mapToolsFor\(/.test(source), `${path}: asks the helper`);
        assert.ok(/<ReadOnlyMapList/.test(source), `${path}: shows the list`);
        // No page looks at the window size to decide this.
        assert.ok(!/hasEditors = computed\(\(\) => [^\n]*(innerWidth|matchMedia)/.test(source), `${path}: the mode decides, not the window`);
    }
});

test('the jurisdiction map hides its setup tools when the editors are off', async () => {
    const source = await readFile(new URL('../../resources/js/Pages/Jurisdictions/Show.vue', import.meta.url), 'utf8');
    assert.ok(/const setupToolsVisible = computed\(\(\) => hasEditors\.value && isOperator\.value/.test(source), 'setup tools need the editors');
});

test('the district mappers refuse to start an edit when the editors are off', async () => {
    for (const name of ['Districts', 'TypeBDistricts']) {
        const source = await readFile(new URL(`../../resources/js/Pages/Legislature/${name}.vue`, import.meta.url), 'utf8');
        for (const fn of ['startEdit', 'startNewDistrict', 'togglePendingAdd', 'togglePendingRemove', 'handleUnassignedClick', 'enterDrawMode', 'startAutoStepTimer']) {
            assert.ok(new RegExp(`function ${fn}\\([^)]*\\) \\{\\r?\\n    if \\(!hasEditors\\.value\\) return`).test(source), `${name}: ${fn} is guarded`);
        }
        assert.ok(/async function runWizardAutoActions\(\) \{\r?\n    if \(!hasEditors\.value\) return false/.test(source), `${name}: the wizard is guarded`);
        assert.ok(/<aside v-if="hasEditors" class="lm-sidebar /.test(source), `${name}: the editor panel shows with the editors only`);
        assert.ok(/<aside v-else class="lm-readonly"/.test(source), `${name}: the read-only panel takes its place`);
    }
});

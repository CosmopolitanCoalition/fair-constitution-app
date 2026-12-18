// node --test tests/js/pairedScreenHeader.test.mjs
//
// A paired screen names itself in the header (Discovery test, 2026-12-17). Pins:
//   - a paired screen gets "<device>, a screen of <node>", with the room when it has one,
//   - every other session gets null, so the header shows the node name as before,
//   - the words come from the catalogue, and both keys are in the English catalogue,
//   - the shell header reads the shared prop pairedScreen through this function.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { pairedScreenTitle } from '../../resources/js/Layouts/pairedScreen.js';

const read = (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');

async function catalogue() {
    return JSON.parse(await read('resources/js/i18n/locales/en/c_gap_shell_operator.json'));
}

/** A translate function over the English catalogue, as vue-i18n fills {name} values. */
async function englishT() {
    const cat = await catalogue();
    return (key, values = {}) => {
        const short = key.replace(/^c_gap_shell_operator\./, '');
        const text = cat[short];
        assert.ok(typeof text === 'string', 'the key is in the catalogue: ' + key);
        return text.replace(/\{(\w+)\}/g, (_, k) => String(values[k]));
    };
}

test('a paired screen names itself with the node', async () => {
    const t = await englishT();
    assert.equal(pairedScreenTitle({ device: 'Discovery', room: null }, 'Voyager', t), 'Discovery, a screen of Voyager');
    assert.equal(pairedScreenTitle({ device: 'Discovery' }, 'Voyager', t), 'Discovery, a screen of Voyager');
    assert.equal(pairedScreenTitle({ device: 'Discovery', room: 'Living room' }, 'Voyager', t), 'Discovery in Living room, a screen of Voyager');
    // Space around a name is not shown, and a room of spaces is no room.
    assert.equal(pairedScreenTitle({ device: ' Discovery ', room: '  ' }, 'Voyager', t), 'Discovery, a screen of Voyager');
});

test('every other session gets null, so the header keeps the node name', async () => {
    const t = await englishT();
    for (const none of [null, undefined, {}, { device: '' }, { device: '   ' }, { device: 5 }, { room: 'Hall' }]) {
        assert.equal(pairedScreenTitle(none, 'Voyager', t), null);
    }
});

test('the words are in the catalogue as plain sentences', async () => {
    const cat = await catalogue();
    assert.equal(cat['app_shell_v2.paired_screen'], '{device}, a screen of {node}');
    assert.equal(cat['app_shell_v2.paired_screen_room'], '{device} in {room}, a screen of {node}');
    for (const k of ['app_shell_v2.paired_screen', 'app_shell_v2.paired_screen_room']) {
        assert.ok(!cat[k].includes('—'), 'no em dash in ' + k);
    }
});

test('the shell header reads pairedScreen through this function', async () => {
    const shell = await read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /import \{ pairedScreenTitle \} from '@\/Layouts\/pairedScreen\.js';/);
    assert.match(shell, /pairedScreenTitle\(page\.props\.pairedScreen, appName\.value, t\)/);
    // Lane F2: the header row shows the logo and the box name; the long name of a paired screen is
    // the link's name and title, and a line of the person menu, so it never squeezes the page title.
    assert.match(shell, /<a class="wordmark" href="\/workspace" :aria-label="headerName" :title="headerName">\s*<StatecraftLogo class="frame-logo" \/>\s*<span class="frame-boxname">\{\{ appName \}\}<\/span>/);
    assert.match(shell, /<p v-if="pairedName" class="citation frame-paired" data-paired-screen>/);
    const share = await read('app/Http/Middleware/HandleInertiaRequests.php');
    assert.match(share, /'pairedScreen' => fn \(\) => app\(\\App\\Services\\Devices\\PairedScreen::class\)->shared\(\$request\)/);
});

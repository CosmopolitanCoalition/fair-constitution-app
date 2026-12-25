// node --experimental-vm-modules --test tests/js/peopleLaneV7.test.mjs
//
// Wave V7, lane people (W-0778, W-0780). Checks that:
//   - the QR hand-off card of the sign-up page shows on a TV or a tablet only (the device filter of S9.11),
//     and the page asks the server for the address only there;
//   - the organizations page shows the start-or-join card (design S2.7) from the server prop;
//   - the shared-screen guest reads 'Screen guest' and the guest of a call reads 'Call guest' (S9.6);
//   - every t() key the two pages use exists in the English catalogue, with no long dash.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { compileScript, parse } from '@vue/compiler-sfc';
import { DEVICE_MODES, HANDOFF_MODES, showsHandoff } from '../../resources/js/lib/deviceMode.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const REGISTER = 'resources/js/Pages/Auth/Register.vue';
const REGISTRY = 'resources/js/Pages/Organizations/Registry.vue';

function englishCatalogue() {
    const dir = path.join(root, 'resources/js/i18n/locales/en');
    const out = {};
    for (const file of readdirSync(dir).filter((f) => f.endsWith('.json'))) {
        const ns = file.replace(/\.json$/, '');
        const flat = (obj, prefix) => {
            for (const [k, v] of Object.entries(obj)) {
                if (v && typeof v === 'object') flat(v, prefix + k + '.');
                else out[prefix + k] = v;
            }
        };
        flat(JSON.parse(readFileSync(path.join(dir, file), 'utf8')), ns + '.');
    }
    return out;
}

test('the two pages compile', () => {
    for (const file of [REGISTER, REGISTRY]) {
        const { descriptor, errors } = parse(read(file), { filename: file });
        assert.deepEqual(errors, [], file + ' parses');
        assert.ok(compileScript(descriptor, { id: path.basename(file), inlineTemplate: true }).content.length > 0, file + ' compiles');
    }
});

test('the hand-off card shows on a TV or a tablet only', () => {
    assert.deepEqual(HANDOFF_MODES, ['tv', 'tablet']);
    for (const mode of DEVICE_MODES) {
        assert.equal(showsHandoff(mode), mode === 'tv' || mode === 'tablet', mode);
    }
    assert.equal(showsHandoff(undefined), false);

    const page = read(REGISTER);
    assert.match(page, /import \{ ensureDeviceMode, showsHandoff, useDeviceMode \} from '@\/lib\/deviceMode\.js'/);
    assert.match(page, /<Card v-if="handoff && handoffHere"/, 'the card needs the device filter');
    // The address is asked for only on a screen that shows the card.
    const load = page.slice(page.indexOf('async function loadHandoff'), page.indexOf('onMounted(() =>'));
    assert.ok(load.indexOf('!handoffHere.value') > 0 && load.indexOf('!handoffHere.value') < load.indexOf("fetch('/api/setup/people/handoff"), 'the filter comes before the fetch');
    assert.match(page, /ensureDeviceMode\(\);/, 'a page with no shell starts the device mode');
});

test('the organizations page shows the start-or-join card', () => {
    const page = read(REGISTRY);
    assert.match(page, /startCard: \{ type: Object, default: null \}/);
    assert.match(page, /<FrameCard v-if="startCard"[^>]*data-card="start-or-join"/);
    assert.match(page, /v-for="o in startCard\.mine"/, 'the organizations the person acts for');
    assert.match(page, /v-for="p in startCard\.plans"/, 'the saved plans');
    assert.match(page, /href="\/setup\/walk\/S2\.7"/, 'the guided steps');
    const controller = read('app/Http/Controllers/Organizations/OrganizationController.php');
    assert.match(controller, /'startCard' => \$viewer !== null \? self::startCard\(\$viewer\) : null,/);
});

test('the guest words name the kind of guest', () => {
    const cat = englishCatalogue();
    assert.equal(cat['c_personal.gst_guest'], 'Screen guest');
    assert.equal(cat['c_personal.gst_guest_title'], 'Screen guest');
    assert.match(cat['c_personal.gst_intro'], /Pick Screen guest for a visitor\./);
    assert.match(cat['c_personal.lrn_display_picker_s2_do'], /Screen guest/);
    assert.equal(cat['c_guestcall.tag_guest'], 'Call guest');
    assert.match(cat['c_guestcall.bar_guest'], /^You are a call guest\./);
    assert.equal(cat['c_guestcall.host_title'], 'Invite a call guest');
    assert.equal(cat['c_setuppeople.house_guest_line'].includes('house guest'), true);
});

test('every t() key the two pages use exists in the English catalogue', () => {
    const cat = englishCatalogue();
    const missing = [];
    for (const file of [REGISTER, REGISTRY]) {
        for (const m of read(file).matchAll(/['"](c_[a-z_]+\.[A-Za-z0-9_.]+)['"]/g)) {
            if (m[1].endsWith('.') || m[1].endsWith('_')) continue;
            if (!(m[1] in cat)) missing.push(file + ': ' + m[1]);
        }
    }
    assert.deepEqual(missing, []);
    for (const [key, value] of Object.entries(cat).filter(([k]) => k.startsWith('c_institutions.registry.start_join'))) {
        assert.ok(!/[—–]/.test(value), 'dash in ' + key);
    }
});

test('the registry has a name for every way an organization is owned', () => {
    const php = readFileSync(path.join(root, 'app/Models/Organization.php'), 'utf8');
    const kinds = [...php.matchAll(/const STRUCTURE_[A-Z_]+ = '([a-z_]+)'/g)].map((m) => m[1]);
    assert.ok(kinds.includes('partnership') && kinds.includes('worker_owned') && kinds.includes('employee_owned'));
    const names = Object.fromEntries([...read(REGISTRY).match(/const STRUCT = \{([^}]+)\}/)[1].matchAll(/(\w+): '([\w.]+)'/g)].map((m) => [m[1], m[2]]));
    const words = englishCatalogue();
    for (const kind of kinds) assert.ok(words[names[kind]], kind + ' has a name in the word list');
});

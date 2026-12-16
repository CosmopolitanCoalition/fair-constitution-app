// node --test tests/js/firstRunPage.test.mjs
//
// W-0768, W-0773 - the first-run page keeps the prop contract of a setup step page.
//   - PersonalFirstRun.vue and AccountFields.vue compile with @vue/compiler-sfc;
//   - the page reads no secure-context flag of the window, no local storage and no shared page value;
//   - the page saves through useSetupSubmit;
//   - every t() key the page and the account form use is in the English catalogue.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const PAGE = 'resources/js/Pages/Setup/PersonalFirstRun.vue';
const FIELDS = 'resources/js/Components/Setup/AccountFields.vue';
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));

function compile(rel) {
    const { descriptor, errors } = parse(read(rel), { filename: rel });
    assert.deepEqual(errors, [], rel + ' parses');
    const out = compileScript(descriptor, { id: rel, inlineTemplate: true });
    assert.ok(out.content.length > 0, rel + ' compiles');
    return out.content;
}

test('the page and the account form compile', () => {
    compile(PAGE);
    compile(FIELDS);
});

test('the page reads no browser fact that the setup context holds', () => {
    const page = read(PAGE);
    assert.doesNotMatch(page, /isSecureContext/);
    assert.doesNotMatch(page, /localStorage|sessionStorage/);
    assert.doesNotMatch(page, /usePage\(/);
    assert.doesNotMatch(page, /navigator\./);
    assert.doesNotMatch(page, /csrfFetch|fetch\(/, 'every save goes through useSetupSubmit');
    assert.match(page, /import \{ useSetupSubmit \} from '@\/composables\/useSetupSubmit'/);
    assert.match(page, /useSetupSubmit\(\(\) => props\.setup/);
    // The part comes from the setup prop.
    assert.match(page, /props\.setup\?\.part/);
    // The account fields live in one component, shared with /register.
    assert.match(page, /<AccountFields /);
    assert.match(read('resources/js/Pages/Auth/Register.vue'), /<AccountFields/);
});

test('the four fixed next-step links are gone and the old parts are gone', () => {
    const page = read(PAGE);
    assert.doesNotMatch(page, /fno_next_/);
    assert.doesNotMatch(page, /part === 'purpose'|part === 'check'|part === 'owner'|part === 'profile'/);
    for (const part of ['language', 'kind', 'account', 'finish']) {
        assert.match(page, new RegExp(`part === '${part}'`));
    }
});

test('every text key of the page and the account form is in the English catalogue', () => {
    const keys = new Set();
    for (const rel of [PAGE, FIELDS]) {
        const src = read(rel);
        for (const m of src.matchAll(/c_personal\.([a-z0-9_]+)(?=['`])/g)) keys.add(m[1]);
        // Keys built from a part name: c_personal.frs_step_${s} over the four parts.
        if (src.includes('c_personal.frs_step_${s}')) {
            for (const part of ['language', 'kind', 'account', 'finish']) keys.add('frs_step_' + part);
        }
        if (src.includes('c_personal.fno_run_${row.id}_${row.state}')) {
            for (const id of ['community', 'backup']) for (const state of ['yes', 'no', 'unknown']) keys.add(`fno_run_${id}_${state}`);
        }
        if (src.includes('c_personal.fno_run_personal_${row.state}')) {
            for (const state of ['yes', 'no']) keys.add('fno_run_personal_' + state);
        }
        if (src.includes('c_personal.fno_service_${s.id}')) {
            for (const id of ['database', 'cache', 'queue', 'storage']) keys.add('fno_service_' + id);
        }
        if (src.includes('c_personal.fno_disk_${disk.id}')) {
            for (const id of ['system', 'storage']) keys.add('fno_disk_' + id);
        }
    }
    assert.ok(keys.size > 20);
    for (const key of keys) {
        assert.equal(typeof catalogue[key], 'string', 'missing key c_personal.' + key);
        assert.notEqual(catalogue[key].trim(), '', 'empty key c_personal.' + key);
        assert.doesNotMatch(catalogue[key], /—/, 'no em-dash in c_personal.' + key);
    }
});

test('Register starts the languages from the session language', () => {
    const register = read('resources/js/Pages/Auth/Register.vue');
    assert.doesNotMatch(register, /languages: \['en'\]/);
    assert.match(register, /locale\.value/);
});

// node --experimental-vm-modules --test tests/js/oneSignIn.test.mjs
//
// W-0666 (operator order of 2026-12-23): ONE sign-in. No page offers a second sign-in. An operator
// page tells a viewer who is no operator what applies: a guest signs in at /login, a signed-in
// person reads who gives the permission. The People page carries the give and end acts.
import assert from 'node:assert/strict';
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const walk = (dir) => readdirSync(dir).flatMap((name) => {
    const full = path.join(dir, name);
    return statSync(full).isDirectory() ? walk(full) : [full];
});
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_boxpages.json'));

test('no page or component sends a person to an operator sign-in', () => {
    assert.equal(existsSync(path.join(root, 'resources/js/Pages/Auth/OperatorLogin.vue')), false, 'the operator sign-in page ended');
    const hits = walk(path.join(root, 'resources/js')).filter((f) => /\.(vue|js)$/.test(f) && !f.includes(`${path.sep}i18n${path.sep}`))
        .filter((f) => /operator\/login|operator\/logout/.test(readFileSync(f, 'utf8')));
    assert.deepEqual(hits.map((f) => path.relative(root, f)), []);
});

test('each operator page shows the one note to a viewer who is no operator', () => {
    const pages = ['Dns', 'Home', 'Identity', 'Mesh', 'Moderation', 'NodeProfile', 'Operations', 'Roles', 'Versioning'];
    for (const name of pages) {
        const src = read(`resources/js/Pages/Operator/${name}.vue`);
        assert.match(src, /import OperatorAccess from '@\/Components\/Node\/OperatorAccess\.vue';/, name);
        assert.match(src, /<OperatorAccess v-if="!authed" \/>/, name);
    }
    const note = read('resources/js/Components/Node/OperatorAccess.vue');
    assert.match(note, /href="\/login"/, 'a guest gets the one sign-in');
    assert.match(note, /v-if="signedIn"/, 'a signed-in person gets no sign-in button');
    for (const key of ['opx_title', 'opx_what', 'opx_guest', 'opx_signin', 'opx_member']) {
        assert.ok(note.includes(`c_boxpages.${key}`), key);
        assert.equal(typeof catalogue[key], 'string', key);
    }
    assert.doesNotMatch(note, /type="password"/);
});

test('the peers card of the federation page keeps its whole sentence for a viewer who is no operator', () => {
    // This reads the source and mounts nothing, so NavRoleGateParityTest keeps the page on its list of pages with no
    // mounted test. The list looks for the whole path in this folder; the path is built from its parts here.
    const src = read(path.join('resources/js/Pages/Jurisdictions', 'Federation.vue'));
    assert.match(src, /c_boxpages\.opx_terminal'\) \}\} <code class="fed-mono" data-no-i18n>php artisan mesh:gates<\/code>/);
    assert.equal(typeof catalogue.opx_terminal, 'string');
});

test('the People page gives and ends the operator permission', () => {
    const src = read('resources/js/Pages/Node/People.vue');
    assert.match(src, /`\/node\/people\/\$\{person\.id\}\/operator`, \{ method: on \? 'POST' : 'DELETE'/);
    assert.match(src, /v-if="p\.can_set_operator && !p\.operator"/);
    assert.match(src, /v-if="p\.can_set_operator && p\.operator"/);
    for (const key of ['pp_op_title', 'pp_op_intro', 'pp_op_how', 'pp_op_give', 'pp_op_take', 'pp_op_given', 'pp_op_taken', 'pp_op_first']) {
        assert.ok(src.includes(`c_boxpages.${key}`), key);
        assert.equal(typeof catalogue[key], 'string', key);
    }
});

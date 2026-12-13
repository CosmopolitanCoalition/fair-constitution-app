// node --test tests/js/addressText.test.mjs
//
// ADDRESS TEXT (lib/addressText.js, W-0495). Pins for every address form on page 5 of the mesh
// diagram: a person at a place, a sub-profile, a group at a place, an own domain, the web profile
// dot form, the short form that drops the mesh root, and the generated id with an alias.
// app/Support/AddressText.php holds the same rules and tests/Feature/AddressBookTest.php pins them.
import assert from 'node:assert/strict';
import test from 'node:test';
import { FORMS, chainOf, isUnique, labelOf, parse, print, stripRoot } from '../../resources/js/lib/addressText.js';

const ROOTS = ['worldofstatecraft.org'];
const CHAIN = 'arivers.mecklenburg.nc.usa.earth';

test('the forms the node and the browser share', () => {
    assert.deepEqual(FORMS, ['mailbox', 'web', 'unique', 'place']);
});

test('a person on a household or organization box', () => {
    const p = parse(`Alex@ARivers.mecklenburg.nc.usa.earth`, ROOTS);
    assert.equal(p.form, 'mailbox');
    assert.equal(p.name, 'Alex');
    assert.equal(p.local, 'alex');
    assert.deepEqual(p.subs, []);
    assert.equal(p.chain, CHAIN);
    assert.deepEqual(p.labels, ['arivers', 'mecklenburg', 'nc', 'usa', 'earth']);
    assert.equal(p.root, null);
    assert.equal(print(p), `Alex@${CHAIN}`);
});

test('a person held by a community box, and a group address', () => {
    assert.equal(parse('Maria@mecklenburg.nc.usa.earth', ROOTS).chain, 'mecklenburg.nc.usa.earth');
    const group = parse('acme@mecklenburg.nc.usa.earth', ROOTS);
    assert.equal(group.form, 'mailbox');
    assert.equal(group.local, 'acme');
});

test('a sub-profile follows a plus sign', () => {
    const p = parse(`Alex+Work@${CHAIN}`, ROOTS);
    assert.equal(p.form, 'mailbox');
    assert.deepEqual(p.subs, ['work']);
    assert.equal(print(p), `Alex+work@${CHAIN}`);
    // The later hosted inbox chains read as more sub-profiles.
    assert.deepEqual(parse('Alex+ARivers+mecklenburg@nc.usa.earth', ROOTS).subs, ['arivers', 'mecklenburg']);
});

test('an own domain is a chain like any other', () => {
    const p = parse('Alex@arivers.com', ROOTS);
    assert.equal(p.form, 'mailbox');
    assert.equal(p.chain, 'arivers.com');
    assert.equal(p.root, null);
    assert.equal(print(p), 'Alex@arivers.com');
});

test('the full form ends with the mesh root and the short form drops it', () => {
    const full = parse(`Alex@${CHAIN}.worldofstatecraft.org`, ROOTS);
    assert.equal(full.chain, CHAIN);
    assert.equal(full.root, 'worldofstatecraft.org');
    assert.equal(print(full), `Alex@${CHAIN}`);
    assert.equal(print(full, null, full.root), `Alex@${CHAIN}.worldofstatecraft.org`);
    // @earth means earth under the mesh root.
    assert.equal(parse('Alex@earth', ROOTS).chain, 'earth');
    assert.equal(parse('Alex@earth.worldofstatecraft.org', ROOTS).chain, 'earth');
    assert.deepEqual(stripRoot('earth.example.org', ROOTS), ['earth.example.org', null]);
});

test('the web profile has a dot in place of the @', () => {
    const p = parse(`Alex.ARivers.mecklenburg.nc.usa.earth.worldofstatecraft.org`, ROOTS);
    assert.equal(p.form, 'web');
    assert.equal(p.name, 'Alex');
    assert.equal(p.chain, CHAIN);
    assert.equal(p.root, 'worldofstatecraft.org');
    assert.equal(print(p, 'web', p.root), `Alex.${CHAIN}.worldofstatecraft.org`);
    // One address prints in both forms. The web form leaves a sub-profile out.
    const mailbox = parse(`Alex+work@${CHAIN}`, ROOTS);
    assert.equal(print(mailbox, 'web'), `Alex.${CHAIN}`);
    assert.equal(print(parse(`Alex.${CHAIN}`, ROOTS), 'mailbox'), `Alex@${CHAIN}`);
});

test('a generated id with an alias', () => {
    const p = parse('Alex+7k3q-9f2m-x1b8+Home@earth', ROOTS);
    assert.equal(p.form, 'unique');
    assert.equal(p.unique, '7k3q-9f2m-x1b8');
    assert.equal(p.alias, 'home');
    assert.equal(p.chain, 'earth');
    assert.equal(print(p), 'Alex+7k3q-9f2m-x1b8+home@earth');
    assert.equal(print({ ...p, alias: null }), 'Alex+7k3q-9f2m-x1b8@earth');
    assert.equal(isUnique('7k3q-9f2m-x1b8'), true);
    // The letters i, l, o and u are not used in an id, so this is a sub-profile.
    assert.equal(isUnique('oooo-iiii-llll'), false);
    assert.equal(parse('Alex+oooo-iiii-llll@earth', ROOTS).form, 'mailbox');
    assert.equal(parse('Alex+7k3q-9f2m-x1b8+a+b@earth', ROOTS), null);
});

test('a place alone', () => {
    assert.equal(parse('@mecklenburg.nc.usa.earth', ROOTS).form, 'place');
    assert.equal(parse('earth', ROOTS).form, 'place');
    assert.equal(print(parse('@Mecklenburg.NC.usa.earth', ROOTS)), '@mecklenburg.nc.usa.earth');
});

test('every form reads back to the same parts', () => {
    const texts = [
        `Alex@${CHAIN}`, `Alex+work@${CHAIN}`, 'acme@mecklenburg.nc.usa.earth', 'Alex@arivers.com',
        `Alex.${CHAIN}`, 'Alex+7k3q-9f2m-x1b8+home@earth', 'Alex+7k3q-9f2m-x1b8@earth', '@mecklenburg.nc.usa.earth', 'earth',
    ];
    for (const text of texts) {
        const first = parse(text, ROOTS);
        assert.ok(first, text);
        for (const root of [null, 'worldofstatecraft.org']) {
            const again = parse(print(first, null, root), ROOTS);
            assert.deepEqual({ ...again, root: null }, { ...first, root: null }, `${text} with root ${root}`);
            assert.equal(again.root, root);
        }
    }
});

test('a text that is not an address is refused', () => {
    for (const text of ['', '   ', 'Alex@', 'Al ex@earth', 'Alex@@earth', 'a@b@earth', 'Alex@-bad.earth', 'Alex+@earth', '+work@earth', 'Alex@ea_rth', `${'a'.repeat(64)}@earth`, 'x'.repeat(400)]) {
        assert.equal(parse(text, ROOTS), null, JSON.stringify(text));
    }
    assert.equal(parse('a.b.c.d.e.f.g.h.i.j.k.l.m', ROOTS), null);
    assert.equal(labelOf('Alex'), 'alex');
    assert.equal(labelOf('al.ex'), null);
    assert.equal(chainOf(' NC.usa.earth. '), 'nc.usa.earth');
    assert.equal(print({ name: 'Alex', chain: 'earth' }, 'unique'), null);
    assert.equal(print({ name: '', chain: 'earth' }, 'mailbox'), null);
    assert.equal(print({ name: 'Alex', chain: 'earth' }, 'nothing'), null);
});

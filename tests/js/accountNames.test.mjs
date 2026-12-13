// Pin (W-0606): the lists of mail, events and contacts show the name the person gave an account.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { accountText } from '../../resources/js/lib/accountNames.js';

const page = name => readFileSync(new URL(`../../resources/js/Pages/Personal/${name}.vue`, import.meta.url), 'utf8');

test('a known account shows its name and an unknown key shows as it is', () => {
    const map = { microsoft: { shown: 'Home · Microsoft account' }, 'microsoft.work': { shown: 'Work · Microsoft account' } };
    assert.equal(accountText(map, 'microsoft.work'), 'Work · Microsoft account');
    assert.equal(accountText(map, 'microsoft'), 'Home · Microsoft account');
    assert.equal(accountText(map, 'gmail'), 'gmail');
    assert.equal(accountText({}, null), '');
    assert.equal(accountText(undefined, 'google.old'), 'google.old');
});

test('the mail, calendar and contact lists show the account of each item', () => {
    assert.match(page('Inbox'), /accountName\(m\.account\)/);
    assert.match(page('Calendar'), /accountName\(e\.external_source\)/);
    assert.match(page('Contacts'), /accountName\(c\.external_source\)/);
});

test('the service page lists accounts by name, adds one by name and removes one with its items', () => {
    const src = page('Services');
    assert.match(src, /v-for="a in accountsOf\(p\)"/);
    assert.match(src, /'\/connections\/accounts'/);
    assert.match(src, /keep_items/);
});

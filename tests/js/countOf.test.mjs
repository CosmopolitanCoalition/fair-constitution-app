// node --experimental-vm-modules --test tests/js/countOf.test.mjs
//
// The form of a counted text follows its number, whatever name the page gives it and also when the
// number is already written for the reader (resources/js/i18n/countOf.js). The app's own t(). DB-free.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { registerViteAlias } from './lib/viteAlias.mjs';
import { pluralRules } from '../../resources/js/i18n/locales.generated.js';
import { WHOLES, countOf, numberOf, withCount } from '../../resources/js/i18n/countOf.js';

registerViteAlias();
const { i18n } = await import('../../resources/js/i18n/index.js');
i18n.global.mergeLocaleMessage('en', { x: { seats: '{seats} seat | {seats} seats', n: '{n} vote | {n} votes', two: '{n} judge of {all} | {n} judges of {all}', plain: '{name} and {seats}', part: '{done} of {total} step closed | {done} of {total} steps closed' } });
i18n.global.mergeLocaleMessage('pl', { x: { seats: '{seats} miejsce | {seats} miejsca | {seats} miejsc' } });
const t = (...a) => i18n.global.t(...a);

test('a written number is a number', () => {
    for (const [v, n] of [[5, 5], [-3, 3], ['1', 1], ['1,234', 1234], ['1.234.567', 1234567], ['1 234', 1234], ['1,5', 1.5], ['۱۲', 12], ['१,२३४', 1234], ['5.00', 5],
        ['', null], ['12 GB', null], ['5/6/2026', null], [null, null], [true, null], [NaN, null]]) assert.equal(numberOf(v), n, String(v));
});

test('the count is n or count, or the only number', () => {
    assert.equal(countOf({ seats: 5, name: 'A' }), 5);
    assert.equal(countOf({ n: '1,234', all: 3 }), 1234);
    assert.equal(countOf({ n: 'unknown' }), 100);
    assert.equal(countOf({ a: 2, b: 3 }), null);
    assert.equal(countOf(null), null);
});

test('a part of a whole takes the word of the whole, on the page and on the server', () => {
    assert.equal(countOf({ done: 1, total: 9 }), 9);
    assert.equal(countOf({ done: '0', total: '1' }), 1);
    assert.equal(countOf({ yes: 4, required: 5, serving: 7 }), 7);
    assert.equal(countOf({ n: 1, total: 9 }), 1, 'n and count come first');
    assert.equal(countOf({ done: 3, held: 2, total: '-' }), 100, 'a whole that is not known takes the general form');
    assert.equal(countOf({ done: '-', total: 1 }), 1);
    assert.equal(t('x.part', { done: 1, total: 1 }), '1 of 1 step closed');
    assert.equal(t('x.part', { done: 1, total: 4 }), '1 of 4 steps closed');
    const php = readFileSync(new URL('../../app/Support/PagePlural.php', import.meta.url), 'utf8').match(/WHOLES = \[([^\]]+)\]/)[1].replace(/['\s]/g, '').split(',');
    assert.deepEqual(php, WHOLES);
});

test('t() gives the right form for every way a page calls it', () => {
    assert.equal(t('x.seats', { seats: 1 }), '1 seat');
    assert.equal(t('x.seats', { seats: 5 }), '5 seats');
    assert.equal(t('x.seats', { seats: '1' }), '1 seat');
    assert.equal(t('x.seats', { named: { seats: 5 } }.named), '5 seats');
    assert.equal(t('x.seats', 'words', { named: { seats: '1,200' } }), '1,200 seats');
    assert.equal(t('x.seats', { seats: 5 }, 'words'), '5 seats');
    assert.equal(t('x.none', { seats: 5 }, 'words {seats}'), 'words 5');
    assert.equal(t('x.none', 'words {seats}', { named: { seats: 5 } }), 'words 5');
    assert.equal(t('x.seats', { seats: 5 }, 1), '5 seat', 'a count that the call gives wins');
    assert.equal(t('x.n', { n: '3' }), '3 votes');
    assert.equal(t('x.two', { n: 1, all: 9 }), '1 judge of 9');
    assert.equal(t('x.plain', { name: 'A', seats: 4 }), 'A and 4');
    const frozen = Object.freeze({ seats: 2 });
    assert.equal(t('x.seats', frozen), '2 seats');
    assert.deepEqual(withCount(['k']), ['k']);
    i18n.global.locale.value = 'pl';
    assert.deepEqual([1, 3, 5].map((seats) => t('x.seats', { seats: String(seats) })), ['1 miejsce', '3 miejsca', '5 miejsc']);
    i18n.global.locale.value = 'en';
});

test('Slovenian has a form for one, two, three and four, and the others', () => {
    assert.deepEqual([0, 1, 2, 3, 4, 5, 21, 101, 102].map((n) => pluralRules.sl(n, 4)), [3, 0, 1, 2, 2, 3, 3, 0, 1]);
    assert.deepEqual([1, 21, 22, 25].map((n) => pluralRules.hr(n, 3)), [0, 0, 1, 2], 'Croatian keeps its rule');
});

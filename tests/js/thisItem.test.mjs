// node --test tests/js/thisItem.test.mjs
//
// Pin (W-0598): "this". A detail page states the one item in front (kind, id, title). The drawer
// sends the kind and the id with a turn. A ballot, a ranking or a secret is never stated.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { THIS_KINDS, THIS_SLOT, cleanItem, clearItem, itemNow, putItem, wireItem } from '../../resources/js/lib/thisItem.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (file) => readFileSync(path.join(root, file), 'utf8');
const ID = '0b9d4c1e-5a3f-4e7b-9c2d-1f6a8e0b7c55';

test('the seven kinds are the same in the browser, in the drawer and on the node', () => {
    assert.deepEqual(THIS_KINDS, ['election', 'race', 'bill', 'petition', 'case', 'organization', 'place']);
    const php = read('app/Services/Assistant/ThisItem.php').match(/public const KINDS = \[([^\]]+)\]/)[1];
    assert.deepEqual(php.split(',').map((s) => s.trim().replace(/'/g, '')), THIS_KINDS);
    const drawer = read('resources/js/composables/useAssistant.js').match(/const PAGE_KINDS = \[([^\]]+)\]/)[1];
    assert.deepEqual(drawer.split(',').map((s) => s.trim().replace(/'/g, '')), THIS_KINDS);
});

test('a page states a kind, an id and a title, and nothing else is kept', () => {
    assert.deepEqual(cleanItem({ kind: 'bill', id: ID.toUpperCase(), title: '  Clean \n Water   Act ', sponsor: 'x', text: 'long' }), { kind: 'bill', id: ID, title: 'Clean Water Act' });
    assert.deepEqual(cleanItem({ kind: 'place', id: ID }), { kind: 'place', id: ID, title: null });
    assert.equal(cleanItem({ kind: 'bill', id: ID, title: 'x'.repeat(300) }).title.length, 120);
    assert.equal(cleanItem(null), null);
    assert.equal(cleanItem('bill'), null);
    assert.equal(cleanItem({ kind: 'task', id: ID }), null, 'a personal item is marked on its element, not stated here');
    assert.equal(cleanItem({ kind: 'bill', id: 'b1' }), null, 'the id is a record id');
    assert.equal(cleanItem({ kind: 'bill', id: ID + "' or 1=1" }), null);
});

test('a ballot, a ranking or a secret is never stated', () => {
    assert.equal(cleanItem({ kind: 'ballot', id: ID, title: 'My ballot' }), null);
    assert.equal(cleanItem({ kind: 'election', id: ID, title: 'General election', secret: true }), null);
    // A title that names a ballot or a secret is dropped. The item keeps its kind and id only.
    assert.deepEqual(cleanItem({ kind: 'election', id: ID, title: 'My ranking: 1 Ann, 2 Bo' }), { kind: 'election', id: ID, title: null });
    assert.deepEqual(cleanItem({ kind: 'race', id: ID, title: 'Ballot for district 4' }), { kind: 'race', id: ID, title: null });
    // What goes to the node is the kind and the id. A ranking given by mistake does not travel.
    assert.deepEqual(wireItem({ kind: 'race', id: ID, title: 'District 4', ranking: [3, 1, 2], choices: ['a'] }), { kind: 'race', id: ID });
    assert.equal(wireItem({ kind: 'race', id: ID, secret: true }), null);
});

test('the stated item is kept while its page is open and cleared when the page closes', () => {
    const holder = {};
    assert.equal(itemNow(holder), null);
    assert.deepEqual(putItem({ kind: 'petition', id: ID, title: 'Open the old bridge' }, holder), { kind: 'petition', id: ID, title: 'Open the old bridge' });
    assert.deepEqual(itemNow(holder), { kind: 'petition', id: ID, title: 'Open the old bridge' });
    // A page that closes clears only its own item. The page that opened after it keeps what it stated.
    clearItem({ kind: 'bill', id: ID }, holder);
    assert.equal(itemNow(holder).kind, 'petition');
    clearItem({ kind: 'petition', id: ID }, holder);
    assert.equal(itemNow(holder), null);
    // Stating nothing clears the item. A value put in the slot by other code is checked again when read.
    putItem({ kind: 'case', id: ID }, holder);
    putItem(null, holder);
    assert.equal(holder[THIS_SLOT], null);
    holder[THIS_SLOT] = { kind: 'ballot', id: ID };
    assert.equal(itemNow(holder), null);
});

test('the drawer sends the stated item when the person touched no marked item', () => {
    const drawer = read('resources/js/composables/useAssistant.js');
    assert.match(drawer, /item: itemNow\(\) \|\| pageItemNow\(\)/, 'a touched item wins, then the item the page stated');
    assert.match(drawer, /window\.__cgaThisItem/);
    assert.equal(THIS_SLOT, '__cgaThisItem');
    // The drawer sends the kind and the id only.
    assert.match(drawer, /\? \{ kind: v\.kind, id: v\.id \} : null;\n\}\n\/\* For a page/);
});

test('the detail pages of the seven kinds state their item, and the item feeds the Continue record', () => {
    const pages = {
        'Elections/ElectionDetail.vue': 'election', 'Elections/Results.vue': 'race', 'Legislature/BillDetail.vue': 'bill',
        'Civic/PetitionDetail.vue': 'petition', 'Judiciary/CaseDetail.vue': 'case', 'Organizations/OrgDetail.vue': 'organization',
        'Organizations/CgcDetail.vue': 'organization', 'Jurisdictions/Home.vue': 'place',
    };
    for (const [file, kind] of Object.entries(pages)) {
        const source = read('resources/js/Pages/' + file);
        assert.match(source, /import ThisItemInFront from '@\/Components\/Assistant\/ThisItemInFront\.vue';/, file);
        assert.ok(source.includes(`<ThisItemInFront `) && source.includes(`item-kind="${kind}" :item-id="`), `${file} states a ${kind}`);
    }
    assert.deepEqual([...new Set(Object.values(pages))].sort(), [...THIS_KINDS].sort(), 'every kind has a page');
    // A ballot page states nothing.
    for (const file of ['Elections/RankedBallot.vue', 'Elections/OpenBallot.vue']) {
        assert.ok(!/ThisItemInFront|useThisItem/.test(read('resources/js/Pages/' + file)), file);
    }
    // The mark shows nothing. It hands the kind, the id and the title to the composable.
    const mark = read('resources/js/Components/Assistant/ThisItemInFront.vue');
    assert.match(mark, /useThisItem\(\(\) => \(props\.itemId \? \{ kind: props\.itemKind, id: props\.itemId, title: props\.itemTitle \} : null\)\);/);
    assert.match(mark, /<template>\s*<slot \/>\s*<\/template>/);
    const composable = read('resources/js/composables/useThisItem.js');
    assert.match(composable, /const \{ setItem \} = useContinue\(\);/);
    assert.match(composable, /stated = putItem\(value\);\s+setItem\(stated\);/);
    assert.match(composable, /clearItem\(stated\);/);
});

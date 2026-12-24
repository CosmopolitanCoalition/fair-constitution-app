// Wave O, lane sites: the pages and cards of W-1107 (search services), W-1106 (Discord roles),
// W-1050 (toolkit requests) and W-0667 (home cut-over list). Plain rules run here with no browser;
// the pages are read as text for the words they use and the parts they are built from.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { cutoverNext, cutoverSummary, mayMove, orderHolds } from '../../resources/js/lib/homeCutover.js';
import { TOOLKIT_CHUNK, TOOLKIT_COLUMNS, TOOLKIT_STATES, addResult, chunks, columnsReady, guessColumns, parseCsv } from '../../resources/js/lib/toolkitRequests.js';
import { BLOCK_KINDS } from '../../resources/js/Components/Sites/blockKinds.js';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const words = JSON.parse(read('resources/js/i18n/locales/en/c_zo_sites.json'));
const personal = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const PAGES = [
    'resources/js/Components/Sites/SearchServicesCard.vue',
    'resources/js/Components/Organizations/DiscordRoles.vue',
    'resources/js/Components/Sites/ToolkitRequestsCard.vue',
    'resources/js/Components/Sites/ToolkitPrintCard.vue',
    'resources/js/Pages/Personal/Toolkits.vue',
    'resources/js/Pages/Personal/HomeCutover.vue',
];

test('every word a page of the lane uses is in the English catalogue', () => {
    for (const p of [...PAGES, 'resources/js/Components/Sites/BlockForm.vue']) {
        const src = read(p);
        const plain = [...src.matchAll(/c_zo_sites\.([a-z0-9_]+)(?=['"`])/g)].map((m) => m[1]);
        assert.ok(p.endsWith('BlockForm.vue') || plain.length > 0, p);
        for (const k of plain) assert.ok(typeof words[k] === 'string' && words[k] !== '', `${p}: c_zo_sites.${k}`);
        // A key made from a value: c_zo_sites.tk_state_${s} needs one word for each value.
        for (const m of src.matchAll(/c_zo_sites\.([a-z0-9_]+_)\$\{/g)) {
            assert.ok(Object.keys(words).some((k) => k.startsWith(m[1])), `${p}: c_zo_sites.${m[1]}*`);
        }
    }
    for (const s of TOOLKIT_STATES) { assert.ok(words[`tk_state_${s}`], s); assert.ok(words[`tk_to_${s}`], s); }
    for (const c of TOOLKIT_COLUMNS) assert.ok(words[`tk_c_${c}`], c);
    for (const k of ['none', 'open', 'done']) assert.ok(words[`hc_sum_${k}`], k);
    for (const k of ['waiting', 'seen', 'moved']) assert.ok(words[`hc_state_${k}`], k);
    for (const k of ['answer', 'command', 'owner']) assert.ok(words[`hc_how_${k}`], k);
    assert.ok(personal.sit_kind_toolkitmap && personal.sit5_type_place && personal.oac_use_roles);
});

test('the pages use the shared parts and no field hides what a person types', () => {
    for (const p of PAGES) {
        const src = read(p);
        assert.ok(!/type=["']password["']/.test(src), `${p}: a key field is never type=password`);
        assert.ok(src.includes("@/Components/Ui/Btn.vue"), `${p}: Ui/Btn`);
        assert.ok(src.includes("@/Components/Ui/Field.vue"), `${p}: Ui/Field`);
        assert.ok(!/:global\([^)]*\)\s+\./.test(src), `${p}: no :global(x) .y in a scoped style`);
        assert.ok(!/<button\b/.test(src), `${p}: a button is a Btn`);
    }
    assert.ok(read('resources/js/Pages/Personal/HomeCutover.vue').includes('@/Components/Ui/DataTable.vue'));
    assert.ok(read('resources/js/Components/Sites/ToolkitRequestsCard.vue').includes('@/Components/Ui/DataTable.vue'));
});

test('the cut-over page has a rule in the space map and a place in the page list', () => {
    assert.ok(read('resources/js/lib/spaces.js').includes("['/household/cutover', 'household'],"));
    assert.ok(read('resources/js/registry/surfaces.js').includes("href: '/household/cutover'"));
    assert.ok(read('routes/web.php').includes("->name('household.cutover')"));
});

test('a device is moved only after it was seen working', () => {
    assert.equal(cutoverNext({ seen_on: null, moved_on: null }), 'see');
    assert.equal(cutoverNext({ seen_on: '2027-02-08', moved_on: null }), 'move');
    assert.equal(cutoverNext({ seen_on: '2027-02-08', moved_on: '2027-02-09' }), 'done');
    assert.equal(cutoverNext(null), 'see');
    assert.equal(mayMove({ seen_on: null }, '2027-02-09'), false);
    assert.equal(mayMove({ seen_on: '2027-02-08' }, '2027-02-07'), false);
    assert.equal(mayMove({ seen_on: '2027-02-08' }, '2027-02-08'), true);
    assert.equal(mayMove({ seen_on: '2027-02-08' }, 'soon'), false);
    assert.equal(orderHolds([{ seen_on: '2027-02-08', moved_on: '2027-02-09' }, { seen_on: null, moved_on: null }]), true);
    assert.equal(orderHolds([{ seen_on: '2027-02-08', moved_on: '2027-02-07' }]), false);
    assert.equal(orderHolds([{ seen_on: null, moved_on: '2027-02-07' }]), false);
    assert.equal(cutoverSummary({ all: 0, seen: 0, moved: 0 }), 'none');
    assert.equal(cutoverSummary({ all: 3, seen: 2, moved: 1 }), 'open');
    assert.equal(cutoverSummary({ all: 3, seen: 3, moved: 3 }), 'done');
    // The server holds the same rule.
    const php = read('app/Services/HomeCutover/HomeCutover.php');
    assert.ok(php.includes('if ($d->seen_on === null) {') && php.includes('if ($day < $seen) {'));
});

test('a file of old toolkit requests is read, matched and cut into chunks', () => {
    const csv = '\uFEFFFull Name,Ship To,Country,Status,Date\r\n"Old, Ada","2 Old Road\nFlat 3",Poland,Shipped,2024-03-05\r\n\r\nBen Old,"He said ""hi""",Kenya,pending,\n';
    const { headings, rows, cut } = parseCsv(csv);
    assert.deepEqual(headings, ['Full Name', 'Ship To', 'Country', 'Status', 'Date']);
    assert.equal(rows.length, 2);
    assert.equal(cut, false);
    assert.deepEqual(rows[0], { 'Full Name': 'Old, Ada', 'Ship To': '2 Old Road\nFlat 3', Country: 'Poland', Status: 'Shipped', Date: '2024-03-05' });
    assert.equal(rows[1]['Ship To'], 'He said "hi"');
    assert.equal(rows[1].Date, '');
    assert.deepEqual(parseCsv(''), { headings: [], rows: [], cut: false });
    assert.equal(parseCsv('a,b\n1,2\n3,4\n5,6', 2).rows.length, 2);
    assert.equal(parseCsv('a,b\n1,2\n3,4\n5,6', 2).cut, true);
    assert.deepEqual(parseCsv('x,x\n1,2').headings, ['x', 'x (2)']);

    const match = guessColumns(headings);
    assert.deepEqual([match.name, match.address, match.place, match.state, match.asked_on], ['Full Name', 'Ship To', 'Country', 'Status', 'Date']);
    assert.equal(columnsReady(match), true);
    assert.equal(columnsReady({ name: 'Full Name', place: '' }), false);
    assert.equal(columnsReady({ place: 'Country' }), false);

    const many = Array.from({ length: TOOLKIT_CHUNK * 2 + 1 }, (_, i) => ({ n: i }));
    assert.deepEqual(chunks(many).map((c) => c.length), [TOOLKIT_CHUNK, TOOLKIT_CHUNK, 1]);
    assert.deepEqual(chunks([]), []);
    assert.deepEqual(addResult(addResult(null, { added: 3, same: 1 }), { added: 2, no_place: 1 }), { added: 5, same: 1, empty: 0, no_place: 1, state_unknown: 0 });
});

test('the lists of the toolkit card are the lists of the server', () => {
    const php = read('app/Services/Sites/SiteToolkits.php');
    assert.ok(php.includes(`public const STATES = [${TOOLKIT_STATES.map((s) => `'${s}'`).join(', ')}];`));
    assert.ok(php.includes(`public const COLUMNS = [${TOOLKIT_COLUMNS.map((s) => `'${s}'`).join(', ')}];`));
    assert.ok(php.includes(`public const IMPORT_CHUNK = ${TOOLKIT_CHUNK};`));
    assert.ok('toolkitmap' in BLOCK_KINDS);
    assert.ok(read('app/Services/Sites/SiteBlocks.php').includes("'toolkitmap' =>"));
    assert.ok(read('resources/js/Components/Sites/BlockForm.vue').includes("block.kind === 'toolkitmap'"));
    // The public block prints counts by place: no answer of a person and no tracking code is given to it.
    const block = read('app/Services/Sites/Blocks/ToolkitMapBlock.php');
    assert.ok(!block.includes('details') && !block.includes('tracking'));
    const view = read('resources/views/sites/blocks/toolkitmap.blade.php');
    assert.ok(!view.includes('{!!') && !view.includes('style="'));
});

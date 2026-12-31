// node --experimental-vm-modules --test tests/js/textFormats.test.mjs
//
// Money, lists and names of persons follow the language of the reader (row W-1110). English keeps the
// text it had. The rules of the other languages come from Intl. No page joins a list or puts a currency
// beside a number by hand. DB-free.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { registerViteAlias } from './lib/viteAlias.mjs';
import { FAMILY_FIRST, formatList, formatMoneyText, formatNumberText, joinPersonName, listJoint, personInitials } from '../../resources/js/lib/textFormats.js';
import { build, joints, languages } from '../../scripts/i18n/list_patterns.mjs';

registerViteAlias();
const { i18n } = await import('../../resources/js/i18n/index.js');
const { andText, listText, orText } = await import('../../resources/js/lib/listText.js');
const { formatAmount, formatCodeMoney, formatCount, formatMoney, formatQuantity } = await import('../../resources/js/lib/money.js');
const { compactText, fixedText, percentText } = await import('../../resources/js/lib/numberText.js');
const { sizeIn } = await import('../../resources/js/lib/fileSize.js');

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const kept = new Map();
const read = (p) => kept.get(p) ?? kept.set(p, readFileSync(path.join(root, p), 'utf8').replace(/\r\n/g, '\n')).get(p);
const plain = (s) => s.replace(/[\u00a0\u202f]/g, ' ').replace(/[\u200e\u200f]/g, '');
const inLanguage = (code, run) => {
    const before = i18n.global.locale.value;
    i18n.global.locale.value = code;
    try { return run(); } finally { i18n.global.locale.value = before; }
};

test('a list takes the marks and the words of the language', () => {
    const abc = ['A', 'B', 'C'];
    assert.equal(formatList(abc, 'en'), 'A, B, C');
    assert.equal(formatList(abc, 'en', 'and'), 'A, B, and C');
    assert.equal(formatList(abc, 'en', 'or'), 'A, B, or C');
    assert.equal(formatList(abc, 'de', 'and'), 'A, B und C');
    assert.equal(formatList(abc, 'ja'), 'A、B、C');
    assert.equal(formatList(abc, 'zh-Hans', 'and'), 'A、B和C');
    assert.equal(formatList(abc, 'ar', 'and'), 'A وB وC');
    assert.equal(formatList(['Ana', 'Inés'], 'es', 'and'), 'Ana e Inés');
    assert.equal(formatList(abc, 'mn'), 'A, B, C');
    assert.equal(formatList([], 'de'), '');
    assert.equal(formatList([null, 'A', '', undefined], 'de'), 'A');
    // A list of links takes the same marks, one before each part.
    for (const loc of ['en', 'de', 'ja', 'ar', 'mn']) for (const n of [1, 2, 3, 5]) {
        const parts = Array.from({ length: n }, (_, i) => `x${i}`);
        assert.equal(parts.map((p, i) => listJoint(i, n, loc) + p).join(''), formatList(parts, loc), `${loc} ${n}`);
    }
    assert.equal(formatList([0, 5], 'en'), '0, 5');
    assert.equal(inLanguage('de', () => listText(abc)), 'A, B und C');
    assert.equal(inLanguage('en', () => andText(['A', 'B']) + ' / ' + orText(['A', 'B'])), 'A and B / A or B');
});

test('every language of the app gives a list with each part once, and the list of the server is current', () => {
    assert.equal(languages().length, 76);
    for (const code of languages()) for (const kind of ['list', 'and', 'or']) {
        const text = formatList(['Q1', 'Q2', 'Q3', 'Q4'], code, kind);
        for (const part of ['Q1', 'Q2', 'Q3', 'Q4']) assert.equal(text.split(part).length, 2, `${code} ${kind}: ${text}`);
        const j = joints(code, kind);
        if (j && code !== 'he') assert.equal(text, `Q1${j[1]}Q2${j[2]}Q3${j[3]}Q4`, code);
    }
    assert.equal(read('config/list_patterns.php'), build(), 'run node scripts/i18n/list_patterns.mjs');
});

test('money keeps every digit and stands as the language writes it', () => {
    const c = { symbol: '$', precision: 2 };
    assert.equal(formatMoneyText('1234567.500000', c, 'en'), '$1,234,567.50');
    assert.equal(formatMoneyText('-45.000000', c, 'en'), '-$45.00');
    assert.equal(formatMoneyText('45.123456', c, 'en'), '$45.123456');
    assert.equal(formatMoneyText('900719925474099312.123456', c, 'en'), '$900,719,925,474,099,312.123456');
    assert.equal(formatMoneyText(null, c, 'en'), '$—');
    assert.equal(formatMoneyText('odd', c, 'en'), '$odd');
    assert.equal(plain(formatMoneyText('1234567.5', c, 'de')), '1.234.567,50 $');
    assert.equal(plain(formatMoneyText('-1234567.5', c, 'pl')), '-1 234 567,50 $');
    assert.equal(plain(formatMoneyText('1234.5', c, 'ja')), '$1,234.50');
    assert.equal(formatMoneyText('1200', { symbol: 'ç', precision: 0 }, 'zh-Hans'), 'ç1,200');
    assert.equal(plain(formatMoneyText('1234.5', c, 'fa')), '$۱٬۲۳۴٫۵۰');
    assert.equal(formatMoneyText('12.5', { code: 'usd' }, 'en'), '12.50 USD');
    assert.equal(plain(formatMoneyText('12.5', { code: 'USD' }, 'de')), '12,50 USD');
    assert.equal(plain(formatMoneyText('12.5', { code: 'USD' }, 'ja')), 'USD 12.50');
    assert.equal(formatMoneyText('12.5', null, 'en'), '12.50');
    for (const code of languages()) {
        const text = formatMoneyText('1234.5', { code: 'EUR' }, code);
        assert.equal(text.split('EUR').length, 2, `${code}: ${text}`);
        assert.ok(text.includes(formatNumberText('1234.5', code, 2)), `${code}: ${text}`);
    }
});

test('the money, count, share and size helpers read the language of the page', () => {
    assert.equal(formatMoney('1234.000000', { symbol: 'ç', precision: 2 }), 'ç1,234.00');
    assert.equal(formatQuantity('1.000000') + formatCount(1234), '11,234');
    assert.equal(formatCodeMoney('12.50', 'USD') + ' ' + formatCodeMoney('1200', 'JPY'), '12.50 USD 1,200 JPY');
    assert.equal(percentText(12.5) + ' ' + percentText('5.00') + ' ' + percentText(7.25, 1), '12.5% 5.00% 7.3%');
    assert.equal(compactText(2_450_000, 1) + ' ' + fixedText(1.005, 1), '2.5M 1.0');
    inLanguage('de', () => {
        assert.equal(formatAmount('1234.50'), '1.234,50');
        assert.equal(formatCount('1234567'), '1.234.567');
        assert.equal(plain(percentText(12.5)), '12,5 %');
        assert.equal(fixedText(3.14159, 2), '3,14');
    });
    assert.equal(sizeIn('1.4', 'GB'), '1.4 GB');
});

test('a name keeps the order of its language and an initial is a whole letter', () => {
    const lee = { given: 'Anna', family: 'Kovács' };
    assert.equal(joinPersonName(lee, 'en'), 'Anna Kovács');
    assert.equal(joinPersonName(lee, 'hu'), 'Kovács Anna');
    assert.equal(joinPersonName({ given: '太郎', family: '山田' }, 'en'), '山田太郎');
    assert.equal(joinPersonName({ given: 'Bo' }, 'hu'), 'Bo');
    assert.equal(personInitials('Łucja żak', 'pl'), 'ŁŻ');
    assert.equal(personInitials('irmak işık', 'tr'), 'İİ');
    assert.equal(personInitials('किरण शर्मा', 'hi'), 'किश');
    assert.equal(personInitials('', 'en'), '');
    const php = read('app/Support/PersonName.php').match(/FAMILY_FIRST = \[([^\]]+)\]/)[1].replace(/['\s]/g, '').split(',');
    assert.deepEqual(php, FAMILY_FIRST, 'the server and the page know the same languages');
});

/* No list, currency or initials by hand. Each exception says why the text is not for a reader. */
const files = (dir) => readdirSync(path.join(root, dir), { withFileTypes: true })
    .flatMap((e) => (e.isDirectory() ? files(`${dir}/${e.name}`) : /\.(vue|js)$/.test(e.name) ? [`${dir}/${e.name}`] : []));
const BY_HAND = {
    'resources/js/lib/liveStream.js': 'the codec list of a video type, read by the browser',
    'resources/js/flows/condition.js': 'a fault for the writer of a flow file',
    'resources/js/flows/definition.js': 'a fault for the writer of a flow file',
    'resources/js/flows/offers.js': 'a fault for the writer of a flow file',
    'resources/js/lib/pageVoice.js': 'a selector of the page',
    'resources/js/lib/textFormats.js': 'the owner',
    'resources/js/lib/workList.js': 'the text of a field, read back at the comma',
    'resources/js/Pages/Flows/screens/BoxMeshDigits.vue': 'digits said one by one: the comma is a pause',
    'resources/js/Pages/Node/Parity.vue': 'a sort value',
    'resources/js/Pages/Personal/Connections.vue': 'the text of a field, read back at the comma',
    'resources/js/Pages/Personal/Machines.vue': 'the text of a field, read back at the comma',
    'resources/js/Pages/Personal/OutsidePosts.vue': 'the text of a field, read back at the comma',
    'resources/js/Pages/Personal/RoutineEditor.vue': 'the text of a field, read back at the comma',
};
test('no page joins a list by hand', () => {
    const hits = files('resources/js').filter((f) => !f.includes('/i18n/') && !f.includes('/Pages/Dev/') && /\.join\((['"])(, | and | or )\1\)/.test(read(f)));
    assert.deepEqual(hits.filter((f) => !BY_HAND[f]), [], 'use listText(), andText() or orText() of lib/listText.js');
    assert.deepEqual(Object.keys(BY_HAND).filter((f) => !hits.includes(f)), [], 'an exception that is not needed leaves the list');
});

test('no page writes a currency or a percent sign beside a number by hand', () => {
    const hits = files('resources/js').filter((f) => !f.includes('/i18n/') && !f.includes('/Pages/Dev/')).flatMap((f) => {
        const template = f.endsWith('.vue') ? read(f).split('<template>').slice(1).join('<template>') : '';
        return [
            ...(/\{\{[^}]*\}\}%/.test(template) ? [`${f}: percentText()`] : []),
            ...(/currency \}\}\{\{|\}\} \{\{ (\w+\.)?currency \}\}|[$€£¥]\s*\{\{/.test(template) ? [`${f}: formatMoney() or formatCodeMoney()`] : []),
            ...(/\} \$\{(\w+\.)?currency\}/.test(read(f)) ? [`${f}: formatCodeMoney()`] : []),
        ];
    });
    assert.deepEqual(hits, []);
});

test('no page makes initials by hand', () => {
    // The two map pages shorten the name of a place to letters on the map. That is no person.
    const hits = files('resources/js').filter((f) => !/\/(TypeB)?Districts\.vue$/.test(f) && /split\(\/\\s\+\/u?\)[^;]*(\[0\]|charAt\(0\))[^;]*toUpperCase/.test(read(f)));
    assert.deepEqual(hits, [], 'use initialsOf() of lib/spaces.js');
});

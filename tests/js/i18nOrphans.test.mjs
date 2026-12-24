// node --experimental-vm-modules --test tests/js/i18nOrphans.test.mjs
//
// A translation exists only for an English text that exists. scripts/i18n/drop_orphans.mjs deletes
// the others from the catalogues, the records and the source marks of every language. DB-free.
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { catalogues, languages, markOf, orphans, strayRecords, takeOut } from '../../scripts/i18n/drop_orphans.mjs';
import { readTest } from '../../scripts/i18n/page_keys.mjs';

test('no language keeps a translation whose English text is gone', () => {
    assert.equal(languages().length, 75);
    assert.ok(catalogues('es').length > 130);
    assert.deepEqual(orphans().map((o) => `${o.code} ${o.row.ns}: ${o.keys.slice(0, 5).join(', ')}`), [], 'run node scripts/i18n/drop_orphans.mjs');
    assert.deepEqual(strayRecords().map((o) => `${o.code} ${o.row.ns}: ${o.records.length} records, ${o.marks.length} marks`), [], 'run node scripts/i18n/drop_orphans.mjs');
});

test('a key leaves its catalogue, its record and its source mark, and nothing else changes', () => {
    const dir = mkdtempSync(path.join(os.tmpdir(), 'i18n-orphans-'));
    const file = (name, text) => { const p = path.join(dir, name); writeFileSync(p, text); return p; };
    const row = {
        file: file('c.json', JSON.stringify({ 'a.x': 'A', 'b.y': 'B' }, null, 2) + '\n'),
        meta: file('m.json', JSON.stringify({ 'a.x': { status: 'machine' }, 'b.y': { status: 'reviewed' } }, null, 2) + '\n'),
        marks: file('s.txt', `${markOf('a.x')}111222\n${markOf('b.y')}333444\n`),
    };
    takeOut(row, ['a.x']);
    assert.deepEqual(JSON.parse(readFileSync(row.file, 'utf8')), { 'b.y': 'B' });
    assert.deepEqual(JSON.parse(readFileSync(row.meta, 'utf8')), { 'b.y': { status: 'reviewed' } });
    assert.equal(readFileSync(row.marks, 'utf8'), `${markOf('b.y')}333444\n`);
    const nested = { ...row, file: file('r.json', JSON.stringify({ app: { name: 'N', old: 'O' }, gone: { one: '1' } }, null, 4) + '\n') };
    takeOut(nested, ['app.old', 'gone.one']);
    assert.equal(readFileSync(nested.file, 'utf8'), JSON.stringify({ app: { name: 'N' } }, null, 4) + '\n', 'the root dictionary keeps its layout');
    rmSync(dir, { recursive: true, force: true });
});

test('a key that code reads is told from a key that no code reads', () => {
    const isRead = readTest();
    assert.equal(isRead('c_civic.private_room.no_messages_yet'), true, 'a call of a page');
    assert.equal(isRead('c_host.not_in_play'), true, 'a call through a helper');
    assert.equal(isRead('c_host.zz_no_page_asks_for_this'), false, 'the helper of the namespace does not read every key');
});

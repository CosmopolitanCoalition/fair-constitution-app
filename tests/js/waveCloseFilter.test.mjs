/*
 * Work row W-1084: the wave-close test set is one file the desk reads at every close
 * (scripts/test/wave_close_filter.txt). This test fails when the file is gone, when it holds
 * more than one filter line, or when one of the words that every close runs is removed.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const REQUIRED = ['Tests.Constitutional', 'Ballot', 'Secrecy', 'Election', 'Nav', 'AuditChain', 'FormRegistry', 'FormCoverage',
    'ElectionVersion', 'SchemaRules', 'Security', 'PhpCatalogue', 'ServerSentence', 'Flow', 'Tour', 'Practice'];

const lines = readFileSync(join(ROOT, 'scripts/test/wave_close_filter.txt'), 'utf8').split(/\r?\n/);
const filters = lines.map(l => l.trim()).filter(l => l !== '' && !l.startsWith('#'));

test('the wave-close file holds one filter line', () => {
    assert.equal(filters.length, 1);
    assert.doesNotThrow(() => new RegExp(filters[0]));
    assert.ok(!/\s/.test(filters[0]), 'the filter holds no space');
});

test('every required word is in the wave-close filter', () => {
    const words = filters[0].split('|');
    for (const word of REQUIRED) {
        assert.ok(words.includes(word), `${word} was removed from scripts/test/wave_close_filter.txt`);
    }
});

test('the file states the time of its last run', () => {
    assert.ok(lines.some(l => /^#\s*Last run:/.test(l)), 'a "# Last run:" line states the date and the minutes');
});

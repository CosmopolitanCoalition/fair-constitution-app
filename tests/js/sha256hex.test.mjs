// node --test tests/js/sha256hex.test.mjs
// The pure SHA-256 of the Learn drawer (resources/js/lib/sha256hex.js) gives the same hex as
// node:crypto, so the flow keys of the drawer match scripts/i18n/extract_flows.mjs.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import test from 'node:test';
import { sha256hex } from '../../resources/js/lib/sha256hex.js';

test('sha256hex matches node:crypto', () => {
    const texts = ['', 'a', 'abc', 'Employment agreement', 'é ü 中文 🙂', 'x'.repeat(55), 'y'.repeat(56), 'z'.repeat(64), 'w'.repeat(1000), 'lone \ud800 half'];
    for (const text of texts) {
        assert.equal(sha256hex(text), createHash('sha256').update(text, 'utf8').digest('hex'), JSON.stringify(text.slice(0, 20)));
    }
});

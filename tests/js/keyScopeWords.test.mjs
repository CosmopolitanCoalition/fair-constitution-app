import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

/* W-0532: the page "Apps and devices" names what a key may do. Every scope of ApiKeys has words, so no person reads a raw text key. */
test('every scope of a key has words on the page Apps and devices', () => {
    const block = readFileSync('app/Support/ApiKeys.php', 'utf8').match(/const SCOPES = \[([\s\S]*?)\];/)[1].replace(/\/\/.*$/gm, '');
    const scopes = [...block.matchAll(/'([a-z:]+)'/g)].map(m => m[1]);
    const words = JSON.parse(readFileSync('resources/js/i18n/locales/en/c_personal.json', 'utf8'));
    assert.ok(scopes.length >= 19);
    assert.deepEqual(scopes.filter(s => !words[`ifc_scope_${s.replace(':', '_')}`]), []);
});

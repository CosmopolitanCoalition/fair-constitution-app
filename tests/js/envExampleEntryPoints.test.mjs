// node --experimental-vm-modules --test tests/js/envExampleEntryPoints.test.mjs
//
// W-0771: every box setting that config/cga.php reads for the front door has a line in
// .env.example. CGA_FEDERATION_KNOWN_ENTRY_POINTS is there with an empty value and a comment
// line in plain words above it.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

test('the known entry points setting has an empty line and a plain comment in .env.example', () => {
    assert.match(read('config/cga.php'), /env\('CGA_FEDERATION_KNOWN_ENTRY_POINTS'/);
    const lines = read('.env.example').split(/\r?\n/);
    const at = lines.findIndex((l) => /^CGA_FEDERATION_KNOWN_ENTRY_POINTS=/.test(l));
    assert.ok(at > 0, 'the line is in .env.example');
    assert.equal(lines[at], 'CGA_FEDERATION_KNOWN_ENTRY_POINTS=', 'the value is empty');
    assert.equal(lines.filter((l) => /^#?\s*CGA_FEDERATION_KNOWN_ENTRY_POINTS=/.test(l)).length, 1, 'one line only');
    const comment = [];
    for (let i = at - 1; i >= 0 && lines[i].startsWith('#'); i--) comment.unshift(lines[i].replace(/^#\s?/, ''));
    assert.ok(comment.length > 0, 'a comment line is above it');
    const text = comment.join(' ');
    assert.doesNotMatch(text, /[—–]|federation|entry point|config|env/i, 'plain words: ' + text);
});

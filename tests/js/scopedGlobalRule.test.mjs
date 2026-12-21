/* A scoped style rule of a Vue file: the global part holds the whole selector.
 *
 * Vue keeps only what is inside :global(...) and drops the selector after it. A rule written as
 *   :global([data-screen="tv"]) .transcript-captions { font-size: 2.2rem; max-height: 24rem; }
 * was built as
 *   [data-screen=tv] { font-size: 2.2rem; max-height: 24rem; }
 * and it set the text size of the whole page on a television (seen on a box display, 2026-12-20:
 * the room page had a root text size of 35 pixels, and the header was wider than the screen).
 * The right form is :global([data-screen="tv"] .transcript-captions).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(fileURLToPath(new URL('.', import.meta.url)), '..', '..', 'resources', 'js');
const BAD = /:global\([^)]*\)\s+[^{,\s]/;

function vueFiles(dir, out = []) {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const path = join(dir, entry.name);
        if (entry.isDirectory()) vueFiles(path, out);
        else if (entry.name.endsWith('.vue')) out.push(path);
    }
    return out;
}

test('the rule finds the fault and accepts the right form', () => {
    assert.equal(BAD.test(':global([data-screen="tv"]) .transcript-captions { font-size: 2.2rem; }'), true);
    assert.equal(BAD.test(':global([data-screen="tv"] .transcript-captions) { font-size: 2.2rem; }'), false);
    assert.equal(BAD.test(':global(.a), :global(.b) { color: red; }'), false);
});

test('no scoped rule puts a selector after its global part', () => {
    const faults = [];
    for (const file of vueFiles(root)) {
        const text = readFileSync(file, 'utf8');
        for (const block of text.matchAll(/<style[^>]*\bscoped\b[^>]*>([\s\S]*?)<\/style>/g)) {
            block[1].split('\n').forEach((line) => { if (BAD.test(line)) faults.push(file.slice(root.length + 1) + ': ' + line.trim().slice(0, 90)); });
        }
    }
    assert.deepEqual(faults, []);
});

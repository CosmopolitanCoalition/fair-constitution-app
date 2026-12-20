// Pin (W-0995): the JS test run decides how many files run at one time from the cores and the free
// memory of the machine, a file larger than the budget runs alone, no file is run a second time,
// and a failure names its file and its reason.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { budgetMb, countsOf, failuresOf, lanesFor, pick } from '../../scripts/test/run_js_tests.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');

test('the lanes come from the cores, one at least, and the setting wins', () => {
    assert.equal(lanesFor(12, 0), 11);
    assert.equal(lanesFor(1, 0), 1);
    assert.equal(lanesFor(4, 0), 3);
    assert.equal(lanesFor(12, 2), 2);
});

test('the budget is a share of the free memory and of what the running files hold', () => {
    assert.equal(budgetMb(3000, 0, 0.6), 1800);
    assert.equal(budgetMb(1000, 1000, 0.5), 1000);
    assert.equal(budgetMb(0, 0, 0.6), 0);
});

test('files start from both ends, inside the budget, and a file too large for it runs alone', () => {
    const queue = [{ file: 'long', mb: 500 }, { file: 'mid', mb: 300 }, { file: 'short', mb: 50 }];
    assert.equal(pick(queue, 0, 1800, 0, true), 0, 'the longest first');
    assert.equal(pick(queue, 500, 1800, 1, false), 2, 'then the shortest');
    assert.equal(pick(queue, 1400, 1800, 2, true), 2, 'the long one does not fit: the other end starts');
    assert.equal(pick([{ file: 'long', mb: 500 }, { file: 'mid', mb: 100 }, { file: 'short', mb: 400 }], 1450, 1800, 2, true), 1, 'neither end fits: the smallest that fits starts');
    assert.equal(pick(queue, 1780, 1800, 3, true), null, 'nothing fits: the start waits');
    assert.equal(pick(queue, 0, 100, 0, true), 0, 'nothing runs: the file starts alone, also above the budget');
    assert.equal(pick([{ file: 'huge', mb: 9000 }], 50, 100, 1, true), null, 'a file above the budget waits for the others to end');
    assert.equal(pick([], 0, 1800, 0, true), null);
});

test('the counts and the failed tests are read from the output of a file', () => {
    const out = '✔ a (1ms)\n✖ b (2ms)\nℹ tests 2\nℹ suites 0\nℹ pass 1\nℹ fail 1\nℹ cancelled 0\nℹ skipped 0\n\n✖ failing tests:\n\ntest at x.mjs:3:1\n✖ b (2ms)\n  AssertionError: 1 !== 2\n';
    assert.deepEqual(countsOf(out), { tests: 2, pass: 1, fail: 1, cancelled: 0, skipped: 0 });
    assert.match(failuresOf(out), /^✖ failing tests:[\s\S]*AssertionError: 1 !== 2$/);
    assert.deepEqual(countsOf('killed'), { tests: 0, pass: 0, fail: 0, cancelled: 0, skipped: 0 });
    assert.equal(failuresOf('killed'), 'killed');
});

test('npm test starts the runner, and the runner runs no file a second time', () => {
    assert.equal(JSON.parse(read('package.json')).scripts.test, 'node scripts/test/run_js_tests.mjs');
    const src = read('scripts/test/run_js_tests.mjs');
    assert.equal(src.match(/runFile\(next\.file/g).length, 1, 'one start per file');
    assert.doesNotMatch(src, /retry|again\(/i);
    assert.match(src, /os\.availableParallelism\(\)/);
    assert.match(src, /os\.freemem\(\)/);
    assert.match(src, /FreeVirtualMemory/, 'on Windows the free commit counts too');
});

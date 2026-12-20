#!/usr/bin/env node
/* The JS test run (npm test). W-0995.

   node scripts/test/run_js_tests.mjs [part of a file name ...]

   Before, one command ran every file of tests/js with as many files at one time as the machine has
   cores less one, with no regard for memory. A page-walk file needs 350 to 550 MB, so on a 16 GB PC
   with other work running the files took more memory than was free. Files were killed, and tests
   that wait a fixed time for a step failed.

   This runner starts each file in its own process and decides how many run at one time:
     lanes    the cores of the machine less one (one at least). JS_TEST_JOBS sets the number.
     memory   each file is charged its peak memory. The sum of the charges of the files that run stays
              inside a share of the memory that is free (JS_TEST_MEMORY_SHARE, default 0.6). The free
              memory is read again before each start, so the run follows the other work on the machine.
              A file that needs more than the share runs alone.
     charge   the peak of the file in the last run on this machine (kept in the temp folder). A file with
              no record is charged the largest peak on record, or JS_TEST_FILE_MB (default 512).
     order    by the time of the last run, from both ends at once: the longest files start first and
              the shortest fill the room beside them.
   No file is run a second time. A failure names its file and its reason: the failed tests, or the
   signal or exit code that ended the process, with its peak memory. JS_TEST_FILE_SECONDS ends a file
   that runs longer (default 0: no limit). */
import { execFile, spawn } from 'node:child_process';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const DIR = path.join(ROOT, 'tests', 'js');
const PROBE = pathToFileURL(path.join(ROOT, 'scripts', 'test', 'js_test_probe.mjs')).href;
const RECORD = path.join(os.tmpdir(), 'statecraft-js-test-costs.json');
const MB = 1024 * 1024;

const num = (name, fallback) => {
    const v = Number(process.env[name]);
    return Number.isFinite(v) && v > 0 ? v : fallback;
};

/** How many files may run at one time, from the cores of the machine. */
export function lanesFor(cores, override) {
    return Math.max(1, Math.floor(override > 0 ? override : cores - 1));
}

/** The memory the running files may be charged: a share of what is free plus what they hold already. */
export function budgetMb(freeMb, chargedMb, share) {
    return Math.max(0, (freeMb + chargedMb) * share);
}

/**
 * The next file to start, or null when none fits beside the files that run.
 * `queue` is sorted longest first. `heavyEnd` says which end to try first. Nothing running: the
 * first choice always starts, so a file larger than the budget runs alone.
 */
export function pick(queue, chargedMb, budget, running, heavyEnd) {
    if (queue.length === 0) return null;
    const ends = heavyEnd ? [0, queue.length - 1] : [queue.length - 1, 0];
    if (running === 0) return ends[0];
    for (const i of ends) {
        if (chargedMb + queue[i].mb <= budget) return i;
    }
    // Neither end fits. The smallest charge that fits may still start (the small files never stop).
    let best = null;
    queue.forEach((f, i) => {
        if (chargedMb + f.mb <= budget && (best === null || f.mb < queue[best].mb)) best = i;
    });
    return best;
}

/** The counts the test reporter prints at the end of a file. */
export function countsOf(output) {
    const n = (word) => Number(output.match(new RegExp('^ℹ ' + word + ' (\\d+)', 'm'))?.[1] ?? 0);
    return { tests: n('tests'), pass: n('pass'), fail: n('fail'), cancelled: n('cancelled'), skipped: n('skipped') };
}

/** The part of a file's output that names its failed tests. */
export function failuresOf(output) {
    const at = output.search(/^✖ failing tests:/m);
    return (at >= 0 ? output.slice(at) : output).trim();
}

/**
 * The free memory in MB. On Windows a process is refused memory when the commit limit is reached,
 * though physical memory is still free, so the free commit is read too (every few seconds, beside
 * the run; a read that fails leaves the physical figure alone).
 */
let commitFreeMb = Infinity;
function readCommit() {
    if (process.platform !== 'win32') return Promise.resolve();
    return new Promise((resolve) => {
        execFile('powershell', ['-NoProfile', '-NonInteractive', '-Command', '(Get-CimInstance Win32_OperatingSystem).FreeVirtualMemory'],
            { windowsHide: true, timeout: 20000 }, (err, stdout) => {
                const kb = Number(String(stdout).trim());
                commitFreeMb = !err && Number.isFinite(kb) && kb > 0 ? kb / 1024 : Infinity;
                resolve();
            });
    });
}
const freeMb = () => Math.min(os.freemem() / MB, commitFreeMb);

function readRecord() {
    try {
        const r = JSON.parse(readFileSync(RECORD, 'utf8'));
        return r && typeof r === 'object' ? r : {};
    } catch {
        return {};
    }
}

function runFile(file, limitSeconds) {
    return new Promise((resolve) => {
        const started = Date.now();
        const child = spawn(process.execPath, ['--experimental-vm-modules', '--disable-warning=ExperimentalWarning', '--test-reporter=spec', '--import', PROBE, path.join('tests', 'js', file)],
            { cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, FORCE_COLOR: '0', NO_COLOR: '1' } });
        let out = '';
        let late = false;
        child.stdout.on('data', (d) => { out += d; });
        child.stderr.on('data', (d) => { out += d; });
        const timer = limitSeconds > 0 ? setTimeout(() => { late = true; child.kill(); }, limitSeconds * 1000) : null;
        child.on('error', (e) => resolve({ file, ok: false, ms: Date.now() - started, mb: 0, out, reason: 'did not start: ' + e.message, counts: countsOf('') }));
        child.on('close', (code, signal) => {
            clearTimeout(timer);
            const probe = out.match(/^@@js-test-probe (\{.*\})$/m);
            const mb = probe ? JSON.parse(probe[1]).mb : 0;
            out = out.replace(/\n?^@@js-test-probe .*$\n?/m, '');
            let counts = countsOf(out);
            // A file of plain checks reports no count. It is one test, as it was under "node --test".
            if (counts.tests === 0) counts = { ...counts, tests: 1, pass: code === 0 && !signal ? 1 : 0, fail: code === 0 && !signal ? 0 : 1, whole: true };
            let reason = '';
            if (late) reason = `ended by the runner after ${limitSeconds} seconds (JS_TEST_FILE_SECONDS)`;
            else if (signal) reason = `the process was ended by signal ${signal}`;
            else if (code !== 0 && (counts.whole || counts.fail + counts.cancelled === 0)) reason = `the process ended with exit code ${code} before it reported its tests`;
            else if (code !== 0) reason = `${counts.fail + counts.cancelled} of ${counts.tests} tests failed`;
            resolve({ file, ok: code === 0 && !signal, ms: Date.now() - started, mb, out, reason, counts });
        });
    });
}

async function main() {
    const filters = process.argv.slice(2);
    const record = readRecord();
    const known = Object.values(record).map((r) => r.mb).filter((v) => v > 0);
    const unknownMb = known.length ? Math.max(...known) : num('JS_TEST_FILE_MB', 512);
    const files = readdirSync(DIR).filter((f) => f.endsWith('.mjs') && (filters.length === 0 || filters.some((x) => f.includes(x)))).sort();
    if (files.length === 0) {
        console.error('No test file matches.');
        process.exit(1);
    }
    const queue = files.map((file) => ({ file, mb: record[file]?.mb > 0 ? record[file].mb : unknownMb, ms: record[file]?.ms ?? Number.MAX_SAFE_INTEGER }))
        .sort((a, b) => b.ms - a.ms || b.mb - a.mb || a.file.localeCompare(b.file));

    const cores = os.availableParallelism();
    const lanes = lanesFor(cores, num('JS_TEST_JOBS', 0));
    const share = Math.min(1, num('JS_TEST_MEMORY_SHARE', 0.6));
    const limit = num('JS_TEST_FILE_SECONDS', 0);
    await readCommit();
    const commitTimer = setInterval(readCommit, 5000);
    console.log(`JS tests: ${files.length} files. ${lanes} at one time at most (${cores} cores${process.env.JS_TEST_JOBS ? ', JS_TEST_JOBS' : ''}). `
        + `Memory: ${Math.round(freeMb())} MB free of ${Math.round(os.totalmem() / MB)} MB, ${Math.round(share * 100)}% of the free memory is used. `
        + (known.length ? `Charges from the last run on this machine (${known.length} files).` : `No record of a run on this machine: each file is charged ${unknownMb} MB.`));

    const started = Date.now();
    const running = new Map();
    const done = [];
    let heavyEnd = true;
    let most = 0;
    let waitedForMemory = 0;

    await new Promise((finish) => {
        const fill = () => {
            while (running.size < lanes && queue.length > 0) {
                const charged = [...running.values()].reduce((a, f) => a + f.mb, 0);
                const i = pick(queue, charged, budgetMb(freeMb(), charged, share), running.size, heavyEnd);
                if (i === null) {
                    waitedForMemory += 1;
                    break;
                }
                const [next] = queue.splice(i, 1);
                heavyEnd = !heavyEnd;
                running.set(next.file, next);
                most = Math.max(most, running.size);
                runFile(next.file, limit).then((r) => {
                    running.delete(next.file);
                    done.push(r);
                    const secs = ((Date.now() - started) / 1000).toFixed(0);
                    const rate = done.length / (Date.now() - started);
                    const left = Math.round((files.length - done.length) / rate / 1000);
                    console.log(`[${String(done.length).padStart(3)}/${files.length}] ${r.ok ? 'ok  ' : 'FAIL'} ${(r.ms / 1000).toFixed(1).padStart(6)}s ${String(r.mb).padStart(4)} MB  ${r.file}`
                        + `  (${secs}s gone, about ${left}s left)` + (r.counts.whole ? '  one test: the file' : '') + (r.ok ? '' : `  ${r.reason}`));
                    fill();
                });
            }
            if (running.size === 0 && queue.length === 0) finish();
        };
        fill();
    });

    clearInterval(commitTimer);
    for (const r of done) {
        if (r.mb > 0 && r.ok) record[r.file] = { mb: r.mb, ms: r.ms };
    }
    try {
        writeFileSync(RECORD, JSON.stringify(record));
    } catch { /* no record: the next run charges each file the default */ }

    const total = done.reduce((a, r) => ({ tests: a.tests + r.counts.tests, pass: a.pass + r.counts.pass, fail: a.fail + r.counts.fail + r.counts.cancelled, skipped: a.skipped + r.counts.skipped }),
        { tests: 0, pass: 0, fail: 0, skipped: 0 });
    const failed = done.filter((r) => !r.ok).sort((a, b) => a.file.localeCompare(b.file));
    const top = (key) => [...done].sort((a, b) => b[key] - a[key]).slice(0, 5);
    console.log(`\nLongest: ${top('ms').map((r) => `${r.file} ${(r.ms / 1000).toFixed(1)}s`).join(', ')}`);
    console.log(`Most memory: ${top('mb').map((r) => `${r.file} ${r.mb} MB`).join(', ')}`);
    console.log(`At one time: ${most} files at most. A start waited for memory ${waitedForMemory} times.`);
    for (const r of failed) {
        console.log(`\n==== FAILED ${r.file}: ${r.reason} (peak ${r.mb || 'unknown'} MB, ${(r.ms / 1000).toFixed(1)}s)\n${failuresOf(r.out)}`);
    }
    console.log(`\nJS tests: ${total.tests} tests, ${total.pass} pass, ${total.fail} fail, ${total.skipped} skipped. `
        + `${done.length} files, ${failed.length} failed. ${((Date.now() - started) / 1000).toFixed(0)} seconds.`);
    process.exit(failed.length === 0 ? 0 : 1);
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    await main();
}

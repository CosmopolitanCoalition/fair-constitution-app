/* ============================================================================
   The notes for translators (resources/js/i18n/glossary/notes.json).

   A note says what an English text means. It is found by the key of the text or
   by its exact English, so a note without its text would be lost in silence.
   ============================================================================ */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const json = (p) => JSON.parse(readFileSync(path.join(root, p), 'utf8'));
const notes = json('resources/js/i18n/glossary/notes.json');

const flat = (o, at = '') => Object.entries(o).flatMap(([k, v]) => (v && typeof v === 'object'
    ? flat(v, `${at}${k}.`) : [[`${at}${k}`, v]]));
const page = (ns) => {
    const p = ns === '_root' ? 'resources/js/i18n/en.json' : `resources/js/i18n/locales/en/${ns}.json`;
    return existsSync(path.join(root, p)) ? new Map(flat(json(p))) : new Map();
};

test('each note of a key has its text', () => {
    const lost = Object.keys(notes.keys).filter((full) => {
        const [ns, key] = full.split(/:(.*)/s);
        return !page(ns).has(key);
    });
    assert.deepEqual(lost, [], 'the key is gone or renamed: move the note or delete it');
});

test('each note of a text has its text', () => {
    const all = new Set(Object.values(json('lang/en.json')).map((v) => v.trim()));
    for (const file of readdirSync(path.join(root, 'resources/js/i18n/locales/en'))) {
        for (const v of page(file.replace(/\.json$/, '')).values()) all.add(String(v).trim());
    }
    assert.deepEqual(Object.keys(notes.texts).filter((t) => !all.has(t)), [], 'the English changed: move the note or delete it');
});

test('a note is a sentence that a work line can hold', () => {
    for (const [name, group] of Object.entries(notes).filter(([n]) => n !== '_schema')) {
        for (const [key, note] of Object.entries(group)) {
            assert.ok(typeof note === 'string' && /^\S.*[.?)"]$/.test(note) && !/\n| ## /.test(note), `${name}: ${key}`);
        }
    }
});

test('the notes reach the translators: in the instructions and behind the text', () => {
    const out = mkdtempSync(path.join(os.tmpdir(), 'i18n-notes-'));
    try {
        const res = spawnSync('python3', [path.join(root, 'scripts/i18n/plan_run.py'), 'export', '--locale', 'de', '--force',
            '--namespace', 'c_civic_courts', '--out', out], { cwd: root, encoding: 'utf8', env: { ...process.env, PYTHONIOENCODING: 'utf-8' } });
        assert.equal(res.status, 0, res.stderr + res.stdout);
        const guide = readFileSync(path.join(out, 'instructions.md'), 'utf8');
        assert.match(guide, /## Meanings/);
        assert.match(guide, /- physical law: The law of the country/);
        assert.match(guide, /- Seat = \S+ \(One elected position/, 'a settled term is given with its meaning');
        const work = readdirSync(path.join(out, 'work')).map((f) => readFileSync(path.join(out, 'work', f), 'utf8')).join('\n');
        assert.ok(work.split('\n').some((l) => / Day to appear ## .*NOTE: On the summons of a juror/.test(l)), 'the note stands behind its text');
    } finally {
        rmSync(out, { recursive: true, force: true });
    }
});

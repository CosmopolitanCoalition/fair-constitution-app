// node --experimental-vm-modules --test tests/js/i18nRunTooling.test.mjs
//
// Wave R, lane run-tooling: the tooling of the mass translation run.
// NOT the run. Every test here uses the stub provider, a recording worker, or
// no provider at all. No test contacts a model and no test spends.
//
// What is pinned:
//   1. the per-language model table: it loads, it is sound, and the rule
//      ("the cheapest model that is a 99 percentile or above. And if none are
//      available, then the best one.") gives the stored choice
//   2. the dry-run report: right counts, the table's model, and it loads no
//      model SDK, no network module and writes no file
//   3. one command covers every catalogue: browser namespaces, lang/en.json
//      and the root dictionary en.json
//   4. resume: a worker continues where it stopped and keeps what is held;
//      the orchestrator runs again only the languages that are not done
//   5. the --yes-spend defect: nothing starts without the flag; with it each
//      worker receives it, with the model of its language; a failed worker
//      makes a failed run
//   6. the second pass: only the entries it would change, with a reason, and
//      no catalogue write before --apply
//   7. what a kill, a halt and a second start may cost: one chunk, never a
//      catalogue, never the same string paid twice, never two workers on one
//      language
//
// The tools are Python scripts. The tests spawn python3 and fail loudly when
// it is absent.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, existsSync, readdirSync, rmSync, statSync } from 'node:fs';
import { spawn, spawnSync } from 'node:child_process';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const dir = path.join(root, 'scripts/i18n');
const script = (name) => path.join(dir, name);
const table = JSON.parse(readFileSync(script('model_table.json'), 'utf8'));

function py(args, env = {}) {
    const res = spawnSync('python3', args, {
        cwd: root, encoding: 'utf8',
        env: { ...process.env, PYTHONIOENCODING: 'utf-8', CGA_TRANSLATE_TICK: '0.1', ...env },
    });
    assert.equal(res.error, undefined, `python3 did not start: ${res.error}`);
    return res;
}

const REGISTRY = [
    'export const LOCALES = [',
    '  { code: "en", name: "English", endonym: "English", dir: "ltr", script: "Latn", enabled: true, target: false },',
    '  { code: "es", name: "Spanish", endonym: "Espa\\u00f1ol", dir: "ltr", script: "Latn", enabled: true, target: true },',
    '  { code: "sw", name: "Swahili", endonym: "Kiswahili", dir: "ltr", script: "Latn", enabled: true, target: true },',
    '];',
].join('\n');

const UI = {
    auth: { 'auth.log_in': 'Log in', 'auth.welcome': 'Welcome back, {name}.', 'auth.done': 'Done', 'auth.cite': 'See Art. II §2 for the rule.' },
    civic: { 'civic.vote': 'Cast your ballot', 'civic.count': 'The count is open.', 'civic.close': 'Close' },
};
const LANG = { 'Enter a name.': 'Enter a name.', 'The :attribute field is required.': 'The :attribute field is required.' };
const ROOT_EN = { app: { name: 'Statecraft', skip: 'Skip to main content' }, nav: { home: 'Home', back: 'Back' } };
// ui 7 + lang 2 + root 4
const ENGLISH_ENTRIES = 13;

function fixture() {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-run-tooling-'));
    const i18n = path.join(tmp, 'resources/js/i18n');
    for (const p of ['locales/en', 'locales/es', 'meta', 'glossary']) mkdirSync(path.join(i18n, p), { recursive: true });
    mkdirSync(path.join(tmp, 'lang'), { recursive: true });
    writeFileSync(path.join(i18n, 'locales.generated.js'), REGISTRY);
    for (const [ns, body] of Object.entries(UI)) writeFileSync(path.join(i18n, `locales/en/${ns}.json`), JSON.stringify(body, null, 2));
    writeFileSync(path.join(tmp, 'lang/en.json'), JSON.stringify(LANG, null, 2));
    writeFileSync(path.join(i18n, 'en.json'), JSON.stringify(ROOT_EN, null, 4));
    // Spanish already holds two strings: one browser string and one root string.
    writeFileSync(path.join(i18n, 'locales/es/auth.json'), JSON.stringify({ 'auth.log_in': 'Iniciar sesión' }, null, 2));
    writeFileSync(path.join(i18n, 'es.json'), JSON.stringify({ nav: { home: 'Inicio' } }, null, 4));
    return tmp;
}

const json = (p) => JSON.parse(readFileSync(p, 'utf8'));
const at = (tmp, rel) => path.join(tmp, rel);

function treeHash(base) {
    const h = createHash('sha1');
    const walk = (d) => {
        for (const name of readdirSync(d).sort()) {
            const p = path.join(d, name);
            if (statSync(p).isDirectory()) walk(p);
            else h.update(path.relative(base, p)).update(readFileSync(p));
        }
    };
    walk(base);
    return h.digest('hex');
}

// A worker that translates nothing: it records what it was started with and
// ends with the code FAKE_EXIT names for its language.
function fakeWorker(tmp) {
    const file = path.join(tmp, 'fake_worker.py');
    writeFileSync(file, [
        'import json, os, sys',
        'argv = sys.argv[1:]',
        'locale = argv[argv.index("--locale") + 1]',
        'with open(os.environ["FAKE_RECORD"], "a", encoding="utf-8") as fh:',
        '    fh.write(json.dumps(argv) + "\\n")',
        'print("fake worker", locale)',
        'sys.exit(json.loads(os.environ.get("FAKE_EXIT", "{}")).get(locale, 0))',
    ].join('\n'));
    return file;
}
const recorded = (file) => (existsSync(file) ? readFileSync(file, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const argOf = (argv, flag) => argv[argv.indexOf(flag) + 1];

/* ── 1. the model table ─────────────────────────────────────────────────── */

test('the model table is sound and covers every target language of the registry', () => {
    const res = py([script('model_table.py'), '--check']);
    assert.equal(res.status, 0, res.stdout + res.stderr);
    const rows = Object.values(table.languages);
    assert.equal(rows.length, 75);
    for (const m of ['claude-haiku-5-5', 'claude-sonnet-5-6', 'claude-opus-5-6', 'claude-fable-5-2']) {
        assert.ok(table.models.some((x) => x.id === m), `model ${m} is in the table`);
    }
    assert.equal(table.rule.operator_words,
        'the cheapest model that is a 99 percentile or above. And if none are available, then the best one.');
    assert.equal(table.rule.threshold, 99);
});

test('a number in the table has a source link; a language without one says so', () => {
    for (const [code, row] of Object.entries(table.languages)) {
        if (row.published) {
            assert.equal(Object.keys(row.scores).length, 4, `${code}: one score per model`);
            assert.match(table.sources[row.source].url, /^https:\/\//, `${code}: the source has a link`);
            assert.ok(row.table_row, `${code}: the row of the source table is named`);
        } else {
            assert.deepEqual(row.scores, {}, `${code}: no number may be stored without a source`);
            assert.match(row.reason, /No published number/, `${code}: says there is no published number`);
            assert.equal(row.chosen, table.rule.best_model, `${code}: the rule gives the best model`);
        }
    }
});

test('the rule: cheapest at the threshold or above, else the best one', () => {
    const code = [
        'import json, sys',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import model_table as mt',
        't = mt.load()',
        'H, S, O, F = "claude-haiku-5-5", "claude-sonnet-5-6", "claude-opus-5-6", "claude-fable-5-2"',
        'out = {',
        ' "all_qualify": mt.choose({H: 99.0, S: 99.5, O: 99.6, F: 99.9}, t),',
        ' "exactly_threshold": mt.choose({H: 98.9, S: 99.0, O: 99.6, F: 99.9}, t),',
        ' "only_best": mt.choose({H: 90.0, S: 95.0, O: 98.9, F: 99.2}, t),',
        ' "none": mt.choose({H: 90.0, S: 95.0, O: 98.0, F: 98.9}, t),',
        ' "no_number": mt.choose({}, t),',
        ' "unknown_language": mt.chosen_for("xx-not-a-language", t),',
        ' "cheapest_first": mt.cheapest_first(t),',
        '}',
        'print(json.dumps(out))',
    ].join('\n');
    const res = py(['-c', code]);
    assert.equal(res.status, 0, res.stderr);
    const out = JSON.parse(res.stdout);
    assert.deepEqual(out.all_qualify, ['claude-haiku-5-5', 'threshold']);
    assert.deepEqual(out.exactly_threshold, ['claude-sonnet-5-6', 'threshold']);
    // Operator order 2026-12-24: Fable is out of use for now (rule.not_used). The way
    // back is pinned in i18nPlanRun.test.mjs.
    assert.deepEqual(out.only_best, ['claude-opus-5-6', 'best']);
    assert.deepEqual(out.none, ['claude-opus-5-6', 'best']);
    assert.deepEqual(out.no_number, ['claude-opus-5-6', 'no_number']);
    assert.equal(out.unknown_language, 'claude-opus-5-6');
    assert.deepEqual(out.cheapest_first, ['claude-haiku-5-5', 'claude-sonnet-5-6', 'claude-opus-5-6', 'claude-fable-5-2']);
    // The stored choices of the published rows, read against the stored scores.
    assert.equal(table.languages.es.chosen, 'claude-sonnet-5-6');
    assert.equal(table.languages.de.chosen, 'claude-opus-5-6');
    assert.equal(table.languages.sw.chosen, 'claude-opus-5-6');
});

test('the loader refuses a choice that differs from the rule, and a number without a source', () => {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-table-'));
    try {
        const wrongChoice = structuredClone(table);
        wrongChoice.languages.es.chosen = 'claude-haiku-5-5';
        writeFileSync(path.join(tmp, 'a.json'), JSON.stringify(wrongChoice));
        let res = py([script('model_table.py'), '--check', '--table', path.join(tmp, 'a.json')]);
        assert.equal(res.status, 1);
        assert.match(res.stdout, /es: stored choice .* differs from the rule/);

        const invented = structuredClone(table);
        invented.languages.af.scores = { 'claude-haiku-5-5': 99.9 };
        writeFileSync(path.join(tmp, 'b.json'), JSON.stringify(invented));
        res = py([script('model_table.py'), '--check', '--table', path.join(tmp, 'b.json')]);
        assert.equal(res.status, 1);
        assert.match(res.stdout, /af: scores are present but published is false/);

        const missing = structuredClone(table);
        delete missing.languages.zu;
        writeFileSync(path.join(tmp, 'c.json'), JSON.stringify(missing));
        res = py([script('model_table.py'), '--check', '--table', path.join(tmp, 'c.json')]);
        assert.equal(res.status, 1);
        assert.match(res.stdout, /zu: a target language of the registry has no row/);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

/* ── 2. the dry-run report ──────────────────────────────────────────────── */

test('the dry-run report counts every catalogue, names the table model, and spends nothing', () => {
    const tmp = fixture();
    try {
        const before = treeHash(tmp);
        // Run the report inside one interpreter, then list what it loaded.
        const code = [
            'import runpy, sys, json',
            `sys.argv = [${JSON.stringify(script('translate_plan.py'))}, "--json"]`,
            'try:',
            `    runpy.run_path(${JSON.stringify(script('translate_plan.py'))}, run_name="__main__")`,
            'except SystemExit as e:',
            '    assert not e.code, e.code',
            'bad = [m for m in ("anthropic", "socket", "ssl", "http.client", "urllib.request", "subprocess", "torch", "transformers") if m in sys.modules]',
            'print("LOADED " + json.dumps(bad), file=sys.stderr)',
        ].join('\n');
        const res = py(['-c', code], { CGA_I18N_ROOT: tmp, ANTHROPIC_API_KEY: '' });
        assert.equal(res.status, 0, res.stderr);
        assert.match(res.stderr, /LOADED \[\]/, 'the report loaded a model SDK or a network module');
        assert.equal(treeHash(tmp), before, 'the report wrote a file');
        assert.equal(existsSync(at(tmp, 'storage')), false, 'the report made a storage folder');

        const report = JSON.parse(res.stdout);
        assert.equal(report.spends, 'nothing');
        assert.equal(report.catalogues, 4, 'auth, civic, lang and the root dictionary');
        assert.equal(report.english_entries, ENGLISH_ENTRIES);
        const by = Object.fromEntries(report.languages.map((r) => [r.locale, r]));
        assert.equal(by.es.first_pass.entries, ENGLISH_ENTRIES - 2, 'Spanish holds two strings');
        assert.equal(by.es.second_pass.entries, 2);
        assert.equal(by.sw.first_pass.entries, ENGLISH_ENTRIES);
        assert.equal(by.sw.second_pass.entries, 0);
        assert.equal(by.es.model, table.languages.es.chosen);
        assert.equal(by.sw.model, table.languages.sw.chosen);
        for (const r of report.languages) {
            assert.ok(r.first_pass.input_tokens > 0 && r.first_pass.output_tokens > 0);
            assert.ok(r.first_pass.cost_usd.standard > 0 || r.first_pass.input_tokens < 5000);
            assert.ok(r.first_pass.cost_usd.batch <= r.first_pass.cost_usd.standard);
            assert.equal(r.first_pass.basis, 'assumptions');
        }
        assert.equal(report.totals.first_pass.entries, by.es.first_pass.entries + by.sw.first_pass.entries);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the report builds no provider and imports no network module', () => {
    const src = readFileSync(script('translate_plan.py'), 'utf8');
    assert.equal(/make_provider\s*\(/.test(src), false, 'translate_plan.py must never build a provider');
    assert.equal(/^\s*import\s+(anthropic|subprocess|socket|urllib)/m.test(src), false);
});

/* ── 3. one command covers every catalogue ──────────────────────────────── */

test('the run reads every English catalogue of the repository, the root dictionary included', () => {
    const code = [
        'import json, sys',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import translate_catalog as tc',
        'print(json.dumps(tc.run_namespaces()))',
    ].join('\n');
    const res = py(['-c', code]);
    assert.equal(res.status, 0, res.stderr);
    const names = JSON.parse(res.stdout);
    const ui = readdirSync(path.join(root, 'resources/js/i18n/locales/en')).filter((f) => f.endsWith('.json')).map((f) => f.slice(0, -5));
    for (const ns of ui) assert.ok(names.includes(ns), `browser namespace ${ns} is in the run`);
    assert.ok(names.includes('lang'), 'lang/en.json is in the run');
    assert.ok(names.includes('_root'), 'the root dictionary en.json is in the run');
    // Every row of the registry names an English file that exists.
    for (const row of json(script('run_catalogues.json')).catalogues) {
        assert.ok(existsSync(path.join(root, row.english)), `${row.english} exists`);
        assert.ok(names.includes(row.ns), `${row.ns} is in the run`);
    }
});

test('one orchestrator command translates every catalogue of every language (stub provider)', () => {
    const tmp = fixture();
    try {
        const res = py([script('translate_run.py'), '--locales', 'all', '--provider', 'stub'], { CGA_I18N_ROOT: tmp });
        assert.equal(res.status, 0, res.stdout + res.stderr);
        const run = json(at(tmp, 'storage/app/i18n-run/run.json'));
        assert.equal(run.status, 'done');
        assert.deepEqual(Object.keys(run.languages).sort(), ['es', 'sw']);
        for (const loc of ['es', 'sw']) {
            assert.equal(run.languages[loc].state, 'done');
            assert.equal(run.languages[loc].exit, 0);
            assert.equal(run.languages[loc].left, 0);
            assert.ok(existsSync(at(tmp, run.languages[loc].log)), 'the worker output is kept in a log file');
            for (const ns of ['auth', 'civic']) {
                assert.deepEqual(Object.keys(json(at(tmp, `resources/js/i18n/locales/${loc}/${ns}.json`))).sort(), Object.keys(UI[ns]).sort());
            }
            assert.deepEqual(Object.keys(json(at(tmp, `lang/${loc}.json`))).sort(), Object.keys(LANG).sort());
        }
        // The root dictionary keeps its nested shape and the English key order.
        const sw = json(at(tmp, 'resources/js/i18n/sw.json'));
        assert.deepEqual(sw, { app: { name: '[sw] Statecraft', skip: '[sw] Skip to main content' }, nav: { home: '[sw] Home', back: '[sw] Back' } });
        assert.deepEqual(Object.keys(sw), ['app', 'nav']);
        assert.match(readFileSync(at(tmp, 'resources/js/i18n/sw.json'), 'utf8'), /^\{\n {4}"app": \{\n {8}"name"/);
        const es = json(at(tmp, 'resources/js/i18n/es.json'));
        assert.equal(es.nav.home, 'Inicio', 'a held root string is kept');
        assert.equal(es.nav.back, '[es] Back');
        // Visible: per language and per catalogue, done and left.
        const status = py([script('translate_run.py'), '--status', '--verbose'], { CGA_I18N_ROOT: tmp });
        assert.match(status.stdout, /run\s+done/);
        assert.match(status.stdout, /estimate/);
        assert.match(status.stdout, /_root\s+done\s+4\s+left\s+0/);

        // The same command runs the second pass over every language: proposals only.
        const held = treeHash(at(tmp, 'resources')) + treeHash(at(tmp, 'lang'));
        const second = py([script('translate_run.py'), '--locales', 'all', '--pass', 'second', '--provider', 'stub'], { CGA_I18N_ROOT: tmp });
        assert.equal(second.status, 0, second.stdout + second.stderr);
        assert.equal(treeHash(at(tmp, 'resources')) + treeHash(at(tmp, 'lang')), held, 'the second pass wrote a catalogue');
        assert.equal(json(at(tmp, 'storage/app/i18n-run/run.json')).pass, 'second');
        const esAuth = json(at(tmp, 'storage/app/i18n-review/es/auth.json')).entries;
        assert.deepEqual(Object.keys(esAuth), ['auth.log_in'], 'only the entry it would change');
        assert.deepEqual(Object.keys(json(at(tmp, 'storage/app/i18n-review/es/_root.json')).entries), ['nav.home']);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

/* ── 4. resume ──────────────────────────────────────────────────────────── */

test('a worker resumes: it continues where it stopped and keeps what the language holds', () => {
    const tmp = fixture();
    try {
        const env = { CGA_I18N_ROOT: tmp };
        let res = py([script('translate_catalog.py'), '--locale', 'sw', '--provider', 'stub', '--chunk', '2', '--limit', '3'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        const authPath = at(tmp, 'resources/js/i18n/locales/sw/auth.json');
        const first = json(authPath);
        assert.equal(Object.keys(first).length, 3, 'the bounded run stopped after three strings');
        // A person corrects one string between the runs.
        const key = Object.keys(first)[0];
        first[key] = 'kept by hand';
        writeFileSync(authPath, JSON.stringify(first, null, 2));

        res = py([script('translate_catalog.py'), '--locale', 'sw', '--provider', 'stub', '--chunk', '2'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.match(res.stdout, new RegExp(`translated ${ENGLISH_ENTRIES - 3}\\b`), 'the second run translates only what is left');
        const done = json(authPath);
        assert.equal(done[key], 'kept by hand');
        assert.equal(Object.keys(done).length, Object.keys(UI.auth).length);

        res = py([script('translate_catalog.py'), '--locale', 'sw', '--provider', 'stub'], env);
        assert.match(res.stdout, /translated 0\b/, 'a third run has nothing to do');
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the orchestrator resumes: a failed worker fails the run, and --resume runs only what is not done', () => {
    const tmp = fixture();
    try {
        const record = path.join(tmp, 'record.jsonl');
        const env = { CGA_I18N_ROOT: tmp, CGA_TRANSLATE_WORKER: fakeWorker(tmp), FAKE_RECORD: record };
        let res = py([script('translate_run.py'), '--locales', 'es,sw', '--provider', 'stub'], { ...env, FAKE_EXIT: '{"sw": 3}' });
        assert.equal(res.status, 1, 'a failed worker gives exit code 1');
        let run = json(at(tmp, 'storage/app/i18n-run/run.json'));
        assert.equal(run.status, 'failed');
        assert.deepEqual(run.failed, ['sw']);
        assert.equal(run.languages.es.state, 'done');
        assert.equal(run.languages.sw.state, 'failed');
        assert.equal(run.languages.sw.exit, 3);
        assert.match(readFileSync(at(tmp, run.languages.sw.log), 'utf8'), /fake worker sw/);
        assert.equal(recorded(record).length, 2);

        writeFileSync(record, '');
        res = py([script('translate_run.py'), '--resume'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        const again = recorded(record);
        assert.equal(again.length, 1, 'only the language that is not done runs again');
        assert.equal(argOf(again[0], '--locale'), 'sw');
        assert.equal(argOf(again[0], '--provider'), 'stub', 'the pass options come from the ledger');
        assert.equal(argOf(again[0], '--chunk'), '40');
        run = json(at(tmp, 'storage/app/i18n-run/run.json'));
        assert.equal(run.status, 'done');
        assert.equal(run.languages.es.state, 'done');
        assert.equal(run.languages.sw.state, 'done');

        res = py([script('translate_run.py'), '--resume'], env);
        assert.equal(res.status, 0);
        assert.match(res.stdout, /nothing to resume/);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

/* ── 5. the --yes-spend defect ──────────────────────────────────────────── */

test('a paid run starts nothing without --yes-spend, and passes it with the model of each language', () => {
    const tmp = fixture();
    try {
        const record = path.join(tmp, 'record.jsonl');
        const env = { CGA_I18N_ROOT: tmp, CGA_TRANSLATE_WORKER: fakeWorker(tmp), FAKE_RECORD: record };
        let res = py([script('translate_run.py'), '--locales', 'es,sw', '--provider', 'claude'], env);
        assert.equal(res.status, 2);
        assert.match(res.stdout, /spends money\. Nothing was started/);
        assert.equal(recorded(record).length, 0, 'no worker may start without the flag');
        assert.equal(existsSync(at(tmp, 'storage/app/i18n-run/run.json')), false);

        // --plan shows the lanes and starts nothing, with or without the flag.
        res = py([script('translate_run.py'), '--locales', 'es,sw', '--provider', 'claude', '--plan'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.match(res.stdout, /rate ceiling \d+ lanes/);
        assert.match(res.stdout, /plan only — nothing started/);
        assert.equal(recorded(record).length, 0);

        // The recording worker stands in for the real one: nothing is spent.
        res = py([script('translate_run.py'), '--locales', 'es,sw', '--provider', 'claude', '--yes-spend'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        const calls = recorded(record);
        assert.equal(calls.length, 2);
        for (const argv of calls) {
            assert.ok(argv.includes('--yes-spend'), 'the consent reaches the worker');
            assert.equal(argOf(argv, '--provider'), 'claude');
            assert.equal(argOf(argv, '--model'), table.languages[argOf(argv, '--locale')].chosen, 'the model of the language');
        }
        // The consent is not kept in the ledger.
        assert.equal(/yes.spend/.test(readFileSync(at(tmp, 'storage/app/i18n-run/run.json'), 'utf8')), false);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the worker and the second pass refuse a paid provider without --yes-spend', () => {
    const tmp = fixture();
    try {
        const env = { CGA_I18N_ROOT: tmp, ANTHROPIC_API_KEY: '' };
        for (const tool of ['translate_catalog.py', 'second_pass.py']) {
            const res = py([script(tool), '--locale', 'es', '--provider', 'claude'], env);
            assert.equal(res.status, 2, tool);
            assert.match(res.stdout, /spends money/, tool);
        }
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the lane logic and the worker rails pass their built-in tests', () => {
    for (const tool of ['translate_run.py', 'translate_catalog.py']) {
        const res = py([script(tool), '--self-test']);
        assert.equal(res.status, 0, `${tool}\n${res.stdout}${res.stderr}`);
        assert.equal(/FAIL/.test(res.stdout), false, res.stdout);
    }
});

/* ── 6. the second pass ─────────────────────────────────────────────────── */

test('the second pass returns only the entries it would change, with a reason, and writes no catalogue', () => {
    const tmp = fixture();
    try {
        const env = { CGA_I18N_ROOT: tmp };
        let res = py([script('translate_catalog.py'), '--locale', 'sw', '--provider', 'stub'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        // One held translation is wrong.
        const civicPath = at(tmp, 'resources/js/i18n/locales/sw/civic.json');
        const civic = json(civicPath);
        civic['civic.vote'] = 'Something else';
        writeFileSync(civicPath, JSON.stringify(civic, null, 2));
        const catalogues = () => [treeHash(at(tmp, 'resources')), treeHash(at(tmp, 'lang'))].join(':');
        const before = catalogues();

        res = py([script('second_pass.py'), '--locale', 'sw', '--provider', 'stub', '--chunk', '3'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.match(res.stdout, new RegExp(`read ${ENGLISH_ENTRIES}\\b`));
        assert.match(res.stdout, /proposed changes 1\b/);
        assert.equal(catalogues(), before, 'the second pass wrote a catalogue');

        const review = at(tmp, 'storage/app/i18n-review/sw');
        const proposals = readdirSync(review).filter((f) => !f.endsWith('.read.json'))
            .flatMap((f) => Object.entries(json(path.join(review, f)).entries));
        assert.equal(proposals.length, 1, 'only the entry it would change');
        const [key, row] = proposals[0];
        assert.equal(key, 'civic.vote');
        assert.equal(row.english, 'Cast your ballot');
        assert.equal(row.current, 'Something else');
        assert.equal(row.proposed, '[sw] Cast your ballot');
        assert.ok(row.reason.length > 0, 'a reason is given');
        assert.equal(row.qa, null);
        assert.equal(row.accept, null, 'a reviewer decides');

        // Resume: what was read is not read again.
        res = py([script('second_pass.py'), '--locale', 'sw', '--provider', 'stub'], env);
        assert.match(res.stdout, /nothing to read/);

        // Apply without an accepted proposal writes nothing.
        res = py([script('second_pass.py'), '--locale', 'sw', '--apply'], env);
        assert.match(res.stdout, /applied 0\b/);
        assert.equal(catalogues(), before);

        // The explicit step writes the proposal that passes the gate.
        res = py([script('second_pass.py'), '--locale', 'sw', '--apply', '--accept-all'], env);
        assert.match(res.stdout, /applied 1\b/);
        assert.equal(json(civicPath)['civic.vote'], '[sw] Cast your ballot');
        const meta = json(at(tmp, 'resources/js/i18n/meta/sw/civic.json'))['civic.vote'];
        assert.equal(meta.provider, 'second-pass:stub');
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the second pass keeps a proposal that breaks a placeholder out of the catalogue', () => {
    const code = [
        'import json, sys',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import translate_catalog as tc',
        'rows = tc.parse_changes(\'note {"changes": [{"i": 1, "new": "Hola", "reason": "tone"}, {"i": 9, "new": "x"}]}\', 3)',
        'bad = None',
        'try:',
        '    tc.parse_changes("no json", 2)',
        'except tc.ProviderReplyError as e:',
        '    bad = str(e)',
        'print(json.dumps({"rows": rows, "bad": bad, "qa": tc.qa("Welcome back, {name}.", "Bienvenido.")}))',
    ].join('\n');
    const res = py(['-c', code]);
    assert.equal(res.status, 0, res.stderr);
    const out = JSON.parse(res.stdout);
    assert.deepEqual(out.rows, [null, { new: 'Hola', reason: 'tone' }, null], 'an index outside the chunk is dropped');
    assert.ok(out.bad, 'a reply that is not the changes object is an error, so the chunk is read again');
    assert.equal(out.qa, 'placeholder mismatch');
});

/* ── 7. what a kill, a halt and a second start may cost ─────────────────── */

test('--force resumes: a string the same run translated again is not translated a second time', () => {
    const tmp = fixture();
    try {
        const env = { CGA_I18N_ROOT: tmp };
        const go = (...more) => py([script('translate_catalog.py'), '--locale', 'es', '--provider', 'stub', '--force', ...more], env);
        let res = go('--run-id', 'run-1', '--chunk', '2', '--limit', '6');
        assert.match(res.stdout, /translated 6\b/, res.stdout + res.stderr);
        res = go('--run-id', 'run-1');
        assert.match(res.stdout, new RegExp(`translated ${ENGLISH_ENTRIES - 6}\\b`), 'the resumed run paid again for finished strings');
        res = go('--run-id', 'run-1');
        assert.match(res.stdout, /translated 0\b/);
        res = go('--run-id', 'run-2');
        assert.match(res.stdout, new RegExp(`translated ${ENGLISH_ENTRIES}\\b`), 'a new forced run translates everything');
        // The orchestrator names the run to each forced worker, and keeps the name on a resume.
        const record = path.join(tmp, 'record.jsonl');
        const fake = { ...env, CGA_TRANSLATE_WORKER: fakeWorker(tmp), FAKE_RECORD: record };
        py([script('translate_run.py'), '--locales', 'es', '--provider', 'stub', '--force'], { ...fake, FAKE_EXIT: '{"es": 3}' });
        py([script('translate_run.py'), '--resume', '--chunk', '7'], fake);
        const calls = recorded(record);
        assert.equal(calls.length, 2);
        assert.ok(argOf(calls[0], '--run-id'));
        assert.equal(argOf(calls[1], '--run-id'), argOf(calls[0], '--run-id'));
        assert.equal(argOf(calls[1], '--chunk'), '7', 'an option typed on the resume wins over the ledger');
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('a parked worker is halted, never done, and --resume runs it again', () => {
    const tmp = fixture();
    try {
        const env = { CGA_I18N_ROOT: tmp };
        mkdirSync(at(tmp, 'storage/app/i18n-run'), { recursive: true });
        writeFileSync(at(tmp, 'storage/app/i18n-run/halt.request'), '1');
        for (const tool of ['translate_catalog.py', 'second_pass.py']) {
            const res = py([script(tool), '--locale', 'es', '--provider', 'stub'], env);
            assert.equal(res.status, 75, `${tool} says by its exit code that it parked\n${res.stdout}${res.stderr}`);
        }
        const record = path.join(tmp, 'record.jsonl');
        const fake = { ...env, CGA_TRANSLATE_WORKER: fakeWorker(tmp), FAKE_RECORD: record };
        py([script('translate_run.py'), '--locales', 'es', '--provider', 'stub'], { ...fake, FAKE_EXIT: '{"es": 75}' });
        assert.equal(json(at(tmp, 'storage/app/i18n-run/run.json')).status, 'halted');
        assert.equal(json(at(tmp, 'storage/app/i18n-run/run.json')).languages.es.state, 'halted');
        py([script('translate_run.py'), '--resume'], fake);
        assert.equal(recorded(record).length, 2);
        assert.equal(json(at(tmp, 'storage/app/i18n-run/run.json')).status, 'done');
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('one worker per language: a second is refused, and a run takes the language over', async () => {
    const tmp = fixture();
    // A left-over worker: it holds the language and does nothing.
    const holder = spawn('python3', ['-c', [
        'import sys, time',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import translate_catalog as tc',
        'lock = tc.RunLock("es")',
        'print("HELD" if lock.acquire() else "NOT", flush=True)',
        'time.sleep(120)',
    ].join('\n')], { env: { ...process.env, CGA_I18N_ROOT: tmp } });
    const ended = new Promise((resolve) => holder.on('exit', resolve));
    try {
        assert.match(String(await new Promise((resolve) => holder.stdout.once('data', resolve))), /HELD/);
        const env = { CGA_I18N_ROOT: tmp };
        for (const tool of ['translate_catalog.py', 'second_pass.py']) {
            const res = py([script(tool), '--locale', 'es', '--provider', 'stub'], env);
            assert.equal(res.status, 2, res.stdout + res.stderr);
            assert.match(res.stdout, /another worker has \[es\]/);
        }
        const res = py([script('translate_run.py'), '--locales', 'es', '--provider', 'stub'], env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.match(res.stdout, /ended an earlier process: es \(pid \d+\)/);
        await ended;
        assert.equal(Object.keys(json(at(tmp, 'lang/es.json'))).length, Object.keys(LANG).length);
    } finally {
        holder.kill();
        await ended;
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('a catalogue that does not read stops the language, and is not overwritten', () => {
    const tmp = fixture();
    try {
        const file = at(tmp, 'resources/js/i18n/locales/es/auth.json');
        writeFileSync(file, '{ "auth.log_in": "Inici');
        const res = py([script('translate_catalog.py'), '--locale', 'es', '--provider', 'stub'], { CGA_I18N_ROOT: tmp });
        assert.notEqual(res.status, 0);
        assert.match(res.stdout + res.stderr, /auth\.json is not valid JSON/);
        assert.equal(readFileSync(file, 'utf8'), '{ "auth.log_in": "Inici');
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('a commit keeps the old file whole when the write fails, and says so', () => {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-commit-'));
    try {
        const code = [
            'import json, os, sys, pathlib',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import translate_catalog as tc',
            'p = pathlib.Path(sys.argv[1]) / "es.json"',
            'tc.dump(p, {"a": "one"})',
            'def broken(*a): raise PermissionError("held")',
            'tc.os.replace = broken',
            'tc.time.sleep = lambda s: None',
            'try:',
            '    tc.dump(p, {"a": "two"}); raised = False',
            'except PermissionError:',
            '    raised = True',
            'print(json.dumps({"raised": raised, "kept": json.loads(p.read_text()), "files": os.listdir(sys.argv[1])}))',
        ].join('\n');
        const res = py(['-c', code, tmp]);
        assert.equal(res.status, 0, res.stderr);
        assert.deepEqual(JSON.parse(res.stdout), { raised: true, kept: { a: 'one' }, files: ['es.json'] });
        // Work is committed with the call that raises; the silent one is for progress only.
        assert.equal(/_write_atomic/.test(readFileSync(script('second_pass.py'), 'utf8')), false);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the second pass splits a chunk with no usable reply, and its estimate counts both texts', () => {
    const code = [
        'import json, sys',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import translate_catalog as tc, model_table as mt',
        'class P(tc.Provider):',
        '    calls = 0',
        '    def review_batch(self, items, target):',
        '        P.calls += 1',
        '        if any(en == "poison" for en, _ in items): raise tc.ProviderReplyError("no reply")',
        '        return [{"new": cur + "!", "reason": "r"} for _, cur in items]',
        'rows = P().review([("a", "1"), ("b", "2"), ("poison", "3"), ("d", "4")], "es")',
        't = mt.load()',
        'size = dict(entries=1, script="Latn", chunk_chars=100, chunk_strings=40, second_pass=True)',
        'print(json.dumps({"rows": rows, "short": mt.estimate_tokens(t, chars=100, **size)["requests"],',
        '                  "both": mt.estimate_tokens(t, chars=100, current_chars=150, **size)["requests"]}))',
    ].join('\n');
    const res = py(['-c', code]);
    assert.equal(res.status, 0, res.stderr);
    const out = JSON.parse(res.stdout);
    assert.deepEqual(out.rows.map((r) => r.new ?? r), ['1!', '2!', { unread: 'no reply' }, '4!']);
    assert.equal(out.short, 1);
    assert.equal(out.both, 3, 'a second-pass request carries the translation too');
});

test('a catalogue list that does not read is an error, never a run without the root dictionary', () => {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-list-'));
    try {
        writeFileSync(path.join(tmp, 'run_catalogues.json'), '{ "catalogues": [');
        const res = py(['-c', [
            'import pathlib, sys',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import translate_catalog as tc',
            'tc.RUN_CATALOGUES = pathlib.Path(sys.argv[1]) / "run_catalogues.json"',
            'print(tc.run_namespaces())',
        ].join('\n'), tmp]);
        assert.notEqual(res.status, 0, res.stdout);
        assert.match(res.stderr, /JSONDecodeError/);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the paid path, end to end against a client double: the model of the language, and measured tokens that add up', () => {
    const tmp = fixture();
    try {
        const go = (runId) => py(['-c', [
            'import json, sys',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import translate_catalog as tc',
            'class Client:',
            '    def __init__(self): self.messages = self',
            '    def create(self, **k):',
            '        assert k["model"] == "claude-sonnet-5-6", k["model"]',
            '        texts = json.loads(k["messages"][0]["content"])',
            '        block = type("B", (), {"type": "text", "text": json.dumps({"t": [t + "." for t in texts]})})()',
            '        usage = type("U", (), {"input_tokens": 100, "output_tokens": 50})()',
            '        return type("M", (), {"content": [block], "stop_reason": "end_turn", "usage": usage})()',
            'tc.make_provider = lambda name, glossary, model=None, lang=None, effort=None: tc.ClaudeProvider(glossary, model=model, lang=lang, client=Client())',
            `sys.argv = ["translate_catalog.py", "--locale", "es", "--provider", "claude", "--yes-spend", "--force", "--run-id", ${JSON.stringify(runId)}]`,
            'sys.exit(tc.main())',
        ].join('\n')], { CGA_I18N_ROOT: tmp, ANTHROPIC_API_KEY: '' });
        const english = [...Object.values(UI).flatMap(Object.values), ...Object.values(LANG), ...Object.values(ROOT_EN).flatMap(Object.values)]
            .reduce((n, t) => n + t.length, 0);
        const usage = () => json(at(tmp, 'storage/app/i18n-run/usage/es.json'));
        let res = go('a');
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.equal(usage().source_chars, english, 'the ratio is set against the English that was finished');
        assert.equal(usage().input_tokens, usage().requests * 100);
        const once = usage().requests;
        res = go('b');
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.equal(usage().requests, once * 2, 'a later run adds to the measurement');
        assert.equal(usage().source_chars, english * 2);
        assert.equal(json(at(tmp, 'resources/js/i18n/meta/es/auth.json'))['auth.done'].provider, 'claude-sonnet-5-6');
        const plan = JSON.parse(py([script('translate_plan.py'), '--json', '--force', '--locales', 'es'], { CGA_I18N_ROOT: tmp }).stdout);
        assert.equal(plan.languages[0].first_pass.basis, 'measured');
        assert.equal(plan.languages[0].first_pass.input_tokens, once * 100);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

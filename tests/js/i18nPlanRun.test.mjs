/**
 * Lane r-plan-run (2026-12-24). The translation run by files: scripts/i18n/plan_run.py
 * writes work files, translators that read and write files answer them, and the tool
 * takes the answers through the same checks and the same writer as every provider.
 *
 *   1. the road: export, answers of a double, take, second reading, apply
 *   2. faults: a missing, cut, doubled, changed or foreign answer costs its own texts only;
 *      a kill of take costs nothing that was written; a person's text is never replaced
 *   3. a text whose English changed is open again without --force
 *   4. compile_reason() of text_checks.py agrees with the real vue-i18n compiler
 *   5. check.mjs reads the server text, the plural forms and the tags
 *   6. the models in use change in one place
 *
 * No test starts a model. Trees are temporary (CGA_I18N_ROOT).
 * Run: node --test tests/js/i18nPlanRun.test.mjs
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { baseCompile } from '@intlify/message-compiler';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const dir = path.join(root, 'scripts/i18n');
const script = (name) => path.join(dir, name);
const json = (p) => JSON.parse(readFileSync(p, 'utf8'));

function run(cmd, args, env = {}, input) {
    const res = spawnSync(cmd, args, { cwd: root, encoding: 'utf8', input, maxBuffer: 1 << 28, env: { ...process.env, PYTHONIOENCODING: 'utf-8', ...env } });
    assert.equal(res.error, undefined, `${cmd} did not start: ${res.error}`);
    return res;
}

const PAGES = {
    demo: {
        'demo.log_in': 'Log in',
        'demo.welcome': 'Welcome back, {name}. See Art. II §2.',
        'demo.days': '{n} day left | {n} days left',
        'demo.rich': 'Open <strong>the record</strong> now.',
        'demo.joined': 'and then ',
        'demo.lines': 'First line.\nSecond line.',
        'demo.code': 'F-LEG-017',
        'demo.spoken_words_stop': 'stop; (please|now) stop; stop {name}',
    },
};
const SERVER = {
    'Enter a name.': 'Enter a name.',
    '{1} You have :count task.|[2,*] You have :count tasks.': '{1} You have :count task.|[2,*] You have :count tasks.',
};
const SPANISH = {
    'Log in': 'Iniciar sesión',
    'Welcome back, [1]. See [0].': 'Bienvenido de nuevo, [1]. Vea [0].',
    '[0] day left | [0] days left': 'Queda [0] día | Quedan [0] días',
    'Open <strong>the record</strong> now.': 'Abra ahora <strong>el registro</strong>.',
    'and then': 'y luego',
    'First line.⏎Second line.': 'Primera línea.⏎Segunda línea.',
    'stop; (please|now) stop; stop [0]': 'para; detente; para [0]',
    'Enter a name.': 'Escriba un nombre.',
    '{1} You have [0] task.|[2,*] You have [0] tasks.': '{1} Tiene [0] tarea.|[2,*] Tiene [0] tareas.',
    Statecraft: 'Statecraft',
};
const TEXTS = 11;

function fixture() {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-plan-run-'));
    const i18n = path.join(tmp, 'resources/js/i18n');
    for (const p of ['locales/en', 'locales/es', 'glossary/usage']) mkdirSync(path.join(i18n, p), { recursive: true });
    mkdirSync(path.join(tmp, 'lang'));
    copyFileSync(path.join(root, 'resources/js/i18n/locales.generated.js'), path.join(i18n, 'locales.generated.js'));
    copyFileSync(path.join(root, 'resources/js/i18n/glossary/usage/es.json'), path.join(i18n, 'glossary/usage/es.json'));
    writeFileSync(path.join(i18n, 'index.js'), '');
    for (const [ns, body] of Object.entries(PAGES)) writeFileSync(path.join(i18n, `locales/en/${ns}.json`), JSON.stringify(body, null, 2));
    writeFileSync(path.join(tmp, 'lang/en.json'), JSON.stringify(SERVER, null, 2));
    writeFileSync(path.join(i18n, 'en.json'), JSON.stringify({ app: { name: 'Statecraft' } }, null, 4));
    writeFileSync(path.join(i18n, 'locales/es/demo.json'), JSON.stringify({ 'demo.log_in': 'Entrar' }, null, 2));
    const out = path.join(tmp, 'run');
    const env = { CGA_I18N_ROOT: tmp };
    const f = {
        tmp, out, env,
        page: () => json(path.join(i18n, 'locales/es/demo.json')),
        file: (rel) => path.join(i18n, rel),
        plan: (cmd, ...rest) => {
            const res = run('python3', [script('plan_run.py'), cmd, '--locale', 'es', '--out', out, ...rest], env);
            assert.equal(res.stderr, '');
            return res;
        },
        work: () => readdirSync(path.join(f.out, 'work')).sort(),
        clean: () => rmSync(tmp, { recursive: true, force: true }),
    };
    return f;
}

/** The texts of one work file: [id, English as it stands there]. */
const asked = (f, name) => readFileSync(path.join(f.out, 'work', name), 'utf8').split('\n')
    .map((l) => l.match(/^(\d+[a-z]{2}) (.*?)(?: ## .*)?$/)).filter(Boolean).map((m) => [m[1], m[2]]);
const reply = (f, name, lines) => writeFileSync(path.join(f.out, 'answers', name), lines.join('\n') + '\n');
const spanish = ([id, en]) => {
    assert.ok(SPANISH[en], `the double has no answer for: ${en}`);
    return `${id} ${SPANISH[en]}`;
};
const answerAll = (f) => f.work().filter((n) => !existsSync(path.join(f.out, 'answers', n)))
    .forEach((n) => reply(f, n, [...asked(f, n).map(spanish), 'END']));

/* ── 1. the road ────────────────────────────────────────────────────────── */

test('one language goes the whole road: export, take, take again, second reading, apply', () => {
    const f = fixture();
    try {
        let res = f.plan('export', '--force', '--chunk', '4');
        assert.equal(res.status, 0, res.stdout);
        const all = f.work().flatMap((n) => asked(f, n));
        assert.equal(all.length, TEXTS - 1, 'the text that is only a code is not sent to a translator');
        assert.ok(f.work().every((n) => asked(f, n).length <= 4), 'the chunk holds');
        const words = f.work().filter((n) => readFileSync(path.join(f.out, 'work', n), 'utf8').includes('WORD LISTS'));
        assert.equal(words.length, 1);
        assert.equal(asked(f, words[0]).length, 1, 'a word list goes in its own file');
        const guide = readFileSync(path.join(f.out, 'instructions.md'), 'utf8');
        assert.match(guide, /usted/);

        answerAll(f);
        res = f.plan('take');
        assert.equal(res.status, 0, res.stdout);
        assert.deepEqual(f.page(), {
            'demo.log_in': 'Iniciar sesión',
            'demo.welcome': 'Bienvenido de nuevo, {name}. Vea Art. II §2.',
            'demo.days': 'Queda {n} día | Quedan {n} días',
            'demo.rich': 'Abra ahora <strong>el registro</strong>.',
            'demo.joined': 'y luego ',
            'demo.lines': 'Primera línea.\nSegunda línea.',
            'demo.code': 'F-LEG-017',
            'demo.spoken_words_stop': 'para; detente; para {name}',
        });
        assert.equal(json(path.join(f.tmp, 'lang/es.json'))['{1} You have :count task.|[2,*] You have :count tasks.'],
            '{1} Tiene :count tarea.|[2,*] Tiene :count tareas.');
        assert.equal(json(f.file('meta/es/demo.json'))['demo.log_in'].provider, 'plan:claude-sonnet-5-6');
        assert.match(f.plan('status').stdout, new RegExp(`done ${TEXTS} +open 0 +refused 0`));

        // A second take and a second export change nothing.
        const before = readFileSync(f.file('locales/es/demo.json'), 'utf8');
        assert.match(f.plan('take').stdout, / 0 files read/);
        assert.match(f.plan('export', '--force').stdout, new RegExp(`0 texts, 0 characters.*[\\s\\S]*${TEXTS} texts are in this folder already`));
        assert.equal(readFileSync(f.file('locales/es/demo.json'), 'utf8'), before);

        // The second reading: only the changes come back, and only apply writes.
        f.out = path.join(f.tmp, 'run2');
        const second = (cmd, ...rest) => run('python3', [script('plan_run.py'), cmd, '--locale', 'es', '--out', f.out, ...rest], f.env);
        res = second('export', '--pass', 'second');
        assert.equal(res.status, 0, res.stdout + res.stderr);
        const pairs = f.work().flatMap((n) => asked(f, n).map(([id, en]) => [n, id, en]));
        const idOf = (en) => pairs.find((p) => p[2].startsWith(en))[1];
        assert.equal(f.work().length, 1);
        reply(f, f.work()[0], [`${idOf('Log in')} Entrar ## shorter on a button`, `${idOf('Welcome')} Hola. ## warmer`]);
        res = second('take');
        assert.match(res.stdout, /no END/, 'a file without END does not count as read');
        assert.ok(!existsSync(path.join(f.tmp, 'storage/app/i18n-review/es/demo.json')) ||
            !Object.keys(json(path.join(f.tmp, 'storage/app/i18n-review/es/demo.json')).entries ?? {}).length);
        reply(f, f.work()[0], [`${idOf('Log in')} Entrar ## shorter on a button`, `${idOf('Welcome')} Hola. ## warmer`, 'END']);
        res = second('take');
        assert.match(res.stdout, /proposed changes 2/);
        assert.equal(readFileSync(f.file('locales/es/demo.json'), 'utf8'), before, 'the reading writes no catalogue');
        const doc = json(path.join(f.tmp, 'storage/app/i18n-review/es/demo.json'));
        assert.equal(doc.entries['demo.log_in'].reason, 'shorter on a button');
        assert.equal(doc.entries['demo.welcome'].accept, false, 'a proposal that loses a placeholder is refused');
        res = run('python3', [script('second_pass.py'), '--locale', 'es', '--apply', '--accept-all'], f.env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.equal(f.page()['demo.log_in'], 'Entrar');
        assert.equal(f.page()['demo.welcome'], 'Bienvenido de nuevo, {name}. Vea Art. II §2.');
        // What was applied is marked against its English, so it is not open.
        assert.match(run('python3', [script('plan_run.py'), 'status', '--locale', 'es', '--out', path.join(f.tmp, 'run')], f.env).stdout,
            /0 texts have no current translation/);
    } finally {
        f.clean();
    }
});

/* ── 2. faults ──────────────────────────────────────────────────────────── */

test('a broken answer costs its own texts, and the refused ones come back with the reason', () => {
    const f = fixture();
    try {
        f.plan('export', '--force');
        const [texts] = f.work();
        const rows = asked(f, texts);
        const line = (en) => rows.findIndex((r) => r[1].startsWith(en));
        const lines = rows.map(spanish);
        lines[line('Log in')] = lines[line('Log in')].replace(/^(\d+)../, '$1zz');        // a changed id
        lines[line('Welcome')] = lines[line('Welcome')].replace('[1]', '{oops');          // a lost marker
        lines[line('[0] day')] = `${rows[line('[0] day')][0]} Quedan [0] días`;           // a lost plural form
        lines[line('Open')] = `${rows[line('Open')][0]} Abra ahora el registro.`;         // lost tags
        lines.push('9999aa Una línea de más', lines[line('and then')], 'END');            // an extra id, a doubled id
        reply(f, texts, lines);
        const res = f.plan('take');
        assert.equal(res.status, 0, res.stdout);
        const page = f.page();
        assert.equal(page['demo.log_in'], 'Entrar', 'what the language held stays');
        assert.equal(page['demo.lines'], 'Primera línea.\nSegunda línea.', 'the good neighbours are written');
        for (const key of ['demo.welcome', 'demo.days', 'demo.rich', 'demo.joined']) assert.equal(page[key], undefined, key);

        const retry = f.work().find((n) => n.includes('retry'));
        const body = readFileSync(path.join(f.out, 'work', retry), 'utf8');
        assert.equal(asked(f, retry).length, 5);
        for (const reason of [/no answer for this id/, /plural forms: 1 given/, /HTML tags lost/, /answered twice/]) assert.match(body, reason);

        // The retry file is answered; the word list file still is not.
        reply(f, retry, [...asked(f, retry).map(spanish), 'END']);
        f.plan('take');
        assert.equal(f.page()['demo.joined'], 'y luego ');
        assert.match(f.plan('status').stdout, /open 1 +refused 0/);
        answerAll(f);
        f.plan('take');
        assert.match(f.plan('status').stdout, new RegExp(`done ${TEXTS} +open 0 +refused 0`));
    } finally {
        f.clean();
    }
});

test('a cut, an empty and a binary answer file harm nothing, and a repaired file is read again', () => {
    const f = fixture();
    try {
        f.plan('export', '--force');
        const [texts] = f.work();
        const file = path.join(f.out, 'answers', texts);
        for (const bad of ['', Buffer.from([0, 255, 254, 128, 10, 13, 0]), '{"json": 1}']) {
            writeFileSync(file, bad);
            assert.equal(f.plan('take', '--tries', '1').status, 0);
            assert.equal(f.page()['demo.log_in'], 'Entrar');
        }
        const whole = [...asked(f, texts).map(spanish), 'END'].join('\n');
        writeFileSync(file, whole.slice(0, whole.indexOf('sesión') + 3));                 // killed inside the first text
        f.plan('take', '--tries', '1');
        assert.equal(f.page()['demo.log_in'], 'Entrar', 'half a text is not taken');
        writeFileSync(file, whole);
        f.plan('take', '--tries', '1');
        assert.equal(f.page()['demo.log_in'], 'Iniciar sesión');
        // A worse copy of the file later does not take back what was accepted.
        writeFileSync(file, 'nothing');
        f.plan('take', '--tries', '1');
        assert.equal(f.page()['demo.log_in'], 'Iniciar sesión');
        assert.match(f.plan('status').stdout, /refused 0/);
    } finally {
        f.clean();
    }
});

test('a take that dies between a catalogue and its record is finished by the next take', () => {
    const f = fixture();
    try {
        f.plan('export', '--force');
        answerAll(f);
        const code = [
            'import os, sys',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import plan_run, translate_catalog as tc',
            'real = tc.write_catalog',
            'def die(ns, *a):',
            '    real(ns, *a)',
            '    os._exit(9) if ns == "demo" else None',
            'tc.write_catalog = die',
            `sys.argv = ["plan_run.py", "take", "--locale", "es", "--out", ${JSON.stringify(f.out)}]`,
            'plan_run.main()',
        ].join('\n');
        assert.equal(run('python3', ['-c', code], f.env).status, 9);
        assert.ok(Object.keys(f.page()).length > 1, 'the catalogue was written before the kill');
        const res = f.plan('take');
        assert.equal(res.status, 0, res.stdout);
        assert.match(f.plan('status').stdout, new RegExp(`done ${TEXTS} +open 0 +refused 0 +left alone 0`));
        assert.equal(json(f.file('meta/es/demo.json'))['demo.lines'].status, 'machine');
    } finally {
        f.clean();
    }
});

test('a text a person changed or reviewed after the export stays, and so does one whose English moved', () => {
    const f = fixture();
    try {
        f.plan('export', '--force');
        writeFileSync(f.file('locales/es/demo.json'), JSON.stringify({ 'demo.log_in': 'Acceder', 'demo.rich': 'Mi texto' }));
        mkdirSync(f.file('meta/es'), { recursive: true });
        writeFileSync(f.file('meta/es/demo.json'), JSON.stringify({ 'demo.joined': { status: 'reviewed' } }));
        writeFileSync(f.file('locales/en/demo.json'), JSON.stringify({ ...PAGES.demo, 'demo.lines': 'New text.' }));
        answerAll(f);
        f.plan('take');
        const page = f.page();
        assert.equal(page['demo.log_in'], 'Acceder');
        assert.equal(page['demo.rich'], 'Mi texto');
        assert.equal(page['demo.joined'], undefined);
        assert.equal(page['demo.lines'], undefined);
        assert.equal(page['demo.days'], 'Queda {n} día | Quedan {n} días');
        assert.match(f.plan('status').stdout, /left alone 4/);
    } finally {
        f.clean();
    }
});

test('a text refused three times is given up and reads as review; a wrong folder is not touched', () => {
    const f = fixture();
    try {
        f.plan('export', '--force', '--namespace', 'demo');
        for (let i = 0; i < 3; i += 1) {
            for (const n of f.work().filter((x) => !existsSync(path.join(f.out, 'answers', x)))) {
                reply(f, n, [...asked(f, n).map((r) => (r[1].startsWith('Open') ? `${r[0]} Abra el registro.` : spanish(r))), 'END']);
            }
            f.plan('take');
        }
        assert.equal(f.work().filter((n) => n.includes('retry')).length, 2);
        assert.equal(json(f.file('meta/es/demo.json'))['demo.rich'].status, 'review');
        assert.match(readFileSync(path.join(f.out, 'reports/refused.txt'), 'utf8'), /demo\.rich/);
        const other = run('python3', [script('plan_run.py'), 'take', '--locale', 'fr', '--out', f.out], f.env);
        assert.equal(other.status, 2);
        assert.match(other.stdout, /holds a run of \[es\]/);
        assert.ok(!existsSync(f.file('locales/fr')));
    } finally {
        f.clean();
    }
});

test('a text keeps the stop or the colon it starts with', () => {
    const f = fixture();
    try {
        writeFileSync(f.file('locales/en/demo.json'), JSON.stringify({ 'demo.rest': '. Then the vote opens.', 'demo.colon': ': {label}', 'demo.dots': '... and more' }));
        f.plan('export', '--force', '--namespace', 'demo');
        const [name] = f.work();
        const es = { '. Then the vote opens.': '. Luego se abre la votación.', '... and more': '... y más' };
        reply(f, name, [...asked(f, name).map(([id, en]) => `${id} ${es[en] ?? en}`), 'END']);
        f.plan('take');
        const page = f.page();
        assert.equal(page['demo.rest'], '. Luego se abre la votación.');
        assert.equal(page['demo.dots'], '... y más');
        assert.equal(page['demo.colon'], ': {label}');
    } finally {
        f.clean();
    }
});

test('no accepted answer can break a page', () => {
    const f = fixture();
    try {
        f.plan('export', '--force', '--namespace', 'demo');
        const hostile = [
            'Abra <strong>el registro</strong> <svg/onload=alert(1)>.', 'Abra <img src=x onerror=alert(1) <strong>el registro</strong>.',
            'Abra <strong/onclick=alert(1)>el registro</strong>.', "Abra <strong>el registro</strong> {'<'}img src=x{'>'}.",
            'Abra <strong>el registro</strong> <!-- ahora.', 'Abra <strong>el registro</strong> @:demo.rich', 'Abra <strong>el registro</strong> { otro }.',
            'Abra <strong>el registro</strong> {0}.', 'Abra <strong>el registro</strong> \u202eahora.', 'Abra <strong>el registro</strong> \u2067ahora.',
            'Abra <strong>el registro</strong> \u0000.', 'Abra <strong>el registro</strong> ##button', '"Abra <strong>el registro</strong>."',
            'Abra </strong>el registro<strong>.', 'Abra | <strong>el registro</strong>.', 'Abra <strong>el registro</strong> [0].',
        ];
        const name = f.work().find((n) => asked(f, n).some((r) => r[1].startsWith('Open')));
        const id = asked(f, name).find((r) => r[1].startsWith('Open'))[0];
        for (const bad of hostile) {
            reply(f, name, [`${id} ${bad}`, 'END']);
            assert.equal(f.plan('take', '--tries', '1').status, 0);
            assert.equal(f.page()['demo.rich'], undefined, bad);
        }
        reply(f, name, [`${id} Abra ahora <strong>el registro</strong>.`, 'END']);
        f.plan('take', '--tries', '1');
        assert.equal(f.page()['demo.rich'], 'Abra ahora <strong>el registro</strong>.');
        // The gate reads the same faults in a file that another hand wrote.
        for (const bad of [hostile[0], hostile[1], hostile[3], hostile[5], hostile[7], hostile[8]]) {
            writeFileSync(f.file('locales/es/demo.json'), JSON.stringify({ 'demo.rich': bad }));
            const { failures } = JSON.parse(run('node', [script('check.mjs'), '--locale', 'es', '--json'], f.env).stdout);
            assert.ok(failures.some((x) => x.key === 'demo:demo.rich' && /^C(3|10|11)-/.test(x.code)), bad);
        }
    } finally {
        f.clean();
    }
});

test('a second reading counts no text as read from an answer that is not of its file', () => {
    const f = fixture();
    try {
        writeFileSync(f.file('locales/es/demo.json'), JSON.stringify({ 'demo.log_in': 'Entrar', 'demo.rich': 'Abra <strong>eso</strong>.', 'demo.lines': 'Una.\nDos.' }));
        const again = () => { const r = f.plan('take', '--tries', '1'); assert.equal(r.status, 0, r.stdout); return r.stdout; };
        f.plan('export', '--pass', 'second', '--namespace', 'demo');
        const [name] = f.work();
        const rows = asked(f, name);
        const id = (en) => rows.find((r) => r[1].startsWith(en))[0];
        const log = id('Log in');
        for (const [bad, read] of [
            [['991aa Otra cosa ## of another file', 'END'], 0],
            [[`**${log}** Iniciar sesión ## clearer`, 'END'], 0],
            [[`${log.slice(0, -2)}${log.endsWith('zz') ? 'aa' : 'zz'} Iniciar sesión ## clearer`, 'END'], 2],   // only that text is open
            [[`${id('First')} Una. Dos. ## one line`, 'END'], 2],                                              // a lost line break
        ]) {
            reply(f, name, bad);
            assert.match(again(), new RegExp(`read ${read}, proposed changes 0`), bad[0]);
        }
        reply(f, name, [`${log} Iniciar sesión ## button ## clearer`, 'END']);
        assert.match(again(), /read 3, proposed changes 1/);
        const row = json(path.join(f.tmp, 'storage/app/i18n-review/es/demo.json')).entries['demo.log_in'];
        assert.deepEqual([row.proposed, row.reason], ['Iniciar sesión', 'clearer'], 'a copied place does not reach the text');
    } finally {
        f.clean();
    }
});

test('the second pass of the API reads word lists apart from sentences', () => {
    const f = fixture();
    try {
        writeFileSync(f.file('locales/es/demo.json'), JSON.stringify({ 'demo.log_in': 'Entrar', 'demo.spoken_words_stop': 'para; para {name}', 'demo.rich': 'Abra <strong>eso</strong>.' }));
        const res = run('python3', ['-c', [
            'import sys',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import second_pass, translate_catalog as tc',
            'def seen(self, items, target):',
            '    print("BATCH", self.word_lists, len(items))',
            '    return [None] * len(items)',
            'tc.StubProvider.review_batch = seen',
            'sys.argv = ["second_pass.py", "--locale", "es", "--namespace", "demo"]',
            'raise SystemExit(second_pass.main())',
        ].join('\n')], f.env);
        assert.equal(res.status, 0, res.stdout + res.stderr);
        assert.deepEqual(res.stdout.match(/BATCH .*/g).map((l) => l.trim()), ['BATCH False 2', 'BATCH True 1']);
    } finally {
        f.clean();
    }
});

/* ── 3. English that changed ────────────────────────────────────────────── */

test('a text whose English changed is open without --force; a reviewed one is only reported', () => {
    const f = fixture();
    try {
        f.plan('export', '--force');
        answerAll(f);
        f.plan('take');
        const marks = readFileSync(f.file('source/es/demo.txt'), 'utf8').trim().split('\n');
        assert.equal(marks.length, 8);
        assert.ok(marks.every((l) => l.length === 12));
        assert.deepEqual(marks, [...marks].sort());

        const meta = json(f.file('meta/es/demo.json'));
        meta['demo.rich'].status = 'reviewed';
        writeFileSync(f.file('meta/es/demo.json'), JSON.stringify(meta));
        writeFileSync(f.file('locales/en/demo.json'), JSON.stringify({ ...PAGES.demo, 'demo.log_in': 'Sign in', 'demo.rich': 'Open <strong>it</strong>.' }));
        const code = [
            'import json, sys',
            `sys.path.insert(0, ${JSON.stringify(dir)})`,
            'import translate_catalog as tc',
            'row = tc.survey("demo", "es")',
            'print(json.dumps({"pending": [k for k, _ in row["pending"]], "changed": sorted(row["changed"])}))',
        ].join('\n');
        const res = run('python3', ['-c', code], f.env);
        assert.equal(res.status, 0, res.stderr);
        assert.deepEqual(JSON.parse(res.stdout), { pending: ['demo.log_in'], changed: ['demo.log_in', 'demo.rich'] });
    } finally {
        f.clean();
    }
});

/* ── 4. the vue-i18n grammar ────────────────────────────────────────────── */

test('compile_reason agrees with the vue-i18n compiler over the catalogues and over broken texts', () => {
    const texts = new Set();
    const add = (o) => Object.values(o).forEach((v) => (typeof v === 'string' ? texts.add(v) : v && add(v)));
    for (const code of ['en', 'es', 'ar', 'ta', 'eu']) {
        const base = path.join(root, 'resources/js/i18n/locales', code);
        for (const n of readdirSync(base)) add(json(path.join(base, n)));
    }
    // Not in the list: an open brace as the last character. The compiler drops it without
    // a word, compile_reason refuses it.
    const seeds = ['a@b', '@', 'a @ b', "a {'@'} b", '@:x', '@.lower:x', '@:{x}', '@.x', '@:', '@: x', '}', '{}', '{a', 'a}', '{a b}', '{ a }', '{0}', '{-1}',
        "{'a", "{'a'}", "{''}", "{'|'}", '|', '| a', 'a |', 'a | | b', 'a | b', ' | ', 'a|b|c', '{a.b}', '{á}', '{$a}', '{a-b}', '{a$}', '\\{', '\\@', '\\|', 'a \\', '[0]', '%{a}', '{{a}}', '',
        'a\n|\nb', '{\na\n}', '100%', '$', "it's {a}", "{'\\''}", "{'\\u0041'}", "{'\\x'}"];
    seeds.forEach((s) => texts.add(s));
    const list = [...texts];
    const real = list.map((t) => {
        try { baseCompile(t, { onError: (e) => { throw e; } }); return true; } catch { return false; }
    });
    const res = run('python3', ['-c', [
        'import json, sys',
        `sys.path.insert(0, ${JSON.stringify(dir)})`,
        'import text_checks',
        'print(json.dumps([text_checks.compile_reason(t) is None for t in json.loads(sys.stdin.buffer.read())]))',
    ].join('\n')], {}, JSON.stringify(list));
    assert.equal(res.status, 0, res.stderr);
    const mine = JSON.parse(res.stdout);
    assert.ok(real.filter((x) => !x).length > 15, 'the list holds texts the compiler refuses');
    assert.deepEqual(list.filter((_, i) => mine[i] !== real[i]).map((t) => [t.slice(0, 120), real[list.indexOf(t)]]), []);
});

/* ── 5. the gate ────────────────────────────────────────────────────────── */

test('check.mjs reads the server text, the plural forms and the tags of one language', () => {
    const f = fixture();
    try {
        const check = () => JSON.parse(run('node', [script('check.mjs'), '--locale', 'es', '--json'], f.env).stdout);
        f.plan('export', '--force');
        answerAll(f);
        f.plan('take');
        assert.deepEqual(check().failures, [], 'a finished language is clean');
        const page = f.page();
        writeFileSync(f.file('locales/es/demo.json'), JSON.stringify({ ...page, 'demo.days': 'Quedan {n} días', 'demo.rich': 'Abra <em>esto</em>.' }));
        const server = json(path.join(f.tmp, 'lang/es.json'));
        const plural = Object.keys(server).find((k) => k.startsWith('{1}'));
        writeFileSync(path.join(f.tmp, 'lang/es.json'), JSON.stringify({ [plural]: 'Tiene tareas.|[2,*] Tiene :count tareas.', Gone: 'Fuera' }));
        const found = check().failures.map((x) => `${x.code} ${x.key}`).sort();
        assert.deepEqual(found, [
            'C1-missing lang:Enter a name.', 'C10-tags demo:demo.rich', 'C2-orphan lang:Gone', 'C9-plural demo:demo.days', `C9-plural lang:${plural}`,
        ].sort());
        writeFileSync(path.join(f.tmp, 'lang/es.json'), JSON.stringify({ ...server, [plural]: '{1} Una tarea.|[2,*] Varias tareas.' }));
        assert.ok(check().failures.some((x) => x.code === 'C3-placeholder' && x.key === `lang:${plural}`));
    } finally {
        f.clean();
    }
});

/* ── 6. the models in use, the self-tests ───────────────────────────────── */

test('a model that is out of use is chosen for no language, and one edit with --write brings it back', () => {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-plan-table-'));
    try {
        const table = json(script('model_table.json'));
        const chosen = (t) => Object.values(t.languages).reduce((a, r) => ({ ...a, [r.chosen]: (a[r.chosen] ?? 0) + 1 }), {});
        assert.equal(table.rule.best_model, 'claude-opus-5-6');
        assert.deepEqual(chosen(table), { 'claude-sonnet-5-6': 4, 'claude-opus-5-6': 71 });
        const file = path.join(tmp, 'table.json');
        writeFileSync(file, JSON.stringify({ ...table, rule: { ...table.rule, best_model: 'claude-fable-5-2', not_used: [] } }));
        assert.equal(run('python3', [script('model_table.py'), '--check', '--table', file]).status, 1, 'the stored choices no longer fit the rule');
        const res = run('python3', [script('model_table.py'), '--write', '--table', file]);
        assert.equal(res.status, 0, res.stdout);
        assert.deepEqual(chosen(json(file)), { 'claude-sonnet-5-6': 4, 'claude-opus-5-6': 7, 'claude-fable-5-2': 64 });
        writeFileSync(file, JSON.stringify({ ...table, rule: { ...table.rule, best_model: 'claude-fable-5-2' } }));
        assert.match(run('python3', [script('model_table.py'), '--check', '--table', file]).stdout, /also in rule.not_used/);
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});

test('the plan road imports no provider, and its self-tests pass', () => {
    const source = readFileSync(script('plan_run.py'), 'utf8');
    assert.doesNotMatch(source, /anthropic|openai|requests|urllib|http\.client|make_provider|api_key/i);
    for (const name of ['plan_run.py', 'translate_catalog.py', 'import_translated.py']) {
        const res = run('python3', [script(name), '--self-test']);
        assert.equal(res.status, 0, `${name}\n${res.stdout.slice(-1500)}${res.stderr.slice(-1500)}`);
    }
});

// node --experimental-vm-modules --test tests/js/i18nAwaiting.test.mjs
//
// The list of text that waits (scripts/i18n/awaiting.mjs) is true for each language. A finished
// language stays finished; a new English text is named under it; the follow-up run of
// scripts/i18n/plan_run.py takes exactly the named texts. Runs on a small copy. DB-free.
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

test('a finished language lacks nothing, and a new English text is named under it for the follow-up run', () => {
    const tmp = mkdtempSync(path.join(os.tmpdir(), 'i18n-awaiting-'));
    const i18n = path.join(tmp, 'resources/js/i18n');
    for (const d of ['locales/en', 'locales/es', 'locales/fr', 'glossary']) mkdirSync(path.join(i18n, d), { recursive: true });
    mkdirSync(path.join(tmp, 'lang'));
    copyFileSync(path.join(root, 'resources/js/i18n/locales.generated.js'), path.join(i18n, 'locales.generated.js'));
    writeFileSync(path.join(i18n, 'index.js'), '');
    const put = (rel, body) => writeFileSync(path.join(tmp, rel), JSON.stringify(body, null, 2) + '\n');
    const at = (rel) => `resources/js/i18n/${rel}`;
    put(at('locales/en/demo.json'), { a: 'Open the page', b: 'Close the page' });
    put(at('locales/es/demo.json'), { a: 'Abra la página', b: 'Cierre la página' });
    put(at('locales/fr/demo.json'), { a: 'Ouvrez la page' });
    put(at('en.json'), { app: { name: 'Statecraft' } });
    for (const c of ['es', 'fr']) put(at(`${c}.json`), { app: { name: 'Statecraft' } });
    put('lang/en.json', { 'Enter a name.': 'Enter a name.' });
    put('lang/es.json', { 'Enter a name.': 'Escriba un nombre.' });
    put('lang/fr.json', {});
    const env = { ...process.env, CGA_I18N_ROOT: tmp, PYTHONIOENCODING: 'utf-8' };
    const run = (cmd, args) => {
        const r = spawnSync(cmd, args, { cwd: root, encoding: 'utf8', env });
        assert.equal(r.status, 0, `${cmd} ${args.join(' ')}\n${r.stdout}${r.stderr}`);
        return r.stdout;
    };
    const list = () => {
        run(process.execPath, ['scripts/i18n/awaiting.mjs']);
        run(process.execPath, ['scripts/i18n/awaiting.mjs', '--check']);
        return JSON.parse(readFileSync(path.join(i18n, 'awaiting_translation.json'), 'utf8'));
    };

    const first = list();
    const nothing = { texts: 0, namespaces: [], keys: {}, root: [], server: [] };
    assert.deepEqual(first.finished, { es: nothing }, 'Spanish lacks nothing, so it is finished');
    assert.ok(first.waiting.languages.includes('fr') && !first.waiting.languages.includes('es'));

    // New English text: one key, one whole namespace, one root text, one server text.
    put(at('locales/en/demo.json'), { a: 'Open the page', b: 'Close the page', c: 'Print the page' });
    put(at('locales/en/extra.json'), { x: 'Add a photo' });
    put(at('en.json'), { app: { name: 'Statecraft', log_in: 'Log in' } });
    put('lang/en.json', { 'Enter a name.': 'Enter a name.', 'Enter a place.': 'Enter a place.' });
    const second = list();
    assert.deepEqual(second.finished, { es: { texts: 4, namespaces: ['extra.json'], keys: { 'demo.json': ['c'] }, root: ['app.log_in'], server: ['Enter a place.'] } });

    // The follow-up run, without --force, takes those four and no other text.
    const out = path.join(tmp, 'run');
    run('python', ['scripts/i18n/plan_run.py', 'export', '--locale', 'es', '--out', out]);
    const files = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? files(path.join(dir, e.name)) : [path.join(dir, e.name)]));
    const text = files(out).map((f) => readFileSync(f, 'utf8')).join('\n');
    for (const t of ['Print the page', 'Add a photo', 'Log in', 'Enter a place.']) assert.ok(text.includes(t), `${t} is in the run`);
    for (const t of ['Open the page', 'Close the page', 'Enter a name.']) assert.ok(!text.includes(t), `${t} is not in the run`);

    // Translated again: the entry is empty.
    put(at('locales/es/demo.json'), { a: 'Abra la página', b: 'Cierre la página', c: 'Imprima la página' });
    put(at('locales/es/extra.json'), { x: 'Añada una foto' });
    put(at('es.json'), { app: { name: 'Statecraft', log_in: 'Inicie sesión' } });
    put('lang/es.json', { 'Enter a name.': 'Escriba un nombre.', 'Enter a place.': 'Escriba un lugar.' });
    assert.deepEqual(list().finished, { es: nothing });
    rmSync(tmp, { recursive: true, force: true });
});

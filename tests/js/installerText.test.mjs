// node --experimental-vm-modules --test tests/js/installerText.test.mjs
//
// The words of the installers. They run before the app exists, so they are not read by the pages.
// The catalogue is locales/en/c_installer.json; scripts/i18n/installer_text.mjs writes the text
// files the scripts read. Pins: every line a script prints goes through txt with the English text
// of the catalogue, the text files are current, a language file is made and read, and a missing
// language or line falls back to English.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, readFileSync, readdirSync, writeFileSync, copyFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { build, consoleCanDraw, englishFile, languageFile, plain, stale, write } from '../../scripts/i18n/installer_text.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => readFileSync(path.join(root, p), 'utf8').replace(/\r\n/g, '\n');
const catalogue = JSON.parse(read('resources/js/i18n/locales/en/c_installer.json'));
const dir = (d) => readdirSync(path.join(root, d)).filter((f) => f.endsWith('.sh')).map((f) => `${d}/${f}`);

const SCRIPTS = ['get-started.sh', 'scripts/install-kiosk-display.sh', 'kiosk/screen-wait.sh',
    ...dir('scripts/install'), ...dir('scripts/install/usb'), ...dir('scripts/install/pi'), ...dir('scripts/install/cloud')];

// Lines that stay outside the catalogue. Each one has its reason.
const ALLOWED = new Map([
    ['scripts/install/cloud/first-boot.sh', 'It runs alone on a new cloud machine, before the code and the text files are there, and prints to the journal of the machine.'],
    // The tools that make the image: the maker of the image reads their lines, on the PC that builds it.
    ...['build-ready.sh', 'ready-db.sh', 'ready-root.sh', 'ready-pack.sh'].map((f) => [`scripts/install/usb/${f}`, 'It makes the image. Its lines are for the maker of the image.']),
    ['scripts/install/pi/ready-pi.sh', 'It makes the image. Its lines are for the maker of the image.'],
    ['scripts/install/usb/ready-start.sh', 'Its lines go to the log of the first start. The screen shows the words of ready-words.json (tests/js/readyWords.test.mjs).'],
    ['scripts/install/usb/ready-preload.sh', 'One start line of the system, before any language can be read.'],
]);

/** The end of a double-quoted shell string whose first character is at i, and its text with every $... taken out. */
function quoted(src, i) {
    let text = '';
    for (; src[i] !== '"' && i < src.length; i++) {
        if (src[i] === '\\') { text += src[i + 1]; i++; continue; }
        if (src[i] === '$' && (src[i + 1] === '(' || src[i + 1] === '{')) {
            const open = src[i + 1]; const close = open === '(' ? ')' : '}';
            let depth = 0; let q = null;
            for (i++; i < src.length; i++) {
                const c = src[i];
                if (c === '\\') { i++; continue; }
                if (q) { if (c === q) q = null; } else if (c === '"' || c === "'") q = c;
                else if (c === open) depth++;
                else if (c === close && --depth === 0) break;
            }
            text += '§'; continue;
        }
        const v = src.slice(i).match(/^\$([A-Za-z_]\w*|[\d*@#?])/);
        if (v) { text += '§'; i += v[0].length - 1; continue; }
        text += src[i];
    }
    return { end: i, text };
}
const SPEAKS = /(?<![\w-])(?:say|fail|die|stop|step|note|later|undone|bad|ok|is|begin|not_done|cannot|act|ask|make|gone|confirm)( +\S+)? +"/g;
/** What a script prints itself, with no txt call: prose of two words or more. */
export function rawLines(src) {
    const out = [];
    for (const m of src.matchAll(SPEAKS)) {
        const start = src.lastIndexOf('\n', m.index) + 1;
        if (/^\s*#/.test(src.slice(start, m.index))) continue;
        const { text } = quoted(src, m.index + m[0].length);
        for (const line of text.split('\n')) {
            // A command for the person to copy, and a printed command of a dry run, are not prose.
            // A command has spaces before it. Prose that starts with the name of a program is still prose.
            if (/^(\s+(docker|sudo|sh|bash|ssh)|\s*\$) /.test(line) || /^\s*# \S+$/.test(line) || line.includes('$ ')) continue;
            if (/[A-Za-z]{2,}[ ,.:;]+(?:\(|")?[A-Za-z]{2,}/.test(line.replace(/\[[^\]]*§[^\]]*\]/g, ''))) out.push(`${src.slice(0, m.index).split('\n').length}: ${line.slice(0, 120)}`);
        }
    }
    return out;
}

test('the scan finds a raw line and passes a line of the catalogue', () => {
    assert.equal(rawLines('say "Docker is not here."').length, 1);
    assert.equal(rawLines('  die 3 "the file $f is missing"').length, 1);
    assert.deepEqual(rawLines('say "[1/$N] $(txt S0_1_x "Docker is not here.") ($(elapsed))"'), []);
    assert.deepEqual(rawLines('# say "Docker is not here."\nsay "  docker compose restart"\nsay "# /etc/systemd/system/x.service"'), []);
    assert.equal(rawLines('not_done "docker is absent, so piper does not run."').length, 1);
    assert.equal(rawLines('say "# x.service is missing in $APP_DIR"').length, 1);
});

test('every line the installers print goes through txt', () => {
    const raw = SCRIPTS.filter((f) => !ALLOWED.has(f)).flatMap((f) => rawLines(read(f)).map((l) => `${f}:${l}`));
    assert.deepEqual(raw, [], 'Print it with txt KEY "English", add KEY to c_installer.json and run node scripts/i18n/installer_text.mjs');
    for (const f of ALLOWED.keys()) assert.ok(SCRIPTS.includes(f), f);
    // The help of the cloud scripts is printed line by line through txt: no block of text, and no option text of a provider in a variable.
    for (const f of dir('scripts/install/cloud').filter((x) => !ALLOWED.has(x))) assert.doesNotMatch(read(f), /cat <<|USAGE_MORE/, f);
    assert.equal(Object.keys(catalogue).filter((k) => k.startsWith('S0_1_cloud_usage_')).length, 21);
    // The Windows scripts: a text of three words or more after a word that prints.
    for (const f of ['get-started.ps1', 'scripts/install/windows/install-windows.ps1']) {
        const loud = read(f).split('\n').filter((l) => !/^\s*#/.test(l)
            && /\b(?:Say|Write-Host|Stop-Run \d|Step \d+ '\w+'|return|throw) *\(?["'][^"'\n]*[A-Za-z]{2,} [A-Za-z]{2,} [A-Za-z]{2,}/.test(l));
        assert.deepEqual(loud, [], f);
    }
});

const unescape = (t) => t.replace(/\\(["$`\\])/g, '$1');
const CALL = /(?:txt|txt_plain|menu_title|screen_word)\s+(S0_[01]_\w+)\s+"((?:[^"\\]|\\.)*)"((?:\s+'\{\w+\}'\s+"(?:[^"\\]|\\.)*")*)/g;
const psCalls = (src) => [...src.matchAll(/\bTxt\s+'(S0_\w+)'\s+'((?:[^']|'')*)'/g)].map((m) => [m[1], m[2].replaceAll("''", "'")]);

test('the English text in each script is the text of the catalogue', () => {
    let calls = 0;
    for (const f of SCRIPTS) {
        for (const [, key, text] of read(f).matchAll(CALL)) {
            calls++;
            assert.ok(key in catalogue, `${f}: ${key} is not in c_installer.json`);
            assert.equal(unescape(text), plain(catalogue[key]), `${f}: the fallback of ${key}`);
        }
    }
    for (const f of ['get-started.ps1', 'scripts/install/windows/install-windows.ps1']) {
        for (const [key, text] of psCalls(read(f))) {
            calls++;
            assert.ok(key in catalogue, `${f}: ${key} is not in c_installer.json`);
            assert.equal(text, plain(catalogue[key]), `${f}: the fallback of ${key}`);
        }
    }
    assert.ok(calls > 650, `only ${calls} calls were found`);
});

test('the text files of the installers are current', () => {
    const { differ, extra } = stale(build());
    assert.deepEqual([...differ, ...extra], [], 'Run: node scripts/i18n/installer_text.mjs');
    for (const [key, text] of Object.entries(catalogue)) {
        assert.match(key, /^S0_[01]_\w+$/);
        assert.ok(!/[\r\n]/.test(text) && text.trim() !== '', key);
    }
});

test('a language file keeps its first lines, leaves out a line with other words in braces, and says what a console can draw', () => {
    const english = { S0_1_a: 'Part {N}', S0_1_b: "a {'|'} b", S0_1_c: 'Done.' };
    const text = languageFile('es', { name: 'Español', dir: 'ltr' }, english, { S0_1_a: 'Parte {M}', S0_1_b: "x {'|'} y", S0_1_c: 'Hecho.\n' });
    assert.match(text, /^# lang=es\n# name=Español\n# dir=ltr\n# console=yes\n/);
    assert.ok(!text.includes('S0_1_a='));
    assert.ok(text.endsWith('S0_1_b=x | y\nS0_1_c=Hecho.\n'));
    assert.match(languageFile('ar', { name: 'x', dir: 'rtl' }, english, { S0_1_c: 'تم.' }), /# dir=rtl\n# console=no/);
    assert.equal(languageFile('fr', undefined, english, {}), null);
    assert.equal(consoleCanDraw(['señal, façon']), true);
    assert.equal(consoleCanDraw(['čeština']), false);
});

test('the English file keeps its comments, drops a retired key and puts a new key after its neighbour', () => {
    assert.equal(englishFile('# Head\nS0_1_a=old\nS0_1_x=gone\n# Next\nS0_1_c=C\n', { S0_1_a: 'A', S0_1_b: 'B', S0_1_c: 'C' }),
        '# Head\nS0_1_a=A\nS0_1_b=B\n# Next\nS0_1_c=C\n');
});

// The rest runs the shell functions. Every host that installs has bash; a host with none skips.
let bash = true;
try { execFileSync('bash', ['-c', 'true']); } catch { bash = false; }
const posix = (p) => p.replaceAll('\\', '/').replace(/^([A-Za-z]):/, (_, d) => `/${d.toLowerCase()}`);
const box = () => {
    const w = mkdtempSync(path.join(tmpdir(), 'installer-text-'));
    mkdirSync(path.join(w, 'scripts/install'), { recursive: true });
    for (const f of ['setup_txt.sh', 'setup_text.env']) copyFileSync(path.join(root, 'scripts/install', f), path.join(w, 'scripts/install', f));
    const files = new Map([
        ['setup_text.es.env', languageFile('es', { name: 'Español', dir: 'ltr' }, catalogue, { S0_1_ready: '¡Listo! Abra {URL}', S0_1_screen_starting: 'Esta caja <arranca>', S0_1_stick_menu_try: 'Probar Statecraft', S0_1_step1: '[1/5] Comprobando Docker...' })],
        ['setup_text.ar.env', languageFile('ar', { name: 'العربية', dir: 'rtl' }, catalogue, { S0_1_screen_starting: 'هذا الجهاز يبدأ', S0_1_stick_menu_try: 'جرّب' })],
    ]);
    for (const [n, t] of files) writeFileSync(path.join(w, 'scripts/install', n), t);
    return w;
};
const run = (script, env = {}) => execFileSync('bash', ['-c', script], { env: { PATH: process.env.PATH, TERM: 'xterm', ...env }, encoding: 'utf8' });

test('setup_txt.sh prints the language of the person, and English for the rest', { skip: !bash }, () => {
    const w = posix(box());
    const say = (line, env) => run(`SETUP_TXT_DIR=${w}/scripts/install; SETUP_TXT_ENV=${w}/.env; . ${w}/scripts/install/setup_txt.sh; ${line}`, env);
    const ready = `txt S0_1_ready "Ready! Open {URL}" '{URL}' "http://x/a&b"`;
    assert.equal(say(ready), 'Ready! Open http://x/a&b');
    assert.equal(say(ready, { CGA_SETUP_LANG: 'es' }), '¡Listo! Abra http://x/a&b');
    assert.equal(say(ready, { CGA_SETUP_LANG: 'xx' }), 'Ready! Open http://x/a&b');
    assert.equal(say(ready, { CGA_SETUP_LANG: '../es' }), 'Ready! Open http://x/a&b');
    assert.equal(say('txt S0_1_step5 "fallback"', { CGA_SETUP_LANG: 'es' }), plain(catalogue.S0_1_step5));
    writeFileSync(path.join(w.replace(/^\/([a-z])\//, '$1:/'), '.env'), 'A=1\nCGA_SETUP_LANG=es\n');
    assert.equal(say(ready), '¡Listo! Abra http://x/a&b', 'the settings file names the language');
    // A boot menu draws ASCII only, and the plain console of Linux only a part of the letters.
    const title = 'txt_plain S0_1_stick_menu_try "Try Statecraft (no change to this PC)"';
    assert.equal(say(title, { CGA_SETUP_LANG: 'es' }), 'Probar Statecraft');
    assert.equal(say(title, { CGA_SETUP_LANG: 'ar' }), 'Try Statecraft (no change to this PC)');
    assert.equal(say('txt S0_1_screen_starting "x"', { CGA_SETUP_LANG: 'ar', TERM: 'linux' }), 'This box is starting');
});

test('get-started.sh takes the language of the computer or of --lang, and prints English for the rest', { skip: !bash }, () => {
    const w = posix(box());
    const src = read('get-started.sh');
    const cut = src.slice(src.indexOf('TXT_CACHE=""\n'), src.indexOf('# Read a line from the TERMINAL'));
    const body = `BOOT=0; BOOT_UNIT=; HOST_UNITS=; APP_DIR=${w}; say() { echo "$*"; }; has_tty() { false; }; ask() { :; }\n${cut}\nchoose_language; txt S0_1_step1 "x"; echo; txt S0_1_step3 "x"`;
    assert.equal(run(`set -euo pipefail\n${body}`), `[1/5] Checking Docker...\n${plain(catalogue.S0_1_step3)}`);
    assert.equal(run(`set -euo pipefail\n${body}`, { LANG: 'es_MX.UTF-8' }), `[1/5] Comprobando Docker...\n${plain(catalogue.S0_1_step3)}`);
    assert.equal(run(`set -euo pipefail\nSETUP_LANG=es\n${body}`), `[1/5] Comprobando Docker...\n${plain(catalogue.S0_1_step3)}`);
    assert.equal(run(`set -euo pipefail\n${body}`, { CGA_SETUP_LANG: 'xx' }), `[1/5] Checking Docker...\n${plain(catalogue.S0_1_step3)}`);
    // A person at the terminal is asked once and can choose English or another language.
    const asked = body.replace('has_tty() { false; }; ask() { :; }', 'has_tty() { true; }; ask() { printf "%s" "$ANSWER"; }');
    assert.match(run(`set -euo pipefail\nANSWER=es\n${asked}`), /^Languages: en English, .*es Español\n\[1\/5\] Comprobando/);
    assert.match(run(`set -euo pipefail\nANSWER=qq\n${asked}`), /There are no lines in qq\. The language stays en\.\n\[1\/5\] Checking/);
    // The last line of the text file is found as fast as the first (15 seconds with a cut from the front).
    assert.doesNotMatch(src, /\$\{TXT_CACHE#/);
    const last = read('scripts/install/setup_text.env').trimEnd().split('\n').pop();
    assert.equal(run(`set -euo pipefail\n${body.replace(/choose_language;.*$/, '')}\ntxt ${last.slice(0, last.indexOf('='))} "x"`), last.slice(last.indexOf('=') + 1));
    assert.match(src, /set_env CGA_SETUP_LANG "\$SETUP_LANG"/, 'the choice is kept for the next runs');
});

test('the start page of the screen has the language and the direction of the box', { skip: !bash }, () => {
    const w = posix(box());
    const page = (words) => Buffer.from(run(`SCREEN_WORDS=${words}; . ${posix(root).replaceAll(' ', '\\ ')}/kiosk/screen-wait.sh; screen_starting_url`).split('base64,')[1], 'base64').toString('utf8');
    assert.match(page(''), /<html lang="en" dir="ltr">.*<title>This box is starting<\/title>/s);
    assert.match(page(`${w}/scripts/install/setup_text.es.env`), /<html lang="es" dir="ltr">.*<h1>Esta caja &lt;arranca&gt;<\/h1><p>The screen opens by itself/s);
    assert.match(page(`${w}/scripts/install/setup_text.ar.env`), /<html lang="ar" dir="rtl">/);
});

test('writing the files puts one file for each language and removes a retired one', () => {
    const out = mkdtempSync(path.join(tmpdir(), 'installer-out-'));
    writeFileSync(path.join(out, 'setup_text.zz.env'), 'S0_1_a=x\n');
    const done = write(new Map([['setup_text.env', 'S0_1_a=A\n'], ['setup_text.es.env', 'S0_1_a=B\n']]), out);
    assert.deepEqual(done, { differ: ['setup_text.env', 'setup_text.es.env'], extra: ['setup_text.zz.env'] });
    assert.deepEqual(readdirSync(out).sort(), ['setup_text.env', 'setup_text.es.env']);
});

// The Windows script. It runs where PowerShell 7 is; a host with none skips.
let pwsh = true;
try { execFileSync('pwsh', ['-NoProfile', '-Command', 'exit 0']); } catch { pwsh = false; }

test('get-started.ps1 takes the language of -Lang or of the answer, and prints English for the rest', { skip: !pwsh }, () => {
    const w = box();
    const src = read('get-started.ps1');
    const cut = src.slice(src.indexOf('function Say('), src.indexOf('function Set-EnvValue('));
    assert.ok(cut.includes('function Txt(') && cut.includes('function Choose-Language') && cut.includes('function Get-EnvValue('));
    const ps = (head, tail, env = {}) => {
        const file = path.join(w, 'run.ps1');
        writeFileSync(file, `$Lang = ''; $Rederive = $false\n${head}\n${cut}\nfunction Say([string]$msg) { [Console]::Out.WriteLine($msg) }\n${tail}\n`);
        return execFileSync('pwsh', ['-NoProfile', '-File', file], { cwd: w, env: { ...process.env, CGA_SETUP_LANG: '', ...env }, encoding: 'utf8' }).replace(/\r\n/g, '\n').trim();
    };
    const lines = "[Console]::OutputEncoding = [System.Text.Encoding]::UTF8; Say (Txt 'S0_1_step1' 'x'); Say (Txt 'S0_1_step3' 'x'); Say (Txt 'S0_1_none' 'Open {URL}' @{ URL = 'http://x' })";
    const english = `[1/5] Checking Docker...\n${plain(catalogue.S0_1_step3)}\nOpen http://x`;
    assert.equal(ps('', lines), english);
    assert.equal(ps("$Lang = 'es'", lines), `[1/5] Comprobando Docker...\n${plain(catalogue.S0_1_step3)}\nOpen http://x`);
    assert.equal(ps('', lines, { CGA_SETUP_LANG: 'es' }), `[1/5] Comprobando Docker...\n${plain(catalogue.S0_1_step3)}\nOpen http://x`);
    assert.equal(ps("$Lang = 'xx'", lines), english);
    assert.equal(ps("$Lang = '..\\es'", lines), english);
    // A person at the first install is asked once and can choose a language that has lines.
    const asked = (answer) => ps('', `function Ask([string]$prompt, [string]$default) { return '${answer}' }\nChoose-Language\n${lines}`);
    assert.match(asked('es'), /^Languages: en English, .*es Español\n\[1\/5\] Comprobando/);
    assert.match(asked('qq'), /There are no lines in qq\. The language stays \w[\w-]*\.\n\[1\/5\] /);
    // A box that has its settings file is not asked again: the kept language is read.
    writeFileSync(path.join(w, '.env'), 'A=1\nCGA_SETUP_LANG=es\n');
    assert.equal(ps('', `function Ask([string]$prompt, [string]$default) { throw 'asked' }\nChoose-Language\n${lines}`), `[1/5] Comprobando Docker...\n${plain(catalogue.S0_1_step3)}\nOpen http://x`);
    assert.match(src, /Set-EnvValue 'CGA_SETUP_LANG' \$script:SetupLang/, 'the choice is kept for the next runs');
});

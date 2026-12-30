// The words of the USB installer and of the page "This box is getting ready" (scripts/install/usb/ready-words.json).
// Every language holds every text, so no screen shows English to a person who chose another language.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (f) => readFileSync(new URL('../../scripts/install/usb/' + f, import.meta.url), 'utf8');
const book = JSON.parse(read('ready-words.json'));
const page = read('ready-page.html');
const status = read('ready-status.py');
const marks = (s) => (s.match(/\{[A-Z]+\}/g) || []).sort().join();

test('every language of the installer holds every text, with its marks', () => {
    const en = book.words.en;
    assert.deepEqual(book.languages.map((l) => l.code).sort(), Object.keys(book.words).sort());
    for (const [lang, words] of Object.entries(book.words)) {
        assert.deepEqual(Object.keys(words).sort(), Object.keys(en).sort(), lang);
        for (const key of Object.keys(en)) {
            assert.ok(words[key].trim(), `${lang} ${key} is empty`);
            assert.equal(marks(words[key]), marks(en[key]), `${lang} ${key}`);
            if (lang !== 'en' && en[key].length > 24) assert.notEqual(words[key], en[key], `${lang} ${key} is English`);
        }
    }
});

test('the installer page has no text that the book of words lacks', () => {
    const block = page.match(/var EN = (\{[\s\S]*?\n  \});/)[1];
    const own = new Function('return ' + block)();
    for (const [key, text] of Object.entries(own)) assert.equal(book.words.en[key], text, key);
    for (const [, key] of page.matchAll(/\bw\("([a-z_]+)"/g)) assert.ok(key.endsWith('_') || own[key], key);
});

test('the getting-ready page takes each text from the book of words', () => {
    const script = status.slice(status.indexOf('PAGE = r"""'));
    for (const [, key] of script.matchAll(/\bw\("(st_[a-z0-9]+)"[,)]/g)) assert.ok(book.words.en[key], key);
    for (const key of ['st_network', 'st_docker', 'st_database', 'st_parts', 'st_voice', 'st_done', 'st_sub1', 'st_sub5']) assert.ok(book.words.en[key], key);
    assert.doesNotMatch(script, /textContent="[A-Za-z]/);
});

test('the installer and the first start use one number for the memory that the full install needs', () => {
    const min = read('ready-server.py').match(/^FULL_MIN_MB = (\d+)$/m)[1];
    assert.ok(read('ready-start.sh').includes(`"$HOST_MB" -lt ${min} ]`));
    assert.match(page, /v === "full" && !opts\.full_fits/);
});

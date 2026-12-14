// node --test tests/js/textTranslation.test.mjs
//
// Lane text-translation (W-0637). Every c_personal.ttr_ key the translation pages use is in the
// English catalogue, and no ttr_ key text has an em-dash.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const root = new URL('../../', import.meta.url);
const FILES = [
    'resources/js/Components/Media/TranslatePanel.vue',
    'resources/js/Pages/Personal/ContentTranslation.vue',
    'resources/js/Pages/Personal/ContentGlossary.vue',
];

test('every ttr key the pages use is in the catalogue', async () => {
    const keys = JSON.parse(await readFile(new URL('resources/js/i18n/locales/en/c_personal.json', root), 'utf8'));
    let used = 0;
    for (const file of FILES) {
        const text = await readFile(new URL(file, root), 'utf8');
        for (const m of text.matchAll(/c_personal\.(ttr_[a-z_]+)/g)) {
            used++;
            assert.equal(typeof keys[m[1]], 'string', `${file}: missing c_personal.${m[1]}`);
        }
    }
    assert.ok(used > 40, 'the pages were read');
    for (const [key, value] of Object.entries(keys)) {
        if (key.startsWith('ttr_')) assert.ok(!value.includes('—'), `${key} has an em-dash`);
    }
});

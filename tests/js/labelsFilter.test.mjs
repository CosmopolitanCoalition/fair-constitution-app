// Labels, tags and projects (W-0604): the one filter sits on each of the five list pages, each page
// sends the chosen label to the server, and every word the label screens show is in the language file.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const LISTS = { Notes: 'note', Tasks: 'task', Contacts: 'contact', Inbox: 'mail', Media: 'media' };

test('each of the five list pages holds the one label filter and the labels of each row', () => {
    for (const [page, kind] of Object.entries(LISTS)) {
        const src = read(`resources/js/Pages/Personal/${page}.vue`);
        assert.match(src, /import LabelFilter from '@\/Components\/Labels\/LabelFilter\.vue'/, `${page} imports the filter`);
        assert.match(src, /<LabelFilter v-model="labelId"( class="car-hide")? \/>/, `${page} shows the filter (hidden in a car on Tasks, lane F29-W3)`);
        // The media page keeps the labels of a file in the menu of the file (operator, 2026-12-31).
        const rows = page === 'Media' ? read('resources/js/Components/Personal/MediaItemMenu.vue') : src;
        assert.match(rows, new RegExp(`<ItemLabels[^>]* kind="${kind}"`), `${page} shows the labels of a row`);
    }
});

test('each list page sends the chosen label to the server and filters nothing by label in the browser', () => {
    for (const page of Object.keys(LISTS)) {
        const src = read(`resources/js/Pages/Personal/${page}.vue`);
        assert.match(src, /label_id/, `${page} sends label_id`);
        assert.match(src, /watch\(labelId, \(\) => /, `${page} reads the list again when the label changes`);
        assert.doesNotMatch(src, /\.filter\([^)]*labelId/, `${page} must not filter by label in the browser`);
    }
    assert.match(read('resources/js/Components/Labels/LabelFilter.vue'), /emit\('update:modelValue'/);
});

test('each list on the server narrows by the label in its own query', () => {
    for (const [file, kind] of Object.entries({ Notes: 'note', Tasks: 'task', Crm: 'contact', Mail: 'mail' })) {
        const src = read(`app/Http/Controllers/Personal/Api/${file}ApiController.php`);
        assert.ok(src.includes(`->narrow($q, (string) $r->user()->id, $r->query('label_id'), '${kind}')`), `${file} list`);
    }
    assert.ok(read('app/Http/Controllers/Personal/MediaController.php').includes('Labels::class)->media('));
});

test('every word of the label screens is in the English language file', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const files = ['Components/Labels/LabelFilter.vue', 'Components/Labels/ItemLabels.vue', 'Pages/Personal/Labels.vue', 'Pages/Personal/Project.vue'];
    const used = new Set();
    for (const file of files) {
        const src = read(`resources/js/${file}`);
        for (const [, key] of src.matchAll(/c_personal\.([a-z0-9_]+)'/g)) used.add(key);
        // Keys built from a kind or a section: lbl_kind_<kind>, lbl_kind_<kind>_many, lbl_sec_<section>.
        if (src.includes('lbl_kind_${')) for (const k of ['label', 'tag', 'project']) { used.add(`lbl_kind_${k}`); used.add(`lbl_kind_${k}_many`); }
        if (src.includes('lbl_sec_${')) for (const s of ['notes', 'tasks', 'contacts', 'mail', 'media']) used.add(`lbl_sec_${s}`);
    }
    assert.ok(used.size > 20, 'the reader found the keys');
    for (const key of used) assert.ok(typeof words[key] === 'string' && words[key] !== '', `c_personal.${key}`);
    // Plain words: no long dash in any label text.
    for (const [key, text] of Object.entries(words)) if (key.startsWith('lbl_')) assert.ok(!text.includes('—'), key);
});

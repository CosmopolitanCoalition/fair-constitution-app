// node --experimental-vm-modules --test tests/js/filingFiles.test.mjs
//
// Work row W-0936: a photo or a file with evidence or a brief. The pure part of the composer, and
// the fields of the advocate page and the docket of the case page.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

import { FILE_ACCEPT, FILE_FORMS, PHOTO_ACCEPT, fileProblem, filingBody, sizeParts, takesFile } from '../../resources/js/lib/filingFiles.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

test('W-0936 evidence and a brief take a file; a new case and a motion do not', () => {
    assert.deepEqual(FILE_FORMS, ['F-ADV-003', 'F-ADV-004']);
    assert.equal(takesFile('F-ADV-003'), true);
    assert.equal(takesFile('F-ADV-004'), true);
    assert.equal(takesFile('F-ADV-002'), false);
    assert.equal(takesFile('F-ADV-001'), false);
    // The server names the same two forms.
    assert.match(read('app/Services/Judiciary/FilingAttachments.php'), /FORMS = \['F-ADV-003', 'F-ADV-004'\]/);
});

test('W-0936 the page says the problem of a file before the upload starts', () => {
    const max = 1048576;
    assert.equal(fileProblem(null, max), null);
    assert.equal(fileProblem({ size: 0, type: 'image/png' }, max), 'empty');
    assert.equal(fileProblem({ size: max + 1, type: 'image/png' }, max), 'large');
    assert.equal(fileProblem({ size: 10, type: 'text/html' }, max), 'kind');
    assert.equal(fileProblem({ size: 10, type: 'application/zip' }, max), 'kind');
    for (const type of ['image/jpeg', 'image/heic', 'application/pdf', 'text/plain', '']) {
        assert.equal(fileProblem({ size: 10, type }, max), null, type);
    }
    // No limit known: the server decides.
    assert.equal(fileProblem({ size: 10 ** 9, type: 'image/png' }, 0), null);
});

test('W-0936 the file rides with the filing only on a form that takes it', () => {
    const file = { name: 'IMG_0042.jpg', size: 10, type: 'image/jpeg' };
    assert.deepEqual(filingBody('F-ADV-003', 'A', 'B', file), { form_id: 'F-ADV-003', title: 'A', body: 'B', attachment: file });
    assert.deepEqual(filingBody('F-ADV-002', 'A', 'B', file), { form_id: 'F-ADV-002', title: 'A', body: 'B' });
    assert.deepEqual(filingBody('F-ADV-004', 'A', 'B', null), { form_id: 'F-ADV-004', title: 'A', body: 'B' });
});

test('W-0936 the size of a file reads in KB below one MB and in MB above', () => {
    assert.deepEqual(sizeParts(70), { key: 'size_kb', n: 1 });
    assert.deepEqual(sizeParts(204800), { key: 'size_kb', n: 200 });
    assert.deepEqual(sizeParts(2621440), { key: 'size_mb', n: 2.5 });
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_civic_courts.json'));
    for (const key of ['ff_size_kb', 'ff_size_mb', 'ff_take_photo', 'ff_choose_file', 'ff_remove', 'ff_problem_empty', 'ff_problem_large', 'ff_problem_kind', 'ff_list', 'ff_picture', 'ff_briefs', 'ff_legend', 'ff_hint', 'ff_chosen']) {
        assert.ok(words[key], key);
    }
});

test('W-0936 the advocate page has a camera field and a file field, and the case page shows the files', () => {
    const page = read('resources/js/Pages/Judiciary/AdvocateConsole.vue');
    const fields = page.match(/<input type="file"[^>]*>/g) ?? [];
    assert.equal(fields.length, 2);
    assert.match(fields[0], /:accept="PHOTO_ACCEPT"/);
    assert.match(fields[0], /capture="environment"/, 'a phone opens its camera');
    assert.match(fields[1], /:accept="FILE_ACCEPT"/);
    assert.doesNotMatch(fields[1], /capture/);
    assert.equal(PHOTO_ACCEPT, 'image/*');
    assert.match(FILE_ACCEPT, /application\/pdf/);
    assert.match(page, /v-if="takesAttachment"/);
    assert.match(page, /forceFormData: !!attachment\.value && takesAttachment\.value/);
    assert.match(page, /filingBody\(composerType\.value, filingForm\.title, filingForm\.body, attachment\.value\)/);
    assert.doesNotMatch(page, /type="password"/);

    const docket = read('resources/js/Pages/Judiciary/CaseDetail.vue');
    assert.equal((docket.match(/<FilingFiles :files="row\.attachments \?\? \[\]" \/>/g) ?? []).length, 2, 'evidence rows and brief rows');
    const files = read('resources/js/Components/Judiciary/FilingFiles.vue');
    assert.match(files, /<a :href="file\.href" target="_blank" rel="noopener" class="filing-files__link">\{\{ file\.name \}\}<\/a>/);
    assert.match(files, /:alt="t\('c_civic_courts\.ff_picture', \{ name: file\.name \}\)"/);
});

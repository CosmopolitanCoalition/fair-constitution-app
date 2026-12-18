// node --test tests/js/personalBareControls.test.mjs
//
// THE PERSONAL PAGES USE THE SHARED CONTROLS (W-0584, first half: page files A to L).
// Pins: no page file in resources/js/Pages/Personal whose name starts with A to L writes a plain
// <button>, <input>, <select> or <textarea> tag, except the few on the allow list below. Each
// entry on that list names the reason the shared component does not fit yet.
import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { parseTemplate, scanFolder, scanSource, walkElements } from '../../scripts/style/bare-controls.mjs';

const folder = fileURLToPath(new URL('../../resources/js/Pages/Personal', import.meta.url));
const mine = (name) => /^[A-L]/.test(name);

// One entry per kind of plain tag that stays. `has` is a piece of the opening tag, `count` is how
// many such tags the file holds. A new plain tag fails the test until it uses a shared component
// or gets an entry here with a reason.
const ALLOWED = [
    { file: 'Copies.vue', tag: 'select', has: 'rep-move-', count: 1,
      reason: 'The label of this select is hidden on purpose: it sits in a row of buttons. Field always draws its label.' },
    { file: 'Household.vue', tag: 'select', has: 'hro_rel_of', count: 1,
      reason: 'A select in a member row, named by aria-label. Field always draws its label.' },
    { file: 'Household.vue', tag: 'select', has: 'hh_role_of', count: 1,
      reason: 'A select in a member row, named by aria-label. Field always draws its label.' },
    { file: 'Jarvis.vue', tag: 'input', has: 'jarvis_say', count: 1,
      reason: 'The message box of the chat, named by aria-label. Field always draws its label.' },
    { file: 'ContentTranslation.vue', tag: 'textarea', has: 'ttr_line_label', count: 1,
      reason: 'A text box in a row of the translation table, named by aria-label. Field always draws its label.' },
    { file: 'CredentialHomes.vue', tag: 'select', has: 'crh-renew-', count: 1,
      reason: 'A select in a credential row, named by aria-labelledby. Field always draws its label.' },
    { file: 'DisplayScreens.vue', tag: 'select', has: 'lay_pick', count: 1,
      reason: 'A select on each tile of the screen layout, named by aria-label. Field always draws its label.' },
    { file: 'DisplayPicker.vue', tag: 'button', has: 'class="gst-tile"', count: 2,
      reason: 'A large person tile for a shared screen. Btn always adds the .btn look and has no tile variant.' },
    { file: 'DisplayPicker.vue', tag: 'button', has: 'class="dsp-key', count: 3,
      reason: 'A key of the PIN pad for a finger or a remote. Btn always adds the .btn look and has no key variant.' },
];

test('the scan finds plain tags and skips tags held by a shared component', () => {
    const page = [
        '<script setup>const a = 1;</script>',
        '<template>',
        '    <form>',
        '        <Field label="Name"><template #control="{ id }"><input :id="id" class="field-input"></template></Field>',
        '        <Btn type="submit" @click="() => a > 0">Save</Btn>',
        '        <button type="button">Plain</button>',
        '        <select><option>1</option></select>',
        '        <!-- <textarea></textarea> -->',
        '    </form>',
        '</template>',
    ].join('\n');
    const found = scanSource(page);
    assert.deepEqual(found.map((row) => [row.tag, row.line]), [['button', 6], ['select', 7]]);
    const names = walkElements(parseTemplate('<a :b="x > 1"><c/></a><d>')).map((element) => element.name);
    assert.deepEqual(names, ['a', 'c', 'd'], 'a ">" inside a quoted value does not end the tag');
});

test('page files A to L hold no plain control outside the allow list', () => {
    const rows = scanFolder(folder, { only: mine });
    assert.ok(rows.length >= 19, 'the page files were found');
    const extra = [];
    const seen = new Map(ALLOWED.map((entry) => [entry, 0]));
    for (const row of rows) {
        for (const control of row.controls) {
            const entry = ALLOWED.find((e) => e.file === row.file && e.tag === control.tag && control.open.includes(e.has));
            if (entry) seen.set(entry, seen.get(entry) + 1);
            else extra.push(`${row.file} line ${control.line}: ${control.open}`);
        }
    }
    assert.deepEqual(extra, [], 'use Btn, Field, CheckboxField or RadioGroup from resources/js/Components/Ui');
    for (const [entry, count] of seen) {
        assert.equal(count, entry.count, `${entry.file} <${entry.tag}> "${entry.has}": the allow list says ${entry.count}, the page has ${count}`);
        assert.ok(entry.reason.length > 20, 'each entry carries a reason');
    }
});

test('every plain control that stays has a name a screen reader can say', () => {
    for (const row of scanFolder(folder, { only: mine })) {
        for (const control of row.controls) {
            // A button is named by its own text. A field needs an id for its label or an aria-label.
            if (control.tag === 'button') continue;
            assert.match(control.open, /(aria-label|:id=|\sid=)/, `${row.file} line ${control.line} has a name`);
        }
    }
});

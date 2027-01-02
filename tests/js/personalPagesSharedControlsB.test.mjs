/**
 * Personal pages M to Z use the shared controls (W-0584, second half).
 *
 * The scan reads each page file in resources/js/Pages/Personal whose name starts with M to Z.
 * A control is "bare" when it is
 *   - a <button> tag (the shared one is Ui/Btn), or
 *   - an <input>, <select> or <textarea> that is not inside a Ui/Field.
 * Ui/CheckboxField and Ui/RadioGroup draw their own input, so a page that uses them has no tag to find.
 *
 * Before the move these pages held 279 bare controls (152 buttons, 90 inputs, 29 selects,
 * 8 textareas). The allow list below names each one that stays, with the reason.
 *
 * Run: node --test tests/js/personalPagesSharedControlsB.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const dir = fileURLToPath(new URL('../../resources/js/Pages/Personal/', import.meta.url));
const pages = readdirSync(dir).filter(name => /^[M-Z].*\.vue$/.test(name)).sort();

/** Each entry: the page, the tag, a piece of text found in that tag, and why the tag stays. */
const ALLOWED = [
    { page: 'Posts.vue', tag: 'select', has: "c_personal.cpo_narrow", why: 'A small menu in a row of buttons. It has an aria-label and no visible label, and Ui/Field always shows a label. It carries the shared class "select".' },
    { page: 'Sound.vue', tag: 'input', has: 'choose(SCREEN)', why: 'A radio whose label holds two lines of text. Ui/RadioGroup takes one plain line for each choice.' },
    { page: 'RoutineEditor.vue', tag: 'input', has: 'type="file"', why: 'A visually hidden file input inside a label drawn as a button. Ui/Btn cannot open a file chooser.' },
    { page: 'Settings.vue', tag: 'input', has: 'id="set-search"', why: 'The settings search bar: an icon and a field with a hidden label in one bar. Ui/Field always shows a label. It carries the shared class "input".' },
    { page: 'TwoNodeCheck.vue', tag: 'textarea', has: 'id="tnc-export-text"', why: 'A read-only copy box under a card that already shows its title; its label is screen-reader only. Ui/Field always shows a label.' },
    { page: 'Sound.vue', tag: 'input', has: 'choose(s.id)', why: 'A radio whose label holds a name, a pill and a status line, with two buttons in the same row. Ui/RadioGroup takes one plain line for each choice.' },
];

/** The index just past the ">" that ends the tag starting at `from`. Quoted text may hold ">". */
function tagEnd(text, from) {
    let quote = null;
    for (let i = from + 1; i < text.length; i++) {
        const c = text[i];
        if (quote) { if (c === quote) quote = null; } else if (c === '"' || c === "'") quote = c; else if (c === '>') return i + 1;
    }
    return text.length;
}

/** Every bare control in one page: [{ tag, text, line }]. */
function bareControls(source) {
    const start = source.indexOf('<template>');
    const template = source.slice(start, source.lastIndexOf('</template>'));
    // The stretches of the template that sit inside a Ui/Field.
    const fields = [];
    for (const m of template.matchAll(/<Field[\s>]/g)) fields.push([m.index, template.indexOf('</Field>', m.index)]);
    const found = [];
    for (const m of template.matchAll(/<(button|input|select|textarea)[\s>/]/g)) {
        const tag = m[1];
        if (tag !== 'button' && fields.some(([a, b]) => m.index > a && m.index < b)) continue;
        const text = template.slice(m.index, tagEnd(template, m.index));
        found.push({ tag, text, line: source.slice(0, start + m.index).split('\n').length });
    }
    return found;
}

const allowedFor = (page, control) => ALLOWED.find(a => a.page === page && a.tag === control.tag && control.text.includes(a.has));

test('the scan covers the pages M to Z', () => {
    assert.ok(pages.length >= 24, `found ${pages.length} pages`);
    for (const name of ['Media.vue', 'Messages.vue', 'Security.vue', 'Voice.vue']) assert.ok(pages.includes(name), name);
});

test('the scan finds a bare control when there is one', () => {
    const sample = '<template>\n<div><button>a</button><Field label="x"><template #control="{ id }"><input :id="id" @keyup="a > b"></template></Field><select></select><Btn>b</Btn></div>\n</template>';
    assert.deepEqual(bareControls(sample).map(c => c.tag), ['button', 'select']);
});

test('no page M to Z holds a bare control outside the allow list', () => {
    const bare = [];
    for (const page of pages) {
        for (const control of bareControls(readFileSync(dir + page, 'utf8'))) {
            if (!allowedFor(page, control)) bare.push(`${page}:${control.line} <${control.tag}>`);
        }
    }
    assert.deepEqual(bare, [], 'use Ui/Btn, Ui/Field, Ui/CheckboxField or Ui/RadioGroup, or add the tag to ALLOWED with a reason');
});

test('every allow-list entry has a reason and still matches one tag', () => {
    for (const entry of ALLOWED) {
        assert.ok(entry.why.length > 20, `${entry.page} ${entry.has}: reason`);
        const hits = bareControls(readFileSync(dir + entry.page, 'utf8')).filter(c => c.tag === entry.tag && c.text.includes(entry.has));
        assert.equal(hits.length, 1, `${entry.page} ${entry.has}`);
    }
});

test('a control inside a Field carries the shared class and the id of its label', () => {
    for (const page of pages) {
        const source = readFileSync(dir + page, 'utf8');
        const template = source.slice(source.indexOf('<template>'), source.lastIndexOf('</template>'));
        for (const m of template.matchAll(/<Field[\s>]/g)) {
            const block = template.slice(m.index, template.indexOf('</Field>', m.index));
            // WeightInput is the shared number field for a weight: one input with the shared class.
            const at = block.search(/<(input|select|textarea|WeightInput)[\s>]/);
            assert.ok(at >= 0, `${page}: a Field with no control`);
            const tag = block.slice(at, tagEnd(block, at));
            // The slot's id may be renamed where the page script already holds an \`id\` (ServiceSetup.vue: { id: fid }).
            const slotId = block.match(/#control="\{\s*id:\s*(\w+)/)?.[1] ?? 'id';
            assert.ok(tag.includes(`:id="${slotId}"`), `${page}: ${tag.slice(0, 60)}`);
            // WeightInput puts the shared class on its own input (Components/Ui/WeightInput.vue).
            if (!tag.startsWith('<WeightInput')) assert.match(tag, /class="(field-input|select)[ "]/, `${page}: ${tag.slice(0, 60)}`);
        }
    }
});

test('every key field stays a text field', () => {
    // A password field is for an account password only. A key, a token or a PIN is never type=password.
    for (const page of pages) {
        const source = readFileSync(dir + page, 'utf8');
        for (const m of source.matchAll(/<input[^>]*type="password"[^>]*>/g)) {
            assert.match(m[0], /autocomplete="current-password"/, `${page}: ${m[0].slice(0, 80)}`);
        }
    }
});

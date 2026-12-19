/*
 * Lane N1: the field lists of the assistant's general form tool are read from the form handlers
 * (scripts/assistant/derive_form_fields.mjs). This test fails when a handler reads a new key, or
 * no longer reads one, and app/Services/Assistant/Forms/derived_fields.php was not written again.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { derive, render, OUT } from '../../scripts/assistant/derive_form_fields.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const forms = derive();

test('the derived field lists are in step with the form handlers', () => {
    const onDisk = readFileSync(join(ROOT, OUT), 'utf8').replace(/\r\n/g, '\n');
    assert.equal(onDisk, render(forms), 'Run: node scripts/assistant/derive_form_fields.mjs');
});

test('every form with a handler has a derived list, and each field is well formed', () => {
    const registry = readFileSync(join(ROOT, 'app/Domain/Forms/FormRegistry.php'), 'utf8');
    const handled = [...registry.slice(registry.indexOf('const HANDLERS')).matchAll(/'(F-[A-Z]+-\d{3})'\s*=>\s*Handlers\\/g)].map(m => m[1]);
    assert.ok(handled.length > 150);
    assert.deepEqual(Object.keys(forms), handled);
    for (const [id, form] of Object.entries(forms)) {
        assert.ok(['community', 'organization', 'court'].includes(form.place), id);
        const names = form.fields.map(f => f.name);
        assert.equal(new Set(names).size, names.length, id + ' lists a field twice');
        for (const f of form.fields) {
            assert.ok(['text', 'longtext', 'id', 'boolean', 'choice', 'list', 'number', 'object'].includes(f.type), id + ' ' + f.name);
            assert.ok(['typed', 'in_front', 'choice'].includes(f.source), id + ' ' + f.name);
            assert.equal(f.type === 'choice', Array.isArray(f.choices) && f.choices.length > 0, id + ' ' + f.name);
            assert.ok(f.label.trim() !== '', id + ' ' + f.name);
            for (const other of Object.keys({ ...(f.only_when || {}), ...(f.needed_when || {}) })) assert.ok(names.includes(other), id + ' ' + f.name + ' depends on ' + other);
        }
    }
});

test('the reading finds what the handlers check', () => {
    const by = id => Object.fromEntries(forms[id].fields.map(f => [f.name, f]));
    // A value the handler refuses to do without, and a fixed list it checks.
    assert.equal(by('F-JDG-013').reason.required, true);
    assert.deepEqual(by('F-JDG-014').ruling.choices, ['granted', 'denied', 'admitted', 'excluded']);
    // The id the page takes from the item in front.
    assert.equal(by('F-JDG-011').case_id.source, 'in_front');
    // A form whose fields depend on the action: one group of fields for each action.
    const motion = by('F-ORG-012');
    assert.deepEqual(motion.action.choices, ['propose', 'vote', 'close', 'set_household_rules']);
    assert.equal(motion.action.required, true);
    assert.deepEqual(motion.text.only_when, { action: ['propose'] });
    assert.deepEqual(motion.value.only_when, { action: ['vote'] });
    // A key read in a method the handler passes its payload to.
    assert.ok('legislature_id' in by('F-LEG-003'));
    assert.ok('law_text' in by('F-LEG-003'));
});

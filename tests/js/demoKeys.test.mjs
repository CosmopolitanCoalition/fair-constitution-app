// node --test tests/js/demoKeys.test.mjs
//
// W-0828 display-only demo. Every i18n key the PHP generator can return exists in the English
// c_demo catalog, and every placeholder an activity or organization key uses gets a param.
// The PHP file is read as text: its key lists are class constants with quoted 'demo_' literals.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const php = await readFile(new URL('../../app/Services/Demo/Display/DemoDisplay.php', import.meta.url), 'utf8');
const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_demo.json', import.meta.url), 'utf8'));

// A literal that ends in '_' is a prefix the generator joins to a name ('demo_dept_' . name), not a key.
const phpKeys = [...new Set([...php.matchAll(/'(demo_[a-z0-9_]+)'/g)].map((m) => m[1]))].filter((k) => !k.endsWith('_'));

test('the generator names keys at all (instrument check)', () => {
    assert.ok(phpKeys.length >= 30, `only ${phpKeys.length} keys found`);
    for (const k of ['demo_role_head', 'demo_note_made_up', 'demo_note_population_not_measured', 'demo_activity_vote_held']) {
        assert.ok(phpKeys.includes(k), k);
    }
});

test('every key the generator can return has English text', () => {
    const missing = phpKeys.filter((k) => typeof en[k] !== 'string' || en[k].trim() === '');
    assert.deepEqual(missing, []);
    // The department key is built from the minister key: demo_role_minister_<x> → demo_dept_<x>.
    const depts = phpKeys.filter((k) => k.startsWith('demo_role_minister_')).map((k) => 'demo_dept_' + k.slice('demo_role_minister_'.length));
    assert.deepEqual(depts.filter((k) => typeof en[k] !== 'string'), []);
});

test('the catalog is flat, prefixed demo_, and every value is a non-empty string', () => {
    for (const [k, v] of Object.entries(en)) {
        assert.match(k, /^demo_[a-z0-9_]+$/, k);
        assert.equal(typeof v, 'string', k);
        assert.ok(v.trim() !== '', k);
        assert.ok(!/[@|]/.test(v), `${k} holds a vue-i18n special character`);
    }
});

test('the page labels exist', () => {
    for (const k of ['demo_title_legislature', 'demo_title_districts', 'demo_title_members', 'demo_title_executive',
        'demo_title_court', 'demo_title_organizations', 'demo_title_activity', 'demo_more', 'demo_label_made_up']) {
        assert.ok(en[k], k);
    }
    assert.match(en.demo_more, /\{n\}/);
});

test('each organization name pattern uses exactly the param the generator passes', () => {
    const rows = [...php.matchAll(/'(demo_org_type_[a-z_]+)' => \['(demo_org_name_[a-z_]+)', '([a-z]+)'\]/g)];
    assert.ok(rows.length >= 5, 'organization rows found');
    for (const [, type, nameKey, param] of rows) {
        const used = [...en[nameKey].matchAll(/\{(\w+)\}/g)].map((m) => m[1]);
        assert.deepEqual(used, [param], `${type} -> ${nameKey}`);
    }
});

test('each activity text uses only params the generator passes', () => {
    const arms = [...php.matchAll(/'(demo_activity_[a-z_]+)' => (\[[^\n]*\]|self::voteParams)/g)];
    assert.equal(arms.length, 8, 'eight activity arms');
    for (const [, key, body] of arms) {
        const passed = body === 'self::voteParams' ? ['yes', 'no'] : [...body.matchAll(/'(\w+)' =>/g)].map((m) => m[1]);
        const used = [...en[key].matchAll(/\{(\w+)\}/g)].map((m) => m[1]);
        for (const p of used) assert.ok(passed.includes(p), `${key} uses {${p}} but the generator passes ${passed.join(',')}`);
    }
});

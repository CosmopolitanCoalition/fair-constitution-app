// The words of the practice worlds and of the founding names (server text of the guides).
//   - every word a scenario file, a fixed value of a flow's act or a founding name holds for a person
//     has an English entry in lang/en.json, so the translation pass reads it
//     (`node scripts/i18n/extract_flows.mjs --guides --write` adds a new one);
//   - no guide code holds the name of a sample thing outside the translation call;
//   - the readers of those files put the words through the call (the server side runs in
//     tests/Feature/Flows/FlowTextTest.php);
//   - the sample words follow the text rules of the guides.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { guideTexts, scenarioTexts, NO_WORDS } from '../../scripts/i18n/extract_flows.mjs';
import { lineFaults } from '../../resources/js/flows/flowText.js';

const root = (p) => fileURLToPath(new URL('../../' + p, import.meta.url));
const read = (p) => fs.readFileSync(root(p), 'utf8');
const EN = JSON.parse(read('lang/en.json'));
const scenarios = fs.readdirSync(root('resources/flows/scenarios')).filter((f) => f.endsWith('.json'))
    .map((f) => JSON.parse(read('resources/flows/scenarios/' + f)));

test('every word of the guide files that a person reads has an English entry', () => {
    const texts = guideTexts();
    assert.ok(texts.length > 450, 'the sweep reads the guide files: ' + texts.length);
    assert.deepEqual(texts.filter((t) => typeof EN[t] !== 'string' || EN[t].trim() === ''), [], 'Run: node scripts/i18n/extract_flows.mjs --guides --write');
    for (const t of ['Sample judge A', 'Sample town court', 'Sample cause: a voter asked the board to check the count.', 'Legislatures: Basic Duties']) {
        assert.ok(texts.includes(t), t);
    }
});

test('the sweep takes the words of a scenario and leaves ids, codes, addresses, times and refs', () => {
    assert.deepEqual(scenarioTexts({
        id: 'sample-x', about: 'A note.',
        cast: [{ as: 'a', name: 'Sample judge A' }],
        world: [{ make: 'event', with: { title: 'Sample event', at: '9 am', judges: ['a'], stage: 'filed' } }],
        moves: [{ after: 'x', by: 'a', act: { form: 'F-JDG-015', payload: { case_id: 'world.case.id' }, fixed: { outcome: 'liable', body: 'Sample body.' } } }],
        prove: [{ name: 'one', answers: { a: { title: 'Sample answer', id: 'read.a.items.0.id', code: 'SAMP-LE22', time: '9 am', email: 'not an email' } } }],
    }), ['Sample judge A', 'Sample event', 'Sample body.', 'Sample answer']);
    const php = read('app/Services/Flows/Practice/Scenarios.php').match(/const NO_WORDS = \[([^\]]*)\]/)[1];
    assert.deepEqual([...php.matchAll(/'([a-z]+)'/g)].map((m) => m[1]), NO_WORDS, 'the server twin leaves the same keys');
});

test('no guide code holds the name of a sample thing outside the translation call', () => {
    // Text for the command line or for the audit entry of a rehearsal (Tests\Support\ServerText::ALLOWED).
    const leftOut = ['app/Services/Flows/Practice/PracticeProver.php', 'app/Services/Flows/Practice/Worlds/SampleOffices.php'];
    const files = (dir) => fs.readdirSync(root(dir), { withFileTypes: true })
        .flatMap((e) => (e.isDirectory() ? files(dir + '/' + e.name) : e.name.endsWith('.php') ? [dir + '/' + e.name] : []));
    // A text literal that holds the word "sample" among other words, wherever the word stands ("Second sample box").
    // A fault of the code (LogicException), a fault of a guide file ($fault) and the text no sign-in matches are no text for a person.
    const bare = (code) => code.split('\n').filter((l) => !/^\s*(\*|\/\/|\/\*)/.test(l) && !/LogicException|\$fault\(|const NO_SIGN_IN/.test(l))
        .flatMap((l) => [...l.matchAll(/(?<!__\()'((?:[^'\\]|\\.)*)'|(?<!__\()"((?:[^"\\]|\\.)*)"/g)]
            .filter((m) => /\bsample\b/i.test(m[1] ?? m[2]) && /[A-Za-z] [A-Za-z]/.test(m[1] ?? m[2])).map(() => l.trim()));
    assert.equal(bare("$x = 'Sample town';\n$y = __('Sample town');\n// 'Sample town'").length, 1, 'the check finds what it must find');
    assert.equal(bare("$x = ['name' => 'Second sample box', 'id' => 'sample-right'];\n$y = __('Second sample box');").length, 1, 'the word may stand anywhere in the text');
    const all = [...files('app/Services/Flows'), ...files('app/Services/Setup')].filter((f) => !leftOut.includes(f));
    assert.ok(all.length > 130);
    assert.deepEqual(all.flatMap((f) => bare(read(f)).map((l) => f + '  ' + l)), []);
});

test('the readers of the guide files put the words through the translation call', () => {
    const acts = read('app/Services/Flows/FlowActs.php');
    assert.ok(!/Scenarios::class\)->get\(/.test(acts), 'a practice request plays the scenario in the language of the reader');
    assert.ok(/Scenarios::class\)->play\(/.test(acts) && /Words::of\(\(array\) \(\$act\['fixed'\]/.test(acts));
    assert.ok(/Scenarios::walkWords\(\$this->walk\(/.test(read('app/Services/Flows/Tour/FlowTour.php')), 'the script of the tour');
    const cite = read('app/Services/Flows/FlowCitations.php');
    assert.ok(!/'name' => \$this->articles\(\)/.test(cite), 'a founding name goes through the call where it is shown');
});

test('a search in a proof walk names a sample person whole, so it finds that person in every language', () => {
    for (const s of scenarios) {
        const names = new Set((s.cast || []).map((c) => c.name));
        for (const w of s.prove || []) for (const [step, a] of Object.entries(w.answers || {})) {
            if (/(^|-)find$/.test(step)) assert.ok(names.has(a.name), s.id + ' ' + w.name + ' ' + step + ': ' + a.name);
        }
    }
});

test('the sample words follow the text rules of the guides', () => {
    for (const s of scenarios) for (const t of scenarioTexts(s)) assert.deepEqual(lineFaults(t).map((f) => f.why), [], s.id + ': ' + t);
});

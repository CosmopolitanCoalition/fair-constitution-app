// Lane Q1: the words of the guided flows (resources/js/flows/flowText.js).
//   - every line of the shared table (fixtures_flow_text.json) gives the rules it breaks; the
//     server twin (App\Services\Flows\FlowText, tests/Feature/Flows/FlowTextTest.php) reads the
//     same table, so both sides agree;
//   - the minutes of every listed flow follow the rule of its steps;
//   - the faults of every flow and every English flow catalogue stay under the ceilings of
//     flowTextRules.json, and a ceiling never stands above the count (it only goes down);
//   - the term list: one name for one thing.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { lineFaults, minutesFor, textFaults, RULES } from '../../resources/js/flows/flowText.js';
import { allTextFaults, flows } from './lib/flowTextFaults.mjs';

const TABLE = JSON.parse(fs.readFileSync(new URL('./fixtures_flow_text.json', import.meta.url), 'utf8'));
const rulesOf = (faults) => [...new Set(faults.map((f) => f.rule))].sort();

test('every line of the shared table breaks exactly the rules it names', () => {
    for (const l of TABLE.lines) {
        assert.deepEqual(rulesOf(lineFaults(l.text, { spoken: !!l.spoken, say: !!l.say })), [...l.want].sort(), l.text);
    }
});

test('the minutes rule: each step half a minute, an act a minute, a question a quarter', () => {
    const def = (kinds) => ({ steps: kinds.map((k, i) => {
        const [kind, n] = k.split(':');
        return kind === 'check' ? { id: 's' + i, kind, questions: Array.from({ length: Number(n) }, () => ({})) } : { id: 's' + i, kind };
    }) });
    for (const m of TABLE.minutes) assert.equal(minutesFor(def(m.kinds)), m.want, m.kinds.join(','));
    for (const d of flows()) if (d.listed !== false) assert.equal(d.minutes, minutesFor(d), d.id + ': minutes follow the steps');
});

test('an info step does not say a sentence of its lede twice', () => {
    for (const r of TABLE.repeat) {
        const def = { listed: false, steps: [{ id: 'a', kind: 'info', say: 's', lede: 'l' }] };
        assert.equal(textFaults(def, { s: r.say, l: r.lede }).filter((f) => f.rule === 'repeat').length, r.want, r.say);
    }
});

test('the faults of every flow stay under the ceilings, and each ceiling only goes down', () => {
    const faults = allTextFaults();
    const count = {};
    for (const f of faults) count[f.rule] = (count[f.rule] || 0) + 1;
    for (const rule of new Set([...Object.keys(count), ...Object.keys(RULES.ceilings)])) {
        const have = count[rule] || 0;
        const max = RULES.ceilings[rule];
        assert.ok(Number.isInteger(max), rule + ': every rule has a ceiling');
        const list = faults.filter((f) => f.rule === rule).map((f) => (f.flow || f.catalogue) + ' ' + f.key + ': ' + f.why).join('\n');
        assert.ok(have <= max, rule + ': ' + have + ' faults over the ceiling ' + max + '\n' + list);
        assert.equal(max, have, rule + ': the ceiling is ' + max + ' and the count is ' + have + '; lower the ceiling');
    }
});

test('the term list: one name for each thing, and no word is both used and refused', () => {
    const use = RULES.terms.map((t) => t.use.toLowerCase());
    for (const t of RULES.terms) {
        assert.ok(t.not.length > 0, t.use);
        for (const n of t.not) assert.ok(!use.includes(n.toLowerCase()) || t.case, n + ' is a word of the list and a refused word');
    }
    assert.ok(use.includes('box') && use.includes('practice') && use.includes('the election board'));
});

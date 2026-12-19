#!/usr/bin/env node
/**
 * Lane Q1: the text faults of every guided flow, by flow and rule. `node scripts/flow-text-report.mjs`
 * prints them; `--json` prints the list. The tests (tests/js/flowText.test.mjs) hold the ceilings.
 */
import { allTextFaults } from '../tests/js/lib/flowTextFaults.mjs';

const faults = allTextFaults();
if (process.argv.includes('--json')) { console.log(JSON.stringify(faults, null, 1)); process.exit(0); }
const by = {};
for (const f of faults) by[f.rule] = (by[f.rule] || 0) + 1;
for (const f of faults) console.log([f.rule.padEnd(8), (f.flow || f.catalogue).padEnd(22), f.key.padEnd(28), f.why].join(' '));
console.log(JSON.stringify(by));

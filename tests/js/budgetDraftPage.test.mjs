// node --experimental-vm-modules --test tests/js/budgetDraftPage.test.mjs
//
// Lane xf-gaps: the public finance page drafts a budget and moves it to a vote.
//
//   1. the draft: money is added as text in whole millionths, never as a JS number; a draft is
//      ready with a period and lines that each have a purpose and an amount above zero;
//   2. who may: a member of the budget's own chamber moves a draft, and only with an executive;
//   3. the page: it posts to the two budget doors the guided flow files through (one write path),
//      its controls sit behind the member check, and a person who may not sees the budgets;
//   4. the device rules (tests/js/lib/civicDevices.mjs): phone width, touch size, TV arrow order;
//   5. every word of the card is in the English catalogue, in plain words.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { analyze, FAULT_CLASSES } from './lib/civicDevices.mjs';
import { draftBody, draftReady, lineReady, mayMove, microOf, newDraft, sumAmounts } from '../../resources/js/lib/budgetDraft.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const PAGE = 'resources/js/Pages/PublicFinance/Show.vue';
const page = read(PAGE);
const card = page.slice(page.indexOf('<!-- Budgets:'), page.indexOf('<!-- Budget lines and grant programmes -->'));
const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const rules = JSON.parse(read('resources/js/flows/flowTextRules.json'));

test('the total of a draft is exact and takes only amounts the server takes', () => {
    assert.equal(microOf('12.5'), 12500000n);
    assert.equal(microOf(' 7 '), 7000000n);
    for (const bad of ['', 'abc', '-1', '1.1234567', '1,5', '1e3', null, undefined]) assert.equal(microOf(bad), null, String(bad));
    assert.equal(sumAmounts([{ amount: '0.1' }, { amount: '0.2' }]), '0.3', 'no float error');
    assert.equal(sumAmounts([{ amount: '999999999999999999' }, { amount: '1.000001' }]), '1000000000000000000.000001', 'no digit is lost');
    assert.equal(sumAmounts([{ amount: '100' }, { amount: 'x' }, { amount: '' }]), '100', 'a line with no amount adds nothing');
    assert.equal(sumAmounts([]), '0');
});

test('a draft is ready with a period and lines that each have a purpose and an amount above zero', () => {
    const d = newDraft();
    assert.equal(d.lines.length, 1);
    assert.equal(draftReady(d), false);
    d.fiscal_label = '2027';
    d.lines[0] = { line: 'Roads', amount: '1200.50', department_id: '' };
    assert.equal(draftReady(d), true);
    assert.equal(lineReady({ line: 'Roads', amount: '0' }), false, 'zero is refused');
    assert.equal(lineReady({ line: '  ', amount: '5' }), false, 'a line names its purpose');
    d.lines.push({ line: 'Parks', amount: '', department_id: '' });
    assert.equal(draftReady(d), false, 'every line is ready');
    d.lines[1].amount = '300';
    d.lines[1].department_id = 'dep-1';
    assert.deepEqual(draftBody(d, 'cur-1'), {
        fiscal_label: '2027',
        lines: [{ line: 'Roads', amount: '1200.50', department_id: null }, { line: 'Parks', amount: '300', department_id: 'dep-1' }],
        currency_id: 'cur-1',
    });
});

test('a member of the budget\'s own chamber moves a draft, and only with an executive', () => {
    const b = { legislature_id: 'leg-1', state: 'draft' };
    assert.equal(mayMove(b, 'leg-1', true), true);
    assert.equal(mayMove({ ...b, state: 'vote_failed' }, 'leg-1', true), true, 'a draft that was not adopted may be moved again');
    assert.equal(mayMove(b, null, true), false, 'a person with no seat');
    assert.equal(mayMove(b, 'leg-2', true), false, 'a member of another chamber');
    assert.equal(mayMove(b, 'leg-1', false), false, 'no executive');
    for (const state of ['in_vote', 'enacted', 'closed']) assert.equal(mayMove({ ...b, state }, 'leg-1', true), false, state);
});

test('the page posts to the budget doors of the guided flow and keeps its controls behind the member check', () => {
    assert.ok(card.length > 500, 'the budgets card is on the page');
    // One write path: the two doors of BudgetController, which file F-LEG-039 like the guide.
    assert.match(page, /send\(`\/\$\{f\.value\.viewer\.legislature_id\}\/budgets`, draftBody\(/);
    assert.match(page, /send\(`\/\$\{b\.legislature_id\}\/budgets\/\$\{b\.id\}\/enact`/);
    assert.equal((page.match(/'\/legislatures'\)/g) || []).length, 2, 'both acts post under /legislatures');
    const routes = read('routes/web.php');
    assert.match(routes, /Route::post\('\/legislatures\/\{legislature\}\/budgets', \[[^\]]*BudgetController::class, 'draft'\]/);
    assert.match(routes, /Route::post\('\/legislatures\/\{legislature\}\/budgets\/\{budget\}\/enact', \[[^\]]*BudgetController::class, 'enact'\]/);
    assert.match(read('app/Services/Flows/Civic/BudgetActGuide.php'), /CivicFiling::file\('F-LEG-039'/);
    assert.match(read('app/Http/Controllers/Legislature/BudgetController.php'), /engine->file\('F-LEG-039'/);

    // Everyone reads the list. The form is inside the member check, and the other person gets one plain line.
    const list = card.indexOf('v-for="b in f.budget.drafts"');
    const gate = card.indexOf('<template v-if="f.viewer.legislature_id">');
    const form = card.indexOf('@submit.prevent="saveBudget"');
    const who = card.indexOf("pfi_budget_who");
    assert.ok(list > 0 && gate > list && form > gate && who > form, 'list, then the member check, then the form, then the line for everyone else');
    assert.ok(card.slice(0, gate).indexOf('<form') === -1, 'no form outside the member check');
    assert.match(card, /<Btn v-if="canMove\(b\)"/, 'the move control shows only to a person who may');
    assert.match(card, /<p v-else class="civ-note frame-card-foot">\{\{ t\('c_personal\.pfi_budget_who'\) \}\}<\/p>/);
    // The total is shown before the draft is saved, and the guide's cards stay on the page.
    assert.match(card, /pfi_budget_total', \{ amount: money\(budgetTotal\) \}/);
    assert.match(page, /surface="finance\.budget"/);
});

test('the page passes the device rules: phone width, touch size, TV arrow order', () => {
    const result = analyze(new Map([[PAGE, page]]));
    assert.deepEqual(result.faults.map((f) => `${f.cls}/${f.kind} line ${f.line}: ${f.what}`), []);
    for (const cls of FAULT_CLASSES) assert.equal(result.counts[cls], 0, cls);
    // The arrows of a TV remote follow the order of the page: nothing changes the focus order.
    assert.doesNotMatch(card, /tabindex/);
    // Every field of the draft has a visible name, and each line is a named part.
    assert.equal((card.match(/<(input|select)\b/g) || []).length, (card.match(/<label [^>]*class="field">/g) || []).length);
    assert.match(card, /<fieldset v-for="\(l, i\) in budget\.lines" :key="i" class="me-fieldset">\s*<legend>/);
    // Add and remove are plain controls, never a submit of the form.
    assert.match(read('resources/js/Components/Ui/Btn.vue'), /type: \{ type: String, default: 'button' \}/);
});

test('every word of the budgets card is in the catalogue, in plain words', () => {
    const keys = [...new Set([...card.matchAll(/c_personal\.(pfi_[a-z_]+)/g)].map((m) => m[1]))];
    assert.ok(keys.length >= 20);
    for (const k of [...keys, 'pfi_budget_saved', 'pfi_budget_moved', 'pfi_training_link', 'pfi_status_draft', 'pfi_status_in_vote', 'pfi_status_vote_failed', 'pfi_status_enacted']) {
        assert.equal(typeof words[k], 'string', k);
    }
    const mine = Object.entries(words).filter(([k]) => /^pfi_(budget|budgets|status_(draft|in_vote|vote_failed|enacted)|training_link)/.test(k));
    assert.ok(mine.length >= 25);
    for (const [k, v] of mine) {
        assert.doesNotMatch(v, new RegExp(rules.long_dash), k);
        assert.doesNotMatch(v, new RegExp(rules.form_id), k);
        for (const j of rules.jargon) assert.doesNotMatch(v, new RegExp('\\b' + j + '\\b', 'i'), k + ': ' + j);
        for (const sentence of v.split(/(?<=[.!?])\s+/)) assert.ok(sentence.split(/\s+/).length <= rules.sentence_max_words, k);
    }
});

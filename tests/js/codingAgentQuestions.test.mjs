// node --test tests/js/codingAgentQuestions.test.mjs
//
// Lane wb-agent. The coding agent page lets the owner use the agent program for their questions. Pins:
//   - the page has the "Use this program to answer my questions" box, bound to answer_questions and sent on save,
//   - on a box where the program runs on the host, the command and folder fields are not shown and a note says why,
//   - every reason the server gives for a refusal has a sentence, and every key the page uses is in the English catalogue,
//   - the refusal reasons the page reads are the ones CodingAgent.php returns.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const read = (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');

async function parts() {
    const [page, cat, php, brain] = await Promise.all([
        read('resources/js/Pages/Node/CodingAgent.vue'),
        read('resources/js/i18n/locales/en/c_personal.json').then(JSON.parse),
        read('app/Services/Assistant/Brain/CodingAgent.php'),
        read('app/Services/Assistant/Brain/CodingAgentBrain.php'),
    ]);
    return { page, cat, php, brain };
}

test('the page has the answer-questions box and sends it on save', async () => {
    const { page } = await parts();
    assert.match(page, /<CheckboxField v-model="form\.answer_questions">\{\{ t\('c_personal\.cab_answer_questions'\) \}\}<\/CheckboxField>/);
    assert.match(page, /answer_questions: !!s\.answer_questions/);
    // The default of the form is off.
    assert.match(page, /const form = ref\(\{[^}]*answer_questions: false/);
});

test('on the host the command and folder fields are hidden and a note says why', async () => {
    const { page } = await parts();
    const block = page.slice(page.indexOf('<template v-if="!state.on_host">'));
    const end = block.indexOf('</template>\n                <Field');
    assert.ok(end > 0, 'the hidden block closes before the time limit field');
    const hidden = block.slice(0, end);
    for (const k of ['cab_command', 'cab_folders', 'cab_working_folder']) {
        assert.ok(hidden.includes(`t('c_personal.${k}')`), k + ' is inside the hidden block');
    }
    assert.ok(!hidden.includes('cab_time_limit'), 'the limits stay visible');
    assert.match(page, /<p v-if="state\.on_host" class="muted">\{\{ t\('c_personal\.cab_on_host_note'\) \}\}<\/p>/);
});

test('every key the page uses is in the English catalogue', async () => {
    const { page, cat } = await parts();
    const keys = [...page.matchAll(/t\('c_personal\.([a-z0-9_]+)'/g)].map((m) => m[1]);
    assert.ok(keys.length > 20);
    for (const k of keys) assert.equal(typeof cat[k], 'string', k);
});

test('every refusal reason and write status has a sentence', async () => {
    const { php, brain, cat } = await parts();
    const reasons = new Set([...php.matchAll(/return '([a-z-]+)';/g)].map((m) => m[1]));
    for (const r of ['questions-off', 'no-ask-command', 'off', 'not-owner', 'not-installed']) assert.ok(reasons.has(r), r);
    for (const r of reasons) assert.equal(typeof cat['cab_problem_' + r.replaceAll('-', '_')], 'string', r);
    // The statuses of a proposed write: the ones CodingAgent::proposeWrite files and the one the brain files on the host.
    const statuses = new Set([...php.matchAll(/\['status' => '([a-z-]+)'\]/g), ...brain.matchAll(/'approval' => null, 'status' => '([a-z-]+)'/g)].map((m) => m[1]));
    assert.ok(statuses.has('refused-host'));
    for (const s of statuses) assert.equal(typeof cat['cab_write_' + s.replaceAll('-', '_')], 'string', s);
});

test('the new sentences are plain', async () => {
    const { cat } = await parts();
    for (const k of ['cab_answer_questions', 'cab_answer_questions_note', 'cab_on_host_note', 'cab_problem_questions_off', 'cab_problem_no_ask_command', 'cab_write_refused_host']) {
        assert.equal(typeof cat[k], 'string', k);
        assert.ok(!cat[k].includes('—'), k + ' has no long dash');
    }
});

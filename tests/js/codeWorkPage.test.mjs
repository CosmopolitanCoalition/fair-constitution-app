// W-1111: the code changes page. Read as text: the page needs no browser here.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { PAGES, pageById } from '../../resources/js/registry/surfaces.js';
import { PAGE_LEARN } from '../../resources/js/registry/pageLearn.js';

const root = new URL('../../', import.meta.url);
const read = (path) => readFileSync(new URL(path, root), 'utf8');
const page = read('resources/js/Pages/Node/CodeWork.vue');
const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
const spoken = JSON.parse(read('resources/js/i18n/locales/en/c_spoken.json'));
const flow = JSON.parse(read('resources/js/i18n/locales/en/c_flow.json'));

test('the page is in the page list, with a name, a guide step and words to open it by voice', () => {
    const row = pageById('node-code-work');
    assert.equal(row.href, '/node/code');
    assert.equal(row.area, 'mynode');
    assert.equal(words[row.labelKey.split('.')[1]], 'Code changes');
    assert.ok(PAGES.some((p) => p.id === 'node-code-work'));
    const registry = JSON.parse(read('resources/registry/pages.json'));
    const rows = Array.isArray(registry) ? registry : registry.pages;
    const listed = rows.find((r) => r.id === 'node-code-work');
    assert.deepEqual([listed.href, listed.operator, listed.sandbox], ['/node/code', false, false]);
    assert.ok(listed.spoken.includes('code changes'));
    const learn = PAGE_LEARN['node-code-work'];
    assert.equal(learn.controls.length, 3);
    for (const key of learn.controls) assert.ok(page.includes(`t('${key}'`), `${key} is a button of the page`);
    for (const key of ['lrn_node_code_work_learn', 'lrn_node_code_work_s1_do', 'lrn_node_code_work_s3_detail', 'lrn_node_code_work_not']) assert.ok(words[key]);
});

test('every text of the page comes from the English word list', () => {
    const keys = [...page.matchAll(/t\('c_personal\.([a-z0-9_]+)'/g)].map((m) => m[1]);
    assert.ok(keys.length > 80);
    for (const key of keys) assert.ok(typeof words[key] === 'string' && words[key] !== '', `c_personal.${key} has no English text`);
    // The state names the page builds a key from.
    const list = (name) => [...page.match(new RegExp(`const ${name} = \\[([^\\]]+)\\]`))[1].matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
    for (const s of list('STATUSES')) assert.ok(words[`cdw_status_${s}`], `no word for the state ${s}`);
    for (const s of list('OFFER')) assert.ok(words[`cdw_ost_${s}`], `no word for the offer state ${s}`);
    // Every state the server writes has a word.
    const server = read('app/Services/Admin/Code/CodeWork.php') + read('app/Services/Admin/Code/CodeOffers.php');
    const written = new Set([...server.matchAll(/'status' => '([a-z_]+)'/g)].map((m) => m[1]));
    for (const s of written) assert.ok(words[`cdw_status_${s}`] || words[`cdw_ost_${s}`], `the server writes the state ${s}; the page has no word for it`);
});

test('the owner reads the change before the approve button works, and the hash sent is the hash shown', () => {
    assert.match(page, /:disabled="busy \|\| !open\[c\.id\] \|\| !canApprove\(c\)" @click="approve\(c\)"/);
    assert.match(page, /const approve = c => call\(`\/\$\{c\.id\}\/approve`, \{ hash: c\.hash, code: code\.value \|\| null \}/);
    // An offer of a linked box has no approve button before it was taken and checked here.
    assert.match(page, /canApprove = c => c\.status === 'ready' && c\.hash/);
    assert.match(page, /v-if="linkedOpen\(c\)"[^>]*>\s*<Btn v-if="c\.status !== 'refused'" variant="primary" :disabled="busy" @click="take\(c\)"/);
});

test('the owner can end every open request, and no state leaves a request with no button', () => {
    const list = (name) => [...page.match(new RegExp(`const ${name} = c => [^\\[]*\\[([^\\]]+)\\]`))[1].matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
    assert.deepEqual(list('stoppable'), ['waiting', 'working', 'checking', 'queued']);
    // A linked change that met a held part or did not fit holds parts of the code: its owner takes it again or declines it.
    assert.deepEqual(list('linkedOpen'), ['offered', 'conflict', 'failed', 'refused', 'join_failed']);
    const server = read('app/Services/Admin/Code/CodeWork.php');
    const closes = server.match(/const CLOSE_FROM = \[([^\]]+)\]/)[1];
    for (const s of [...list('stoppable'), ...list('linkedOpen'), 'ready']) assert.ok(closes.includes(`'${s}'`), s);
});

test('the page takes no request on a box that cannot close the agent in, and the seconds are not read out each time', () => {
    assert.match(page, /<form v-if="state\.box\.runs" class="cdw-form" @submit\.prevent="ask">/);
    const status = page.match(/<span role="status">.*?<\/span>/)[0];
    assert.ok(!status.includes('cdw_quiet'));
    assert.ok(!/aria-live/.test(page));
});

test('text of agents, checks and other boxes is shown as plain text, and request lines of an agent are not shown', () => {
    assert.ok(!/v-html/.test(page));
    assert.match(page, /filter\(l => !l\.startsWith\('@@'\)\)/);
});

test('the page holds no secret field, uses logical CSS and names its regions', () => {
    assert.ok(!/type="password"/.test(page));
    assert.match(page, /autocomplete="one-time-code"/);
    const css = page.slice(page.indexOf('<style scoped>'));
    assert.ok(!/(margin|padding|border)-(left|right|top|bottom)|\b(left|right):|text-align: (left|right)|max-height|max-width/.test(css), 'the CSS uses logical properties');
    for (const m of page.matchAll(/<pre[^>]*>/g)) assert.match(m[0], /tabindex="0" role="region" :aria-label=/, 'a scroll box takes the keyboard and has a name');
    for (const m of page.matchAll(/<section[^>]*>/g)) assert.match(m[0], /aria-labelledby="cdw-[a-z]+"/);
    assert.match(page, /role="alert"/);
    assert.match(page, /role="status"/);
});

test('the voice words and the spoken answers of code changes are in the English lists', () => {
    for (const list of ['code_ask', 'code_status', 'code_show', 'code_decide', 'tool_cdw_change']) assert.ok(spoken[`spoken_words_${list}`], list);
    assert.match(spoken.spoken_words_code_ask, /\{name\}/);
    const answers = [...read('app/Services/Admin/Code/SpokenCodeWork.php').matchAll(/'(spoken_cdw_[a-z_]+)'/g)].map((m) => m[1]);
    assert.ok(answers.length >= 15);
    for (const key of answers) assert.ok(flow[key], `c_flow.${key} has no English text`);
    // No spoken answer says that the assistant approved a change.
    assert.match(flow.spoken_cdw_decide, /I cannot approve/);
});

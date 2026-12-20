// node --test tests/js/pageVoice.test.mjs
//
// Pin (lane V1, W-0973 and W-0962): the voice contract of the page in front is derived from the page.
// The labelled controls give entries of a name and a kind. A secret field is never set or read. A part
// that shows a ballot gives no entry and no text. A control that files is pressed only with the mark of
// an approval. A fake of the few DOM calls stands in for the page: no browser runs here.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    CONTROL_SELECTOR, KINDS, MAX_CONTROLS, MAX_ROWS, NAME_CHARS, PAGE_ACT, VOICE_SLOT,
    collectPageVoice, declarePageVoice, entryOf, factsOf, isSecretField, pageVoiceNow, plainWords, runPageAct, startPageVoice, voiceName, wirePageVoice,
} from '../../resources/js/lib/pageVoice.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (file) => readFileSync(path.join(root, file), 'utf8');

/** A fake element: a tag, its attributes, its words and what it stands inside. */
function el(tag, attrs = {}, text = '', { within = [], label = null, props = {} } = {}) {
    return {
        tagName: tag.toUpperCase(), textContent: text, attrs,
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        closest: (sel) => (sel === 'label' ? (label ? { textContent: label } : null) : (within.some((w) => sel.includes(w)) ? {} : null)),
        labels: label ? [{ textContent: label }] : undefined,
        clicked: 0, focused: 0, events: [],
        click() { this.clicked++; }, focus() { this.focused++; }, scrollIntoView() {},
        dispatchEvent(e) { this.events.push(e.type); },
        ...props,
    };
}
/** A fake page: its controls, whether a part is sealed, and its open dialogs. */
const page = (els, { sealed = false } = {}) => ({ querySelectorAll: () => els, querySelector: (sel) => (sel === '[data-voice-sealed]' && sealed ? {} : null) });
const doc = (dialogs = []) => ({ querySelectorAll: () => dialogs, getElementById: () => null });
class FakeEvent { constructor(type) { this.type = type; } }
const names = (contract) => contract.entries.map((e) => `${e.kind}:${e.name}`);

test('the words of a name are read the same way as on the node', () => {
    assert.equal(plainWords("  Add a  Comment… (2)"), 'add a comment 2');
    assert.equal(plainWords('Sponsor: Ann O’Neil'), 'sponsor ann oneil');
    assert.equal(plainWords('Zurück — Über'), 'zurück über');
    assert.match(read('app/Services/Flows/Spoken/SpokenLexicon.php'), /preg_replace\('\/\[\^\\p\{L\}\\p\{M\}\\p\{N\}\]\+\/u', ' ', \$t\)/, 'SpokenLexicon::plain keeps letters, marks and numbers');
    const long = voiceName('word '.repeat(40));
    assert.ok(long.length <= NAME_CHARS && !long.endsWith(' '));
});

test('each labelled control gives an entry of a name and a kind', () => {
    const cases = [
        [el('button', { type: 'button' }, 'Add a comment'), { name: 'add a comment', kind: 'button' }],
        [el('button', { type: 'button', 'aria-label': 'Close the panel' }, '×'), { name: 'close the panel', kind: 'button' }],
        [el('button', { type: 'button', 'data-voice-name': 'Cast my vote' }, 'Go'), { name: 'cast my vote', kind: 'button' }],
        [el('a', { href: '/elections' }, 'All elections'), { name: 'all elections', kind: 'link' }],
        [el('a', { href: '/x?page=2', rel: 'next' }, 'Older'), { name: 'older', kind: 'link', next: true }],
        [el('button', { role: 'tab', type: 'button' }, 'Amendments'), { name: 'amendments', kind: 'tab' }],
        [el('input', { type: 'text', name: 'q' }, '', { label: 'Search candidates' }), { name: 'search candidates', kind: 'field' }],
        [el('textarea', { placeholder: 'Your comment' }), { name: 'your comment', kind: 'field' }],
        [el('select', { name: 'sort' }, '', { label: 'Sort by' }), { name: 'sort by', kind: 'select' }],
        [el('input', { type: 'checkbox' }, '', { label: 'Current officeholders' }), { name: 'current officeholders', kind: 'choice' }],
        [el('button', { role: 'switch', type: 'button', 'aria-label': 'Dark mode' }), { name: 'dark mode', kind: 'choice' }],
        [el('tr', { tabindex: '0' }, 'Bill 12 Clean water Passed', { props: { querySelector: () => ({ textContent: 'Bill 12' }) } }), { name: 'bill 12', kind: 'row' }],
        [el('div', { 'data-voice-row': 'Ann Lee' }, 'Ann Lee, member since 2024'), { name: 'ann lee', kind: 'row' }],
        // A control that files: a submit button, the main or the danger button of a page, a control a page marked.
        [el('button', { type: 'submit' }, 'Search'), { name: 'search', kind: 'act' }],
        [el('button', {}, 'Send'), { name: 'send', kind: 'button' }],
        [el('button', {}, 'Send'), { name: 'send', kind: 'act' }, ['form']],
        [el('button', { type: 'button', class: 'btn btn--primary' }, 'File the petition'), { name: 'file the petition', kind: 'act' }],
        [el('button', { type: 'button', class: 'btn btn--danger btn--sm' }, 'Withdraw'), { name: 'withdraw', kind: 'act' }],
        [el('button', { type: 'button', class: 'btn btn--secondary', 'data-voice': 'act' }, 'Endorse for the Tenants Union'), { name: 'endorse for the tenants union', kind: 'act' }],
        [el('input', { type: 'submit', value: 'Save changes' }), { name: 'save changes', kind: 'act' }],
        // A link moves to a page. It files nothing, whatever it looks like.
        [el('a', { href: '/register', class: 'btn btn--primary' }, 'Register'), { name: 'register', kind: 'link' }],
    ];
    for (const [node, want, within] of cases) {
        // The third part names what the control stands inside (a form).
        if (within) node.closest = (sel) => (within.some((w) => sel === w) ? {} : null);
        assert.deepEqual(entryOf(factsOf(node)), want, node.textContent || JSON.stringify(node.attrs));
    }
    assert.ok(KINDS.includes('secret') && KINDS.every((k) => typeof k === 'string'));
});

test('a control that is hidden, switched off, disabled, unnamed or inside a ballot gives no entry', () => {
    const none = [
        el('button', { type: 'button' }, 'Hidden', { within: ['hidden'] }),
        el('button', { type: 'button', 'data-voice': 'off' }, 'Decoration'),
        el('button', { type: 'button', 'aria-disabled': 'true' }, 'Not now'),
        el('button', { type: 'button' }, 'Gone', { props: { disabled: true } }),
        el('button', { type: 'button' }, '   '),
        el('button', { type: 'button' }, 'No box', { props: { getClientRects: () => [] } }),
        el('input', { type: 'hidden', name: '_token' }),
        el('input', { type: 'file' }, '', { label: 'Upload' }),
        el('button', { type: 'button', 'aria-label': 'Move Omar Diaz up' }, '↑', { within: ['data-voice-sealed'] }),
        el('div', {}, 'Plain text'),
    ];
    for (const node of none) assert.equal(entryOf(factsOf(node)), null, node.textContent || JSON.stringify(node.attrs));
});

test('a secret field is listed by its name only and never takes or gives a value', () => {
    const secrets = [
        el('input', { type: 'password' }, '', { label: 'Password' }),
        el('input', { type: 'text', autocomplete: 'one-time-code' }, '', { label: 'Code from your app' }),
        el('input', { type: 'text', autocomplete: 'section-pay cc-number' }, '', { label: 'Number' }),
        el('input', { type: 'text', name: 'api_key' }, '', { label: 'Key' }),
        el('textarea', {}, '', { label: 'Recovery phrase' }),
        el('input', { type: 'text', 'data-voice': 'secret' }, '', { label: 'Stream name' }),
        el('input', { type: 'text' }, '', { label: 'Access token' }),
    ];
    for (const node of secrets) {
        node.value = 'hunter2';
        const facts = factsOf(node);
        assert.equal(isSecretField(facts), true, node.labels[0].textContent);
        assert.equal(entryOf(facts).kind, 'secret');
        assert.ok(!JSON.stringify(facts).includes('hunter2'), 'the value of a field is never read');
        const contract = collectPageVoice({ root: page([node]), doc: doc() });
        const done = runPageAct({ verb: 'set', name: contract.entries[0].name, value: 'spoken out loud' }, contract, { Event: FakeEvent });
        assert.deepEqual(done, { ok: false, why: 'secret' });
        assert.equal(node.value, 'hunter2', 'a secret field is not written');
        assert.deepEqual(node.events, []);
    }
    // A plain field is no secret. Its value is not read either.
    const plain = el('input', { type: 'text', name: 'city' }, '', { label: 'City', props: { value: 'Kraków' } });
    assert.equal(isSecretField(factsOf(plain)), false);
    assert.ok(!JSON.stringify(factsOf(plain)).includes('Kraków'));
    assert.ok(!JSON.stringify(wirePageVoice(collectPageVoice({ root: page([plain]), doc: doc() }))).includes('Kraków'), 'no value leaves the page');
});

test('the contract of a page holds its controls once, up to the limits, and reports names and kinds only', () => {
    const rows = Array.from({ length: MAX_ROWS + 10 }, (_, i) => el('div', { 'data-voice-row': `Member ${i + 1}` }, `Member ${i + 1}`));
    const many = Array.from({ length: MAX_CONTROLS + 40 }, (_, i) => el('button', { type: 'button' }, `Thing ${i + 1}`));
    const twice = [el('button', { type: 'button' }, 'Save'), el('button', { type: 'button' }, 'Save')];
    const contract = collectPageVoice({ root: page([...twice, ...rows, ...many]), doc: doc() });
    assert.equal(contract.entries.filter((e) => e.name === 'save').length, 1, 'the same name twice is one entry: the first');
    assert.equal(contract.entries[0].el, twice[0]);
    assert.equal(contract.entries.filter((e) => e.kind === 'row').length, MAX_ROWS);
    assert.equal(contract.entries.length, MAX_CONTROLS);
    const wire = wirePageVoice(contract);
    assert.deepEqual(Object.keys(wire), ['sealed', 'controls']);
    assert.deepEqual(wire.controls[0], { n: 'save', k: 'button' });
    assert.ok(wire.controls.every((c) => Object.keys(c).every((k) => ['n', 'k', 'x'].includes(k))), 'a name, a kind and the next mark, nothing else');
    // The selector names every kind of control the rules read.
    for (const part of ['button', 'a[href]', 'input', 'select', 'textarea', '[role="tab"]', '[data-voice-name]', '[data-voice-row]']) assert.ok(CONTROL_SELECTOR.includes(part), part);
});

test('an open dialog is the page in front, and a page adds entries of its own', () => {
    const behind = el('button', { type: 'button' }, 'Behind the dialog');
    const inFront = el('button', { type: 'button' }, 'Keep editing');
    const contract = collectPageVoice({ root: page([behind]), doc: doc([page([inFront])]) });
    assert.deepEqual(names(contract), ['button:keep editing']);

    let ran = 0;
    const undo = declarePageVoice({ controls: () => [{ name: 'Next step', run: () => { ran++; }, next: true }, { name: 'No handler' }, { name: 'Password', kind: 'field', run() {} }] });
    try {
        const own = collectPageVoice({ root: page([behind]), doc: doc() });
        assert.deepEqual(names(own), ['button:next step', 'button:behind the dialog'], 'a declared entry is pressed; it is never a field');
        assert.deepEqual(runPageAct({ verb: 'press', name: 'next step' }, own), { ok: true, why: null });
        assert.equal(ran, 1);
    } finally { undo(); }
    assert.deepEqual(names(collectPageVoice({ root: page([behind]), doc: doc() })), ['button:behind the dialog'], 'the declaration ends with the page');
});

test('a spoken act presses, opens, sets and focuses the control it names', () => {
    const save = el('button', { type: 'button' }, 'Save draft');
    const tab = el('button', { role: 'tab', type: 'button' }, 'Votes');
    const name = el('input', { type: 'text' }, '', { label: 'Display name', props: { value: '' } });
    const sort = el('select', {}, '', { label: 'Sort by', props: { value: 'new', options: [{ value: 'new', textContent: 'Newest first' }, { value: 'old', textContent: 'Oldest first' }] } });
    const box = el('input', { type: 'checkbox' }, '', { label: 'Show history', props: { checked: false } });
    const contract = collectPageVoice({ root: page([save, tab, name, sort, box]), doc: doc() });
    const run = (act) => runPageAct(act, contract, { path: '/bills/1', Event: FakeEvent });

    assert.deepEqual(run({ verb: 'press', name: 'save draft', kind: 'button', path: '/bills/1' }), { ok: true, why: null });
    assert.equal(save.clicked, 1);
    assert.deepEqual(run({ verb: 'press', name: 'votes', kind: 'tab' }), { ok: true, why: null });
    assert.equal(tab.clicked, 1);
    assert.deepEqual(run({ verb: 'set', name: 'display name', value: 'Ann Lee' }), { ok: true, why: null });
    assert.equal(name.value, 'Ann Lee');
    assert.deepEqual(name.events, ['input', 'change'], 'the page hears the change as if it was typed');
    assert.deepEqual(run({ verb: 'set', name: 'sort by', value: 'Oldest first' }), { ok: true, why: null });
    assert.equal(sort.value, 'old');
    assert.deepEqual(run({ verb: 'set', name: 'sort by', value: 'by colour' }), { ok: false, why: 'no-value' });
    assert.deepEqual(run({ verb: 'set', name: 'show history', value: 'on' }), { ok: true, why: null });
    assert.equal(box.clicked, 1);
    box.checked = true;
    run({ verb: 'set', name: 'show history', value: 'on' });
    assert.equal(box.clicked, 1, 'a choice that is already on is not pressed again');
    assert.deepEqual(run({ verb: 'focus', name: 'display name' }), { ok: true, why: null });
    assert.ok(name.focused >= 1);
    // Words said on another page, and a control the page no longer holds, do nothing.
    assert.deepEqual(run({ verb: 'press', name: 'save draft', path: '/bills/2' }), { ok: false, why: 'moved' });
    assert.deepEqual(run({ verb: 'press', name: 'delete everything' }), { ok: false, why: 'gone' });
    assert.deepEqual(run(null), { ok: false, why: 'gone' });
    assert.equal(save.clicked, 1);
});

test('one command on a ballot page, on an endorsement page and on a bill page acts on the page', () => {
    // The ballot page: its choices are sealed, so they give no entry. The other controls take commands.
    const back = el('a', { href: '/elections/1' }, 'Back to the election');
    const moveUp = el('button', { type: 'button', 'aria-label': 'Move Omar Diaz up' }, '↑', { within: ['data-voice-sealed'] });
    const review = el('button', { type: 'button', class: 'btn btn--primary' }, 'Review ballot', { within: ['data-voice-sealed'] });
    const undo = declarePageVoice({ sealed: true });
    let ballot;
    try { ballot = collectPageVoice({ root: page([back, moveUp, review], { sealed: true }), doc: doc() }); } finally { undo(); }
    assert.equal(ballot.sealed, true);
    assert.deepEqual(names(ballot), ['link:back to the election']);
    assert.ok(!JSON.stringify(wirePageVoice(ballot)).includes('omar'), 'no choice of a ballot is reported');
    assert.deepEqual(runPageAct({ verb: 'press', name: 'move omar diaz up' }, ballot), { ok: false, why: 'gone' });
    assert.deepEqual(runPageAct({ verb: 'press', name: 'review ballot', ok: true }, ballot), { ok: false, why: 'gone' }, 'a ballot is not cast by a press by voice');
    assert.equal(moveUp.clicked + review.clicked, 0);
    assert.deepEqual(runPageAct({ verb: 'press', name: 'back to the election' }, ballot), { ok: true, why: null });
    assert.equal(back.clicked, 1);

    // The endorsement page: Endorse files. The words alone move the focus. The approved press files once.
    const endorse = el('button', { type: 'button', class: 'btn btn--primary btn--sm', 'data-voice': 'act' }, 'Endorse');
    const statement = el('input', { type: 'text' }, '', { label: 'Your statement', props: { value: '' } });
    const endorsing = collectPageVoice({ root: page([statement, endorse]), doc: doc() });
    assert.deepEqual(runPageAct({ verb: 'set', name: 'your statement', value: 'Clean water matters' }, endorsing, { Event: FakeEvent }), { ok: true, why: null });
    assert.deepEqual(runPageAct({ verb: 'press', name: 'endorse', kind: 'act' }, endorsing), { ok: false, why: 'needs-yes' });
    assert.deepEqual([endorse.clicked, endorse.focused], [0, 1], 'the words alone press nothing');
    assert.deepEqual(runPageAct({ verb: 'press', name: 'endorse', kind: 'act', ok: true }, endorsing), { ok: true, why: null });
    assert.equal(endorse.clicked, 1);

    // The bill page: a tab by its name.
    const amendments = el('button', { role: 'tab', type: 'button' }, 'Amendments');
    const bill = collectPageVoice({ root: page([amendments]), doc: doc() });
    assert.deepEqual(runPageAct({ verb: 'press', name: 'Amendments', kind: 'tab' }, bill), { ok: true, why: null });
    assert.equal(amendments.clicked, 1);
});

test('the shell keeps the reader of the contract and runs the act the overlay passes on', () => {
    const save = el('button', { type: 'button' }, 'Save');
    const listeners = {};
    const told = [];
    const win = {
        Event: FakeEvent, CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        addEventListener: (name, fn) => { listeners[name] = fn; }, removeEventListener: (name) => { delete listeners[name]; },
        dispatchEvent: (e) => told.push(e),
    };
    const stop = startPageVoice({ win, doc: doc(), root: () => page([save]), path: () => '/here' });
    assert.deepEqual(pageVoiceNow(win), { sealed: false, controls: [{ n: 'save', k: 'button' }] });
    listeners['jarvis:act']({ detail: { act: 'calendar', arg: 'next' } });
    assert.equal(save.clicked, 0, 'another act is not for this listener');
    listeners['jarvis:act']({ detail: { act: PAGE_ACT, arg: JSON.stringify({ verb: 'press', name: 'save', path: '/here' }) } });
    assert.equal(save.clicked, 1);
    assert.deepEqual(told[0].detail, { verb: 'press', name: 'save', ok: true, why: null });
    listeners['jarvis:act']({ detail: { act: PAGE_ACT, arg: '{not json' } });
    assert.equal(save.clicked, 1);
    stop();
    assert.equal(win[VOICE_SLOT], null);
    assert.equal(pageVoiceNow(win), null);
    assert.equal(listeners['jarvis:act'], undefined);
});

test('the shell, the overlay and the node hold the same contract', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /import PageVoice from '@\/Components\/Shell\/PageVoice\.vue'/);
    assert.match(shell, /<PageVoice \/>/, 'the one shell mounts the contract for every page');
    assert.match(read('resources/js/Components/Shell/PageVoice.vue'), /startPageVoice\(\{ win: window, doc: document/);
    const overlay = read('resources/js/Components/Jarvis/JarvisOverlay.vue');
    assert.match(overlay, /a\.act === PAGE_ACT\) sayToPage\(PAGE_ACT, a\.arg\)/, 'the overlay passes the act on');
    assert.match(overlay, /const voice = pageVoiceNow\(\)/);
    assert.match(overlay, /\[data-voice-sealed\]'\)\.forEach\(n => n\.remove\(\)\)/, 'a sealed part is cut from the text the display reports');
    assert.match(overlay, /text: voice\?\.sealed \? '' :/, 'a sealed page reports no text');
    const node = read('app/Services/Assistant/Voice/PageVoice.php');
    const kinds = node.match(/public const KINDS = \[([^\]]+)\]/)[1].split(',').map((s) => s.trim().replace(/'/g, ''));
    assert.deepEqual(kinds, KINDS);
    assert.equal(Number(node.match(/public const MAX = (\d+);/)[1]), MAX_CONTROLS);
    assert.equal(Number(node.match(/public const NAME = (\d+);/)[1]), NAME_CHARS);
    assert.match(node, /VoiceCommands::sendToScreen\(\$uid, 'page',/);
    assert.match(read('app/Services/Assistant/VoiceCommands.php'), /'page' => fn \(\) => app\(Voice\\PageVoice::class\)->handle\(\$uid, \$raw\)/);
    assert.match(read('app/Http/Controllers/Personal/OverlayController.php'), /PageVoice::clean\(\$d\['voice'\], \$d\['path'\]\)/);
});

test('the ballot pages are sealed and the endorsement buttons are marked as filing', () => {
    for (const file of ['resources/js/Pages/Elections/RankedBallot.vue', 'resources/js/Pages/Elections/OpenBallot.vue']) {
        const src = read(file);
        assert.match(src, /usePageVoice\(\{ sealed: true \}\)/, file);
        assert.match(src, /data-voice-sealed/, file);
    }
    const ranked = read('resources/js/Pages/Elections/RankedBallot.vue');
    assert.match(ranked, /id="ballot-area" class="civ-split" data-voice-sealed/, 'the ranking of the page');
    assert.match(ranked, /class="rb-review-card" data-voice-sealed/, 'the review of the ranking');
    const endorse = read('resources/js/Components/Civic/CivicEndorsements.vue');
    assert.equal((endorse.match(/data-voice="act"/g) ?? []).length, 4, 'endorse and withdraw, for the person and for an organization');
    // The node seals a ballot page by its address too, whatever a display reports.
    assert.match(read('app/Services/Assistant/Voice/PageVoice.php'), /\(ranked-ballot\|open-ballot\)/);
});

test('the words for a page and for a ballot are lists of the catalogue, served to the room loop', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_flow.json'));
    const served = JSON.parse(read('voice-assistant/tests/fixtures/spoken_words_en.json'));
    for (const kind of ['help', 'next', 'tab', 'press', 'open', 'set', 'focus']) {
        assert.equal(typeof words[`spoken_words_page_${kind}`], 'string', kind);
        assert.ok(served.page.some(([, k]) => k === kind), `served: ${kind}`);
    }
    for (const kind of ['rank', 'read', 'cast']) {
        assert.equal(typeof words[`spoken_words_ballot_${kind}`], 'string', kind);
        assert.ok(served.ballot.some(([, k]) => k === kind), `served: ${kind}`);
    }
    assert.deepEqual(served.acts.map(([, flow]) => flow), ['vote-referendum', 'endorse-candidate', 'ranked-ballot']);
    const said = (list, text) => list.filter(([p]) => new RegExp(p, 'u').test(text)).map(([, k]) => k);
    assert.deepEqual(said(served.page, 'press add a comment'), ['press']);
    assert.deepEqual(said(served.page, 'go to the amendments tab'), ['tab', 'tab']);
    assert.deepEqual(said(served.page, 'open the votes tab'), ['tab', 'tab', 'open'], 'every reading is tried; the page decides which names a control');
    assert.deepEqual(said(served.page, 'set display name to ann lee'), ['set']);
    assert.deepEqual(said(served.page, 'what can i say here'), ['help']);
    assert.deepEqual(said(served.ballot, 'rank maria first'), ['rank']);
    assert.deepEqual(said(served.acts, 'i want to vote'), ['ranked-ballot']);
    for (const text of ['what time is it', 'play some music', 'next', 'yes', 'add milk to the list']) {
        assert.deepEqual([...said(served.page, text), ...said(served.ballot, text), ...said(served.acts, text)], [], text);
    }
    // Every sentence the node says about a page is a line of the catalogue.
    const node = read('app/Services/Assistant/Voice/PageVoice.php');
    for (const [, key] of node.matchAll(/'(spoken_page_[a-z_]+)'/g)) assert.equal(typeof words[key], 'string', key);
});

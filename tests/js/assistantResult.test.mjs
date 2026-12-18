// node --test tests/js/assistantResult.test.mjs
//
// Lane wi-voice-state-card (lib/assistantResult.js). The overlay and the drawer show one word for what
// the assistant does: listening only while the microphone records, then "Heard you. Writing down your
// words.", then thinking, then speaking. A turn that made a record shows a card with Open and Undo. Undo
// uses the routes the pages already use. A record of the main box has no Open and no Undo here.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ASSISTANT_STATES, RESULT_KINDS, RESULT_SECONDS, assistantState, cardOpen, resultCard, undoRequest } from '../../resources/js/lib/assistantResult.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const php = readFileSync(new URL('../../app/Services/Assistant/TurnResult.php', import.meta.url), 'utf8');
const ID = '0b7f6d3e-1c2a-4f5b-9a8e-7d6c5b4a3f21';

test('the microphone records: listening. It closed: transcribing, then thinking, then speaking', () => {
    assert.equal(assistantState({ loop: 'listening' }), 'listening');
    assert.equal(assistantState({ loop: 'waiting' }), 'listening');
    assert.equal(assistantState({ loop: 'dictating' }), 'listening');
    assert.equal(assistantState({ loop: 'transcribing' }), 'transcribing');
    assert.equal(assistantState({ loop: 'thinking' }), 'thinking');
    assert.equal(assistantState({ loop: 'speaking' }), 'speaking');
    assert.equal(assistantState({ loop: 'idle' }), null);
    assert.equal(assistantState({}), null);
});

test('the drawer: its own microphone is listening, a turn that waits is thinking', () => {
    assert.equal(assistantState({ micOn: true, loop: 'thinking' }), 'listening');
    assert.equal(assistantState({ pending: true }), 'thinking');
    assert.equal(assistantState({ pending: true, loop: 'transcribing' }), 'transcribing');
});

test('every state and every card line has English words, and the transcribing words are exact', () => {
    for (const s of ASSISTANT_STATES) assert.ok(en[`ast_state_${s}`], s);
    assert.equal(en.ast_state_transcribing, 'Heard you. Writing down your words.');
    assert.equal(en.ov_transcribing, 'Heard you. Writing down your words.');
    assert.equal(en.vlp_state_transcribing, 'Heard you. Writing down your words.');
    for (const k of RESULT_KINDS) assert.ok(en[`res_made_${k}`], k);
    for (const k of ['res_card', 'res_in', 'res_open', 'res_undo', 'res_close', 'res_undoing', 'res_undone', 'res_undo_failed', 'res_remote', 'ast_group']) assert.ok(en[k], k);
});

test('the kinds match the node', () => {
    for (const k of RESULT_KINDS) assert.ok(php.includes(`'${k}'`), k);
});

test('a card is checked: a known kind, an id, its words and the page that shows it', () => {
    const c = resultCard({ kind: 'task', id: ID.toUpperCase(), title: ' Milk ', list: 'Tasks', link: 'https://elsewhere.test/' });
    assert.deepEqual(c, { kind: 'task', id: ID, title: 'Milk', list: 'Tasks', link: '/workspace/tasks', remote: false, n: null });
    assert.equal(resultCard({ kind: 'bomb', id: ID, title: 'x' }), null);
    assert.equal(resultCard({ kind: 'task', id: '1; drop', title: 'x' }), null);
    assert.equal(resultCard(null), null);
    assert.equal(resultCard({ kind: 'note', id: ID, title: 'x', list: '  ' }).list, null);
});

test('undo uses the routes the pages use, as the person', () => {
    assert.deepEqual(undoRequest({ kind: 'task', id: ID, title: 'x' }), { method: 'DELETE', url: `/workspace/api/tasks/${ID}`, body: null });
    assert.deepEqual(undoRequest({ kind: 'note', id: ID, title: 'x' }), { method: 'DELETE', url: `/workspace/api/notes/${ID}`, body: null });
    assert.deepEqual(undoRequest({ kind: 'event', id: ID, title: 'x' }), { method: 'POST', url: `/workspace/api/events/${ID}/cancel`, body: null });
    assert.deepEqual(undoRequest({ kind: 'timer', id: ID, title: 'x' }), { method: 'POST', url: `/workspace/timers/${ID}`, body: { act: 'cancel' } });
    assert.deepEqual(undoRequest({ kind: 'alarm', id: ID, title: 'x' }), { method: 'POST', url: `/workspace/timers/${ID}`, body: { act: 'cancel' } });
    assert.deepEqual(undoRequest({ kind: 'watch', id: ID, title: 'x' }), { method: 'DELETE', url: `/settings/watches/${ID}`, body: null });
});

test('a record of the main box has no undo here', () => {
    assert.equal(undoRequest({ kind: 'task', id: ID, title: 'x', remote: true }), null);
    assert.equal(resultCard({ kind: 'task', id: ID, title: 'x', remote: true }).remote, true);
});

test('the card closes after 30 seconds', () => {
    assert.equal(RESULT_SECONDS, 30);
    assert.equal(cardOpen(1000, 1000 + 29999), true);
    assert.equal(cardOpen(1000, 1000 + 30000), false);
    assert.equal(cardOpen(undefined, 5), false);
});

// node --experimental-vm-modules --test tests/js/cohostPanel.test.mjs
//
// Work row W-0545, between two boxes: a co-host on another box asks the host of a room, the host allows or
// refuses, the room shows who is live, and the end works from both sides. The two boxes are pinned in
// tests/Feature/CohostTwoBoxTest.php. This file pins the page side: the steps of the spoken acts, the calls
// of the panel and its words.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { LIVE_ACTS, liveAskStep, liveBroadcastStep, liveCallStep, liveCohostStep, liveHostStep, readLiveAct } from '../../resources/js/lib/liveRoomActs.js';

const src = async (path) => readFile(new URL('../../' + path, import.meta.url), 'utf8');

test('"ask the host" asks one time, and only in a room on another box', () => {
    assert.equal(liveAskStep('ask_live', { id: null, box: 'Ash box', state: 'none' }), true);
    for (const state of ['asked', 'allowed', 'refused']) assert.equal(liveAskStep('ask_live', { id: 'c1', box: 'Ash box', state }), false, state);
    assert.equal(liveAskStep('ask_live', null), false, 'a room of this box needs no question');
    assert.equal(liveAskStep('go_live', { state: 'none' }), false);
    assert.deepEqual(readLiveAct('ask_live'), { act: 'ask_live', places: [] });
    assert.deepEqual(readLiveAct('refuse_ask'), { act: 'refuse_ask', places: [] });
});

test('the host ends, allows and refuses people of other boxes with only what the server gave', () => {
    const others = [{ id: 'b1', can_end: true }, { id: 'c1', can_end: true, away: true }, { id: 'c2', can_end: false, away: true }];
    const asks = [{ id: 'c3', state: 'asked' }, { id: 'c4', state: 'refused' }, { id: 'c5', state: 'allowed' }];
    assert.deepEqual(liveCohostStep('refuse_live', { others, asks }), { end: ['c1'], allow: [], refuse: [] });
    assert.deepEqual(liveCohostStep('allow_live', { others, asks }), { end: [], allow: ['c3', 'c4'], refuse: [] });
    assert.deepEqual(liveCohostStep('refuse_ask', { others, asks }), { end: [], allow: [], refuse: ['c3'] });
    // A broadcast of this box and one of another box end through their own calls: neither list holds the other.
    assert.deepEqual(liveHostStep('refuse_live', { others }), { end: ['b1'], allow: [] });
    // A person who is not the host gets no list from the server, so nothing is done.
    for (const act of LIVE_ACTS) assert.deepEqual(liveCohostStep(act, {}), { end: [], allow: [], refuse: [] }, act);
    // The call and the own broadcast are left alone by the two new acts.
    for (const act of ['ask_live', 'refuse_ask']) {
        assert.deepEqual(liveCallStep(act, { inCall: true, micOn: true }), { join: false, leave: false, mic: null, camera: null });
        assert.equal(liveBroadcastStep(act, { inCall: true, ready: true, mine: true, phase: 'live' }), null);
    }
});

test('the calls of the page reach the routes of the box', async () => {
    const lib = await src('resources/js/lib/roomBroadcast.js');
    const routes = await src('routes/web.php');
    assert.match(lib, /askCohost = \(room\) => post\('\/broadcasts\/cohosts', \{ room \}\)/);
    assert.match(lib, /withdrawCohost = \(id\) => post\(`\/broadcasts\/cohosts\/\$\{id\}`, null, true, 'DELETE'\)/);
    assert.match(lib, /decideCohost = \(id, allow\) => post\(`\/broadcasts\/cohosts\/\$\{id\}\/\$\{allow \? 'allow' : 'refuse'\}`\)/);
    assert.match(lib, /endCohost = \(id\) => post\(`\/broadcasts\/cohosts\/\$\{id\}\/end`\)/);
    for (const line of ["Route::post('/cohosts', [$c, 'ask'])", "Route::delete('/cohosts/{id}', [$c, 'withdraw'])", "Route::post('/cohosts/{id}/allow', [$c, 'allow'])",
        "Route::post('/cohosts/{id}/refuse', [$c, 'refuse'])", "Route::post('/cohosts/{id}/end', [$c, 'end'])"]) assert.ok(routes.includes(line), line);
});

test('the panel asks, waits for the yes of the host, and gives the host the two answers', async () => {
    const panel = await src('resources/js/Components/Civic/Room/BroadcastPanel.vue');
    // The start is closed until the host of the other box said yes.
    assert.match(panel, /const awayWaits = computed\(\(\) => Boolean\(away\.value\) && away\.value\.state !== 'allowed'\)/);
    assert.match(panel, /const canStart = computed\(\(\) => [^\n]*!awayWaits\.value/);
    assert.match(panel, /:disabled="!ready \|\| refused \|\| awayWaits"/);
    assert.match(panel, /watch\(awayWaits, \(waits\) => \{ if \(waits\) open\.value = false; \}\)/);
    assert.match(panel, /<Btn variant="secondary" @click="askHost">\{\{ t\('c_personal\.coh_ask'\) \}\}<\/Btn>/);
    assert.match(panel, /<p class="text-sm" role="status">\{\{ t\('c_personal\.coh_asked'\) \}\}<\/p>/);
    assert.match(panel, /@click="askBack">\{\{ t\('c_personal\.coh_ask_back'\) \}\}/);
    assert.match(panel, /<p v-if="askProblem"[^>]*role="alert">\{\{ askProblem \}\}<\/p>/);
    // The host: each person who asks has Allow and Refuse, each with a label that names the person.
    assert.match(panel, /<li v-for="a in asks"[\s\S]*:aria-label="t\('c_personal\.coh_ask_allow_label', \{ name: a\.name \}\)" @click="decide\(a, true\)"/);
    assert.match(panel, /v-if="a\.state !== 'refused'"[^>]*:aria-label="[^"]*t\('c_personal\.coh_ask_refuse_label', \{ name: a\.name \}\)" @click="decide\(a, false\)"/);
    // Who is live: a person of another box is named with the box, and ended through the request.
    assert.match(panel, /<template v-if="b\.away">[^\n]*coh_other_box_to', \{ name: b\.by, box: b\.box, places: placesOf\(b\) \}/);
    assert.match(panel, /const endOther = \(b\) => \(b\.away \? endCohost\(b\.id\) : endBroadcast\(b\.id\)\)/);
    // While the question waits the page reads the answer each 5 seconds.
    assert.match(panel, /away\.value\?\.state === 'asked' \|\| beats % 3 === 0/);
    // The spoken acts use the same calls as the buttons.
    assert.match(panel, /if \(liveAskStep\(act, away\.value\)\) await askHost\(\)/);
    assert.match(panel, /for \(const id of far\.refuse\) await decide\(\{ id \}, false\)/);
    assert.doesNotMatch(panel, /type="password"/);
    // Right to left: no left or right spacing class in the panel.
    assert.doesNotMatch(panel, /\b(ml|mr|pl|pr|left|right)-\d/);
});

test('every word of the panel is in the English list, and the spoken acts have their words', async () => {
    const panel = await src('resources/js/Components/Civic/Room/BroadcastPanel.vue');
    const words = JSON.parse(await src('resources/js/i18n/locales/en/c_personal.json'));
    const used = [...panel.matchAll(/t\('c_personal\.(coh_[a-z_]+)'/g)].map((m) => m[1]);
    for (const key of ['coh_away', 'coh_ask', 'coh_asked', 'coh_ask_back', 'coh_ask_allowed', 'coh_other_box', 'coh_other_box_to', 'coh_asks_title', 'coh_asks_note',
        'coh_ask_from', 'coh_ask_refused', 'coh_ask_allow', 'coh_ask_allow_label', 'coh_ask_refuse', 'coh_ask_refuse_label', 'coh_ask_may', 'coh_ask_stop', 'coh_ask_stop_label']) assert.ok(used.includes(key), key);
    for (const key of used) assert.equal(typeof words[key], 'string', key);
    const spoken = JSON.parse(await src('resources/js/i18n/locales/en/c_spoken.json'));
    const said = JSON.parse(await src('resources/js/i18n/locales/en/c_flow.json'));
    const php = await src('app/Services/Assistant/Voice/PersonalRoomVoice.php');
    for (const [act, list, answer] of [['ask_live', 'live_ask_live', 'spoken_live_ask_host'], ['refuse_ask', 'live_refuse_ask', 'spoken_live_refuse_ask']]) {
        assert.ok(php.includes(`'${act}' => ['${list}', '${answer}'],`), act);
        assert.equal(typeof spoken['spoken_words_' + list], 'string', list);
        assert.equal(typeof said[answer], 'string', answer);
    }
});

test('the page for a room on another box asks by address, lists the answers and opens the room after the yes', async () => {
    const page = await src('resources/js/Pages/Personal/AwayRooms.vue');
    assert.match(page, /askCohost\(address\.value\.trim\(\)\)/);
    // The room opens only for a question the host allowed, with the pass of that question.
    assert.match(page, /v-if="current && current\.state === 'allowed'"[\s\S]*call-mode="cohost" :token-url="`\/broadcasts\/cohosts\/\$\{current\.id\}\/call-token`"/);
    assert.match(page, /<HhStatus :notice="notice" :error="error" \/>/);
    const words = JSON.parse(await src('resources/js/i18n/locales/en/c_personal.json'));
    for (const [, key] of page.matchAll(/t\('c_personal\.([a-z_]+)'/g)) assert.equal(typeof words[key], 'string', key);
    for (const state of ['asked', 'allowed', 'refused']) assert.equal(typeof words['awr_state_' + state], 'string', state);
    // The call takes its pass from that address, and the room shows the broadcast panel and hears the spoken acts.
    const call = await src('resources/js/lib/callSession.js');
    assert.match(call, /descriptor\.mode === 'cohost' && descriptor\.tokenUrl\) return passRequester\(descriptor\.tokenUrl\)/);
    const room = await src('resources/js/Components/Civic/Room/LiveRoom.vue');
    assert.match(room, /v-if="callMode !== 'url' && callMode !== 'guest'"/);
    // The page stands in the page list, so the menus, the search and the voice know it.
    assert.match(await src('resources/registry/pages.json'), /"href":"\/broadcasts\/rooms"/);
});

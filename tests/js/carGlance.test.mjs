// node --test tests/js/carGlance.test.mjs
//
// THE GLANCE CARDS OF THE CAR HOME (work row W-0926): lib/carGlance.js, Pages/Device/Car.vue,
// Layouts/carVoice.js. Pins: the three cards and their words, the same words shown and said; the
// navigation link of the next event; each card is said when the driver asks for it by voice.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { GLANCE_CARDS, GLANCE_URL, glanceLine, glanceWhen, loadGlance, sayGlance, spokenGlance } from '../../resources/js/lib/carGlance.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const en = JSON.parse(await read('resources/js/i18n/locales/en/c_personal.json'));
/* The English catalogue, read the way the app reads it. */
const t = (key, values = {}, count = 1) => {
    const text = en[key.replace(/^c_personal\./, '')];
    assert.equal(typeof text, 'string', 'missing key ' + key);
    const forms = text.split(' | ');
    const form = forms.length > 1 && count !== 1 ? forms[1] : forms[0];
    return form.replace(/\{(\w+)\}/g, (_, name) => String(values[name]));
};
const now = new Date('2026-03-02T08:00:00');
const glance = {
    event: { title: 'Dentist', starts_at: '2026-03-03T14:30:00', all_day: false, place: '12 Example Street', navigation_url: 'https://www.openstreetmap.org/search?query=12%20Example%20Street' },
    unread: { total: 4, messages: 2, texts: 1, mail: 1 },
    deadline: { kind: 'ranked', place: 'Springfield', at: '2026-03-05T20:00:00', href: '/elections/x' },
};

test('the three cards are pinned, in order', () => {
    assert.deepEqual(GLANCE_CARDS, ['event', 'unread', 'deadline']);
    assert.equal(GLANCE_URL, '/car/data');
});

test('each card has words for what it holds and for nothing', () => {
    const how = { locale: 'en', now };
    assert.equal(glanceLine('event', glance, t, how), 'Dentist, Tuesday, March 3 at 2:30 PM. It is at 12 Example Street.');
    assert.equal(glanceLine('unread', glance, t, how), 'You have 4 unread messages.');
    assert.equal(glanceLine('deadline', glance, t, how), 'Voting in Springfield closes Thursday, March 5 at 8:00 PM.');
    assert.equal(glanceLine('deadline', { deadline: { ...glance.deadline, kind: 'approval' } }, t, how), 'The approval round in Springfield closes Thursday, March 5 at 8:00 PM.');
    // An event with no place, an all-day event, one message.
    assert.equal(glanceLine('event', { event: { ...glance.event, place: null } }, t, how), 'Dentist, Tuesday, March 3 at 2:30 PM.');
    assert.equal(glanceLine('event', { event: { title: 'Fair', starts_at: '2026-03-02T00:00:00', all_day: true, place: null } }, t, how), 'Fair, all day today.');
    assert.equal(glanceLine('event', { event: { title: 'Fair', starts_at: '2026-03-04T00:00:00', all_day: true, place: null } }, t, how), 'Fair, all day on Wednesday, March 4.');
    assert.equal(glanceLine('unread', { unread: { total: 1 } }, t, how), 'You have 1 unread message.');
    // Nothing to show: the card says so.
    const empty = { event: null, unread: { total: 0 }, deadline: null };
    assert.equal(glanceLine('event', empty, t, how), 'You have no event coming.');
    assert.equal(glanceLine('unread', empty, t, how), 'You have no unread messages.');
    assert.equal(glanceLine('deadline', empty, t, how), 'No civic deadline is coming for the places you live in.');
    assert.equal(glanceLine('other', glance, t, how), '');
    assert.equal(glanceWhen('not a date'), '');
});

test('spoken words pick a card, and other words pick none', () => {
    for (const said of ['What is my next event?', 'next appointment', 'where am I going next']) assert.equal(spokenGlance(said, t), 'event', said);
    for (const said of ['Do I have unread messages?', 'how many new messages', 'any messages', 'read the unread count']) assert.equal(spokenGlance(said, t), 'unread', said);
    for (const said of ['What is the next civic deadline?', 'next deadline', 'when does voting close']) assert.equal(spokenGlance(said, t), 'deadline', said);
    for (const said of ['', 'call my sister', 'play music', 'add an event for tomorrow', 'send a message to Bo']) assert.equal(spokenGlance(said, t), null, said);
});

test('a driver asks for a card in Spanish', async () => {
    const texts = JSON.parse(await read('resources/js/i18n/locales/es/c_personal.json'));
    const es = key => texts[key.replace(/^c_personal\./, '')];
    for (const said of ['¿Cuál es mi próximo evento?', 'próxima cita', '¿adónde voy ahora?', 'dime mi próxima reunión']) assert.equal(spokenGlance(said, es), 'event', said);
    for (const said of ['¿Tengo mensajes sin leer?', '¿cuántos mensajes nuevos tengo?', 'hay mensajes nuevos']) assert.equal(spokenGlance(said, es), 'unread', said);
    for (const said of ['¿Cuál es el próximo plazo?', '¿cuándo cierra la votación?', 'cuándo termina la votación']) assert.equal(spokenGlance(said, es), 'deadline', said);
    for (const said of ['', 'llama a mi hermana', 'pon música', 'añade un evento para mañana', 'envía un mensaje a Ana']) assert.equal(spokenGlance(said, es), null, said);
});

test('a card asked for by voice is read from the node and said', async () => {
    const said = [];
    const how = { load: async () => glance, t, say: text => said.push(text), locale: 'en' };
    for (const card of GLANCE_CARDS) assert.ok((await sayGlance(card, how)).length > 0, card);
    assert.equal(said.length, 3);
    assert.match(said[0], /^Dentist, /);
    assert.equal(said[1], 'You have 4 unread messages.');
    assert.match(said[2], /^Voting in Springfield closes /);
    // The node did not answer, or the read failed: nothing is said and the words go to the assistant.
    assert.equal(await sayGlance('event', { ...how, load: async () => null }), '');
    assert.equal(await sayGlance('event', { ...how, load: async () => { throw new Error('offline'); } }), '');
    assert.equal(await sayGlance('other', how), '');
    assert.equal(said.length, 3);
    // The read of the cards.
    const calls = [];
    const got = await loadGlance(async (url, init) => { calls.push([url, init.credentials]); return { ok: true, json: async () => ({ glance }) }; });
    assert.deepEqual(calls, [['/car/data', 'same-origin']]);
    assert.equal(got, glance);
    assert.equal(await loadGlance(async () => ({ ok: false })), null);
});

test('the car home shows the cards large, with a Read button each and the navigation link of the event', async () => {
    const page = await read('resources/js/Pages/Device/Car.vue');
    assert.match(page, /GLANCE_CARDS\.map\(id => \(\{ id, text: glanceLine\(id, props\.glance, t, /);
    assert.match(page, /<article v-for="c in cards" :key="c\.id" class="carhome-card" :data-glance="c\.id">/);
    assert.match(page, /<Btn class="carhome-card-btn" variant="secondary" @click="read\(c\.text\)">/, 'the button says the words the card shows');
    assert.match(page, /<a v-if="c\.id === 'event' && navUrl" class="btn btn--primary carhome-card-btn" :href="navUrl"/);
    assert.match(page, /rel="noopener noreferrer"/);
    assert.match(page, /\.carhome-card-text \{[^}]*font-size: clamp\(1\.4rem/, 'large type');
    assert.match(page, /\.carhome-card-btn \{ min-block-size: 4rem/, 'a large target');
    // The voice button of the car bar says a card before it sends the words to the assistant.
    const voice = await read('resources/js/Layouts/carVoice.js');
    const at = voice.indexOf('const card = spokenGlance(said, glanceWords);');
    assert.ok(at > 0 && at < voice.indexOf('await send(said, { path: path.value });'));
    assert.match(voice, /if \(card && await sayGlance\(card, \{ load: \(\) => loadGlance\(\), t: glanceWords, say: readAloud, /);
});

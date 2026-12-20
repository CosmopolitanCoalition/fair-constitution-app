// W-0579: the rooms list inside the Messages page. The "when" of a row, and the wiring of the merge.
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import test from 'node:test';
import { roomWhen } from '../../resources/js/lib/roomsList.js';

const read = (p) => readFileSync(new URL('../../' + p, import.meta.url), 'utf8');
const NOW = Date.parse('2026-12-20T12:00:00Z');

test('the when of a room row: now, minutes, hours, a weekday, then a date', () => {
    assert.equal(roomWhen(null, NOW), null);
    assert.equal(roomWhen('not a time', NOW), null);
    assert.deepEqual(roomWhen('2026-12-20T11:59:40Z', NOW), { unit: 'now' });
    assert.deepEqual(roomWhen('2026-12-20T11:15:00Z', NOW), { unit: 'm', n: 45 });
    assert.deepEqual(roomWhen('2026-12-20T05:00:00Z', NOW), { unit: 'h', n: 7 });
    assert.equal(roomWhen('2026-12-17T12:00:00Z', NOW).unit, 'weekday');
    assert.equal(roomWhen('2026-12-01T12:00:00Z', NOW).unit, 'day');
});

test('the rooms list is part of the Messages page and has no page of its own', () => {
    assert.equal(existsSync(new URL('../../resources/js/Pages/Civic/PrivateRooms.vue', import.meta.url)), false);
    const page = read('resources/js/Pages/Personal/Messages.vue');
    assert.match(page, /<RoomsList :created="created_room" \/>/);
    const list = read('resources/js/Components/Messages/RoomsList.vue');
    assert.match(list, /\/civic\/rooms\/list/);
    // The share step of a new room, the personal room and the public live rooms are one step away.
    for (const mark of ["kind: 'space'", '/civic/rooms/new', '/civic/rooms/mine', 'href="/rooms"']) assert.ok(list.includes(mark), mark);
});

test('no page links the old rooms list address', () => {
    for (const p of ['resources/js/Components/Civic/CommunityNav.vue', 'resources/js/Pages/Civic/PrivateRoom.vue', 'resources/js/Pages/Civic/PrivateRoomCreate.vue',
        'resources/js/Pages/Personal/ShareIn.vue', 'resources/js/Pages/Rooms/Directory.vue']) {
        assert.equal(/href:? ?=?"?'?\/civic\/rooms['"]/.test(read(p).replace("path: '/civic/rooms'", '')), false, p);
    }
});

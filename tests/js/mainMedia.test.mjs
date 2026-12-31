// node --test tests/js/mainMedia.test.mjs
//
// Lane main-media: the pure parts of the main box source on the Media page of a helper box.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { HERE, MAIN, isMainAddress, mainActList, mixActList, mainFault, mainPlayItem, mainPlayList, parentPath, sourceChoices } from '../../resources/js/lib/mainMedia.js';
import { tracked } from '../../resources/js/lib/playPosition.js';
import { knownDirect } from '../../resources/js/lib/playSource.js';

const TOKEN = 'A'.repeat(24) + 'b'.repeat(24);
const ADDRESS = `https://home.example.test/sound/out/${TOKEN}`;

test('the source choice shows only when the main box is offered', () => {
    assert.deepEqual(sourceChoices(null), []);
    assert.deepEqual(sourceChoices(undefined), []);
    assert.deepEqual(sourceChoices({ name: 'Home box' }).map(c => c.id), [HERE, MAIN]);
});

test('only an address of a tokened file on the main box is taken', () => {
    assert.equal(isMainAddress(ADDRESS), true);
    assert.equal(isMainAddress(`http://192.168.1.5:8080/sound/out/${TOKEN}`), true);
    assert.equal(isMainAddress(`https://home.example.test/sub/sound/out/${TOKEN}`), true);
    assert.equal(isMainAddress(`javascript:alert(1)//sound/out/${TOKEN}`), false);
    assert.equal(isMainAddress(`https://home.example.test/sound/out/short`), false);
    assert.equal(isMainAddress(`https://home.example.test/sound/out/${TOKEN}?x=1`), false);
    assert.equal(isMainAddress(`/sound/out/${TOKEN}`), false);
    assert.equal(isMainAddress(null), false);
});

test('a file of the main box plays from its address and never meets a file of this box', () => {
    const entry = { name: 'Film.mp4', path: 'Films/Film.mp4', kind: 'video', dir: false };
    const item = mainPlayItem(entry, { address: ADDRESS, kind: 'video', name: 'Film.mp4' });
    assert.equal(item.src, ADDRESS);
    assert.equal(item.path, 'main:Films/Film.mp4');
    assert.equal(item.kind, 'video');
    assert.equal(item.source, MAIN);
    // The player opens the address directly and asks this box for no copy.
    assert.equal(knownDirect(item), true);
    // The position of an item with its own address stays out of this box's saved positions.
    assert.equal(tracked(item), false);

    assert.equal(mainPlayItem({ ...entry, dir: true }, { address: ADDRESS }), null);
    assert.equal(mainPlayItem(entry, { address: '/workspace/media/stream?path=x' }), null);
    assert.equal(mainPlayItem(entry, null), null);
    assert.equal(mainPlayItem({ ...entry, kind: 'image' }, { address: ADDRESS, kind: 'image' }), null);
});

test('the folder above a path', () => {
    assert.equal(parentPath('Films/Old/One'), 'Films/Old');
    assert.equal(parentPath('Films'), '');
    assert.equal(parentPath(''), '');
    assert.equal(parentPath(null), '');
});

test('a refusal is said with the key of this lane, and anything else is "did not answer"', () => {
    const t = k => `T:${k}`;
    assert.equal(mainFault(t, { message_key: 'c_personal.mmb_refused' }), 'T:c_personal.mmb_refused');
    assert.equal(mainFault(t, { message_key: 'c_auth.something' }), 'T:c_personal.mmb_no_answer');
    assert.equal(mainFault(t, null), 'T:c_personal.mmb_no_answer');
    assert.equal(mainFault(t, {}), 'T:c_personal.mmb_no_answer');
});

test('every key the page and the server name exists in English', () => {
    const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
    for (const k of ['mmb_source', 'mmb_this_box', 'mmb_main_box', 'mmb_main_intro', 'mmb_loading', 'mmb_not_owner', 'mmb_no_answer', 'mmb_refused', 'mmb_no_library', 'mmb_not_found']) {
        assert.equal(typeof en[k], 'string', k);
        assert.equal(en[k].includes('\u2014'), false, `${k} has no em-dash`);
    }
    assert.match(en.sat_from_media_stream, /own/);
});

test('the next song of the main box follows by itself, and a spoken play becomes a list', () => {
    const files = [{ name: 'A', path: 'M/a.mp3', kind: 'audio' }, { name: 'Sub', path: 'M/Sub', dir: true, kind: 'folder' }, { name: 'B', path: 'M/b & c.mp3', kind: 'audio' }];
    const picked = { path: 'main:M/a.mp3', src: 'http://box/sound/out/x' };
    const list = mainPlayList(files, picked);
    assert.equal(list.length, 2);
    assert.equal(list[0], picked);
    assert.deepEqual([list[1].path, list[1].src, list[1].play], ['main:M/b & c.mp3', '/workspace/media/main/open?path=M%2Fb%20%26%20c.mp3', 'direct']);
    const said = mainActList('main:' + JSON.stringify([{ path: 'M/a.mp3', name: 'A', kind: 'audio' }]));
    assert.equal(said[0].src, '/workspace/media/main/open?path=M%2Fa.mp3');
    // Songs and films stay in their order. The one with "at" plays first, on this box and from the main box.
    const files2 = [{ path: 'M/a.mp3', name: 'A', kind: 'audio' }, { path: 'F/f.mp4', name: 'F', kind: 'video', at: true }, { path: 'F/x.jpg', name: 'X', kind: 'image' }];
    assert.deepEqual(mixActList('mix:' + JSON.stringify(files2)), [{ name: 'A', kind: 'audio', dir: false, path: 'M/a.mp3' }, { name: 'F', kind: 'video', dir: false, path: 'F/f.mp4', at: true }]);
    assert.deepEqual(mainActList('main:' + JSON.stringify(files2)).map(i => [i.path, i.at]), [['main:M/a.mp3', undefined], ['main:F/f.mp4', true]]);
    assert.deepEqual([mixActList('main:[]'), mixActList('mix:{'), mixActList(undefined)], [[], [], []]);
    assert.deepEqual([mainActList('pause'), mainActList('main:{bad'), mainActList(null)], [[], [], []]);
});

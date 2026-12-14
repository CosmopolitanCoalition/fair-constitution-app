// node --test tests/js/projectFiles.test.mjs
//
// Lane project-files: the helpers of the content project page (which player an item takes, its
// caption files, the time left of an upload, the piece-by-piece upload) and the English keys.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { pjfCaptionsOf, pjfFileUrl, pjfSendFile, pjfShowAs, pjfTimeLeft } from '../../resources/js/lib/projectFiles.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));

test('each item kind takes its own player', () => {
    assert.equal(pjfShowAs({ kind: 'thumbnail', name: 'a 01.jpg' }), 'picture');
    assert.equal(pjfShowAs({ kind: 'audio', name: 'a audio.m4a' }), 'audio');
    assert.equal(pjfShowAs({ kind: 'master', name: 'a.mp4', path: 'Projects/x/a.mp4' }), 'video');
    assert.equal(pjfShowAs({ kind: 'recording', name: 'voice.wav', path: 'voice.wav' }), 'audio');
    // A file of an organization is kept under its id; the name gives the type.
    assert.equal(pjfShowAs({ kind: 'recording', name: 'voice.mp3', path: '0b8c-id' }), 'audio');
    assert.equal(pjfShowAs({ kind: 'transcript', name: 't.json' }), null);
    assert.equal(pjfFileUrl('p', 'i'), '/workspace/content/p/items/i/file');
});

test('the caption files of an item are the ones made from it', () => {
    const items = [{ id: 'c1', kind: 'captions', source_item_id: 'm' }, { id: 'c2', kind: 'translated_captions', source_item_id: 'm' },
        { id: 'c3', kind: 'captions', source_item_id: 'x' }, { id: 'a', kind: 'audio', source_item_id: 'm' }];
    assert.deepEqual(pjfCaptionsOf(items, 'm').map(i => i.id), ['c1', 'c2']);
    assert.deepEqual(pjfCaptionsOf(null, 'm'), []);
});

test('the time left is not known before a piece is measured', () => {
    assert.equal(pjfTimeLeft(0, 0, 100), null);
    assert.equal(pjfTimeLeft(50, 5, 100), 10);
});

test('a file goes in pieces from the byte the node has, and ends with the project', async () => {
    const calls = [];
    let received = 2; // an upload on its way: the node already has two bytes
    const send = async (url, o) => {
        calls.push(url);
        if (url.endsWith('/uploads')) {
            return new Response(JSON.stringify({ upload: { id: 'u', received_bytes: received, chunk_bytes: 3 } }), { status: 200 });
        }
        const offset = Number(o.body.get('offset'));
        const size = o.body.get('chunk').size;
        assert.equal(offset, received);
        received += size;
        const done = received === 10;
        return new Response(JSON.stringify({ upload: { id: 'u', received_bytes: received, chunk_bytes: 3 }, done, project: done ? { id: 'p' } : undefined }), { status: 200 });
    };
    const seen = [];
    let clock = 0;
    const out = await pjfSendFile({ file: new Blob(['0123456789']), name: 'a.mp4', base: '/workspace/content/p', send,
        onProgress: p => seen.push(p.received), now: () => (clock += 1000) });
    assert.deepEqual(out.project, { id: 'p' });
    assert.deepEqual(seen, [2, 5, 8, 10]);
    assert.equal(calls.filter(u => u.endsWith('/chunk')).length, 3);
});

test('every key the project file parts use exists in English', () => {
    for (const rel of ['../../resources/js/Components/Media/ProjectChunkUpload.vue', '../../resources/js/Components/Media/ProjectItemPlayer.vue', '../../resources/js/Pages/Node/MediaWorker.vue']) {
        const src = readFileSync(new URL(rel, import.meta.url), 'utf8');
        for (const [, key] of src.matchAll(/c_personal\.(pjf_[a-z_]+)/g)) assert.ok(en[key], key);
    }
});

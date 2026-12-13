// node --test tests/js/videoUpload.test.mjs
//
// W-0449 - the sender that puts a film on the box in pieces
// (resources/js/lib/videoUpload.js). A small fake box stands in for the
// server: it counts bytes the way the real one does. No network, no DOM.
import assert from 'node:assert/strict';
import test from 'node:test';
import { sendFile, sizeText, UploadError } from '../../resources/js/lib/videoUpload.js';

const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

// A fake box. `plan` can make chosen chunk requests fail.
function fakeBox({ chunk = 4, alreadyReceived = 0, plan = {} } = {}) {
    const box = { received: alreadyReceived, total: 0, bytes: [], calls: [], chunkCalls: 0, status: 'open', stopped: false };
    box.fetcher = async (url, options = {}) => {
        box.calls.push(`${options.method} ${url}`);
        if (url === '/videos/manage/uploads' && options.method === 'POST') {
            const body = JSON.parse(options.body);
            box.started = body;
            box.total = body.total_bytes;
            return json(200, { ok: true, id: 'u1', video_id: 'v-film', status: 'open', received_bytes: box.received, total_bytes: box.total, chunk_bytes: chunk });
        }
        if (url === '/videos/manage/uploads/u1' && options.method === 'GET') {
            const status = box.total > 0 && box.received === box.total ? 'done' : box.status;
            return json(200, { ok: true, id: 'u1', video_id: 'v-film', status, received_bytes: box.received, total_bytes: box.total });
        }
        if (url === '/videos/manage/uploads/u1' && options.method === 'DELETE') {
            box.stopped = true;
            return json(200, { ok: true });
        }
        if (url === '/videos/manage/uploads/u1/chunk') {
            box.chunkCalls += 1;
            const act = plan[box.chunkCalls];
            const offset = Number(options.body.get('offset'));
            const piece = new Uint8Array(await options.body.get('chunk').arrayBuffer());
            if (act === 'drop-before') throw new TypeError('network down');
            if (offset !== box.received) return json(409, { ok: false, reason: 'offset', received_bytes: box.received });
            if (act === 'wrong-type') return json(422, { ok: false, reason: 'wrong_type', message: 'not a film' });
            box.bytes.push(...piece);
            box.received += piece.length;
            // The piece was written, but the answer never reached the sender.
            if (act === 'drop-after') throw new TypeError('network down');
            const done = box.received === box.total;
            return json(200, { ok: true, received_bytes: box.received, total_bytes: box.total, done, video_id: 'v-film' });
        }
        return json(404, {});
    };
    return box;
}

const fileOf = (text, name = 'film.mp4') => new File([text], name);
const noWait = async () => {};

test('a file goes up in pieces and the bytes arrive in order', async () => {
    const box = fakeBox({ chunk: 4 });
    const seen = [];
    const done = await sendFile({
        file: fileOf('0123456789'),
        start: { title: 'Film', kind: 'master' },
        fetcher: box.fetcher,
        onProgress: (r, t) => seen.push(`${r}/${t}`),
        pause: noWait,
    });
    assert.equal(done.done, true);
    assert.equal(done.video_id, 'v-film');
    assert.equal(box.chunkCalls, 3);
    assert.equal(Buffer.from(box.bytes).toString(), '0123456789');
    assert.deepEqual(seen, ['0/10', '4/10', '8/10', '10/10']);
    assert.equal(box.started.filename, 'film.mp4');
    assert.equal(box.started.total_bytes, 10);
    assert.equal(box.started.kind, 'master');
});

test('an upload already on its way goes on from the byte the box names', async () => {
    const box = fakeBox({ chunk: 4, alreadyReceived: 8 });
    box.bytes.push(...Buffer.from('01234567'));
    await sendFile({ file: fileOf('0123456789'), start: { video_id: 'v-film', kind: 'master' }, fetcher: box.fetcher, pause: noWait });
    assert.equal(box.chunkCalls, 1);
    assert.equal(Buffer.from(box.bytes).toString(), '0123456789');
});

test('a dropped connection: no byte is lost and none is written twice', async () => {
    const box = fakeBox({ chunk: 4, plan: { 2: 'drop-before', 3: 'drop-after' } });
    const done = await sendFile({ file: fileOf('0123456789'), start: { title: 'Film', kind: 'master' }, fetcher: box.fetcher, pause: noWait });
    assert.equal(done.done, true);
    assert.equal(Buffer.from(box.bytes).toString(), '0123456789');
    assert.ok(box.calls.includes('GET /videos/manage/uploads/u1'), 'the sender asked the box for its count');
});

test('the last piece arrives but its answer is lost: the upload still ends as done', async () => {
    const box = fakeBox({ chunk: 4, plan: { 3: 'drop-after' } });
    const done = await sendFile({ file: fileOf('0123456789'), start: { title: 'Film', kind: 'master' }, fetcher: box.fetcher, pause: noWait });
    assert.equal(done.done, true);
    assert.equal(done.video_id, 'v-film');
    assert.equal(box.chunkCalls, 3);
    assert.equal(Buffer.from(box.bytes).toString(), '0123456789');
});

test('a connection that stays down ends with the reason "network"', async () => {
    const plan = {};
    for (let i = 1; i <= 20; i += 1) plan[i] = 'drop-before';
    const box = fakeBox({ chunk: 4, plan });
    await assert.rejects(
        sendFile({ file: fileOf('0123456789'), start: { title: 'Film', kind: 'master' }, fetcher: box.fetcher, retries: 3, pause: noWait }),
        (err) => err instanceof UploadError && err.reason === 'network',
    );
    assert.equal(box.chunkCalls, 4);
});

test('a refusal from the box carries its reason', async () => {
    const box = fakeBox({ chunk: 4, plan: { 1: 'wrong-type' } });
    await assert.rejects(
        sendFile({ file: fileOf('not a film'), start: { title: 'Film', kind: 'master' }, fetcher: box.fetcher, pause: noWait }),
        (err) => err instanceof UploadError && err.reason === 'wrong_type' && err.message === 'not a film',
    );

    const refuse = async () => json(403, { message: 'Forbidden' });
    await assert.rejects(
        sendFile({ file: fileOf('x'), start: { title: 'Film', kind: 'master' }, fetcher: refuse }),
        (err) => err instanceof UploadError && err.reason === 'forbidden',
    );
});

test('stop ends the upload and tells the box to delete what arrived', async () => {
    const box = fakeBox({ chunk: 4 });
    let pieces = 0;
    await assert.rejects(
        sendFile({
            file: fileOf('0123456789'),
            start: { title: 'Film', kind: 'master' },
            fetcher: box.fetcher,
            onProgress: () => { pieces += 1; },
            isStopped: () => pieces >= 2,
            pause: noWait,
        }),
        (err) => err instanceof UploadError && err.reason === 'stopped',
    );
    assert.equal(box.stopped, true);
    assert.equal(box.chunkCalls, 1);
});

test('sizeText gives a short size', () => {
    assert.equal(sizeText(512), '512 B');
    assert.equal(sizeText(1536), '1.5 KB');
    assert.equal(sizeText(4 * 1024 * 1024), '4.0 MB');
    assert.equal(sizeText(-1), '');
});

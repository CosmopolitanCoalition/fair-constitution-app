// Send one file to the video manager in pieces (W-0449).
//
// The box counts the bytes that arrived. This sender asks the box where to go
// on, cuts the next piece from the file and sends it. When a request fails, it
// asks the box for the count again and goes on from that byte. So a dropped
// connection, or a page that was closed and opened again, costs one piece.
//
// The caller passes `fetcher`, a fetch-like function that adds the session
// headers. That keeps this file free of the page and easy to test.

import { sizeIn } from './fileSize.js';

/** A refusal from the box, or a failure of the connection. `reason` is a short fixed word. */
export class UploadError extends Error {
    constructor(reason, message = '', extra = {}) {
        super(message || reason);
        this.name = 'UploadError';
        this.reason = reason;
        this.extra = extra;
    }
}

const BASE = '/videos/manage/uploads';

async function readJson(res) {
    try {
        return await res.json();
    } catch {
        return {};
    }
}

// Turn an answer that is not a success into an UploadError.
function refusal(res, body) {
    if (res.status === 403) return new UploadError('forbidden', body.message);
    if (res.status === 429) return new UploadError('busy', body.message);
    if (body && body.reason) return new UploadError(body.reason, body.message, body);
    // A form check from the box: the first message it gives.
    const first = body && body.errors ? Object.values(body.errors)[0] : null;
    return new UploadError('generic', Array.isArray(first) ? first[0] : (body.message || ''));
}

/**
 * Send `file`. `start` names the film and the kind:
 *   { video_id } or { title, subject, summary }, plus kind, lang, replace.
 * Returns the last answer of the box: { done: true, video_id, ... }.
 *
 * onProgress(received, total) runs after every piece.
 * isStopped() is asked before every piece; true ends the upload with reason 'stopped'.
 * retries is how many failed requests in a row are accepted before giving up.
 * pause(ms) waits between tries; a test passes a function that does not wait.
 */
export async function sendFile({ file, start, fetcher, onProgress = null, isStopped = null, retries = 5, pause = null }) {
    const wait = pause || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
    const total = file.size;

    const opened = await fetcher(BASE, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...start, filename: file.name, total_bytes: total }),
    });
    const first = await readJson(opened);
    if (!opened.ok || !first.ok) throw refusal(opened, first);

    const id = first.id;
    const piece = Math.max(1, Number(first.chunk_bytes) || 1);
    let received = Number(first.received_bytes) || 0;
    let failures = 0;
    if (onProgress) onProgress(received, total);

    // Ask the box how many bytes it has. Used after a failed request.
    const recount = async () => {
        const res = await fetcher(`${BASE}/${id}`, { method: 'GET' });
        const body = await readJson(res);
        if (!res.ok || !body.ok) throw refusal(res, body);
        if (body.status !== 'open' && body.status !== 'done') throw new UploadError('closed', '');
        return body;
    };

    while (received < total) {
        if (isStopped && isStopped()) {
            try {
                await fetcher(`${BASE}/${id}`, { method: 'DELETE' });
            } catch {
                // The box clears an upload that gets no new piece.
            }
            throw new UploadError('stopped', '');
        }

        const form = new FormData();
        form.append('offset', String(received));
        form.append('chunk', file.slice(received, Math.min(total, received + piece)), 'piece.bin');

        let res;
        try {
            res = await fetcher(`${BASE}/${id}/chunk`, { method: 'POST', body: form });
        } catch {
            // The connection failed. Wait, ask for the count, go on from there.
            failures += 1;
            if (failures > retries) throw new UploadError('network', '');
            await wait(Math.min(8000, 500 * 2 ** failures));
            try {
                const now = await recount();
                // The last piece arrived and only its answer was lost.
                if (now.status === 'done') {
                    if (onProgress) onProgress(total, total);
                    return { ok: true, done: true, video_id: now.video_id, received_bytes: total, total_bytes: total };
                }
                received = Number(now.received_bytes) || 0;
            } catch (err) {
                if (err instanceof UploadError && err.reason !== 'generic') throw err;
            }
            continue;
        }

        const body = await readJson(res);

        if (res.status === 409 && body.reason === 'offset') {
            // The box waits for another byte. Go on from the byte it names.
            failures += 1;
            if (failures > retries) throw new UploadError('network', '');
            received = Number(body.received_bytes) || 0;
            continue;
        }
        if (res.status >= 500 && body.reason !== 'disk') {
            failures += 1;
            if (failures > retries) throw refusal(res, body);
            await wait(Math.min(8000, 500 * 2 ** failures));
            continue;
        }
        if (!res.ok || !body.ok) throw refusal(res, body);

        failures = 0;
        received = Number(body.received_bytes) || 0;
        if (onProgress) onProgress(received, total);
        if (body.done) return body;
    }

    throw new UploadError('broken', '');
}

/** A byte count as a short text, for example "1.4 GB". */
export function sizeText(bytes) {
    const n = Number(bytes);
    if (!Number.isFinite(n) || n < 0) return '';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = n;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }
    return sizeIn(unit === 0 ? value : value.toFixed(value >= 100 ? 0 : 1), units[unit]);
}

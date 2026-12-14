/**
 * Lane project-files. Helpers of the content project page: the address of an item's file, which
 * player an item takes, its caption files, and the piece-by-piece upload of a large recording.
 */

const AUDIO_EXT = ['mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'flac'];

/** The address of the file of one project item. The route checks that the reader sees the project. */
export function pjfFileUrl(projectId, itemId) {
    return `/workspace/content/${projectId}/items/${itemId}/file`;
}

/** The address of a caption file of the project as WebVTT. */
export function pjfCaptionUrl(projectId, itemId) {
    return `/workspace/content/${projectId}/items/${itemId}/captions.vtt`;
}

/** How a page shows an item: 'picture', 'audio', 'video', or null when it has no file to show. */
export function pjfShowAs(item) {
    if (!item) return null;
    if (item.kind === 'thumbnail') return 'picture';
    if (item.kind === 'audio') return 'audio';
    if (!['recording', 'master', 'cut'].includes(item.kind)) return null;
    const ext = String(item.path || item.name || '').split('.').pop().toLowerCase();
    const fromName = String(item.name || '').split('.').pop().toLowerCase();
    return AUDIO_EXT.includes(ext) || AUDIO_EXT.includes(fromName) ? 'audio' : 'video';
}

/** The caption files and translated caption files made from one item. */
export function pjfCaptionsOf(items, itemId) {
    return (items || []).filter(i => (i.kind === 'captions' || i.kind === 'translated_captions') && i.source_item_id === itemId);
}

/**
 * The time left of an upload, from the bytes measured in this session. Null until one piece is
 * measured, so no time is invented.
 */
export function pjfTimeLeft(sentBytes, seconds, leftBytes) {
    if (!(sentBytes > 0) || !(seconds > 0)) return null;
    return Math.ceil(leftBytes / (sentBytes / seconds));
}

async function readJson(r) {
    try { return await r.json(); } catch { return {}; }
}

/**
 * Sends one file to a project in pieces and returns the last answer (it holds the project when
 * the file is complete). An upload of the same file already on its way goes on from the byte the
 * node has. When the node waits for another byte (409 with received_bytes), the next piece starts
 * there. A dropped connection is tried again a few times from the count the node reports.
 *
 * @param {object} o
 * @param {File|Blob} o.file
 * @param {string} o.name
 * @param {string} o.base           the project address, /workspace/content/<id>
 * @param {Function} o.send         csrfFetch or a test double: (url, options) => Response
 * @param {Function} [o.read]       fetch for reads: (url, options) => Response
 * @param {Function} [o.onProgress] ({ received, total, elapsed, left, uploadId }) on each piece
 * @param {() => boolean} [o.stopped] true when the person stopped the upload
 * @param {() => number} [o.now]    milliseconds, for tests
 */
export async function pjfSendFile({ file, name, base, send, read = null, onProgress = () => {}, stopped = () => false, now = () => Date.now() }) {
    const total = file.size;
    let r = await send(`${base}/uploads`, {
        method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ name, total_bytes: total }),
    });
    let j = await readJson(r);
    if (!r.ok) throw new Error(j.message || 'failed');
    let upload = j.upload;
    const began = now();
    const firstByte = upload.received_bytes;
    let tries = 0;
    let last = j;
    onProgress({ received: upload.received_bytes, total, elapsed: 0, left: null, uploadId: upload.id });

    while (upload.received_bytes < total) {
        if (stopped()) return { stopped: true, upload };
        const from = upload.received_bytes;
        const piece = file.slice(from, Math.min(total, from + upload.chunk_bytes));
        const form = new FormData();
        form.append('offset', String(from));
        form.append('chunk', piece, 'piece');
        try {
            r = await send(`${base}/uploads/${upload.id}/chunk`, { method: 'POST', headers: { Accept: 'application/json' }, body: form });
        } catch (e) {
            // The connection dropped. Ask the node how many bytes it has, then go on from there.
            if (++tries > 3 || !read) throw e;
            const s = await read(`${base}/uploads/${upload.id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (s.ok) upload = (await readJson(s)).upload || upload;
            continue;
        }
        j = await readJson(r);
        if (r.status === 409 && Number.isInteger(j.received_bytes)) {
            if (++tries > 3) throw new Error(j.message || 'failed');
            upload = { ...upload, received_bytes: j.received_bytes };
            continue;
        }
        if (!r.ok) throw new Error(j.message || 'failed');
        tries = 0;
        last = j;
        upload = j.upload;
        const elapsed = (now() - began) / 1000;
        onProgress({
            received: upload.received_bytes, total, elapsed,
            left: pjfTimeLeft(upload.received_bytes - firstByte, elapsed, total - upload.received_bytes), uploadId: upload.id,
        });
        if (j.done) break;
    }
    return last;
}

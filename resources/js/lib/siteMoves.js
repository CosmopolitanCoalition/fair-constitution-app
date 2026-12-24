/**
 * lib/siteMoves (W-1037): the file of a moved site goes to the box in pieces, and what stayed
 * behind on the old box, with the page where each key is set again. Plain rules, no framework.
 */
export const MOVE_OPEN = ['queued', 'running'];

/** The page where the person sets each key again. A code with no page needs no act. */
export const LEFT_HREF = {
    analytics: '/connections/services/site_analytics/setup',
    search: '/connections/services/search_console/setup',
    edge: '/connections/services/cloudflare/setup',
    payment: '/connections/payments',
};

/** Whole percent, never 100 before the end. */
export function percent(done, total) {
    if (!(total > 0)) return 0;
    return done >= total ? 100 : Math.min(99, Math.floor((done / total) * 100));
}

/** The seconds left, from the work already done in this visit. Null before the first part. */
export function secondsLeft(startedAt, now, from, done, total) {
    const did = done - from;
    if (did <= 0 || total <= done) return null;
    return ((now - startedAt) / 1000) * ((total - done) / did);
}

/**
 * Sends the file from the byte the box already has. `sendPiece(offset, blob)` answers how many
 * bytes the box has now. A box that answers another number moves the place; a box that takes
 * nothing three times ends the upload. Answers false when the person stopped it.
 */
export async function sendPieces({ file, have, pieceBytes, sendPiece, onProgress = () => {}, stopped = () => false }) {
    let at = have, idle = 0;
    onProgress(at);
    while (at < file.size) {
        if (stopped()) return false;
        const got = await sendPiece(at, file.slice(at, Math.min(file.size, at + pieceBytes)));
        idle = got > at ? 0 : idle + 1;
        if (idle >= 3) throw new Error('');
        at = got;
        onProgress(at);
    }
    return true;
}

/** An upload of this owner that is not finished, for a file of the same size. */
export const unfinished = (moves, owner, size) => (moves || []).find((m) => m.state === 'uploading' && m.owner.type === owner.type && m.owner.id === owner.id && m.bytes === size) || null;

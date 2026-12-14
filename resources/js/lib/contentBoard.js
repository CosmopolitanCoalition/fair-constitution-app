/**
 * Lane content-board (W-0639). Small helpers of the content board page.
 *
 * The node sends the board as columns, one for each stage. These helpers read that shape and
 * have no tie to Vue or to a browser, so they can be tested.
 */

/** The stages in their order. The node sends the same list; this one is used when it sends none. */
export const CBD_STAGES = ['recording', 'cut', 'captions', 'translated', 'published'];

/** The kind of row in the change feed that says a content project changed. */
export const CBD_FEED_KIND = 'media_project';

/** The address of the board data for one owner: "me" or the id of an organization. */
export function cbdDataUrl(owner) {
    const q = new URLSearchParams();
    if (owner && owner !== 'me') q.set('owner', String(owner));
    const s = q.toString();
    return s ? `/workspace/content/board/data?${s}` : '/workspace/content/board/data';
}

/**
 * The columns of a board in stage order. A stage the node did not send gets an empty column.
 * @param {{ stages?: string[], columns?: Array<{ stage: string, cards: object[] }> }} board
 * @returns {Array<{ stage: string, cards: object[] }>}
 */
export function cbdColumns(board) {
    const stages = Array.isArray(board?.stages) && board.stages.length ? board.stages : CBD_STAGES;
    const byStage = new Map((board?.columns || []).map((c) => [c.stage, Array.isArray(c.cards) ? c.cards : []]));
    return stages.map((stage) => ({ stage, cards: byStage.get(stage) || [] }));
}

/** The number of cards on a board. */
export function cbdCount(board) {
    return cbdColumns(board).reduce((n, c) => n + c.cards.length, 0);
}

/** True when a card has a job that can still move. The board then shows its step count. */
export function cbdJobOpen(card) {
    return !!card?.job && ['queued', 'running', 'paused'].includes(card.job.state);
}

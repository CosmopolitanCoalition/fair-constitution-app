/* ============================================================================
   CGA - lib/ballotVoice.js
   Work row W-0962: the words of a ballot said or typed in the assistant drawer
   while the person's own ballot page is in front.

   The node answers such a turn with `ballot_page` (App\Services\Assistant\Voice\
   BallotPageVoice). The drawer (composables/useAssistant.js, giveBallotAct) gives it to the page in front as the spoken act
   "ballot" (lib/spokenAct.js), and the page shows it:

     { kind: 'ranked', election, race, state, order: [candidacy id, ...] }
        state  ranking  the order that waits: the page puts it in its ranking list
               review   the order goes to the review card of the page
               cast     the ballot was cast by voice: the page reads its state again
               other    nothing to show
     { kind: 'open', election, race, marks: [{ id, on }] }
        each mark is set through the switch of the page (the request a tap makes)

   The act lives in the memory of the page only. This file keeps nothing: no
   storage, no log. A page takes an act only for the election and the race it
   shows, so an act for another ballot changes nothing.
   ============================================================================ */

export const BALLOT_ACT = 'ballot';

const same = (a, b) => typeof a === 'string' && typeof b === 'string' && a.toLowerCase() === b.toLowerCase();

/** The act as an object, or null when it is not one of the two kinds. It may arrive as JSON text. */
export function readBallotAct(arg) {
    let act = arg;
    if (typeof arg === 'string') {
        try { act = JSON.parse(arg); } catch { return null; }
    }
    if (!act || typeof act !== 'object' || !['ranked', 'open'].includes(act.kind) || typeof act.election !== 'string') return null;
    return act;
}

/**
 * What the ranked ballot page does with an act, or null when the act is not for the race it shows.
 *
 * @param {object|string} arg
 * @param {{ electionId: string, raceId: string, finalists: Array<{candidacy_id: string, name: string}>, current: Array<{id: string}> }} page
 * @returns {{ ranking: Array|null, review: boolean, reload: boolean }|null}
 *   ranking  the new ranking list in the said order (null: keep the list)
 *   review   open the review card
 *   reload   the ballot was cast: read the state of the page again
 */
export function rankedFromVoice(arg, { electionId, raceId, finalists = [], current = [] } = {}) {
    const act = readBallotAct(arg);
    if (!act || act.kind !== 'ranked' || !same(act.election, electionId) || !same(act.race, raceId)) return null;
    if (act.state === 'cast') return { ranking: [], review: false, reload: true };
    if (!['ranking', 'review'].includes(act.state)) return { ranking: null, review: false, reload: false };
    const kept = new Map(current.map(e => [e.id, e]));
    const listed = new Map(finalists.map(f => [f.candidacy_id, f]));
    const ranking = [];
    for (const id of Array.isArray(act.order) ? act.order : []) {
        if (typeof id !== 'string' || ranking.some(e => e.id === id)) continue;
        const f = listed.get(id);
        // A name the person added by hand as a write-in keeps its mark. An id the page does not list is left out.
        if (kept.has(id) && !f) ranking.push(kept.get(id));
        else if (f) ranking.push({ id, name: f.name, write_in: false, chips: [] });
    }
    return { ranking, review: act.state === 'review' && ranking.length > 0, reload: false };
}

/**
 * The marks the open ballot page sets, or an empty list when the act is not for the race it shows.
 *
 * @returns {Array<{ id: string, on: boolean }>}
 */
export function marksFromVoice(arg, { electionId, raceId } = {}) {
    const act = readBallotAct(arg);
    if (!act || act.kind !== 'open' || !same(act.election, electionId) || !same(act.race, raceId)) return [];
    return (Array.isArray(act.marks) ? act.marks : []).filter(m => m && typeof m.id === 'string' && typeof m.on === 'boolean').map(m => ({ id: m.id, on: m.on }));
}

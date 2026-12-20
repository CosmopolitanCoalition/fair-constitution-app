/* ============================================================================
   CGA — lib/districtMoves.js
   The list way to change a district map (work row W-0931): move one child place
   from one district to another, with buttons and keys.

   This file works out what the page SHOWS before a move is filed: the seats of the
   two districts now and after the move. It decides nothing. The node works out
   the seats itself when the move is filed (LegislatureController::updateDistrictMembers,
   the same act the desktop editor files) and its answer is what the page keeps.

   The seat numbers here read the shares the node already gave for each place
   (fractional_seats). A share is rounded to the nearest whole number and held
   between the floor and the ceiling of a district, the same way the desktop
   editor shows a pending change.

   Data and plain functions only, so a test runs it with no browser.
   ============================================================================ */

/** The limits of a district when the page gave none. The page gives the limits of the legislature. */
export const DEFAULT_LIMITS = { floor: 5, ceiling: 9, giant_threshold: 9.5 };

const share = members => (members || []).reduce((sum, m) => sum + (Number(m.fractional_seats) || 0), 0);

/** The seats a share of this size shows: nearest whole number, held between the floor and the ceiling. */
export function seatsForShare(value, limits = DEFAULT_LIMITS) {
    const floor = Number(limits?.floor ?? DEFAULT_LIMITS.floor);
    const ceiling = Number(limits?.ceiling ?? DEFAULT_LIMITS.ceiling);
    return Math.max(floor, Math.min(ceiling, Math.round(value)));
}

/** The districts a list can edit: the ones made of child places. A drawn district has no member and is left out. */
export function editableDistricts(districts) {
    return (districts || []).filter(d => Array.isArray(d.members) && d.members.length > 0);
}

/** The districts a place can move to: every other editable district. */
export function moveTargets(districts, fromId) {
    return editableDistricts(districts).filter(d => d.id !== fromId);
}

/**
 * The seat effect of one move, for the page to show.
 *
 * @returns {{ ok: boolean, reason: (null|'same'|'unknown'|'last-place'|'too-large'),
 *             from: {id, name, seatsNow, seatsAfter, shareAfter}|null,
 *             to: {id, name, seatsNow, seatsAfter, shareAfter}|null }}
 *   last-place: the place is the only one of its district, so the move would leave a district with no place.
 *   too-large:  the district that gets the place would pass the largest size of one district.
 */
export function moveEffect(districts, placeId, fromId, toId, limits = DEFAULT_LIMITS) {
    const from = (districts || []).find(d => d.id === fromId);
    const to = (districts || []).find(d => d.id === toId);
    const place = from?.members?.find(m => m.id === placeId);
    if (!from || !to || !place) return { ok: false, reason: 'unknown', from: null, to: null };
    if (fromId === toId) return { ok: false, reason: 'same', from: null, to: null };
    const moved = Number(place.fractional_seats) || 0;
    const fromAfter = share(from.members) - moved;
    const toAfter = share(to.members) + moved;
    const side = (d, after) => ({ id: d.id, name: d.name ?? '', seatsNow: Number(d.seats) || 0, seatsAfter: seatsForShare(after, limits), shareAfter: Math.round(after * 100) / 100 });
    const giant = Number(limits?.giant_threshold ?? DEFAULT_LIMITS.giant_threshold);
    let reason = null;
    if (from.members.length <= 1) reason = 'last-place';
    else if (toAfter >= giant) reason = 'too-large';
    return { ok: reason === null, reason, from: side(from, fromAfter), to: side(to, toAfter) };
}

/** The address and the body of the act that files a move. The same act the desktop editor files with "add". */
export function moveRequest(legislatureId, toId, placeId, { labelScopeId = null, mapId = null } = {}) {
    return {
        url: `/api/legislatures/${legislatureId}/districts/${toId}/members`,
        method: 'PATCH',
        body: { add: [placeId], remove: [], label_scope_id: labelScopeId, map_id: mapId },
    };
}

/**
 * The next button for an arrow key in a list of `count` buttons. Up and down move one, Home and End
 * go to the ends. The move stops at both ends, so the frame can take the focus out of the list.
 */
export function nextMoveIndex(index, key, count) {
    if (count <= 0) return -1;
    if (key === 'ArrowDown') return Math.min(index + 1, count - 1);
    if (key === 'ArrowUp') return Math.max(index - 1, 0);
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;
    return index;
}

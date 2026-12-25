/* THE PEOPLE AND NODES LAYER OF THE ATLAS (W-1116), the part with no map in it. The server answers
   entries (App\Services\Atlas\MapLayer): each one names an area or a square of the grid, never a
   point. Entries of the same area or square stand in one group, so an area is shaded once and its
   people are a list. */

export const KINDS = ['node', 'organization', 'person'];

/** The most areas that are shaded at one time. The list always names all of them. */
export const MAX_SHAPES = 40;

/** Entries of the kinds that are on, by the shape they share. The order of the answer is kept. */
export function groupEntries(entries, on = {}) {
    const groups = new Map();
    for (const e of entries ?? []) {
        if (on[e.type] === false) continue;
        const s = e.square;
        const key = e.place ? 'a:' + e.place.id : s ? `s:${s.km}:${s.row}:${s.col}` : null;
        if (!key) continue;
        if (!groups.has(key)) groups.set(key, { key, place: e.place ?? null, square: s ?? null, entries: [] });
        groups.get(key).entries.push(e);
    }
    return [...groups.values()];
}

/** The question for one view of the map, from its edges. Three decimals: the view is not sent finer than about 100 metres. */
export function viewUrl(bounds) {
    const at = (n) => Number(n).toFixed(3);
    const q = new URLSearchParams({ south: at(bounds.getSouth()), west: at(bounds.getWest()), north: at(bounds.getNorth()), east: at(bounds.getEast()) });
    return '/atlas/entries?' + q.toString();
}

/** The detail of a shape for a zoom of the map. The server keeps one shape for every zoom up to 7, so the page asks for few. */
export const shapeZoom = (zoom) => (zoom <= 7 ? 7 : Math.min(12, Math.round(zoom)));

/** Runs the steps with at most `lanes` at one time. A step that fails does not stop the others. */
export async function inLanes(items, lanes, step) {
    const left = [...items];
    const lane = async () => { while (left.length) { try { await step(left.shift()); } catch { /* the group stays in the list */ } } };
    await Promise.all(Array.from({ length: Math.min(lanes, left.length) }, lane));
}

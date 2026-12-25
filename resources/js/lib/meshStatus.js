/* THE MESH STATUS PAGE (W-1116), the part with no page in it. The server says in one word how each
   linked box stands (App\Services\Mesh\MeshAttention::statusOf). Here each word gets its mark, its
   tone and its line on the map, so no state is told by a colour alone. */
import { groupEntries } from './mapEntries.js';

export const PAGE = '/settings/mesh-health';

/** status => mark, tone of the chip, colour token and dash of the line on the map. */
const LOOKS = {
    here: { icon: 'home', tone: 'info', token: '--wong-blue', dash: null },
    answers: { icon: 'check', tone: 'ok', token: '--wong-green', dash: null },
    away: { icon: 'x', tone: 'danger', token: '--wong-vermil', dash: '2 8' },
    refused: { icon: 'lock', tone: 'danger', token: '--wong-vermil', dash: '12 4 2 4' },
    trouble: { icon: 'alert-triangle', tone: 'warn', token: '--wong-orange', dash: '10 6' },
    starting: { icon: 'clock', tone: 'muted', token: '--wong-skyblue', dash: '4 4' },
    blocked: { icon: 'shield', tone: 'muted', token: '--wong-purple', dash: '1 6' },
    ended: { icon: 'minus', tone: 'muted', token: '--wong-purple', dash: '1 6' },
    unknown: { icon: 'minus', tone: 'muted', token: '--wong-skyblue', dash: '4 4' },
};
export const STATUSES = Object.keys(LOOKS);
export const statusLook = (status) => LOOKS[status] ?? LOOKS.unknown;
/* The words the page already had. */
const WORDS = { answers: 'mhl_health_good', trouble: 'mhl_health_trouble', unknown: 'mhl_health_unknown', starting: 'mhl_state_starting', ended: 'mhl_state_ended' };
export const statusKey = (status) => 'c_personal.' + (WORDS[LOOKS[status] ? status : 'unknown'] ?? 'mst_status_' + status);

/** An entry of the list of things that need attention: its mark, its tone and the word for how serious it is. */
export const toneLook = (tone) => ({ bad: { icon: 'alert-triangle', tone: 'danger', key: 'c_personal.mst_tone_bad' }, warn: { icon: 'alert-triangle', tone: 'warn', key: 'c_personal.mst_tone_warn' } }[tone]
    ?? { icon: 'info', tone: 'info', key: 'c_personal.mst_tone_info' });

/** The most serious status of a group gives the line of its shape. */
const ORDER = ['away', 'refused', 'trouble', 'unknown', 'starting', 'answers', 'here', 'ended', 'blocked'];
export const worst = (statuses) => ORDER.find((s) => statuses.includes(s)) ?? 'unknown';

/**
 * The boxes for the map: the groups that share an area or a square, and the boxes that show no place.
 * A box that shows no place is in the list only.
 */
export function boxesOnMap(state) {
    const here = state?.here ? [{ name: state.here.name, status: 'here', key: 'here', map: state.here.map }] : [];
    const boxes = [...here, ...(state?.nodes ?? []).map((n) => ({ name: n.name, status: n.status, key: n.server_id, map: n.map }))];
    const placed = (b) => !!(b.map?.place || b.map?.square);
    return {
        groups: groupEntries(boxes.filter(placed).map((b) => ({ type: 'node', place: b.map.place, square: b.map.square, box: b })))
            .map((g) => ({ key: g.key, place: g.place, square: g.square, boxes: g.entries.map((e) => e.box), status: worst(g.entries.map((e) => e.box.status)) })),
        hidden: boxes.filter((b) => !placed(b)),
    };
}

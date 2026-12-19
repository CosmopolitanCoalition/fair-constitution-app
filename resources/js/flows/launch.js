/**
 * Lane GF4: the launch cards of the guided flows, the parts that need no Vue.
 *
 * GROUP_ORDER   the order of the groups on the Learn by doing page (Pages/Learn/Flows.vue).
 * groupFlows(cards)  the cards of GET /api/flows grouped by their flow file's `group`, in that
 *               order; a group not in the order comes after, by name. A card keeps the order the
 *               server gave it inside its group.
 */
export const GROUP_ORDER = Object.freeze(['voter', 'legislator', 'judge', 'board', 'everyone']);

export function groupFlows(cards) {
    const by = new Map();
    for (const c of Array.isArray(cards) ? cards : []) {
        const g = typeof c?.group === 'string' && c.group ? c.group : 'everyone';
        if (!by.has(g)) by.set(g, []);
        by.get(g).push(c);
    }
    const rank = (g) => {
        const i = GROUP_ORDER.indexOf(g);
        return i < 0 ? GROUP_ORDER.length : i;
    };
    return [...by.keys()]
        .sort((a, b) => rank(a) - rank(b) || a.localeCompare(b))
        .map((group) => ({ group, flows: by.get(group) }));
}

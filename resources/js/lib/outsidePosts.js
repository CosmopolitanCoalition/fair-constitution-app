// Lane post-queue (W-0642, W-0644): the helpers of the outside posts page.

/** The states of a post, in the order a post moves through them. */
export const OPQ_STATES = ['draft', 'waiting', 'approved', 'sending', 'sent', 'failed', 'cancelled'];

/** The address of the queue data of one owner. "me" is the person. */
export function opqDataUrl(owner, from, to) {
    const q = new URLSearchParams();
    if (owner && owner !== 'me') q.set('owner', owner);
    if (from) q.set('from', from);
    if (to) q.set('to', to);
    const s = q.toString();
    return s ? `/workspace/posts/data?${s}` : '/workspace/posts/data';
}

/** The local day of a time, as YYYY-MM-DD. */
export function opqDay(iso) {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const p = n => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

/**
 * The posts grouped by local day, earliest first. Posts with no time come first, under the day "".
 * Inside a day the posts are in time order.
 */
export function opqByDay(posts) {
    const groups = new Map();
    const sorted = [...(posts || [])].sort((a, b) => {
        if (!a.publish_at && !b.publish_at) return 0;
        if (!a.publish_at) return -1;
        if (!b.publish_at) return 1;
        return new Date(a.publish_at) - new Date(b.publish_at);
    });
    for (const p of sorted) {
        const day = p.publish_at ? opqDay(p.publish_at) : '';
        if (!groups.has(day)) groups.set(day, []);
        groups.get(day).push(p);
    }
    return [...groups.entries()].map(([day, list]) => ({ day, posts: list }));
}

/** The value of a datetime-local field for a time, in local time. Empty for no time. */
export function opqLocalInput(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const p = n => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** The time of a datetime-local field, as an ISO string in UTC. Null for an empty field. */
export function opqIsoFromLocal(value) {
    if (!value) return null;
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

/** The most characters the text may have under a platform's rules, given the number of files. Null when there is no limit. */
export function opqTextMax(rules, files) {
    if (!rules) return null;
    if (files > 0 && Number.isFinite(rules.text_max_with_files)) return rules.text_max_with_files;
    return Number.isFinite(rules.text_max) ? rules.text_max : null;
}

/** The characters left under the limit. Negative when the text is too long. Null when there is no limit. */
export function opqTextLeft(text, rules, files) {
    const max = opqTextMax(rules, files);
    return max === null ? null : max - [...(text || '')].length;
}

/**
 * Lane GF8: the offer rules of a flow file, the parts that need no server. The same vocabulary as
 * App\Services\Flows\Offers\OfferRules (the server decides the offers; this file lets the linter and
 * the page check a rule).
 *
 *   "offer": [ { "role": "R-10", "reason": "<key>" }, { "work": "open-vote", "reason": "<key>" },
 *              { "empty": "routine", "reason": "<key>" } ]
 *
 * One rule names exactly one of role, work or empty. `reason` is a key of the flow's own catalogue:
 * one plain line on why the guide is offered now, with {place} when the fact has a place.
 */
export const OFFER_WORK = Object.freeze(['open-vote', 'committee-meeting', 'petition', 'open-election', 'candidacy-open', 'appealable-case', 'jury-vote']);
export const OFFER_EMPTY = Object.freeze(['task', 'task_list', 'assistant', 'calendar', 'routine', 'screen', 'household', 'residency', 'box-people', 'backup', 'map-data', 'box-link', 'mesh-down', 'account', 'voice']);
const ROLE = /^R-\d{2}$/;
const KEY = /^[a-z0-9_]+$/;

/** The faults of one rule, as sentences (the same sentences as OfferRules::faults). */
export function offerFaults(rule) {
    if (!rule || typeof rule !== 'object' || Array.isArray(rule)) return ['an offer rule is an object.'];
    const out = [];
    const kinds = ['role', 'work', 'empty'].filter((k) => k in rule);
    if (kinds.length !== 1) out.push('an offer rule names one of role, work or empty.');
    else {
        const v = rule[kinds[0]];
        if (kinds[0] === 'role' && !(typeof v === 'string' && ROLE.test(v))) out.push('role is a role id (R-10).');
        if (kinds[0] === 'work' && !OFFER_WORK.includes(v)) out.push('work is one of ' + OFFER_WORK.join(', ') + '.');
        if (kinds[0] === 'empty' && !OFFER_EMPTY.includes(v)) out.push('empty is one of ' + OFFER_EMPTY.join(', ') + '.');
    }
    if (typeof rule.reason !== 'string' || !KEY.test(rule.reason)) out.push('an offer rule needs its reason key.');
    const extra = Object.keys(rule).filter((k) => !['role', 'work', 'empty', 'reason'].includes(k));
    if (extra.length) out.push('an offer rule has no key ' + extra.join(', ') + '.');
    return out;
}

/** The first `max` offers of the list, in the server's order (most relevant first). */
export function todayOffers(offers, max = 3) {
    return (Array.isArray(offers) ? offers : []).filter((o) => o && typeof o.flow === 'string').slice(0, max);
}

/**
 * Work row W-0868: the offers of one space (the Community home), the guide of an office first. The
 * order of the server is kept inside each part. An office gained is never pushed out by open work.
 */
export function spaceOffers(offers, space, max = 3) {
    const mine = todayOffers(offers, Infinity).filter((o) => o.space === space);
    return [...mine.filter((o) => o.kind === 'role'), ...mine.filter((o) => o.kind !== 'role')].slice(0, max);
}

/** The badge text of the Learn menu: '' for none, the number up to 9, then "9+". */
export function badgeText(n) {
    const c = Number.isInteger(n) && n > 0 ? n : 0;
    return c === 0 ? '' : c > 9 ? '9+' : String(c);
}

/** A role path as a short line's parts: { done, of } of a path of FlowProgress, or null. */
export function pathCount(path) {
    if (!path || !Number.isInteger(path.of) || path.of < 1) return null;
    return { done: Math.min(path.done || 0, path.of), of: path.of };
}

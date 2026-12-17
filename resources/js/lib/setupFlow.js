/* Setup flow wave V1 (W-0766): the step reducer of the setup flow.
 *
 * Pure functions over the step list (registry/setupSteps.json) and a context. The PHP twin is
 * App\Support\SetupSteps; both follow the same rules, and tests pin them on the same cases.
 * This file has no imports, so node --test can load it and pass the list it reads with fs.
 *
 * The context has the same keys everywhere:
 *   variant    one of the variants of the list
 *   box_kind   'full' or 'satellite'
 *   light      true on a light install
 *   online     false on a box with no internet
 *   secure     true when the page is at a secure address
 *   model_key  true when an assistant model key exists
 *   device     'phone', 'tablet', 'desktop', 'tv', 'car' or null (any)
 *   role       'owner', 'head', 'person', 'child', 'house_guest' or 'guest'
 *   operator   true for the box owner signed in fully
 *   rehearsal  true in the rehearsal
 *   shown      the step ids a household head switched on for a child (S9.5); [] when none
 * A partial context reads the defaults of App\Support\SetupSteps: box_kind 'full', shown [].
 *
 * A step shows when:
 *   its box_kinds hold ctx.box_kind ('full' when absent);
 *   ctx.light is false, or the step shows on a light install;
 *   ctx.online is not false, or the step needs no internet (needs_online);
 *   ctx.device is null, or the device list holds it: devices for the owner, later_devices for
 *     every other role (a later person on a TV or a car screen sees P1 and P3 only, S9.11);
 *   it is asked of a group the role belongs to (see ROLE_ASKED);
 *   its hidden_for does not hold the role (the child and house guest defaults, S9.5, S9.6), or
 *     ctx.shown holds its id (the head switched the step on for the child, S9.5).
 * Outside the rehearsal, a step asked only of 'nobody', a terminal step, and a row of the flows
 * 'tool' (stage R) and 'about' (stage S9) do not show; a 'fallback' row (S0.2) shows only in the
 * rehearsal too, because its own page opens it when the database is not prepared.
 *
 * Order: the list order, except that data.lead[ctx.variant] names steps that come first, in that
 * order (S9.8: a resident from the public page takes P6 right after P1 and P2).
 * next, back and first stay inside one flow: the setup walk (S0 to S8, with the fallback), the
 * guest walk (stage G), the rehearsal tool (stage R) and the later-person notes (stage S9).
 *
 * Each row has a scope: 'box' (one progress row per box), 'person' (one per person), 'both' (a
 * split step: a box half and a person half) or 'none'. stepScopes gives the halves a context
 * answers. */

/** The groups of the 'asked' column that each role belongs to. */
export const ROLE_ASKED = {
    owner: ['box', 'person', 'head', 'host', 'call_host'],
    head: ['person', 'head', 'call_host'],
    person: ['person'],
    child: ['person'],
    house_guest: ['person'],
    guest: ['guest'],
};

/** The context of each variant, before the request or the rehearsal changes it. */
const VARIANT_CONTEXT = {
    owner_full: { role: 'owner' },
    satellite: { role: 'owner', box_kind: 'satellite' },
    light: { role: 'owner', light: true },
    large_host: { role: 'owner' },
    offline: { role: 'owner', online: false },
    invited: { role: 'head' },
    household_adult: { role: 'person' },
    child: { role: 'child' },
    house_guest: { role: 'house_guest' },
    org_member: { role: 'head' },
    resident_public: { role: 'head' },
    call_guest: { role: 'guest' },
    other_box: { role: 'head' },
};

/** The step id with its dot written as an underscore: S1.2 -> S1_2, S7.4a -> S7_4a. */
export function stepSlug(id) {
    return String(id).replace('.', '_');
}

/** The context of a variant. An unknown variant gives the first owner on a full box. */
export function contextForVariant(variant) {
    const name = Object.prototype.hasOwnProperty.call(VARIANT_CONTEXT, variant) ? variant : 'owner_full';
    const ctx = {
        variant: name,
        box_kind: 'full',
        light: false,
        online: true,
        secure: false,
        model_key: false,
        device: null,
        role: 'owner',
        operator: false,
        rehearsal: false,
        shown: [],
        ...VARIANT_CONTEXT[name],
    };
    ctx.operator = ctx.role === 'owner';
    return ctx;
}

function rows(data) {
    return Array.isArray(data?.steps) ? data.steps : [];
}

function find(data, id) {
    return rows(data).find((row) => row.id === id) ?? null;
}

/** The rows in flow order for this context: the lead of the variant first, then the rest. */
function ordered(data, ctx) {
    const list = rows(data);
    const lead = data?.lead?.[ctx?.variant];
    if (!Array.isArray(lead) || lead.length === 0) return list;
    const first = lead.map((id) => list.find((row) => row.id === id)).filter(Boolean);
    return [...first, ...list.filter((row) => !lead.includes(row.id))];
}

/** The walk a row belongs to. The fallback row walks with the setup rows. */
function walkOf(row) {
    const flow = row.flow ?? 'setup';
    return flow === 'fallback' ? 'setup' : flow;
}

function reasonFor(row, ctx = {}) {
    if (!(row.box_kinds ?? []).includes(ctx.box_kind ?? 'full')) return 'box_kind';
    if (ctx.light && !row.light) return 'light';
    if (ctx.online === false && row.needs_online === true) return 'online';
    const devices = ctx.role === 'owner' ? row.devices : (row.later_devices ?? row.devices);
    if (ctx.device && !(devices ?? []).includes(ctx.device)) return 'device';
    const asked = row.asked ?? [];
    const nobodyOnly = asked.length > 0 && asked.every((a) => a === 'nobody');
    const flow = row.flow ?? 'setup';
    if (!ctx.rehearsal && (nobodyOnly || row.terminal === true || flow === 'tool' || flow === 'about')) return 'rehearsal_only';
    if (!ctx.rehearsal && flow === 'fallback') return 'fallback';
    if (nobodyOnly) return null;
    const groups = ROLE_ASKED[ctx.role] ?? [];
    if (!asked.some((a) => groups.includes(a))) return 'asked';
    if ((row.hidden_for ?? []).includes(ctx.role) && !(Array.isArray(ctx.shown) && ctx.shown.includes(row.id))) return 'role';
    return null;
}

/** Why a step is hidden in this context: 'box_kind', 'light', 'online', 'device', 'rehearsal_only', 'fallback', 'asked', 'role', or null when it shows. An unknown id gives 'asked'. */
export function hiddenReason(data, id, ctx) {
    const row = find(data, id);
    return row ? reasonFor(row, ctx) : 'asked';
}

/** The ids of the steps that show in this context, in flow order. With a flow, only the rows of that flow. */
export function visibleSteps(data, ctx, flow = null) {
    return ordered(data, ctx)
        .filter((row) => (flow === null || (row.flow ?? 'setup') === flow) && reasonFor(row, ctx) === null)
        .map((row) => row.id);
}

function step(data, id, ctx, by) {
    const list = ordered(data, ctx);
    const at = list.findIndex((row) => row.id === id);
    if (at < 0) return null;
    const walk = walkOf(list[at]);
    for (let i = at + by; i >= 0 && i < list.length; i += by) {
        if (walkOf(list[i]) === walk && reasonFor(list[i], ctx) === null) return list[i].id;
    }
    return null;
}

/** The next step that shows after this one in the same walk, or null. */
export function nextStep(data, id, ctx) {
    return step(data, id, ctx, 1);
}

/** The step that shows before this one in the same walk, or null. */
export function backStep(data, id, ctx) {
    return step(data, id, ctx, -1);
}

/** The first step that shows in the setup walk or the guest walk, in one stage when a stage is given, or null. */
export function firstStep(data, ctx, stage = null) {
    const row = ordered(data, ctx).find((r) => (stage === null || r.stage === stage)
        && (stage !== null || ['setup', 'guest'].includes(walkOf(r)))
        && reasonFor(r, ctx) === null);
    return row ? row.id : null;
}

/** The halves of a step this context answers: 'box' and 'person', in that order. A row asked of nobody gives none. */
export function stepScopes(data, id, ctx) {
    const row = find(data, id);
    if (!row) return [];
    const scope = row.scope ?? 'person';
    if (scope === 'none') return [];
    if (scope === 'box') return ['box'];
    if (scope === 'person') return ['person'];
    const groups = ROLE_ASKED[ctx.role] ?? [];
    const boxHalf = (row.asked ?? []).some((a) => (a === 'box' || a === 'host') && groups.includes(a));
    return boxHalf ? ['box', 'person'] : ['person'];
}

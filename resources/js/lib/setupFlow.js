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
 *
 * A step shows when:
 *   its box_kinds hold ctx.box_kind;
 *   ctx.light is false, or the step shows on a light install;
 *   ctx.device is null, or the step devices hold it;
 *   it is asked of a group the role belongs to (see ROLE_ASKED);
 *   a step asked only of 'nobody', and a terminal step, show only in the rehearsal. */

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
    invited: { role: 'person' },
    household_adult: { role: 'person' },
    child: { role: 'child' },
    house_guest: { role: 'house_guest' },
    org_member: { role: 'person' },
    resident_public: { role: 'person' },
    call_guest: { role: 'guest' },
    other_box: { role: 'person' },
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

function reasonFor(row, ctx) {
    if (!(row.box_kinds ?? []).includes(ctx.box_kind)) return 'box_kind';
    if (ctx.light && !row.light) return 'light';
    if (ctx.device && !(row.devices ?? []).includes(ctx.device)) return 'device';
    const asked = row.asked ?? [];
    const nobodyOnly = asked.length > 0 && asked.every((a) => a === 'nobody');
    if ((nobodyOnly || row.terminal === true) && !ctx.rehearsal) return 'rehearsal_only';
    if (nobodyOnly) return null;
    const groups = ROLE_ASKED[ctx.role] ?? [];
    if (!asked.some((a) => groups.includes(a))) return 'asked';
    return null;
}

/** Why a step is hidden in this context: 'box_kind', 'light', 'device', 'asked', 'rehearsal_only', or null when it shows. An unknown id gives 'asked'. */
export function hiddenReason(data, id, ctx) {
    const row = find(data, id);
    return row ? reasonFor(row, ctx) : 'asked';
}

/** The ids of the steps that show in this context, in flow order. */
export function visibleSteps(data, ctx) {
    return rows(data).filter((row) => reasonFor(row, ctx) === null).map((row) => row.id);
}

/** The next step that shows after this one, or null. */
export function nextStep(data, id, ctx) {
    const list = rows(data);
    const at = list.findIndex((row) => row.id === id);
    if (at < 0) return null;
    for (let i = at + 1; i < list.length; i++) if (reasonFor(list[i], ctx) === null) return list[i].id;
    return null;
}

/** The step that shows before this one, or null. */
export function backStep(data, id, ctx) {
    const list = rows(data);
    const at = list.findIndex((row) => row.id === id);
    if (at < 0) return null;
    for (let i = at - 1; i >= 0; i--) if (reasonFor(list[i], ctx) === null) return list[i].id;
    return null;
}

/** The first step that shows, in one stage when a stage is given, or null. */
export function firstStep(data, ctx, stage = null) {
    const row = rows(data).find((r) => (stage === null || r.stage === stage) && reasonFor(r, ctx) === null);
    return row ? row.id : null;
}

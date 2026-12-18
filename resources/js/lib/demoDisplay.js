/**
 * Text for the display-only demo bands (W-0828). Pure helpers, no Vue.
 *
 * The node sends i18n keys and params, never assembled English text. These helpers turn them into
 * one line each. `t` is the vue-i18n translate function. `num` formats a number for the locale.
 * A key that does not start with demo_ is refused, so a prop can never name another catalog.
 */

export const NS = 'c_demo';

/** True for a key of the demo catalog. */
export function isDemoKey(key) {
    return typeof key === 'string' && /^demo_[a-z0-9_]+$/.test(key);
}

/** The full key of a demo catalog entry, or null for a key that is not one. */
export function demoKey(key) {
    return isDemoKey(key) ? `${NS}.${key}` : null;
}

const plainNumber = (n) => String(n);

/** Params with every number passed through the locale formatter. Text stays as it is. */
export function formatParams(params, num = plainNumber) {
    const out = {};
    for (const [k, v] of Object.entries(params ?? {})) {
        out[k] = typeof v === 'number' && Number.isFinite(v) ? num(v) : String(v ?? '');
    }
    return out;
}

/** One translated line from a demo key and its params. Empty for a key that is not a demo key. */
export function demoText(t, key, params = {}, num = plainNumber) {
    const full = demoKey(key);
    return full === null ? '' : t(full, formatParams(params, num));
}

/** The name of a made-up organization, from its name pattern and its place or family param. */
export function organizationName(org, t) {
    return demoText(t, org?.name_key, org?.name_params ?? {});
}

/** The type of a made-up organization. */
export function organizationType(org, t) {
    return demoText(t, org?.type_key);
}

/** One line of made-up activity. */
export function activityLine(row, t, num = plainNumber) {
    return demoText(t, row?.kind_key, row?.params ?? {}, num);
}

/** How long ago a made-up event happened: today, one day, or a number of days. */
export function daysAgoText(days, t, num = plainNumber) {
    const n = Number(days);
    if (!Number.isFinite(n) || n <= 0) return t(`${NS}.demo_days_ago_today`);
    if (n === 1) return t(`${NS}.demo_days_ago_one`);
    return t(`${NS}.demo_days_ago`, { n: num(n) });
}

/** "and {n} more", or empty when nothing is left out. */
export function moreText(n, t, num = plainNumber) {
    const v = Number(n);
    return Number.isFinite(v) && v > 0 ? t(`${NS}.demo_more`, { n: num(v) }) : '';
}

/** The districts the chamber has that the list leaves out. */
export function districtsLeftOut(legislature) {
    const total = Number(legislature?.district_count ?? 0);
    const listed = Array.isArray(legislature?.districts) ? legislature.districts.length : 0;
    return Math.max(0, total - listed);
}

/** The rows a list shows before "show all" is pressed. */
export const PREVIEW_ROWS = 10;

/**
 * What one capped list shows.
 * `rows` are the rows the node sent. `leftOut` is what the node did not send (its `more` count).
 * Folded, the list shows the first `preview` rows and a "show all" control when rows are hidden.
 * Open, it shows every row sent. The "and n more" line shows only when no sent row is hidden,
 * so the two counts never show at once.
 */
export function listView(rows, open, leftOut = 0, preview = PREVIEW_ROWS) {
    const all = Array.isArray(rows) ? rows : [];
    const cut = Math.max(1, Number(preview) || PREVIEW_ROWS);
    const shown = open || all.length <= cut ? all : all.slice(0, cut);
    const hidden = all.length - shown.length;
    const more = Number(leftOut);
    return {
        shown,
        hidden,
        canToggle: all.length > cut,
        more: hidden === 0 && Number.isFinite(more) && more > 0 ? more : 0,
    };
}

/** The text of the "show all" control: "Show all {n}" folded, "Show fewer" open. */
export function toggleText(open, total, t, num = plainNumber) {
    return open ? t(`${NS}.demo_show_fewer`) : t(`${NS}.demo_show_all`, { n: num(Number(total ?? 0)) });
}

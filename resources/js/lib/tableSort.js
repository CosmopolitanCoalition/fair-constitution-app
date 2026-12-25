/* lib/tableSort: the one sort of every table (work row W-1018, ruling petition-signer-order).
 *
 * "Tables sort by any column, here and everywhere." Ui/DataTable, Ui/SortedRows and Ui/SortTh
 * use these functions. No table holds its own sort code.
 *
 * THE STATE is a list, first column first: [{ key, dir }], dir 'asc' or 'desc'.
 *   - a press on a column head: that column, ascending. A second press: descending. A third: no sort.
 *   - a press with the Shift key adds the column after the ones that sort now, with the same three steps.
 *   - with no keyboard (a finger, the OK key of a remote, a screen reader): the "Then by" list sets or
 *     removes the second column (work row W-1079), through setLevel().
 * At most MAX_COLUMNS columns sort at one time.
 *
 * THE TEXT FORM, for a link and for the server: "name,-signed_on". A minus sign is descending.
 * The server reads it through App\Support\TableSort, which accepts only the columns a table lists.
 *
 * THE ORDER OF VALUES. Numbers by size. Text by the rules of the language, with digits read as
 * numbers ("row 9" before "row 10"). An empty value is last in both directions. Rows that are
 * equal keep the order they came in.
 *
 * This file has no imports. Tests load it as it is.
 */

export const MAX_COLUMNS = 3;

/** The state after a press on the column `key`. `add` is true for a press with the Shift key. */
export function nextSort(state, key, add = false) {
    const list = Array.isArray(state) ? state : [];
    const at = list.findIndex((s) => s.key === key);
    const now = at < 0 ? null : list[at].dir;
    const dir = now === null ? 'asc' : now === 'asc' ? 'desc' : null;
    if (!add) return dir ? [{ key, dir }] : [];
    if (at < 0) return list.length >= MAX_COLUMNS ? list : [...list, { key, dir: 'asc' }];
    return dir ? list.map((s, i) => (i === at ? { key, dir } : s)) : list.filter((_, i) => i !== at);
}

/** 'ascending' | 'descending' | 'none': the aria-sort value of a column head. */
export function ariaSort(state, key) {
    const s = (state || []).find((x) => x.key === key);
    return !s ? 'none' : s.dir === 'asc' ? 'ascending' : 'descending';
}

/** The place of a column among the sorting columns, from 1, or 0. */
export function sortPlace(state, key) {
    return (state || []).findIndex((x) => x.key === key) + 1;
}

/**
 * Work row W-1079: the state after a pick in the list of one level of the sort (0 the first column,
 * 1 the second). `text` is the text form of one column ("name" or "-name"), or '' for none.
 * None at level 0 ends the sort; none at level 1 keeps the first column only. A column already at
 * an earlier level is not taken again. A later level keeps its column when it is another one.
 */
export function setLevel(state, level, text) {
    const list = Array.isArray(state) ? state : [];
    const at = Math.max(0, Math.min(level, list.length, MAX_COLUMNS - 1));
    const before = list.slice(0, at);
    const pick = decodeSort(text)[0] ?? null;
    if (!pick) return at === 0 ? [] : before;
    if (before.some((s) => s.key === pick.key)) return list;
    const after = list.slice(at + 1).filter((s) => s.key !== pick.key);
    return [...before, pick, ...after].slice(0, MAX_COLUMNS);
}

/** "name,-signed_on" */
export function encodeSort(state) {
    return (state || []).map((s) => (s.dir === 'desc' ? '-' : '') + s.key).join(',');
}

/** The state of a text form. A part that is not a plain column name is left out. */
export function decodeSort(text) {
    if (typeof text !== 'string' || text === '') return [];
    const out = [];
    for (const part of text.split(',')) {
        const desc = part.startsWith('-');
        const key = desc ? part.slice(1) : part;
        if (!/^[A-Za-z0-9_.]{1,64}$/.test(key) || out.some((s) => s.key === key)) continue;
        out.push({ key, dir: desc ? 'desc' : 'asc' });
        if (out.length >= MAX_COLUMNS) break;
    }
    return out;
}

/** The value at a path of a row: 'name' or 'report.added'. */
export function valueAt(row, path) {
    if (row === null || row === undefined) return undefined;
    if (Object.prototype.hasOwnProperty.call(Object(row), path)) return row[path];
    let v = row;
    for (const part of String(path).split('.')) {
        if (v === null || v === undefined) return undefined;
        v = v[part];
    }
    return v;
}

const isEmpty = (v) => v === null || v === undefined || v === '' || (typeof v === 'number' && Number.isNaN(v));

/** A value a comparison can read: a number, or text. A list sorts by its length, an object by its text. */
function plain(v) {
    if (typeof v === 'number' || typeof v === 'string') return v;
    if (typeof v === 'boolean') return v ? 1 : 0;
    if (typeof v === 'bigint') return Number(v);
    if (v instanceof Date) return v.getTime();
    if (Array.isArray(v)) return v.length;
    try { return JSON.stringify(v) ?? ''; } catch { return ''; }
}

let collator = null;
function textOrder(a, b) {
    if (collator === null) {
        try { collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }); } catch { collator = false; }
    }
    return collator ? collator.compare(a, b) : a < b ? -1 : a > b ? 1 : 0;
}

/** Ascending order of two values that are not empty. */
export function compareValues(a, b) {
    const x = plain(a), y = plain(b);
    if (typeof x === 'number' && typeof y === 'number') return x < y ? -1 : x > y ? 1 : 0;
    const nx = typeof x === 'string' && x.trim() !== '' ? Number(x) : NaN, ny = typeof y === 'string' && y.trim() !== '' ? Number(y) : NaN;
    const fx = typeof x === 'number' ? x : nx, fy = typeof y === 'number' ? y : ny;
    if (!Number.isNaN(fx) && !Number.isNaN(fy)) return fx < fy ? -1 : fx > fy ? 1 : 0;
    return textOrder(String(x), String(y));
}

/**
 * The rows in the order of the state. A new list: the rows given are not changed.
 * `accessors` maps a column key to a function (row) => value. A column with none reads valueAt(row, key).
 */
export function sortRows(rows, state, accessors = {}) {
    const list = Array.isArray(rows) ? rows : rows && typeof rows === 'object' ? Object.values(rows) : [];
    const by = (state || []).map((s) => ({ get: typeof accessors[s.key] === 'function' ? accessors[s.key] : (row) => valueAt(row, s.key), sign: s.dir === 'desc' ? -1 : 1 }));
    if (!by.length) return list;
    const keyed = list.map((row, i) => ({ row, i, v: by.map((b) => b.get(row)) }));
    keyed.sort((p, q) => {
        for (let c = 0; c < by.length; c++) {
            const a = p.v[c], b = q.v[c];
            const ea = isEmpty(a), eb = isEmpty(b);
            if (ea || eb) {
                if (ea && eb) continue;
                return ea ? 1 : -1;
            }
            const d = compareValues(a, b);
            if (d !== 0) return d * by[c].sign;
        }
        return p.i - q.i;
    });
    return keyed.map((k) => k.row);
}

/**
 * The words a screen reader hears after a press. `t` is the page's translate function,
 * `labels` maps a column key to its name.
 */
export function sortWords(state, labels, t) {
    const list = state || [];
    if (!list.length) return t('c_ui_a.data_table.sort_cleared', 'The table is in its original order.');
    const one = (s) => (s.dir === 'desc'
        ? t('c_ui_a.data_table.sorted_descending', 'Sorted by {column}, descending.', { named: { column: labels[s.key] ?? s.key } })
        : t('c_ui_a.data_table.sorted_ascending', 'Sorted by {column}, ascending.', { named: { column: labels[s.key] ?? s.key } }));
    return list.map(one).reduce((first, next) => t('c_ui_a.data_table.sorted_and', '{first} Then: {next}', { named: { first, next } }));
}

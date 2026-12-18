/* Lane F1 (the one frame): how Accounts and keys names and sorts its rows.
   The rows come from App\Services\Frame\AccountsAndKeys. A row of kind service or payment
   carries the provider's own name; every other kind is named here from a word key. */

export const OWNERS = ['me', 'household', 'organization', 'box'];
export const STATES = ['ok', 'needs', 'off', 'info'];

/** The space of each owner: its mark and colour in the frame. */
export const OWNER_SPACE = { me: 'me', household: 'household', organization: 'organizations', box: 'box' };

/** The icon of each owner. */
export const OWNER_ICON = { me: 'user', household: 'home', organization: 'building', box: 'box' };

/** The icon and the chip class of each state. A state always shows a word too, never a colour alone. */
export const STATE_LOOK = {
    ok: { icon: 'check', tone: 'ok' },
    needs: { icon: 'alert-triangle', tone: 'warn' },
    off: { icon: 'minus', tone: 'muted' },
    info: { icon: 'info', tone: 'info' },
};

/** The kinds named by a word key: c_frame.kind_<kind>. */
export const NAMED_KINDS = ['vault', 'org_accounts', 'signin', 'model_keys', 'app_keys', 'calendar_sync', 'reach', 'domains', 'zone'];

/** The shown name of a row. */
export function accountName(row, t) {
    if (row?.name) return row.name;
    return NAMED_KINDS.includes(row?.kind) ? t('c_frame.kind_' + row.kind) : String(row?.kind ?? '');
}

/** The line under the name: a count, a word or the last message of a check. */
export function accountDetail(row, t) {
    const d = row?.detail;
    if (d === null || d === undefined || d === '') return '';
    if (row.kind === 'signin') return t('c_frame.detail_' + d);
    if (d === 'signin') return t('c_frame.detail_signin_again');
    if (['vault', 'reach', 'app_keys'].includes(row.kind) && /^\d+$/.test(d)) return t('c_frame.detail_count_' + row.kind, { n: Number(d) });
    return d;
}

/** The rows of one owner filter. 'all' keeps every row. */
export function filterRows(rows, owner) {
    return owner === 'all' ? rows : rows.filter((r) => r.owner === owner);
}

/** How many rows each owner has, and how many need the person. */
export function countRows(rows) {
    const out = { all: rows.length, needs: 0 };
    for (const o of OWNERS) out[o] = 0;
    for (const r of rows) {
        if (out[r.owner] !== undefined) out[r.owner] += 1;
        if (r.state === 'needs') out.needs += 1;
    }
    return out;
}

/* The rules of the compact setup row of the Me home (Components/Setup/SetupRow.vue).
 *
 * The count is the server's one count of setup progress (GET /api/setup/steps, `progress`): the box
 * half and the person half, added together. "Hide" is kept on this device, per person.
 *
 * This file has no imports, so node --test loads it. */

/** The device key that keeps "Hide" for one person. */
export const HIDE_PREFIX = 'cga.setupRow.hidden.';

/** The steps closed and the steps in all, from the answer of the steps address. */
export function setupRowTotals(answer) {
    const p = answer?.built === false ? {} : (answer?.progress ?? {});
    let done = 0;
    let total = 0;
    for (const half of [p.box, p.person]) {
        if (!half?.total) continue;
        done += Number(half.closed ?? 0);
        total += Number(half.total);
    }
    return { done, total };
}

function store() {
    try { return globalThis.localStorage ?? null; } catch { return null; }
}

/** True when this person hid the row on this device. */
export function setupRowHidden(person, storage = store()) {
    if (!person || !storage) return false;
    try { return storage.getItem(HIDE_PREFIX + person) === '1'; } catch { return false; }
}

/** Keep "Hide" for this person on this device. */
export function rememberSetupRowHidden(person, storage = store()) {
    if (!person || !storage) return;
    try { storage.setItem(HIDE_PREFIX + person, '1'); } catch { /* storage is closed: the row hides for this page only */ }
}

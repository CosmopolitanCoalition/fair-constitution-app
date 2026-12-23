/* ============================================================================
   lib/homeCutover.js (W-0667): the plain rules the home cut-over page shows.
   Data and plain functions only, so a test runs them with no browser. The
   server holds the same rule (App\Services\HomeCutover\HomeCutover).
   ============================================================================ */

/** The one next step of a device: 'see' (not seen working yet), 'move' (seen, not moved) or 'done'. */
export function cutoverNext(device) {
    if (!device || !device.seen_on) return 'see';
    return device.moved_on ? 'done' : 'move';
}

/** True when a move day may be written: the device has a seen day and the move day is not before it. */
export function mayMove(device, day) {
    return !!(device && device.seen_on && typeof day === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(day) && day >= device.seen_on);
}

/** No device has a move day before its seen day. */
export function orderHolds(devices) {
    return (devices || []).every((d) => !d.moved_on || (!!d.seen_on && d.moved_on >= d.seen_on));
}

/** Which summary line a list gets: 'none' (empty), 'done' (every device moved) or 'open'. */
export function cutoverSummary(counts) {
    if (!counts || !counts.all) return 'none';
    return counts.moved >= counts.all ? 'done' : 'open';
}

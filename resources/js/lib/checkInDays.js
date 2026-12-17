/* Setup flow S8.4 (W-0788): the check-in days of a home, for the Finish card row and the S8.4
 * page. A pure function of the answer of GET /api/setup/checkin (ResidencyService::checkIn).
 *
 *   state    'none', 'waiting', 'ready' or 'confirmed'
 *   waiting  true while a home is declared and not confirmed (the Finish card shows the row)
 *   percent  the part of the window done, 0 to 100
 * Null when there is no answer. */
const STATES = ['none', 'waiting', 'ready', 'confirmed'];

export function checkInView(answer) {
    if (!answer || typeof answer !== 'object') return null;
    const state = STATES.includes(answer.state) ? answer.state : 'none';
    const window = Math.max(0, Number(answer.window) || 0);
    const days = Math.max(0, Number(answer.days) || 0);
    const left = state === 'confirmed' ? 0 : Math.max(0, Number(answer.days_left ?? window - days) || 0);
    const percent = state === 'confirmed' || window === 0 ? 100 : Math.min(100, Math.round((days / window) * 100));
    return {
        state,
        place: answer.place?.name ?? null,
        days,
        window,
        left,
        percent,
        instant: answer.instant === true,
        waiting: state === 'waiting' || state === 'ready',
    };
}

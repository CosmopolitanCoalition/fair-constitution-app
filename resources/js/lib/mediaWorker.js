/**
 * Lane media-worker (W-0633). Small helpers of the media worker pages.
 */

/**
 * A number of seconds in plain words: "42 s", "5 min", "1 h 5 min".
 * `t` is the translate function of the page. A missing value gives an empty text.
 */
export function mwkDuration(t, seconds) {
    if (seconds === null || seconds === undefined || !Number.isFinite(Number(seconds))) return '';
    const s = Math.max(0, Math.round(Number(seconds)));
    if (s < 60) return t('c_personal.mwk_seconds', { n: s });
    const m = Math.round(s / 60);
    if (m < 60) return t('c_personal.mwk_minutes', { n: m });
    const h = Math.floor(m / 60);
    const rest = m % 60;
    return rest === 0 ? t('c_personal.mwk_hours', { n: h }) : t('c_personal.mwk_hours_minutes', { h, m: rest });
}

/** The job states in which a job is not finished. The pages read the jobs again while one is open. */
export const MWK_OPEN = ['queued', 'running', 'paused'];

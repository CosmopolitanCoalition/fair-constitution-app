/**
 * W-0579: the short "when" of a room row in the Messages page. Pure, so a test reads it.
 * Returns null for no time or a time that cannot be read. Else { unit, n?, date? }:
 * 'now', 'm' (minutes), 'h' (hours), 'weekday' (inside a week) or 'day' (older).
 */
export function roomWhen(iso, nowMs) {
    if (!iso) return null;
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return null;
    const min = Math.floor((nowMs - d.getTime()) / 60000);
    if (min < 1) return { unit: 'now' };
    if (min < 60) return { unit: 'm', n: min };
    const hr = Math.floor(min / 60);
    if (hr < 24) return { unit: 'h', n: hr };
    return { unit: Math.floor(hr / 24) < 7 ? 'weekday' : 'day', date: d };
}

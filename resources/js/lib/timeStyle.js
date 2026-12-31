/**
 * How the app writes a date and a time. The person chooses it under Seeing and hearing (field "clock"):
 *   language  as in the language of the app (the way it always was)
 *   iso       2026-12-31 14:05 (ISO 8601)
 *
 * Every page writes its times with the three functions of Date. They are the one place where the choice acts,
 * so no page needs its own code for it. A name of a day or of a month alone stays in the language.
 */
import { ref } from 'vue';

export const clockStyle = ref('language');
const own = { toLocaleString: Date.prototype.toLocaleString, toLocaleDateString: Date.prototype.toLocaleDateString, toLocaleTimeString: Date.prototype.toLocaleTimeString };
const DAY = ['year', 'month', 'day', 'dateStyle'], TIME = ['hour', 'minute', 'second', 'timeStyle'];

/** The text in the ISO form, or null where only the language has a word for it (a day of the week, "May 2026"). */
export function isoText(date, kind, locale, o = {}) {
    if (Number.isNaN(date.getTime())) return null;
    const has = names => names.some(n => o[n] !== undefined);
    const plain = !has(DAY) && !has(TIME) && o.weekday === undefined;
    const day = plain ? kind !== 'time' : has(DAY) || (kind === 'date' && has(TIME) && o.weekday === undefined);
    const time = plain ? kind !== 'date' : has(TIME) || (kind === 'time' && o.weekday === undefined);
    if (!day && !time) return null;
    if (day && !time && !plain && o.day === undefined && o.dateStyle === undefined) return null;
    const zone = o.timeZone ? { timeZone: o.timeZone } : {};
    const p = {};
    for (const x of new Intl.DateTimeFormat('en-US', { ...zone, hourCycle: 'h23', calendar: 'gregory', numberingSystem: 'latn', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }).formatToParts(date)) p[x.type] = x.value;
    const out = [];
    if (o.weekday || o.dateStyle === 'full') out.push(own.toLocaleDateString.call(date, locale, { ...zone, weekday: o.weekday || 'long' }));
    if (day) out.push(`${p.year.padStart(4, '0')}-${p.month}-${p.day}`);
    if (time) out.push(`${p.hour}:${p.minute}${plain || o.second || ['medium', 'long', 'full'].includes(o.timeStyle) ? `:${p.second}` : ''}`);
    if (o.timeZoneName || ['long', 'full'].includes(o.timeStyle)) {
        const name = new Intl.DateTimeFormat(locale, { ...zone, hour: 'numeric', timeZoneName: o.timeZoneName || 'short' }).formatToParts(date).find(x => x.type === 'timeZoneName');
        if (name) out.push(name.value);
    }
    return out.join(' ');
}

/** Once, at the start of the app. */
export function startTimeStyle() {
    for (const [name, kind] of [['toLocaleString', 'both'], ['toLocaleDateString', 'date'], ['toLocaleTimeString', 'time']]) {
        // eslint-disable-next-line no-extend-native
        Date.prototype[name] = function (locale, options) {
            return (clockStyle.value === 'iso' ? isoText(this, kind, locale, options || {}) : null) ?? own[name].call(this, locale, options);
        };
    }
}

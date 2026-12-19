/* The inline editor of a calendar event and of a task (lane F29-W3).
 *
 * Calendar and Tasks are the most used pages of the Me space. Every act on them (add, edit, move,
 * complete, delete) must work by touch at 360 pixels, by keys and by a TV remote (arrows, OK, Back).
 * A drag is never the only way: an event moves with buttons (an hour or a day earlier or later) and
 * with its date and time fields; a task moves to another list with a choice.
 *
 * These are plain functions: the pages keep the state and send the change with the same workspace
 * calls as before (PATCH /events/{id}, PATCH /tasks/{id}). Nothing here changes what a change does.
 */
import { isoDate, parseTs } from './workspaceApi.js';

const pad = (n) => String(n).padStart(2, '0');
const hhmm = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;
const at = (date, time) => new Date(`${date}T${time}`);

/* Whole days between two local dates (2026-12-19 to 2026-12-20 is 1). */
const daysBetween = (a, b) => Math.round((at(b, '12:00') - at(a, '12:00')) / 86400000);

/** The editable fields of one event, in local time. `span` is the number of days the event runs past its first day. */
export function eventDraft(e) {
    const start = parseTs(e.starts_at), end = parseTs(e.ends_at || e.starts_at);
    return { title: e.title || '', location: e.location || '', date: isoDate(start), start: hhmm(start), end: hhmm(end), span: Math.max(0, daysBetween(isoDate(start), isoDate(end))) };
}

/** The draft moved by `minutes` (negative is earlier). The length of the event stays the same. */
export function shiftDraft(d, minutes) {
    const start = at(d.date, d.start);
    const end = at(d.date, d.end);
    end.setDate(end.getDate() + (d.span || 0));
    start.setMinutes(start.getMinutes() + minutes);
    end.setMinutes(end.getMinutes() + minutes);
    return { ...d, date: isoDate(start), start: hhmm(start), end: hhmm(end), span: Math.max(0, daysBetween(isoDate(start), isoDate(end))) };
}

/** The four quick moves: [key of the words, minutes]. */
export const EVENT_MOVES = [['earlier_day', -1440], ['earlier_hour', -60], ['later_hour', 60], ['later_day', 1440]];

/** The body of PATCH /events/{id}. The event keeps its span of days; an end at or before the start ends a day later. */
export function eventPatch(d) {
    const start = at(d.date, d.start);
    const end = at(d.date, d.end);
    end.setDate(end.getDate() + (d.span || 0));
    if (end <= start) end.setDate(end.getDate() + 1);
    return { title: d.title, location: d.location || null, starts_at: start.toISOString(), ends_at: end.toISOString() };
}

/** The editable fields of one task. */
export function taskDraft(task) {
    return { title: task.title || '', due: task.due_at ? isoDate(parseTs(task.due_at)) : '', priority: Number(task.priority || 3), project_id: task.project_id || '' };
}

/** The body of PATCH /tasks/{id}: the same shape the add form sends (a due day ends at five in the afternoon). */
export function taskPatch(d) {
    return { title: d.title, priority: Number(d.priority), due_at: d.due ? new Date(`${d.due}T17:00`).toISOString() : null, project_id: d.project_id || null };
}

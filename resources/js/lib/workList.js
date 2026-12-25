/**
 * The work lists (W-1109): the plain functions behind the pages of a numbered task list.
 * The pages keep the state. The server (App\Services\Tasks\TaskBook) decides who may change what.
 */
import { csrfFetch } from './csrf.js';
import { formatList, normalizeLocale } from './textFormats.js';
import { say } from './say.js';
import { isoDate, parseTs } from './workspaceApi.js';

export const PER_PAGE = 50;
export const VIEWS = ['open', 'blocked', 'mine', 'closed', 'all'];
export const SORTS = ['order', 'number', 'title', 'due', 'changed', 'section', 'state'];

/** The filters of a list nobody has touched. */
export const noFilters = () => ({ view: 'open', q: '', section: '', state: '', kind: '', blocker: '', assignee: '', label_id: '', sort: 'order', page: 1 });

/** True when a person chose more than the view. */
export const isFiltered = f => ['q', 'section', 'state', 'kind', 'blocker', 'assignee', 'label_id'].some(k => f[k]);

/** The address of one page of the list. A chosen status says more than the view, so it goes first. */
export function searchOf(listId, f) {
    const q = new URLSearchParams({ project_id: listId, page: String(f.page), per_page: String(PER_PAGE), sort: f.sort });
    for (const k of ['q', 'section', 'state', 'kind', 'blocker', 'assignee', 'label_id']) if (f[k]) q.set(k, f[k]);
    if (!f.state) {
        if (f.view === 'open') q.set('status', 'open');
        if (f.view === 'blocked') q.set('blocked', '1');
        if (f.view === 'mine') { q.set('status', 'open'); q.set('assignee', 'me'); }
        if (f.view === 'closed') q.set('status', 'done');
    }
    return `/tasks?${q}`;
}

const KNOWN = ['open', 'doing', 'blocked', 'awaiting_go', 'deferred', 'done', 'moot'];
const words = key => { const s = String(key).replace(/_/g, ' '); return s.charAt(0).toUpperCase() + s.slice(1); };

/** The name of a status: the name a person gave it, a known word, or the word of the file. */
export function statusName(t, key, statuses = []) {
    const own = statuses.find(s => s.key === key)?.name;
    return own || (KNOWN.includes(key) ? t(`c_worklist.st_${key}`) : words(key));
}

/** "F01" with its name, when the list names the section. */
export function sectionName(id, sections = []) {
    const name = sections.find(s => s.id === id)?.name;
    return name && name !== id ? `${id}: ${name}` : (id || '');
}

/** A blocker word of a file ("device") or of a person, as text. */
export const plain = v => String(v ?? '').replace(/_/g, ' ');

const FIELDS = ['title', 'section', 'kind', 'blocker', 'priority', 'sort_order', 'state', 'due_at', 'assignee', 'depends_on', 'list', 'notes', 'done_when', 'sources'];

/** One change of the history in one short sentence. */
export function changeLine(t, c, statuses = []) {
    if (c.f === 'added' || c.f === 'removed') return t(`c_worklist.h_${c.f}`);
    const field = FIELDS.includes(c.f) ? t(`c_worklist.f_${c.f}`) : plain(c.f);
    if (!('to' in c)) return t('c_worklist.h_changed', { field });
    const v = x => (x === '' || x == null ? t('c_worklist.h_nothing') : c.f === 'state' ? statusName(t, x, statuses) : String(x));
    return t('c_worklist.h_from_to', { field, from: v(c.from), to: v(c.to) });
}

/** Who made a line of the history. A line that came with a file and names nobody is "From the file". */
export function whoLine(t, h) {
    if (!h.by) return h.imported ? t('c_worklist.by_file') : '';
    if (h.by.kind !== 'agent') return h.by.name;
    return h.by.for ? t('c_worklist.by_agent_for', { name: h.by.name, person: h.by.for }) : t('c_worklist.by_agent', { name: h.by.name });
}

/** The day of a line, in the language of the reader. A date the file wrote in another form is shown as it is. */
export function dayOf(date, locale) {
    const m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(String(date ?? ''));
    return m ? new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(locale, { year: 'numeric', month: 'short', day: 'numeric' }) : String(date ?? '');
}

/** A source or a proof of a file: text, or an object with a list, a reference and a text. */
export const sourceLine = (s, locale) => (s !== null && typeof s === 'object' ? formatList(Object.values(s).filter(v => typeof v !== 'object'), normalizeLocale(locale)) : String(s));

/** The fields of the change form of one task. */
export function draftOf(task) {
    return {
        title: task.title || '', state: task.state, section: task.section || '', kind: task.kind || '', blocker: task.blocker || '',
        due: task.due_at ? isoDate(parseTs(task.due_at)) : '', notes: task.notes || '', done_when: task.done_when || '',
        waits: (task.waits_on || []).map(w => w.number).filter(Boolean).join(', '),
        who: !task.assignee ? '' : task.assignee.kind === 'agent' ? 'agent' : task.assignee.id, agent: task.assignee?.kind === 'agent' ? task.assignee.name : '', note: '',
    };
}

/** The body of a change: only what differs from the task. Empty when the person changed nothing. */
export function patchOf(task, d) {
    const was = draftOf(task), out = {};
    for (const k of ['title', 'state', 'section', 'kind', 'blocker', 'notes', 'done_when']) if (d[k] !== was[k]) out[k] = d[k] || null;
    if (d.due !== was.due) out.due_at = d.due ? new Date(`${d.due}T17:00`).toISOString() : null;
    const numbers = String(d.waits).split(/[,;\s]+/).filter(Boolean);
    if (numbers.join(', ') !== was.waits) out.depends_on = numbers;
    if (d.who !== was.who || (d.who === 'agent' && d.agent !== was.agent)) {
        out.assignee = d.who === '' ? null : d.who === 'agent' ? { kind: 'agent', name: d.agent } : { kind: 'person', id: d.who };
    }
    if (String(d.note).trim()) out.note = String(d.note).trim();
    return out;
}

/** A key for a new status or section, from its name. A name with no Latin letter gets a plain key. */
export function keyFor(name, taken) {
    const base = String(name).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 20) || 'part';
    let key = base;
    for (let n = 2; taken.includes(key); n++) key = `${base}_${n}`;
    return key;
}

/** Sends a list file to the server. Without `write` it only says what would happen. */
export async function sendList(file, fields, listId = '') {
    const body = new FormData();
    body.append('file', file);
    for (const [k, v] of Object.entries(fields)) if (v !== '' && v !== null && v !== undefined && v !== false) body.append(k, v === true ? '1' : v);
    const response = await csrfFetch(`/workspace/api/projects/${listId ? `${listId}/` : ''}import`, { method: 'POST', body });
    const answer = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(answer.message || say('c_pagewords.request_failed', 'Request failed ({status})', { status: response.status }));
    return answer.data;
}

/**
 * Labels, tags and projects (W-0604): the one place the pages read and change them.
 *
 * The label list is read once and shared by every control on the page. The labels on the rows of
 * a list are asked in one call for the whole list: each row asks for its own key, the keys are
 * gathered for a moment, and one request goes to the server.
 */
import { reactive } from 'vue';
import { csrfFetch } from '@/lib/csrf';
import { say } from '@/lib/say.js';

export const LABEL_KINDS = ['label', 'tag', 'project'];
export const ITEM_KINDS = ['note', 'contact', 'task', 'mail', 'media'];
/** The most keys one lookup call sends. The server refuses more. */
export const MAX_KEYS = 200;

export const labelState = reactive({
    list: [], // every label the person reads
    owners: [], // who the person can make a label for
    loaded: false,
    byItem: {}, // "kind\nkey" -> label ids on that item
});

const JSON_HEADERS = { Accept: 'application/json', 'Content-Type': 'application/json' };

async function answer(response) {
    const body = response.status === 204 ? null : await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body?.message || say('c_pagewords.request_failed', 'Request failed ({status})', { status: response.status }));
    return body;
}
const send = (path, method, data) => csrfFetch(`/labels${path}`, { method, headers: JSON_HEADERS, body: data ? JSON.stringify(data) : undefined }).then(answer);

let reading = null;
/** Reads the label list. Many controls can call this at once: one request is made. */
export function loadLabels(force = false) {
    if (labelState.loaded && !force) return Promise.resolve(labelState.list);
    if (reading && !force) return reading;
    reading = fetch('/labels/list', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(answer)
        .then(out => { labelState.list = out.data; labelState.owners = out.owners; labelState.loaded = true; return out.data; })
        .finally(() => { reading = null; });
    return reading;
}

export const itemSlot = (kind, key) => `${kind}\n${key}`;
export const labelById = id => labelState.list.find(l => l.id === id) || null;

/** Splits a list of keys into groups the server accepts. */
export function keyGroups(keys, size = MAX_KEYS) {
    const unique = [...new Set(keys)];
    const out = [];
    for (let i = 0; i < unique.length; i += size) out.push(unique.slice(i, i + size));
    return out;
}

const waiting = {}; // kind -> Set of keys that rows asked for
let timer = null;
async function flush() {
    timer = null;
    for (const kind of Object.keys(waiting)) {
        const keys = [...waiting[kind]];
        delete waiting[kind];
        for (const group of keyGroups(keys)) {
            try {
                const found = (await send('/lookup', 'POST', { kind, keys: group })).data || {};
                for (const key of group) labelState.byItem[itemSlot(kind, key)] = found[key] || [];
            } catch { /* the row shows no labels; the next read of the list asks again */ }
        }
    }
}
/** A row asks for the labels on its item. The answer arrives in labelState.byItem. */
export function wantLabels(kind, key, again = false) {
    if (!key || (!again && labelState.byItem[itemSlot(kind, key)] !== undefined)) return;
    (waiting[kind] ??= new Set()).add(key);
    if (!timer) timer = setTimeout(flush, 40);
}

export async function makeLabel(data) {
    const made = (await send('', 'POST', data)).data;
    labelState.list = [...labelState.list, made];
    await loadLabels(true); // the list comes back in order, with owner names
    return made;
}
export async function changeLabel(id, data) {
    const row = (await send(`/${id}`, 'PATCH', data)).data;
    await loadLabels(true);
    return row;
}
export async function removeLabel(id) {
    await send(`/${id}`, 'DELETE');
    labelState.list = labelState.list.filter(l => l.id !== id);
    for (const slot of Object.keys(labelState.byItem)) labelState.byItem[slot] = labelState.byItem[slot].filter(x => x !== id);
}
export async function putLabel(id, kind, key) {
    await send(`/${id}/items`, 'POST', { kind, key });
    const slot = itemSlot(kind, key);
    labelState.byItem[slot] = [...new Set([...(labelState.byItem[slot] || []), id])];
}
export async function takeLabel(id, kind, key) {
    await send(`/${id}/items/remove`, 'POST', { kind, key });
    const slot = itemSlot(kind, key);
    labelState.byItem[slot] = (labelState.byItem[slot] || []).filter(x => x !== id);
}
export const readProject = id => fetch(`/labels/projects/${id}/items`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(answer);

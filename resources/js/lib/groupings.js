import { csrfFetch } from '@/lib/csrf';
import { say } from '@/lib/say.js';

/**
 * Note folders, contact books and media libraries of the signed-in person (W-0605).
 * The kind is note_folder, contact_book or media_library.
 */
async function call(kind, path = '', method = 'GET', data = null) {
    const url = `/workspace/groupings/${kind}${path}`;
    const options = { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } };
    if (data !== null) options.body = JSON.stringify(data);
    const response = method === 'GET' ? await fetch(url, { ...options, credentials: 'same-origin' }) : await csrfFetch(url, options);
    if (!response.ok) {
        const body = await response.json().catch(() => ({}));
        throw new Error(body.message || say('c_pagewords.request_failed', 'Request failed ({status})', { status: response.status }));
    }
    return response.status === 204 ? null : response.json();
}

export const listGroupings = async kind => (await call(kind)).data;
export const addGrouping = async (kind, name) => (await call(kind, '', 'POST', { name })).data;
export const renameGrouping = async (kind, id, name) => (await call(kind, `/${id}`, 'PATCH', { name })).data;
export const deleteGrouping = (kind, id) => call(kind, `/${id}`, 'DELETE');
/** Moves one item. A null grouping is the default one. The item is an id, or a path for media. */
export const moveToGrouping = (kind, item, grouping) => call(kind, '/move', 'POST', { item, grouping: grouping || null });
/** The locked-area kind of a grouping kind (W-0607): a note folder and a media library can be locked. A contact book cannot. */
export const lockKindOf = kind => ({ note_folder: 'folder', media_library: 'library' })[kind] || null;
/** True when the view value names one grouping, not "all" and not "default". */
export const isOneGrouping = view => view !== 'all' && view !== 'default';

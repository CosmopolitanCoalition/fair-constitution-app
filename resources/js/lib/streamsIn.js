/**
 * Work row W-1119, lane 5: the acts on the streams of other tools in a call. The box holds every rule
 * (App\Services\Rooms\StreamsIn). The list of the streams is a part of the state of the meeting (lib/meetingState.js).
 */
import { csrfFetch } from '@/lib/csrf.js';
import { readMeeting } from '@/lib/meetingState.js';

async function send(url, data, { fallback = '', t } = {}) {
    try {
        const response = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) }, t);
        const json = await response.json().catch(() => ({}));
        return response.ok ? json : json.error || json.message || fallback || 'error';
    } catch {
        return fallback || 'error';
    }
}

/** Makes a send address: { id, key, server, port }, or the sentence that says why not. The key is in this answer only. */
export async function offerStream(source, name, how) {
    const made = await send('/rooms/streams', { room: source.room, name: String(name ?? '').trim() || null }, how);
    if (typeof made === 'string') return made;
    await readMeeting(source.room);
    return { id: made.id, key: made.key, server: made.server ?? null, port: made.port };
}

/** admit, mute, unmute or end. Returns the sentence that says why it did not change, or null. */
export async function actOnStream(source, id, act, how) {
    const said = await send(`/rooms/streams/${id}/${act}`, {}, how);
    await readMeeting(source.room);
    return typeof said === 'string' ? said : null;
}

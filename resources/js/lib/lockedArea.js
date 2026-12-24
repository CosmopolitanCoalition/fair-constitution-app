/* The locked area in the browser (W-0607): the calls of the settings page and the passkey step. */
import { csrfFetch } from '@/lib/csrf';
import { say } from '@/lib/say.js';

const toBytes = text => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(text.length / 4) * 4, '=')), c => c.charCodeAt(0));
const toText = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/** One call to the locked area. Returns the new state. Throws an Error carrying the server's message. */
export async function lockedCall(path, method = 'POST', data = null) {
    const options = { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } };
    if (data !== null) options.body = JSON.stringify(data);
    const response = await csrfFetch(`/locked-area${path}`, options);
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.message || say('c_pagewords.request_failed', 'Request failed ({status})', { status: response.status }));
    return body;
}

/** The state of the locked area for this session. Reading it does not keep the area open. */
export async function lockedState() {
    const response = await fetch('/locked-area/state', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) throw new Error(say('c_pagewords.request_failed', 'Request failed ({status})', { status: response.status }));
    return response.json();
}

/** Unlock with a passkey of this device. Returns the new state. */
export async function unlockWithPasskey() {
    const o = await lockedCall('/passkey/options');
    const credential = await navigator.credentials.get({ publicKey: {
        ...o, challenge: toBytes(o.challenge), allowCredentials: (o.allowCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })),
    } });
    return lockedCall('/passkey', 'POST', {
        id: toText(credential.rawId), clientDataJSON: toText(credential.response.clientDataJSON),
        authenticatorData: toText(credential.response.authenticatorData), signature: toText(credential.response.signature),
    });
}

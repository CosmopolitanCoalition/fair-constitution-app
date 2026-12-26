/* Passkeys in the browser. The server sends options with base64url text; the browser wants bytes. */
import { csrfFetch } from '@/lib/csrf';

const toBytes = text => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(text.length / 4) * 4, '=')), c => c.charCodeAt(0));
const toText = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

export const passkeysSupported = () => typeof window !== 'undefined' && !!window.PublicKeyCredential && !!navigator.credentials;

/**
 * True when this device has a lock of its own (a fingerprint, a face, a screen lock). A PC without one can
 * still use a security key, but the browser then asks for a key that most people do not have.
 */
export async function deviceLockAvailable() {
    if (!passkeysSupported()) return false;
    const ask = window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable;
    if (typeof ask !== 'function') return true;
    try { return Boolean(await ask.call(window.PublicKeyCredential)); } catch { return false; }
}

async function post(path, data) {
    const response = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || 'failed');
    return response.status === 204 || response.status === 201 && response.headers.get('content-length') === '0' ? null : response.json().catch(() => null);
}

/** Make a passkey on this device and store its public key for the signed-in person. */
export async function addPasskey(name) {
    const o = await post('/connections/security/passkeys/options');
    const credential = await navigator.credentials.create({ publicKey: {
        ...o, challenge: toBytes(o.challenge), user: { ...o.user, id: toBytes(o.user.id) },
        excludeCredentials: (o.excludeCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })),
    } });
    await post('/connections/security/passkeys', {
        name, clientDataJSON: toText(credential.response.clientDataJSON), attestationObject: toText(credential.response.attestationObject),
    });
}

/** Sign in with a passkey. Returns the address to go to. */
export async function signInWithPasskey() {
    const o = await post('/login/passkey/options');
    const credential = await navigator.credentials.get({ publicKey: {
        ...o, challenge: toBytes(o.challenge), allowCredentials: (o.allowCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })),
    } });
    const out = await post('/login/passkey', {
        id: toText(credential.rawId), clientDataJSON: toText(credential.response.clientDataJSON),
        authenticatorData: toText(credential.response.authenticatorData), signature: toText(credential.response.signature),
    });
    return out.redirect;
}

/** Take over a shared display with the passkey of one household member. Returns the address to go to. */
export async function unlockDisplayWithPasskey(userId) {
    const o = await post('/display/passkey/options', { user_id: userId });
    const credential = await navigator.credentials.get({ publicKey: {
        ...o, challenge: toBytes(o.challenge), allowCredentials: (o.allowCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })),
    } });
    const out = await post('/display/passkey', {
        id: toText(credential.rawId), clientDataJSON: toText(credential.response.clientDataJSON),
        authenticatorData: toText(credential.response.authenticatorData), signature: toText(credential.response.signature),
    });
    return out.redirect;
}

/**
 * Work row W-1080: approve a waiting request with a passkey of the signed-in person. The device must check
 * the person (a fingerprint, a face or the PIN of the device). The act the request runs is recorded as biometric.
 * Returns the answer of the overlay (the new state, and what the approved request ran).
 */
export async function approveWithPasskey(approvalId) {
    const o = await post('/workspace/overlay/decide/passkey/options');
    const credential = await navigator.credentials.get({ publicKey: {
        ...o, challenge: toBytes(o.challenge), allowCredentials: (o.allowCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })),
    } });
    return post('/workspace/overlay/decide/passkey', {
        id: approvalId, credential: toText(credential.rawId), clientDataJSON: toText(credential.response.clientDataJSON),
        authenticatorData: toText(credential.response.authenticatorData), signature: toText(credential.response.signature),
    });
}

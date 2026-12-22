/* ============================================================================
   lib/phoneApp.js — the installed app on a phone (W-0548).

   Four small jobs, all for the signed-in person:
     1. Notifications on this device: switch them on, switch them off, and tell
        which device in the list is this one.
     2. The badge: the number on the app icon is cleared when the app is opened.
     3. A notification that is tapped while the app is open opens its page here.
     4. A person who starts a call in a private room rings the other members.
   ============================================================================ */
import { csrfFetch } from '@/lib/csrf.js';

export const pushSupported = () => typeof window !== 'undefined' && 'PushManager' in window && 'serviceWorker' in navigator && 'Notification' in window;

const json = (method, data) => ({ method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });

/** The app's background worker, or an error after ten seconds. */
function registration() {
    return Promise.race([navigator.serviceWorker.ready, new Promise((_, reject) => setTimeout(() => reject(new Error('worker')), 10000))]);
}

/** The SHA-256 of this device's push address, as the server lists it. Null when this device has none. */
export async function currentEndpointHash() {
    if (!pushSupported()) return null;
    const sub = await (await registration()).pushManager.getSubscription();
    if (!sub) return null;
    const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint));
    return [...new Uint8Array(bytes)].map(x => x.toString(16).padStart(2, '0')).join('');
}

/**
 * Switches notifications on for this device. Call it straight from a click, because the browser
 * asks the person for permission. Returns "on", "denied", "unsupported" or "refused": the browser
 * gave no address for notifications (a private window, or the push service of the browser did not answer).
 */
export async function enablePushHere(publicKey) {
    if (!pushSupported()) return 'unsupported';
    if ((await Notification.requestPermission()) !== 'granted') return 'denied';
    const reg = await registration();
    const key = Uint8Array.from(atob(publicKey.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
        try { sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }); } catch { return 'refused'; }
    }
    const response = await csrfFetch('/app-notifications/subscriptions', json('POST', sub.toJSON()));
    if (!response.ok) {
        // The server refused this address. The browser's half is removed so the two stay the same.
        await sub.unsubscribe().catch(() => {});
        throw new Error((await response.json().catch(() => ({}))).message || 'failed');
    }
    return 'on';
}

/** Switches notifications off for this device: the browser's half first, then the server's row. */
export async function disablePushHere(deviceId) {
    if (pushSupported()) {
        const sub = await (await registration()).pushManager.getSubscription();
        if (sub) await sub.unsubscribe().catch(() => {});
    }
    if (deviceId) await csrfFetch(`/settings/notifications/devices/${deviceId}`, json('DELETE'));
}

let seenAt = 0;
/** The person is looking at the app: clear the number on the app icon here and on the server. */
export function markSeen() {
    if (Date.now() - seenAt < 60000) return;
    seenAt = Date.now();
    if (navigator.clearAppBadge) navigator.clearAppBadge().catch(() => {});
    csrfFetch('/app-notifications/seen', json('POST')).catch(() => {});
}

/**
 * Starts the phone-app behaviour of a page. `signedIn` says whether a person is signed in.
 * `router` is the Inertia router: it opens a page without a reload and tells when a sign-out starts.
 */
export function startPhoneApp({ signedIn, router }) {
    if (typeof window === 'undefined' || !('serviceWorker' in navigator)) return;
    navigator.serviceWorker.addEventListener('message', event => {
        if (event.data?.type !== 'open' || typeof event.data.url !== 'string') return;
        try {
            const url = new URL(event.data.url, window.location.origin);
            if (url.origin === window.location.origin) router.visit(url.pathname + url.search);
        } catch { /* not an address: nothing opens */ }
    });
    router.on('before', event => {
        const url = event.detail?.visit?.url;
        if (url && url.pathname === '/logout') tellSignedOut();
    });
    if (!signedIn()) return;
    markSeen();
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && signedIn()) markSeen(); });
}

/** Tells the background worker the person signed out, so the number on the app icon goes. */
export function tellSignedOut() {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
    navigator.serviceWorker.controller?.postMessage({ type: 'signed-out' });
    // The server removes this session's subscription on sign-out. The browser's half goes here.
    navigator.serviceWorker.ready.then(reg => reg.pushManager?.getSubscription()).then(sub => sub?.unsubscribe()).catch(() => {});
}

/**
 * Rings the other members of a private room. `chatKey` is the room's conversation key,
 * "private:<room id>". The server refuses a person who is not in the room.
 */
export function ringRoom(chatKey) {
    const match = /^private:([0-9a-fA-F-]{36})$/.exec(String(chatKey || ''));
    if (!match) return;
    csrfFetch('/app-notifications/ring', json('POST', { space: match[1] })).catch(() => {});
}

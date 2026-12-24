import { ref } from 'vue';

export const installAvailable = ref(false);
export const appInstalled = ref(window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true);
let installPrompt = null;
window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installPrompt = event;
    installAvailable.value = true;
});
window.addEventListener('appinstalled', () => {
    appInstalled.value = true;
    installAvailable.value = false;
    installPrompt = null;
});
export async function installApp() {
    if (!installPrompt) return;
    const prompt = installPrompt;
    installPrompt = null;
    installAvailable.value = false;
    await prompt.prompt();
    await prompt.userChoice;
}
/* The setup rehearsal (W-0769, design R4) shows a page as if it were at a secure address or not.
 * The override lasts for this page only: it is a value in memory, never written to storage.
 * registerAppWorker keeps reading the real browser value. */
let secureOverride = null;

/** True when the page is at a secure address: the rehearsal override when set, else the browser value. */
export function secureAddress() {
    if (secureOverride !== null) return secureOverride;
    return window.isSecureContext === true;
}

/** Sets the secure address override for this page only. null returns to the browser value. */
export function setSecureAddressOverride(value) {
    secureOverride = value === null || value === undefined ? null : !!value;
}

/* The worker shows the offline page and a notification with no text of its own in the language the
 * person reads: the language of the page, told at the start and again when the person changes it. */
async function tellLanguage() {
    const tell = async () => {
        const worker = (await navigator.serviceWorker.ready).active;
        worker?.postMessage({ type: 'language', code: document.documentElement.lang || navigator.language });
    };
    new MutationObserver(tell).observe(document.documentElement, { attributes: true, attributeFilter: ['lang'] });
    await tell();
}

export function registerAppWorker() {
    if (window.isSecureContext && 'serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' })
            .then(tellLanguage)
            .catch(error => console.warn('App background support is unavailable', error));
    }
}

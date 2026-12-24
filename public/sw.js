/* The service worker of the installed app.

   What it keeps on the device: the offline page, the app icons and the built files of the app
   (scripts, styles, fonts). These are the same for every person. It never keeps a personal page,
   a JSON answer, an API answer, a ballot or wallet data, and it never queues a change offline.
   The rule is in sw-rules.js. */
importScripts('/sw-rules.js');
const { cacheRule, mayStore, safePath, SHELL_FILES } = self.swRules;
const OFFLINE_CACHE = 'wos-offline-v2';
const STATIC_CACHE = 'wos-static-v1';
const STATIC_MAX = 300;
/* The words of this worker in the language of the person: one public file, /i18n/app/<language>.json
   (scripts/i18n/installed_app.mjs). It holds the offline page and the fallback words of a notification,
   the same for every person who reads that language. With no such file the English words are used. */
const WORDS_CACHE = 'wos-words-v1';
const ENGLISH = { app: 'World of Statecraft', update: 'You have an update. Open the app to see it.', open_call: 'Open the call', not_now: 'Not now' };

async function keepWords(codes) {
    const cache = await caches.open(WORDS_CACHE);
    for (const code of codes) {
        if (!/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/.test(code || '')) continue;
        const path = '/i18n/app/' + code + '.json';
        try { await cache.add(path); } catch { continue; } /* no such language, or no connection: the kept words stay */
        for (const old of await cache.keys()) if (new URL(old.url).pathname !== path) await cache.delete(old);
        return;
    }
}
async function words() {
    try {
        const cache = await caches.open(WORDS_CACHE);
        const [key] = await cache.keys();
        return key ? await (await cache.match(key)).json() : {};
    } catch { return {}; }
}
/* The languages of the browser as catalogue codes: zh-CN is zh-Hans, es-MX is es. */
function browserLanguages() {
    return (self.navigator.languages || [self.navigator.language]).flatMap(tag => {
        const base = String(tag || '').split('-')[0];
        if (base === 'zh') return [/TW|HK|MO|Hant/i.test(tag) ? 'zh-Hant' : 'zh-Hans'];
        return [tag, base];
    });
}

self.addEventListener('install', event => {
    event.waitUntil(caches.open(OFFLINE_CACHE).then(cache => cache.addAll(SHELL_FILES)).then(() => keepWords(browserLanguages())).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
    event.waitUntil(Promise.all([
        caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith('wos-') && key !== OFFLINE_CACHE && key !== STATIC_CACHE && key !== WORDS_CACHE).map(key => caches.delete(key)))),
        self.clients.claim(),
    ]));
});

/* A built file: from the device when it is there, else from the network, and then kept. */
async function staticAnswer(request) {
    const cache = await caches.open(STATIC_CACHE);
    const kept = await cache.match(request);
    if (kept) return kept;
    const response = await fetch(request);
    if (mayStore('static', response)) {
        await cache.put(request, response.clone());
        trim(cache);
    }
    return response;
}
/* Old built files leave when the list grows past the limit. The oldest go first. */
async function trim(cache) {
    const keys = await cache.keys();
    for (const key of keys.slice(0, Math.max(0, keys.length - STATIC_MAX))) await cache.delete(key);
}
/* A page: always from the network. With no connection the device shows the offline page. */
async function pageAnswer(request) {
    try { return await fetch(request); }
    catch {
        const { offline } = await words();
        if (offline) return new Response(offline, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        return (await caches.match('/app-offline.html')) || new Response('Connection needed', { status: 503 });
    }
}
self.addEventListener('fetch', event => {
    const rule = cacheRule(event.request, self.location.origin);
    if (rule === 'static') event.respondWith(staticAnswer(event.request).catch(() => fetch(event.request)));
    else if (rule === 'shell') event.respondWith(pageAnswer(event.request));
    /* Every other request goes to the network untouched. */
});

/* The page tells the worker when the person signs out. Nothing personal is kept, so this only clears the badge.
   It also tells the language the person reads (resources/js/lib/installedApp.js). */
self.addEventListener('message', event => {
    if (event.data?.type === 'language') event.waitUntil(keepWords([event.data.code]));
    if (event.data?.type === 'signed-out' && self.navigator.clearAppBadge) self.navigator.clearAppBadge().catch(() => {});
});

self.addEventListener('push', event => {
    let payload = {};
    try { payload = event.data?.json() || {}; } catch { /* An empty push still needs a visible notification. */ }
    event.waitUntil(words().then(own => notify(payload, { ...ENGLISH, ...own.push }, own)));
});
function notify(payload, say, own) {
    const call = payload.kind === 'call';
    const options = {
        body: payload.body || say.update,
        icon: '/app-icons/icon-192.png', badge: '/app-icons/icon-192.png',
        tag: payload.tag || 'statecraft-update', data: { url: safePath(payload.url, self.location.origin) },
    };
    /* A title or body with no words of its own is in the kept language. */
    if (!payload.title && !payload.body && own.lang) Object.assign(options, { lang: own.lang, dir: own.dir });
    if (call) {
        /* A call stays on the screen until the person answers or dismisses it, and it rings again when it repeats. */
        Object.assign(options, { requireInteraction: true, renotify: true, vibrate: [300, 150, 300, 150, 300],
            actions: [{ action: 'open', title: payload.answer || say.open_call }, { action: 'dismiss', title: payload.dismiss || say.not_now }] });
    }
    const work = [self.registration.showNotification(payload.title || say.app, options)];
    /* The number on the app icon. */
    const count = Number(payload.badge);
    if (count > 0 && self.navigator.setAppBadge) work.push(self.navigator.setAppBadge(count).catch(() => {}));
    return Promise.all(work);
}

self.addEventListener('notificationclick', event => {
    event.notification.close();
    if (event.action === 'dismiss') return;
    const target = safePath(event.notification.data?.url, self.location.origin);
    /* An open app window is shown and told which page to open, so a call or text in it is not lost. Else a new window opens. */
    event.waitUntil(self.clients.matchAll({ type: 'window' }).then(async windows => {
        const open = windows.find(w => new URL(w.url).origin === self.location.origin);
        if (open) {
            try { await open.focus(); open.postMessage({ type: 'open', url: target }); return; } catch { /* a new window opens below */ }
        }
        return self.clients.openWindow(target);
    }));
});

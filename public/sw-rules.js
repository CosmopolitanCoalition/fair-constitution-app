/* The cache rule of the installed app. The service worker loads this file, and a test pins it.

   Three answers:
     static   a built file of the app (script, style, font, icon). The same bytes for every person.
              It may be kept on the device.
     shell    a page the person opens. It always comes from the network. When there is no
              connection the device shows the offline page. The page itself is never kept.
     network  everything else. It goes to the network and nothing is kept.

   An answer made for one signed-in person is never kept: no page, no JSON, no API answer.
   So one person's data cannot reach the next person who uses the same device. */
(function (root) {
    const STATIC_PREFIXES = ['/build/assets/', '/app-icons/'];
    const SHELL_FILES = ['/app-offline.html', '/app-icons/icon-192.png', '/app-icons/icon-512.png'];
    /* A request with one of these headers asks for an answer made for one person. */
    const PERSONAL_HEADERS = ['authorization', 'x-inertia', 'x-requested-with', 'x-xsrf-token', 'x-csrf-token'];
    const STATIC_TYPES = /^(text\/css|text\/javascript|application\/javascript|font\/|image\/|application\/font|application\/wasm)/i;

    function header(headers, name) {
        if (!headers) return '';
        if (typeof headers.get === 'function') return headers.get(name) || '';
        const found = Object.keys(headers).find(key => key.toLowerCase() === name);
        return found ? String(headers[found] || '') : '';
    }

    /* request: { method, url, mode, headers }. origin: the address of this app. */
    function cacheRule(request, origin) {
        let url;
        try { url = new URL(request.url, origin); } catch { return 'network'; }
        if (request.method !== 'GET' || url.origin !== origin) return 'network';
        if (PERSONAL_HEADERS.some(name => header(request.headers, name) !== '')) return 'network';
        if (/json/i.test(header(request.headers, 'accept'))) return 'network';
        const path = url.pathname;
        const isStatic = !url.search && !path.includes('..') && STATIC_PREFIXES.some(prefix => path.startsWith(prefix));
        if (isStatic) return 'static';
        return request.mode === 'navigate' ? 'shell' : 'network';
    }

    /* May this answer be kept? Only a complete, same-site, public answer to a static request. */
    function mayStore(rule, response) {
        if (rule !== 'static' || !response || response.status !== 200 || response.type !== 'basic') return false;
        if (/no-store|private/i.test(header(response.headers, 'cache-control'))) return false;
        if (header(response.headers, 'set-cookie') !== '') return false;
        return STATIC_TYPES.test(header(response.headers, 'content-type'));
    }

    /* The page a notification opens. It is always a page of this app, never another site. */
    function safePath(path, origin, fallback) {
        const home = origin + (fallback || '/system/app');
        try {
            const url = new URL(path || home, origin);
            return url.origin === origin ? url.href : home;
        } catch { return home; }
    }

    root.swRules = { cacheRule, mayStore, safePath, STATIC_PREFIXES, SHELL_FILES };
})(typeof self !== 'undefined' ? self : globalThis);

/* The site's one service worker (registered by js/pwa.js and js/push.js; keep this file name,
   push subscriptions belong to its registration). It does three things:
   1. Staff push alerts. The push itself carries no text: fetch it with the staff member's own
      session and show it (see legacy/includes/web-push.php).
   2. Offline page: a page that cannot be reached shows offline.html. Signed-in pages are
      never stored, so nothing personal stays on the device.
   3. Static files: css/js come from the network (cached copy only when offline); images and
      fonts come from cache and are refreshed in the background. */
const CACHE = 'ims-static-v1';
const OFFLINE_URL = '/offline.html';
const PRECACHE = [OFFLINE_URL, '/images/app-icons/icon-192.png'];
const STATIC_PATH = /^\/(?:css|js|images|fonts)\//;

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE)
        .then((c) => c.addAll(PRECACHE))
        .catch(() => { /* offline page is a nice-to-have; never block install */ })
        .then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter((k) => k.startsWith('ims-') && k !== CACHE).map((k) => caches.delete(k)));
    if (self.registration.navigationPreload) {
        try { await self.registration.navigationPreload.enable(); } catch (e) { /* not supported */ }
    }
    await self.clients.claim();
})()));

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    if (req.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                const preloaded = await event.preloadResponse;
                return preloaded || await fetch(req);
            } catch (e) {
                return (await caches.match(OFFLINE_URL)) || Response.error();
            }
        })());
        return;
    }

    if (STATIC_PATH.test(url.pathname)) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE);
            if (/^\/(?:css|js)\//.test(url.pathname)) {
                // Code: always the deployed copy when online; the cached one only offline.
                try {
                    const res = await fetch(req);
                    if (res && res.ok && res.type === 'basic') cache.put(req, res.clone());
                    return res;
                } catch (e) {
                    return (await cache.match(req)) || Response.error();
                }
            }
            const cached = await cache.match(req);
            const network = fetch(req).then((res) => {
                if (res && res.ok && res.type === 'basic') cache.put(req, res.clone());
                return res;
            }).catch(() => null);
            if (cached) {
                event.waitUntil(network);
                return cached;
            }
            return (await network) || Response.error();
        })());
    }
    // Everything else (pages' data, uploads, push-api, downloads) goes straight to the network.
});

self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let items = [];
        try {
            const r = await fetch('push-api?action=pending', { credentials: 'include', cache: 'no-store' });
            const data = await r.json();
            items = Array.isArray(data.items) ? data.items : [];
        } catch (e) { /* offline or signed out */ }
        if (!items.length) {
            items = [{ title: 'Something is waiting for you', body: 'Sign in to see what needs your action.', url: 'dashboard' }];
        }
        await Promise.all(items.map((it, i) => self.registration.showNotification(it.title, {
            body: it.body, tag: 'ims-' + Date.now() + '-' + i, data: { url: it.url },
            icon: 'images/app-icons/icon-192.png', badge: 'images/favicon.png',
        })));
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || 'dashboard', self.registration.scope).href;
    event.waitUntil((async () => {
        const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const c of all) {
            if (c.url === url && 'focus' in c) return c.focus();
        }
        return self.clients.openWindow(url);
    })());
});

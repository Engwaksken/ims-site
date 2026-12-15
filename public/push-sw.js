/* Staff push alerts. The push itself carries no text: fetch it with the
   staff member's own session and show it (see legacy/includes/web-push.php). */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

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
            icon: 'images/favicon.png', badge: 'images/favicon.png',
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

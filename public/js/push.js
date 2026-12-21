/* "Pop-ups on this device" button: <button data-push-toggle data-csrf="..."> */
(function () {
    const btn = document.querySelector('[data-push-toggle]');
    if (!btn) return;
    const status = document.querySelector('[data-push-status]');
    const say = (t) => { if (status) status.textContent = t; };
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.isSecureContext) {
        btn.disabled = true;
        say('This browser or connection does not support pop-ups (they need HTTPS).');
        return;
    }
    const csrf = btn.dataset.csrf || '';
    const b64ToBytes = (s) => {
        const pad = '='.repeat((4 - s.length % 4) % 4);
        const raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    };
    const post = (action, body) => fetch('push-api?action=' + action, {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify(Object.assign({ action }, body)),
    }).then((r) => r.json());

    let reg, sub, key;
    const render = () => {
        btn.textContent = sub ? 'Turn off pop-ups on this device' : 'Turn on pop-ups on this device';
        say(sub ? 'This device shows a pop-up for new notifications.' : (Notification.permission === 'denied'
            ? 'Notifications are blocked for this site in your browser settings.' : 'Get a pop-up on this device for new notifications, even when the site is closed.'));
    };
    (async () => {
        try {
            const k = await fetch('push-api?action=key', { credentials: 'include' }).then((r) => r.json());
            if (!k.ok) { btn.disabled = true; say(k.error || 'Push alerts are not available.'); return; }
            key = k.key;
            reg = await navigator.serviceWorker.register('push-sw.js');
            sub = await reg.pushManager.getSubscription();
            if (sub) await post('subscribe', { endpoint: sub.endpoint }); // keep it linked to this user
            render();
        } catch (e) { btn.disabled = true; say('Pop-ups could not be set up: ' + e.message); }
    })();
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        try {
            if (sub) {
                await post('unsubscribe', { endpoint: sub.endpoint });
                await sub.unsubscribe();
                sub = null;
            } else {
                if (await Notification.requestPermission() !== 'granted') { render(); return; }
                sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(key) });
                const r = await post('subscribe', { endpoint: sub.endpoint });
                if (!r.ok) throw new Error(r.error || 'not saved');
            }
            render();
        } catch (e) { say('Could not change pop-ups: ' + e.message); }
        finally { btn.disabled = false; }
    });
})();

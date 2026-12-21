/* Fingerprint sign-in on computers (passkeys: Windows Hello, Touch ID, ...). Server: /passkey.
   - [data-passkey-only] elements are shown only when this device has a built-in fingerprint /
     face / PIN reader the browser can use (and not inside the phone app, which has its own).
   - [data-passkey-setup] button (My Profile > Fingerprint): sets up this computer.
   - [data-passkey-login] button (login page): signs in.
   - [data-passkey-status] shows messages. */
(function () {
    'use strict';
    if (/IMSApp\//.test(navigator.userAgent)) return;

    function b64uToBuf(s) {
        s = s.replace(/-/g, '+').replace(/_/g, '/');
        while (s.length % 4) s += '=';
        var bin = atob(s), a = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i);
        return a.buffer;
    }
    function bufToB64u(buf) {
        var a = new Uint8Array(buf), s = '';
        for (var i = 0; i < a.length; i++) s += String.fromCharCode(a[i]);
        return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    }
    function say(text, bad) {
        document.querySelectorAll('[data-passkey-status]').forEach(function (el) {
            el.textContent = text;
            el.classList.toggle('passkey-error', !!bad);
        });
    }
    function post(fields) {
        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (k) { body.set(k, fields[k]); });
        var t = csrf();
        if (t) body.set('csrf_token', t);
        return fetch('/passkey', {
            method: 'POST', credentials: 'same-origin', body: body,
            headers: t ? { 'X-CSRF-Token': t } : {}
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'The server did not answer (' + r.status + ').' }; });
        });
    }
    function cancelled(e) {
        return e && (e.name === 'NotAllowedError' || e.name === 'AbortError');
    }

    async function setup(btn) {
        btn.disabled = true;
        say('Follow the fingerprint prompt on your computer...');
        try {
            var r = await post({ action: 'register_options' });
            if (!r.ok) throw new Error(r.error || 'Could not start.');
            var o = r.options;
            o.challenge = b64uToBuf(o.challenge);
            o.user.id = b64uToBuf(o.user.id);
            o.excludeCredentials = (o.excludeCredentials || []).map(function (c) { return { type: c.type, id: b64uToBuf(c.id) }; });
            var cred = await navigator.credentials.create({ publicKey: o });
            var done = await post({ action: 'register', credential: JSON.stringify({
                id: bufToB64u(cred.rawId),
                clientDataJSON: bufToB64u(cred.response.clientDataJSON),
                attestationObject: bufToB64u(cred.response.attestationObject)
            }) });
            if (!done.ok) throw new Error(done.error || 'Could not turn it on.');
            try { localStorage.setItem('ims-passkey', '1'); } catch (e) { /* private mode */ }
            say('Fingerprint sign-in is on for this computer.');
            location.reload();
        } catch (e) {
            if (e && e.name === 'InvalidStateError') say('This computer is already set up.', true);
            else say(cancelled(e) ? 'Cancelled. Nothing was changed.' : (e.message || String(e)), !cancelled(e));
            btn.disabled = false;
        }
    }

    async function login(btn) {
        btn.disabled = true;
        say('Touch the fingerprint reader...');
        try {
            var r = await post({ action: 'login_options' });
            if (!r.ok) throw new Error(r.error || 'Could not start.');
            var o = r.options;
            o.challenge = b64uToBuf(o.challenge);
            var cred = await navigator.credentials.get({ publicKey: o });
            var done = await post({ action: 'login', credential: JSON.stringify({
                id: bufToB64u(cred.rawId),
                clientDataJSON: bufToB64u(cred.response.clientDataJSON),
                authenticatorData: bufToB64u(cred.response.authenticatorData),
                signature: bufToB64u(cred.response.signature),
                userHandle: cred.response.userHandle ? bufToB64u(cred.response.userHandle) : ''
            }) });
            if (!done.ok) throw new Error(done.error || 'Sign-in failed.');
            try { localStorage.setItem('ims-passkey', '1'); } catch (e) { /* private mode */ }
            say('Signed in.');
            location.href = done.redirect || '/dashboard';
        } catch (e) {
            say(cancelled(e) ? 'Cancelled. You can use your password instead.' : (e.message || String(e)), !cancelled(e));
            btn.disabled = false;
        }
    }

    async function init() {
        var ok = false;
        try {
            ok = !!(window.PublicKeyCredential && window.isSecureContext
                && await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable());
        } catch (e) { ok = false; }
        document.querySelectorAll('[data-passkey-only]').forEach(function (el) { el.hidden = !ok; });
        document.querySelectorAll('[data-passkey-none]').forEach(function (el) { el.hidden = ok; });
        if (!ok) return;
        document.querySelectorAll('[data-passkey-setup]').forEach(function (b) { b.addEventListener('click', function () { setup(b); }); });
        document.querySelectorAll('[data-passkey-login]').forEach(function (b) {
            b.addEventListener('click', function () { login(b); });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();

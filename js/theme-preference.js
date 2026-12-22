/* Share the public site theme with the Account subdomain. No account data in this cookie. */
(() => {
    'use strict';
    const key = 'llama-theme';
    const valid = value => ['light', 'dark', 'system'].includes(value);
    const sharedHost = ['llamascout.com', 'www.llamascout.com', 'account.llamascout.com']
        .includes(window.location.hostname);

    function readCookie() {
        if (!sharedHost) return null;
        try {
            for (const item of document.cookie.split(';')) {
                const [name, value] = item.trim().split('=');
                if (name === key && valid(value)) return value;
            }
        } catch (_) { /* cookies unavailable */ }
        return null;
    }

    function writeCookie(value) {
        if (!sharedHost) return;
        try {
            document.cookie = key + '=' + value + '; Domain=llamascout.com; Path=/; Max-Age=31536000; SameSite=Lax; Secure';
        } catch (_) { /* cookies unavailable */ }
    }

    function localValue() {
        try {
            const value = window.localStorage.getItem(key);
            return valid(value) ? value : null;
        } catch (_) { return null; }
    }

    function mirror(value) {
        try { window.localStorage.setItem(key, value); } catch (_) { /* storage unavailable */ }
    }

    function read() {
        const shared = readCookie();
        if (shared) {
            mirror(shared);
            return shared;
        }

        const local = localValue();
        // Migrate an existing preference once; don't create a cookie just for visiting.
        if (local) writeCookie(local);
        return local || 'system';
    }

    function apply(value) {
        if (value === 'light' || value === 'dark') {
            document.documentElement.dataset.theme = value;
        } else {
            delete document.documentElement.dataset.theme;
        }
    }

    function set(value) {
        value = valid(value) ? value : 'system';
        mirror(value);
        writeCookie(value);
        apply(value);
    }

    window.LlamaThemePreference = Object.freeze({read, set});
    apply(read());
    window.addEventListener('pageshow', event => {
        if (event.persisted) apply(read());
    });
})();

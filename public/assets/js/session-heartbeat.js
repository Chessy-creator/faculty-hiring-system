/* Keep native sessions responsive during a timed demonstration bypass.
 * A background request is not evidence of user activity. */
(() => {
    'use strict';
    const config = document.getElementById('fhs-session-heartbeat');
    if (!config) return;
    let pendingActivity = false, busy = false, stopped = false, lastActivitySent = 0;
    const interval = 30000;
    const endpoint = new URL(config.dataset.endpoint, location.href);
    const login = new URL(config.dataset.loginUrl, location.href);
    if (endpoint.origin !== location.origin || login.origin !== location.origin) return;
    const send = async () => {
        if (busy || stopped || navigator.onLine === false) return;
        busy = true;
        const active = pendingActivity;
        if (active) lastActivitySent = Date.now();
        pendingActivity = false;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(endpoint.href, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'X-CSRF-Token': config.dataset.csrfToken},
                body: new URLSearchParams({activity: active ? '1' : '0'}),
                signal: controller.signal
            });
            const responseUrl = new URL(response.url || endpoint.href, location.href);
            if (response.status === 401 || (response.redirected && responseUrl.origin === login.origin && responseUrl.pathname === login.pathname)) {
                stopped = true;
                // No stale tab may continue to operate an expired account.
                location.replace(login.href);
            } else if (response.status === 403) {
                // A switched account or stale CSRF token requires a fresh page;
                // do not send activity on behalf of the new account.
                stopped = true;
            } else if (response.status !== 204) {
                pendingActivity = pendingActivity || active;
            }
        } catch (_) {
            // Network/hosting outages must not be mistaken for logout.
            pendingActivity = pendingActivity || active;
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    };
    const activity = event => {
        if (!event.isTrusted || stopped || document.hidden) return;
        pendingActivity = true;
        if (Date.now() - lastActivitySent >= interval) send();
    };
    for (const name of ['pointerdown', 'keydown', 'input', 'wheel', 'touchstart']) {
        document.addEventListener(name, activity, {passive: true, capture: true});
    }
    // Do not skip hidden tabs: demonstrations often switch between role accounts.
    // Browsers/hosts may still throttle or suspend their timers.
    window.setInterval(send, interval);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) send(); });
    window.addEventListener('online', send);
    window.addEventListener('pageshow', event => { if (event.persisted) send(); });
})();

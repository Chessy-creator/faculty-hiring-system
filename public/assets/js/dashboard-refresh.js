/* Read-only, role-checked dashboard snapshots. No background job or cron needed. */
document.addEventListener('DOMContentLoaded', () => {
    'use strict';
    let dashboard = document.querySelector('main[data-dashboard-kind]');
    if (!dashboard) return;
    const kind = dashboard.dataset.dashboardKind;
    const endpoint = new URL(window.location.href);
    endpoint.searchParams.set('dashboard_fragment', '1');
    const interval = ['developer', 'system administrator'].includes(kind) ? 60000 : 30000;
    let timer, running = false, stopped = false, lastCheck = 0;
    const showStatus = message => {
        const status = dashboard.querySelector('[data-dashboard-refresh-status]');
        if (status) { status.textContent = message; status.hidden = !message; }
    };
    const refresh = async () => {
        if (stopped || running || document.hidden || Date.now() - lastCheck < 2000) return;
        // Keep selection and interactive controls intact. Links can be restored after refresh.
        if (window.getSelection()?.toString()) return;
        if (dashboard.contains(document.activeElement) && !document.activeElement.closest('a[href]')) return;
        running = true;
        lastCheck = Date.now();
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(endpoint.href, { credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'text/html' }, signal: controller.signal });
            if (response.redirected || response.status === 401 || response.status === 403) {
                stopped = true;
                window.clearInterval(timer);
                showStatus('Dashboard refresh stopped. Reload the page to confirm your session and permissions.');
                return;
            }
            if (!response.ok || response.headers.get('X-FHS-Dashboard-Fragment') !== '1') throw new Error('Invalid dashboard response');
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = doc.querySelector('main[data-dashboard-kind]');
            if (!next || next.dataset.dashboardKind !== kind) throw new Error('Dashboard role changed');
            if (window.getSelection()?.toString()) return;
            const focused = dashboard.contains(document.activeElement) ? document.activeElement : null;
            const focusHref = focused?.closest('a[href]')?.getAttribute('href');
            if (focused && !focusHref) return;
            // Preserve nodes when only the timestamp has changed.
            showStatus('');
            const oldTime = dashboard.querySelector('[data-dashboard-timestamp]');
            const newTime = next.querySelector('[data-dashboard-timestamp]');
            if (oldTime && newTime) oldTime.textContent = newTime.textContent;
            if (dashboard.innerHTML !== next.innerHTML) {
                dashboard.replaceWith(next);
                dashboard = next;
                if (focusHref) {
                    const replacement = Array.from(dashboard.querySelectorAll('a[href]')).find(link => link.getAttribute('href') === focusHref);
                    if (replacement) replacement.focus({ preventScroll: true });
                }
            }
        } catch (_) {
            showStatus('Automatic refresh unavailable. Displaying the last loaded dashboard.');
        } finally {
            window.clearTimeout(timeout);
            running = false;
        }
    };
    timer = window.setInterval(refresh, interval);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    window.addEventListener('focus', refresh);
    window.addEventListener('online', refresh);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('fhs:outlook-sync-finished', refresh);
});

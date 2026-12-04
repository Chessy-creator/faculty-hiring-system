/* Refresh existing, recipient-owned notifications without reloading the page. */
document.addEventListener('DOMContentLoaded', () => {
    'use strict';
    const area = document.querySelector('[data-notification-refresh-url]');
    const bell = document.getElementById('notificationToggle');
    const menu = document.getElementById('notificationMenu');
    if (!area || !bell || !menu) return;
    const pageList = document.getElementById('fhsNotificationPageList');
    const markAll = document.getElementById('fhsNotificationMarkAll');
    const endpoint = new URL(area.dataset.notificationRefreshUrl, window.location.href);
    if (endpoint.origin !== window.location.origin) return;
    if (pageList) endpoint.searchParams.set('full', '1');
    const intervalMs = 15 * 1000;
    let running = false;
    let queued = false;
    let stopped = false;
    let lastMenuHtml = null;
    let lastPageHtml = null;
    let timer;
    let lastCheck = 0;

    // Preserve open/closed state, scroll position and link focus. Unchanged
    // snapshots do not replace any nodes, so reading/clicking is uninterrupted.
    const replaceContent = (container, html) => {
        const focused = document.activeElement;
        const focusedLink = focused && container.contains(focused) ? focused.closest('a[href]') : null;
        const focusHref = focusedLink?.getAttribute('href');
        const oldList = container.querySelector('.notification-list');
        const scroll = oldList?.scrollTop || 0;
        container.innerHTML = html; // Escaped HTML from our existing PHP notification templates.
        const newList = container.querySelector('.notification-list');
        if (newList) newList.scrollTop = scroll;
        if (focusHref) {
            const replacement = Array.from(container.querySelectorAll('a[href]'))
                .find(link => link.getAttribute('href') === focusHref);
            if (replacement) replacement.focus({ preventScroll: true });
            else if (container === menu) bell.focus({ preventScroll: true });
        }
    };
    const updateCount = count => {
        let badge = bell.querySelector('.notification-count');
        if (count > 0) {
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'notification-count';
                bell.appendChild(badge);
            }
            const label = count > 99 ? '99+' : String(count);
            if (badge.textContent !== label) badge.textContent = label;
        } else if (badge) badge.remove();
        bell.setAttribute('aria-label', count ? `Notifications (${count} unread)` : 'Notifications');
        if (markAll) markAll.hidden = count === 0;
    };
    const check = async (afterSync = false) => {
        if (stopped || navigator.onLine === false) return;
        if (running) {
            if (afterSync) queued = true; // A completed import may be newer than the in-flight snapshot.
            return;
        }
        if (!afterSync && Date.now() - lastCheck < 1000) return;
        running = true;
        lastCheck = Date.now();
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(endpoint.href, {
                credentials: 'same-origin', cache: 'no-store',
                headers: { 'Accept': 'application/json' }, signal: controller.signal
            });
            if (response.redirected || response.status === 401 || response.status === 403) {
                stopped = true;
                window.clearInterval(timer);
                return;
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) return;
            const result = await response.json();
            if (result.status !== 'ok' || !Number.isSafeInteger(result.unread_count) || result.unread_count < 0
                || typeof result.menu_html !== 'string' || (pageList && typeof result.page_html !== 'string')) return;
            updateCount(result.unread_count);
            if (result.menu_html !== lastMenuHtml) {
                replaceContent(menu, result.menu_html);
                lastMenuHtml = result.menu_html;
            }
            if (pageList && result.page_html !== lastPageHtml) {
                replaceContent(pageList, result.page_html);
                lastPageHtml = result.page_html;
            }
        } catch (_) {
            // Keep the last valid notifications if offline or temporarily unavailable.
            // Regular checks retry automatically; do not interrupt the user's work.
        } finally {
            window.clearTimeout(timeout);
            running = false;
            if (queued) {
                queued = false;
                if (!stopped) check(true);
            }
        }
    };
    // Existing Outlook completion event refreshes the bell immediately, while
    // polling also covers webhooks and notifications from other system users.
    document.addEventListener('fhs:outlook-sync-finished', () => check(true));
    bell.addEventListener('click', () => check());
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
    window.addEventListener('focus', () => check());
    window.addEventListener('online', () => check());
    window.addEventListener('pageshow', () => check());
    timer = window.setInterval(() => check(), intervalMs);
    // An initial snapshot catches changes since the server rendered the page.
    check();
});

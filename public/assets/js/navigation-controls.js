/* Centralized, delegated navigation controls.
 * This remains independent of module scripts and does not write inline styles. */
(function () {
    'use strict';
    const breakpoint = 980;
    const sidebarPreferenceKey = 'fhs.sidebar.collapsed';
    function savedSidebarCollapsed() {
        try { return window.localStorage.getItem(sidebarPreferenceKey) === 'true'; }
        catch (_) { return false; }
    }
    function saveSidebarCollapsed(collapsed) {
        try { window.localStorage.setItem(sidebarPreferenceKey, String(collapsed)); }
        catch (_) { /* Sidebar still works when browser storage is unavailable. */ }
    }
    const state = () => ({
        layout: document.querySelector('.app-layout'),
        sidebar: document.getElementById('appSidebar'),
        toggle: document.getElementById('sidebarToggleBtn'),
        bell: document.getElementById('notificationToggle'),
        menu: document.getElementById('notificationMenu')
    });
    function isNarrow() { return window.matchMedia('(max-width: ' + breakpoint + 'px)').matches; }
    function syncSidebar() {
        const {layout, sidebar, toggle} = state();
        if (!layout || !sidebar || !toggle) return;
        const mobile = isNarrow();
        const expanded = mobile ? sidebar.classList.contains('open') : !layout.classList.contains('sidebar-collapsed');
        toggle.setAttribute('aria-expanded', String(expanded));
        const name = mobile ? (expanded ? 'Close navigation' : 'Open navigation') : (expanded ? 'Collapse sidebar' : 'Expand sidebar');
        toggle.setAttribute('aria-label', name);
        toggle.title = name;
    }
    function closeNotifications() {
        const {bell, menu} = state();
        if (!bell || !menu) return;
        menu.hidden = true;
        bell.setAttribute('aria-expanded', 'false');
    }
    document.addEventListener('click', function (event) {
        const {layout, sidebar, toggle, bell, menu} = state();
        if (toggle && event.target.closest('#sidebarToggleBtn')) {
            if (!layout || !sidebar) return;
            if (isNarrow()) {
                sidebar.classList.toggle('open');
            } else {
                layout.classList.toggle('sidebar-collapsed');
                saveSidebarCollapsed(layout.classList.contains('sidebar-collapsed'));
                sidebar.classList.remove('open');
            }
            syncSidebar();
            return;
        }
        if (bell && event.target.closest('#notificationToggle')) {
            if (!menu) return;
            const show = menu.hidden;
            menu.hidden = !show;
            bell.setAttribute('aria-expanded', String(show));
            return;
        }
        if (menu && bell && !menu.contains(event.target)) closeNotifications();
        if (sidebar && toggle && isNarrow() && sidebar.classList.contains('open') &&
            !sidebar.contains(event.target)) {
            sidebar.classList.remove('open');
            syncSidebar();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        closeNotifications();
        const {sidebar, toggle} = state();
        if (sidebar && toggle && isNarrow() && sidebar.classList.contains('open')) {
            sidebar.classList.remove('open');
            syncSidebar();
            toggle.focus();
        }
    });
    window.addEventListener('resize', function () {
        const {sidebar} = state();
        if (sidebar && !isNarrow()) sidebar.classList.remove('open');
        syncSidebar();
    });
    function init() {
        const {layout, sidebar, menu, bell} = state();
        if (layout && savedSidebarCollapsed()) layout.classList.add('sidebar-collapsed');
        if (sidebar) sidebar.querySelectorAll('.nav-item').forEach(item => {
            const label = item.querySelector('span');
            if (label && !item.hasAttribute('title')) item.title = label.textContent.trim();
        });
        if (menu && bell) bell.setAttribute('aria-expanded', String(!menu.hidden));
        syncSidebar();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

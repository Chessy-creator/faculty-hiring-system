/* Presentation-only tab navigation for the recruitment workflow detail pages. */
(function () {
    'use strict';
    var nav = document.querySelector('[data-workflow-tabs]');
    if (!nav) return;
    var tabs = Array.prototype.slice.call(nav.querySelectorAll('[data-workflow-tab]'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('[data-workflow-panel]'));
    var keys = tabs.map(function (tab) { return tab.getAttribute('data-workflow-tab'); });
    if (!tabs.length || panels.length !== tabs.length || !tabs.every(function (tab) {
        return panels.some(function (panel) { return panel.getAttribute('data-workflow-panel') === tab.getAttribute('data-workflow-tab'); });
    })) return; // With no JavaScript or a markup mismatch, every section stays visible.

    function activate(key, updateHash, focus) {
        if (keys.indexOf(key) === -1) key = nav.getAttribute('data-default-tab') || keys[0];
        if (keys.indexOf(key) === -1) key = keys[0];
        tabs.forEach(function (tab) {
            var selected = tab.getAttribute('data-workflow-tab') === key;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            if (selected && focus) tab.focus();
        });
        panels.forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-workflow-panel') !== key;
        });
        if (updateHash && window.history && history.replaceState) {
            history.replaceState(null, '', '#workflow-' + key);
        }
    }
    var errorTab = nav.getAttribute('data-error-tab');
    var hashTab = location.hash.indexOf('#workflow-') === 0 ? location.hash.slice(10) : '';
    activate(errorTab || hashTab || nav.getAttribute('data-default-tab'), false, false);
    nav.classList.add('is-ready');
    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { activate(tab.getAttribute('data-workflow-tab'), true, false); });
        tab.addEventListener('keydown', function (event) {
            var next = event.key === 'ArrowRight' ? index + 1 : event.key === 'ArrowLeft' ? index - 1 : event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : -1;
            if (next === -1) return;
            event.preventDefault();
            activate(keys[(next + tabs.length) % tabs.length], true, true);
        });
    });
    window.addEventListener('hashchange', function () {
        if (location.hash.indexOf('#workflow-') === 0) activate(location.hash.slice(10), false, false);
    });
    // Preserve the active tab on POST validation errors without changing the target of explicit actions.
    panels.forEach(function (panel) {
        panel.querySelectorAll('form:not([action])').forEach(function (form) {
            form.addEventListener('submit', function () {
                form.action = location.pathname + location.search + '#workflow-' + panel.getAttribute('data-workflow-panel');
            });
        });
    });
}());

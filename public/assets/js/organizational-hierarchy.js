/* Read-only, dependency-free organization explorer. Access checks remain server-side. */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    const chart = document.querySelector('[data-org-directory]');
    if (!chart) return;

    const viewport = chart.querySelector('.org-tree-viewport');
    const stage = chart.querySelector('.org-tree-stage');
    if (!viewport || !stage) return;

    const search = chart.querySelector('#orgHierarchySearch');
    const toggle = chart.querySelector('#orgExpandAll');
    const results = chart.querySelector('#orgResultSummary');
    const emptyMessage = chart.querySelector('#orgNoResults');
    const branches = Array.from(chart.querySelectorAll('[data-org-department]'));
    const details = branches.map(function (branch) { return branch.querySelector('details'); }).filter(Boolean);
    const leaders = Array.from(chart.querySelectorAll('.org-leader-node'));
    const totalFaculty = chart.querySelectorAll('[data-org-faculty]').length;
    const zoomOut = chart.querySelector('#orgZoomOut');
    const zoomIn = chart.querySelector('#orgZoomIn');
    const fitButton = chart.querySelector('#orgFit');
    const resetButton = chart.querySelector('#orgReset');
    const zoomLabel = chart.querySelector('#orgZoomValue');

    const MIN_ZOOM = 0.15;
    const MAX_ZOOM = 2;
    let zoom = 1;
    let panX = 0;
    let panY = 0;
    let autoFit = true;
    const pointers = new Map();
    let pinchStart = null;

    function clamp(value, min, max) { return Math.min(max, Math.max(min, value)); }
    function render() {
        stage.style.transform = 'translate(' + panX + 'px, ' + panY + 'px) scale(' + zoom + ')';
        if (zoomLabel) zoomLabel.textContent = Math.round(zoom * 100) + '%';
        if (zoomOut) zoomOut.disabled = zoom <= MIN_ZOOM + 0.0001;
        if (zoomIn) zoomIn.disabled = zoom >= MAX_ZOOM - 0.0001;
    }
    function centerAt(scale) {
        zoom = clamp(scale, MIN_ZOOM, MAX_ZOOM);
        panX = (viewport.clientWidth - stage.offsetWidth * zoom) / 2;
        panY = (viewport.clientHeight - stage.offsetHeight * zoom) / 2;
        render();
    }
    function fit() {
        const roomX = Math.max(1, viewport.clientWidth - 48);
        const roomY = Math.max(1, viewport.clientHeight - 44);
        centerAt(Math.min(1, roomX / Math.max(1, stage.offsetWidth), roomY / Math.max(1, stage.offsetHeight)));
        autoFit = true;
    }
    function reset() { centerAt(1); autoFit = false; }
    function zoomAt(scale, clientX, clientY) {
        const nextZoom = clamp(scale, MIN_ZOOM, MAX_ZOOM);
        const rect = viewport.getBoundingClientRect();
        const px = clientX - rect.left;
        const py = clientY - rect.top;
        const worldX = (px - panX) / zoom;
        const worldY = (py - panY) / zoom;
        zoom = nextZoom;
        panX = px - worldX * zoom;
        panY = py - worldY * zoom;
        autoFit = false;
        render();
    }
    function zoomCentered(factor) {
        const rect = viewport.getBoundingClientRect();
        zoomAt(zoom * factor, rect.left + rect.width / 2, rect.top + rect.height / 2);
    }
    function focusNode(node) {
        if (!node) return;
        // DOM rectangles are already scaled. Convert back into canvas coordinates.
        const nodeRect = node.getBoundingClientRect();
        const stageRect = stage.getBoundingClientRect();
        const worldX = (nodeRect.left - stageRect.left + nodeRect.width / 2) / zoom;
        const worldY = (nodeRect.top - stageRect.top + nodeRect.height / 2) / zoom;
        zoom = Math.max(zoom, .80);
        panX = viewport.clientWidth / 2 - worldX * zoom;
        panY = viewport.clientHeight / 2 - worldY * zoom;
        autoFit = false;
        render();
    }

    [ [zoomIn, 1.2], [zoomOut, 1 / 1.2] ].forEach(function (entry) {
        if (entry[0]) entry[0].addEventListener('click', function () { zoomCentered(entry[1]); });
    });
    if (fitButton) fitButton.addEventListener('click', fit);
    if (resetButton) resetButton.addEventListener('click', reset);

    viewport.addEventListener('wheel', function (event) {
        // Keep scrolling inside an expanded faculty roster working normally.
        if (event.target.closest('.org-faculty-list') && !event.ctrlKey) return;
        event.preventDefault();
        zoomAt(zoom * (event.deltaY < 0 ? 1.12 : 1 / 1.12), event.clientX, event.clientY);
    }, { passive: false });

    function pinchGeometry() {
        const points = Array.from(pointers.values());
        if (points.length < 2) return null;
        return {
            x: (points[0].x + points[1].x) / 2,
            y: (points[0].y + points[1].y) / 2,
            distance: Math.hypot(points[0].x - points[1].x, points[0].y - points[1].y)
        };
    }
    function beginPinch() {
        const info = pinchGeometry();
        if (!info) return;
        const rect = viewport.getBoundingClientRect();
        pinchStart = {
            distance: Math.max(1, info.distance),
            zoom: zoom,
            worldX: (info.x - rect.left - panX) / zoom,
            worldY: (info.y - rect.top - panY) / zoom
        };
    }
    viewport.addEventListener('pointerdown', function (event) {
        if (event.button !== 0 || event.target.closest('a, button, input, textarea, select, summary')) return;
        pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        viewport.setPointerCapture(event.pointerId);
        if (pointers.size === 2) beginPinch();
    });
    viewport.addEventListener('pointermove', function (event) {
        if (!pointers.has(event.pointerId)) return;
        const before = pointers.get(event.pointerId);
        pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (pointers.size >= 2) {
            if (!pinchStart) beginPinch();
            const info = pinchGeometry();
            if (!info || !pinchStart) return;
            const rect = viewport.getBoundingClientRect();
            zoom = clamp(pinchStart.zoom * info.distance / pinchStart.distance, MIN_ZOOM, MAX_ZOOM);
            panX = info.x - rect.left - pinchStart.worldX * zoom;
            panY = info.y - rect.top - pinchStart.worldY * zoom;
        } else {
            panX += event.clientX - before.x;
            panY += event.clientY - before.y;
        }
        autoFit = false;
        viewport.classList.add('is-dragging');
        render();
        event.preventDefault();
    });
    function finishPointer(event) {
        pointers.delete(event.pointerId);
        if (viewport.hasPointerCapture(event.pointerId)) viewport.releasePointerCapture(event.pointerId);
        if (pointers.size < 2) pinchStart = null;
        if (pointers.size === 0) viewport.classList.remove('is-dragging');
    }
    viewport.addEventListener('pointerup', finishPointer);
    viewport.addEventListener('pointercancel', finishPointer);
    viewport.addEventListener('lostpointercapture', function (event) {
        pointers.delete(event.pointerId);
        if (pointers.size === 0) { pinchStart = null; viewport.classList.remove('is-dragging'); }
    });

    viewport.addEventListener('keydown', function (event) {
        if (event.target !== viewport) return;
        const delta = event.shiftKey ? 85 : 35;
        if (event.key === 'ArrowLeft') panX += delta;
        else if (event.key === 'ArrowRight') panX -= delta;
        else if (event.key === 'ArrowUp') panY += delta;
        else if (event.key === 'ArrowDown') panY -= delta;
        else if (event.key === '+' || event.key === '=') { event.preventDefault(); zoomCentered(1.2); return; }
        else if (event.key === '-') { event.preventDefault(); zoomCentered(1 / 1.2); return; }
        else if (event.key.toLowerCase() === 'f') { event.preventDefault(); fit(); return; }
        else if (event.key === '0') { event.preventDefault(); reset(); return; }
        else return;
        autoFit = false;
        render();
        event.preventDefault();
    });

    function updateToggleLabel() {
        if (!toggle) return;
        const visible = details.filter(function (detail) { return !detail.closest('[data-org-department]').hidden; });
        toggle.textContent = visible.length > 0 && visible.every(function (detail) { return detail.open; })
            ? 'Collapse all' : 'Expand all';
        toggle.disabled = visible.length === 0;
    }
    function updateConnector() {
        const visible = branches.filter(function (branch) { return !branch.hidden; });
        branches.forEach(function (branch) { branch.removeAttribute('data-org-last-visible'); });
        if (visible.length) visible[visible.length - 1].setAttribute('data-org-last-visible', '');
    }
    function applySearch() {
        if (!search) return;
        const query = search.value.trim().toLocaleLowerCase();
        const leadershipMatch = query && leaders.some(function (leader) {
            return leader.textContent.toLocaleLowerCase().includes(query);
        });
        let shownDepartments = 0;
        let shownFaculty = 0;
        let firstMatch = null;
        leaders.forEach(function (leader) {
            leader.classList.toggle('org-search-match', !!query && leader.textContent.toLocaleLowerCase().includes(query));
            if (!firstMatch && leader.classList.contains('org-search-match')) firstMatch = leader;
        });
        branches.forEach(function (branch) {
            const heading = branch.querySelector('.org-branch-heading');
            const head = branch.querySelector('.org-head-node');
            const headingMatch = !!query && [heading, head].some(function (node) {
                return node && node.textContent.toLocaleLowerCase().includes(query);
            });
            let matchingFaculty = 0;
            let matchMember = null;
            branch.querySelectorAll('[data-org-faculty]').forEach(function (member) {
                const memberMatch = !query || leadershipMatch || headingMatch || member.textContent.toLocaleLowerCase().includes(query);
                member.hidden = !memberMatch;
                member.classList.toggle('org-search-match', !!query && memberMatch && !headingMatch && !leadershipMatch);
                if (memberMatch) {
                    matchingFaculty++;
                    if (!matchMember) matchMember = member;
                }
            });
            branch.hidden = !!query && !leadershipMatch && !headingMatch && matchingFaculty === 0;
            branch.classList.toggle('org-search-match', !!query && headingMatch);
            const counter = branch.querySelector('.org-faculty-count');
            if (counter) counter.textContent = String(matchingFaculty);
            if (!branch.hidden) {
                shownDepartments++;
                shownFaculty += matchingFaculty;
                if (query && matchingFaculty) branch.querySelector('details').open = true;
                if (!firstMatch && query) firstMatch = (!headingMatch && matchMember) ? matchMember : branch;
            }
        });
        if (results) results.textContent = query
            ? shownDepartments + ' matching ' + (shownDepartments === 1 ? 'department' : 'departments') + ' · ' + shownFaculty + ' faculty members shown'
            : branches.length + ' ' + (branches.length === 1 ? 'department' : 'departments') + ' · ' + totalFaculty + ' active ' + (totalFaculty === 1 ? 'faculty member' : 'faculty members');
        if (emptyMessage) emptyMessage.hidden = shownDepartments > 0 || !!leadershipMatch || !query;
        updateConnector();
        updateToggleLabel();
        requestAnimationFrame(function () {
            if (!query) { fit(); return; }
            if (firstMatch) {
                const list = firstMatch.closest('.org-faculty-list');
                if (list) {
                    const r = firstMatch.getBoundingClientRect(), lr = list.getBoundingClientRect();
                    list.scrollTop += (r.top - lr.top) / zoom - list.clientHeight / 3;
                }
                focusNode(firstMatch);
            }
        });
    }
    if (search) search.addEventListener('input', applySearch);
    if (toggle) toggle.addEventListener('click', function () {
        const visible = details.filter(function (detail) { return !detail.closest('[data-org-department]').hidden; });
        const expand = visible.some(function (detail) { return !detail.open; });
        visible.forEach(function (detail) { detail.open = expand; });
        updateToggleLabel();
        requestAnimationFrame(function () { if (autoFit) fit(); });
    });
    details.forEach(function (detail) {
        detail.addEventListener('toggle', function () {
            updateToggleLabel();
            if (autoFit) requestAnimationFrame(fit);
        });
    });
    updateConnector();
    updateToggleLabel();
    fit();
    window.addEventListener('resize', function () { if (autoFit) fit(); });
});

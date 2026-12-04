/* Local, dependency-free SVG chart. No external scripts or inline code. */
(function () {
    'use strict';
    const filter = document.getElementById('analytics-filter-form');
    const period = document.getElementById('period');
    if (filter && period) {
        function showDates() {
            filter.classList.toggle('analytics-show-custom', period.value === 'custom');
        }
        period.addEventListener('change', showDates);
        showDates();
    }
    const printButton = document.getElementById('analytics-print');
    if (printButton) printButton.addEventListener('click', () => window.print());

    const chart = document.getElementById('analytics-trend-chart');
    if (!chart) return;
    let rows;
    try { rows = JSON.parse(chart.dataset.series || '[]'); } catch (error) { rows = []; }
    if (!Array.isArray(rows) || rows.length === 0) return;

    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace, 'svg');
    const width = 850;
    const height = 230;
    const left = 37;
    const right = 12;
    const top = 14;
    const bottom = 38;
    const plotWidth = width - left - right;
    const plotHeight = height - top - bottom;
    svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
    svg.setAttribute('preserveAspectRatio', 'none');
    svg.setAttribute('aria-hidden', 'true');
    const add = function (tag, attributes, parent = svg) {
        const node = document.createElementNS(namespace, tag);
        Object.entries(attributes).forEach(([key, value]) => node.setAttribute(key, String(value)));
        parent.appendChild(node);
        return node;
    };
    const maximum = Math.max(1, ...rows.flatMap(row => [Number(row.received) || 0, Number(row.registered) || 0]));
    const axisMaximum = Math.ceil(maximum / 4) * 4 || 4;
    for (let tick = 0; tick <= 4; tick++) {
        const y = top + plotHeight - (tick / 4) * plotHeight;
        add('line', {x1:left, y1:y, x2:width-right, y2:y, class:'analytics-axis-line'});
        const label = add('text', {x:left-8, y:y+4, 'text-anchor':'end'});
        label.textContent = String((axisMaximum * tick) / 4);
    }
    const step = plotWidth / rows.length;
    const groupWidth = Math.min(42, step * .76);
    const barWidth = Math.max(1, groupWidth / 2 - 1.4);
    const labelEvery = Math.max(1, Math.ceil(rows.length / 12));
    rows.forEach((row, index) => {
        const mid = left + (index + .5) * step;
        [['received', 'analytics-bar-received', -1], ['registered', 'analytics-bar-registered', 0]].forEach(([field, className, shift]) => {
            const value = Math.max(0, Number(row[field]) || 0);
            const barHeight = value / axisMaximum * plotHeight;
            const bar = add('rect', {
                x:mid + shift * (barWidth + 1.4), y:top + plotHeight - barHeight,
                width:barWidth, height:barHeight, class:className, rx:1.5
            });
            const title = add('title', {}, bar);
            title.textContent = `${row.label}: ${field === 'received' ? 'Received' : 'Registered'} ${value}`;
        });
        if (index % labelEvery === 0 || index === rows.length - 1) {
            const label = add('text', {x:mid, y:height-15, 'text-anchor':'middle'});
            label.textContent = String(row.label || '');
        }
    });
    chart.replaceChildren(svg);
})();

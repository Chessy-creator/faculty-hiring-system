(function () {
    const rows = Array.from(document.querySelectorAll('[data-demo-criterion]'));
    const count = document.getElementById('m5-demo-score-count');
    const progress = document.getElementById('m5-demo-score-progress');
    const fill = document.getElementById('m5-demo-score-fill');
    if (!rows.length || !count || !progress || !fill) return;
    function updateProgress() {
        const rated = rows.filter(row => row.querySelector('input[type="radio"]:checked')).length;
        count.textContent = rated + ' / ' + rows.length + ' rated';
        progress.setAttribute('aria-valuenow', String(rated));
        for (let i = 0; i <= 100; i++) fill.classList.remove('ex-width-' + i);
        fill.classList.add('ex-width-' + Math.max(0, Math.min(100, Math.round(rated / rows.length * 100))));
    }
    rows.forEach(row => row.addEventListener('change', updateProgress));
    updateProgress();
})();

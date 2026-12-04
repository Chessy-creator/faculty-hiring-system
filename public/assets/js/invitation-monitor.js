document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.inv-monitor').forEach(monitor => {
    const filter = monitor.querySelector('[data-inv-filter]');
    const search = monitor.querySelector('[data-inv-search]');
    const items = Array.from(monitor.querySelectorAll('[data-inv-item]'));
    const empty = monitor.querySelector('[data-inv-empty]');
    const apply = () => {
      const type = filter?.value || 'all';
      const query = (search?.value || '').trim().toLowerCase();
      let shown = 0;
      items.forEach(item => {
        const match = (type === 'all' || item.dataset.invStatus === type) && (!query || (item.dataset.invKey || '').includes(query));
        item.hidden = !match;
        if (match) shown++;
      });
      if (empty) empty.hidden = shown !== 0;
    };
    filter?.addEventListener('change', apply);
    search?.addEventListener('input', apply);
    apply();
  });
});

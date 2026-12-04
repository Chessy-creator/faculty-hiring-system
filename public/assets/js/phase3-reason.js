document.querySelectorAll('[data-phase3-reason]').forEach(field => {
  const select = field.form?.elements.namedItem(field.dataset.phase3Reason);
  if (!select) return;
  const sync = () => { field.required = select.value === field.dataset.phase3Reject; };
  select.addEventListener('change', sync); sync();
});

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-confirm-send]').forEach(f => f.addEventListener('submit', e => {
    if (!confirm('Authorize this specific outgoing email through Outlook?')) e.preventDefault();
  }));
  document.querySelectorAll('[data-confirm-archive]').forEach(b => b.addEventListener('click', e => {
    if (!confirm('Archive this template?')) e.preventDefault();
  }));
  const a = document.getElementById('comm-applicant');
  const i = document.getElementById('comm-intake');
  if (a && i) {
    a.addEventListener('change', () => { if (a.value !== '0') i.value = '0'; });
    i.addEventListener('change', () => { if (i.value !== '0') a.value = '0'; });
  }
  // Date and venue belong only to recruitment invitations, never outcome notices.
  const template = document.getElementById('comm-template');
  const scheduleCard = document.getElementById('comm-recruitment-schedule');
  const requirementsField = document.getElementById('comm-requirements-field');
  if (template && scheduleCard) {
    const date = scheduleCard.querySelector('[name="proposed_exam_at"]');
    const venue = scheduleCard.querySelector('[name="proposed_venue"]');
    const updateScheduleFields = () => {
      const selected = template.options[template.selectedIndex];
      const invitation = selected?.dataset.recruitmentInvitation === '1';
      scheduleCard.hidden = !invitation;
      if (requirementsField) {
        const supportsRequirements = invitation || selected?.value === '0' || selected?.dataset.requirements === '1';
        requirementsField.hidden = !supportsRequirements;
        const req = requirementsField.querySelector('[name="requirements"]');
        if (req) req.disabled = !supportsRequirements;
      }
      if (date) { date.required = invitation; date.disabled = !invitation; }
      if (venue) { venue.required = invitation; venue.disabled = !invitation; }
    };
    template.addEventListener('change', updateScheduleFields);
    updateScheduleFields();
  }
  // Search the current history filter without another navigation step.
  const historySearch = document.getElementById('comm-history-search');
  if (historySearch) {
    const rows = Array.from(document.querySelectorAll('[data-comm-history-item]'));
    const empty = document.getElementById('comm-search-empty');
    const update = () => {
      const term = historySearch.value.trim().toLocaleLowerCase();
      let visible = 0;
      rows.forEach(row => {
        const match = !term || row.textContent.toLocaleLowerCase().includes(term);
        row.hidden = !match;
        if (match) visible++;
      });
      if (empty) empty.hidden = visible > 0;
    };
    historySearch.addEventListener('input', update);
  }
  const form = document.getElementById('comm-compose');
  if (form) {
    let dirty = false;
    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('change', () => { dirty = true; });
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  }
});

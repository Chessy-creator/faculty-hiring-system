/* Review navigation matches Applicant Intake; all existing forms/actions stay server-side. */
(() => {
  'use strict';
  const nav = document.querySelector('[data-web-review-nav]');
  if (!nav) return;
  const tabs = [...nav.querySelectorAll('[data-web-tab]')];
  const panels = [...document.querySelectorAll('[data-web-panel]')];
  const keys = tabs.map(tab => tab.dataset.webTab);
  function show(key, focusTab = false) {
    if (!keys.includes(key)) key = 'overview';
    tabs.forEach(tab => {
      const selected = tab.dataset.webTab === key;
      tab.setAttribute('aria-selected', String(selected));
      tab.tabIndex = selected ? 0 : -1;
      if (selected && focusTab) tab.focus();
    });
    panels.forEach(panel => { panel.hidden = panel.dataset.webPanel !== key; });
    const url = new URL(window.location.href);
    url.searchParams.set('section', key);
    window.history.replaceState(null, '', url.pathname + url.search + url.hash);
  }
  nav.addEventListener('click', event => {
    const tab = event.target.closest('[data-web-tab]');
    if (!tab || !nav.contains(tab) || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    show(tab.dataset.webTab);
  });
  nav.addEventListener('keydown', event => {
    const tab = event.target.closest('[data-web-tab]');
    if (!tab) return;
    const i = tabs.indexOf(tab);
    let next = null;
    if (event.key === 'ArrowRight') next = tabs[(i + 1) % tabs.length];
    else if (event.key === 'ArrowLeft') next = tabs[(i + tabs.length - 1) % tabs.length];
    else if (event.key === 'Home') next = tabs[0];
    else if (event.key === 'End') next = tabs[tabs.length - 1];
    if (next) { event.preventDefault(); show(next.dataset.webTab, true); }
  });
  document.querySelectorAll('[data-web-next]').forEach(link => {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      show(link.dataset.webNext);
      nav.scrollIntoView({block: 'start', behavior: 'auto'});
    });
  });
  show(new URLSearchParams(window.location.search).get('section') || 'overview');
})();

/* Prevent double submissions and make mutually exclusive screening actions obvious. */
(() => {
  'use strict';
  const container = document.querySelector('[data-web-decisions]');
  if (!container) return;
  const cards = [...container.querySelectorAll('.web-hr-decision')];
  cards.forEach(card => {
    const fields = card.querySelectorAll('input:not([type=hidden]), textarea');
    fields.forEach(field => field.addEventListener('input', () => {
      const selected = [...fields].some(input => {
        const value = input.value.trim();
        return value && (input.name !== 'proposed_venue' || value !== 'HR Room');
      });
      cards.forEach(other => {
        if (other === card) return;
        other.classList.toggle('is-inactive', selected);
        other.querySelectorAll('button, input:not([type=hidden]), textarea, select').forEach(control => { control.disabled = selected; });
      });
      if (!selected && !cards.some(other => other !== card && other.classList.contains('is-inactive'))) {
        cards.forEach(other => other.classList.remove('is-inactive'));
      }
    }));
    card.querySelectorAll('form').forEach(form => form.addEventListener('submit', event => {
      const button = event.submitter;
      if (!button) return;
      const label = (button.textContent || '').trim();
      if (!window.confirm(label + ' for this applicant? This action will update screening records and may send an Outlook email.')) {
        event.preventDefault(); return;
      }
      if (form.dataset.webSubmitting === '1') { event.preventDefault(); return; }
      form.dataset.webSubmitting = '1';
    }));
  });
})();

/* Read-only source-document workspace: share Intake's presentation without changing evidence. */
(() => {
  'use strict';
  const workspace = document.querySelector('[data-web-evidence]');
  if (!workspace) return;
  const select = workspace.querySelector('[data-web-evidence-select]');
  const preview = workspace.querySelector('[data-web-evidence-frame]');
  const message = workspace.querySelector('[data-web-evidence-message]');
  const openLink = workspace.querySelector('[data-web-evidence-open]');
  const filename = workspace.querySelector('[data-web-evidence-filename]');
  const count = workspace.querySelector('[data-web-evidence-count]');
  const empty = workspace.querySelector('[data-web-evidence-empty]');
  const cards = [...workspace.querySelectorAll('[data-web-qualification-file]')];
  if (!select || !preview || !openLink) return;
  const originalHref = openLink.getAttribute('href');
  const sourceUrl = originalHref && originalHref !== '#' ? new URL(originalHref, window.location.href) : null;

  function update() {
    const option = select.selectedOptions[0];
    const value = option?.value || '';
    const knownFile = /^\d+$/.test(value) && sourceUrl;
    let shown = 0;
    cards.forEach(card => {
      const visible = (card.dataset.webQualificationFile || 'other') === value;
      card.hidden = !visible;
      if (visible) shown++;
    });
    if (count) count.textContent = `${shown} qualification${shown === 1 ? '' : 's'} linked to the selected source`;
    if (empty) empty.hidden = shown !== 0;
    if (filename) filename.textContent = knownFile ? option.textContent.trim() : 'No source PDF selected';
    if (!knownFile) {
      openLink.hidden = true;
      openLink.removeAttribute('href');
      preview.hidden = true;
      preview.removeAttribute('src');
      if (message) { message.hidden = false; message.textContent = value === 'other' ? 'No stored source document is linked to these qualifications.' : 'Select a document to review its evidence.'; }
      return;
    }
    const url = new URL(sourceUrl.href);
    url.searchParams.set('file', value);
    url.searchParams.set('mode', 'view');
    openLink.href = url.href;
    openLink.hidden = false;
    if (option.dataset.webPdf === '1') {
      url.searchParams.set('mode', 'embed');
      if (preview.getAttribute('src') !== url.href) preview.src = url.href;
      preview.hidden = false;
      if (message) message.hidden = true;
    } else {
      preview.hidden = true;
      preview.removeAttribute('src');
      if (message) { message.hidden = false; message.textContent = 'Inline preview is available for PDF documents. Use Open original for other file types.'; }
    }
  }
  select.addEventListener('change', update);
  update();
})();

/* Intake-style expandable document rows; no uploads or verification changes here. */
(() => {
  'use strict';
  document.querySelectorAll('[data-web-document-toggle]').forEach(button => {
    const details = document.getElementById(button.getAttribute('aria-controls') || '');
    if (!details) return;
    button.addEventListener('click', () => {
      const expanded = button.getAttribute('aria-expanded') === 'true';
      button.setAttribute('aria-expanded', String(!expanded));
      details.hidden = expanded;
      button.closest('[data-web-document-row]')?.classList.toggle('intake-document-summary-row--expanded', !expanded);
    });
  });
})();

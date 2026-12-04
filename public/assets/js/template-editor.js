(() => {
  'use strict';
  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-tpl-confirm]').forEach(button => {
      button.addEventListener('click', event => { if (!window.confirm(button.dataset.tplConfirm)) event.preventDefault(); });
    });
    const form = document.getElementById('tpl-editor-form');
    if (!form) return;
    const catalog = JSON.parse(form.dataset.templateCatalog), fields = JSON.parse(form.dataset.templateFields);
    const assignment = document.getElementById('tpl-assignment'), subject = document.getElementById('tpl-subject'), body = document.getElementById('tpl-body');
    const tokens = document.getElementById('tpl-tokens'), note = document.getElementById('tpl-assignment-note'), required = document.getElementById('tpl-required-note');
    const preview = document.getElementById('tpl-preview'), previewButton = document.getElementById('tpl-preview-toggle'), validation = document.getElementById('tpl-validation');
    let target = body;
    const targetButtons = [...form.querySelectorAll('[data-tpl-target]')];
    function setTarget(el) { target = el; targetButtons.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.tplTarget === el.name))); }
    [subject, body].forEach(el => el.addEventListener('focus', () => setTarget(el)));
    targetButtons.forEach(b => b.addEventListener('click', () => { setTarget(b.dataset.tplTarget === 'subject' ? subject : body); target.focus(); }));
    const info = () => catalog[assignment.value] || catalog.custom;
    const findProblems = () => {
      const text = subject.value + '\n' + body.value, meta = info(), problems = [];
      const found = [...text.matchAll(/\{\{([a-z_]+)\}\}/g)].map(m => m[1]);
      const unknown = [...new Set(found.filter(key => !meta.fields.includes(key)))];
      if (unknown.length) problems.push('Remove unsupported information: ' + unknown.map(k => fields[k]?.label || k).join(', ') + '.');
      if (/\{\{|\}\}/.test(text.replace(/\{\{[a-z_]+\}\}/g, ''))) problems.push('A placeholder is malformed. Use the insertion buttons.');
      const absent = meta.required.filter(key => !body.value.includes('{{' + key + '}}'));
      if (absent.length) problems.push('Insert in the message: ' + absent.map(k => fields[k].label).join(', ') + '.');
      return problems;
    };
    function updatePreview(showProblems = false) {
      const replace = value => value.replace(/\{\{([a-z_]+)\}\}/g, (_, key) => fields[key] && info().fields.includes(key) ? fields[key].sample : '[Unsupported: ' + key + ']');
      document.getElementById('tpl-preview-subject').textContent = replace(subject.value) || '(No subject)';
      document.getElementById('tpl-preview-body').textContent = replace(body.value) || '(No message)';
      if (showProblems || !validation.hidden) { const problems = findProblems(); validation.textContent = problems.join(' '); validation.hidden = !problems.length; }
    }
    function updateFields() {
      const meta = info(); tokens.replaceChildren();
      note.textContent = assignment.value === 'custom' ? 'Available for manual correspondence only. Not triggered automatically.' : 'Used automatically for ' + meta.label.toLowerCase() + '. Activating a replacement deactivates the previous active template for this action.';
      required.textContent = meta.required.length ? 'Required in the message: ' + meta.required.map(k => fields[k].label).join(', ') + '. Other fields are optional and must have a value when sending.' : 'All information fields are optional; inserted fields must have a value when sending.';
      for (const key of meta.fields) {
        const button = document.createElement('button'); button.type = 'button'; button.className = 'tpl-token-button'; button.textContent = '+ ' + fields[key].label + (meta.required.includes(key) ? ' *' : '');
        button.title = 'Insert ' + fields[key].label;
        button.addEventListener('mousedown', event => event.preventDefault());
        button.addEventListener('click', () => {
          const start = target.selectionStart ?? target.value.length, end = target.selectionEnd ?? start;
          target.setRangeText('{{' + key + '}}', start, end, 'end'); target.focus(); target.dispatchEvent(new Event('input', {bubbles:true}));
        }); tokens.append(button);
      }
      updatePreview();
    }
    assignment.addEventListener('change', () => { updateFields(); updatePreview(true); });
    [subject, body].forEach(el => el.addEventListener('input', () => updatePreview()));
    previewButton.addEventListener('click', () => { preview.hidden = !preview.hidden; previewButton.textContent = preview.hidden ? 'Preview Email' : 'Hide Preview'; previewButton.setAttribute('aria-expanded', String(!preview.hidden)); updatePreview(!preview.hidden); });
    form.addEventListener('submit', event => { const problems = findProblems(); if (problems.length) { event.preventDefault(); updatePreview(true); validation.scrollIntoView({block:'nearest'}); } });
    updateFields();
  });
})();

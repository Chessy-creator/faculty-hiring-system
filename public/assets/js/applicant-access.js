/* Account-free application: optional browser PDF text-first extraction and
 * controlled, sequential failed-document retries. No applicant document is requested
 * from a public server endpoint. The original upload is always retained. */
(() => {
  const status = document.querySelector('#web-app-ai-status');
  const uploadStatus = document.querySelector('#web-app-upload-status');
  const reviewForm = document.querySelector('#web-app-review-form');
  // Advisory duplicate check at the initial details stage, before files are
  // processed. Never display other applicants' names, email or record IDs.
  const registrationForm = document.querySelector('[data-upload-form]');
  let eligibilityBlocked = false;
  const duplicateWarning = registrationForm?.querySelector('[data-public-duplicate-warning]');
  if (registrationForm && duplicateWarning) {
    const watch = ['first_name', 'last_name', 'email', 'phone', 'position_id'];
    let lastSignature = '';
    let requestNumber = 0;
    let checkTimer;
    const check = async () => {
      const form = new FormData(registrationForm);
      const first = String(form.get('first_name') || '').trim();
      const last = String(form.get('last_name') || '').trim();
      const email = String(form.get('email') || '').trim();
      const position = String(form.get('position_id') || '');
      const signature = [first, last, email.toLowerCase(), String(form.get('phone') || ''), position].join('|');
      if (!first || !last || !position || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || ['first_name','last_name','email','phone'].some(name => {const c=registrationForm.elements[name]; return c && c.value && !c.validity.valid;})) {
        duplicateWarning.hidden = true; eligibilityBlocked = false;
        lastSignature = '';
        return;
      }
      if (signature === lastSignature) return;
      lastSignature = signature;
      const number = ++requestNumber;
      const body = new FormData();
      watch.forEach(name => body.set(name, String(form.get(name) || '')));
      body.set('_csrf_token', String(form.get('_csrf_token') || ''));
      body.set('action', 'duplicate_check');
      try {
        const response = await fetch(registrationForm.action || window.location.href, {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', body,
          headers: {'Accept': 'application/json'}
        });
        if (!response.ok) throw new Error('Check unavailable');
        const result = await response.json();
        if (number === requestNumber) { eligibilityBlocked = Boolean(result.possible_duplicate); duplicateWarning.hidden = !eligibilityBlocked; }
      } catch (_) {
        // A network/rate-limit failure must not block a legitimate application.
        if (number === requestNumber) { duplicateWarning.hidden = true; eligibilityBlocked = false; lastSignature = ''; }
      }
    };
    watch.forEach(name => registrationForm.elements[name]?.addEventListener('input', () => {
      clearTimeout(checkTimer);
      requestNumber++; // Invalidate an earlier response as soon as identity changes.
      duplicateWarning.hidden = true; eligibilityBlocked = false; lastSignature = '';
      checkTimer = setTimeout(check, 550);
    }));
    registrationForm.elements.position_id?.addEventListener('change', () => {
      clearTimeout(checkTimer); checkTimer = setTimeout(check, 100);
    });
    if (watch.every(name => registrationForm.elements[name])) check();
  }
  const reviewShell = document.querySelector('[data-review-shell]');
  let reviewDirty = false;
  if (reviewForm) reviewForm.addEventListener('input', () => { reviewDirty = true; });
  // Keep the unusual-name warning current as the applicant corrects AI results.
  // This is a user prompt only; the server enforces acknowledgement on submission.
  const nameWarning = reviewForm?.querySelector('[data-name-review-warning]');
  if (nameWarning) {
    const confirm = nameWarning.querySelector('[data-name-review-confirm]');
    const message = nameWarning.querySelector('[data-name-review-message]');
    const names = ['first_name', 'middle_name', 'last_name'];
    const tokens = value => String(value || '').toLocaleLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean);
    const warning = () => {
      const values = names.map(key => String(reviewForm.elements.namedItem(key)?.value || '').trim());
      if (values.some(v => /(?:^|[^\p{L}])(?:instructor|lecturer|professor|faculty|position|department)(?:$|[^\p{L}])/iu.test(v)))
        return 'A name field appears to include a job title or position. Keep position details in the separate faculty-position field.';
      const words = values.map(tokens);
      if (words.some(parts => parts.some((word, index) => index > 0 && word === parts[index - 1])))
        return 'A word is repeated in the applicant name. Check the first, middle and last names.';
      for (const [a, b] of [[0, 1], [1, 2], [0, 2]]) {
        if (a === 0 && b === 2 && words[1].length) continue;
        if (words[a].length && words[b].length && words[a].at(-1) === words[b][0])
          return 'A word is repeated across the applicant name fields. Check whether the first, middle and last names overlap.';
      }
      return '';
    };
    const refresh = () => {
      const issue = warning();
      nameWarning.hidden = !issue;
      if (message) message.textContent = issue;
      if (confirm) {confirm.required = !!issue; if (!issue) confirm.checked = false; window.FHSFormValidation.refresh(confirm);}
    };
    names.forEach(key => reviewForm.elements.namedItem(key)?.addEventListener('input', () => {
      if (confirm) confirm.checked = false;
      refresh();
    }));
    refresh();
  }

  // Reuse Intake's blocking dialog behavior without changing any API request.
  // The overlay is a sibling of the page, so only the underlying interface
  // becomes inert. If a request fails, always restore applicant interaction.
  const analysisOverlay = document.querySelector('#web-app-analysis-overlay');
  const analysisTitle = document.querySelector('#web-app-analysis-title');
  const analysisDescription = document.querySelector('#web-app-analysis-description');
  const analysisMessage = document.querySelector('#web-app-analysis-message');
  const analysisStop = document.querySelector('[data-web-analysis-stop]');
  let previousFocus = null;
  let previousInert = [];
  let overlayActive = false;

  function updateAnalysisOverlay(message) {
    if (analysisMessage && typeof message === 'string') analysisMessage.textContent = message;
  }
  function showAnalysisOverlay(mode, message) {
    if (!analysisOverlay) return;
    const details = {
      upload: ['Preparing your documents', 'Your uploaded files are being prepared securely before AI analysis.'],
      automatic: ['Preparing applicant review', 'Gemini is extracting information and qualifications from your uploaded documents.'],
      retry: ['Retrying failed documents', 'Only failed analyses are being retried; completed results will be preserved.']
    }[mode] || ['Processing documents', 'Your application documents are being processed.'];
    if (analysisTitle) analysisTitle.textContent = details[0];
    if (analysisDescription) analysisDescription.textContent = details[1];
    updateAnalysisOverlay(message || 'Starting document analysis…');
    if (analysisStop) { analysisStop.hidden = mode !== 'retry'; analysisStop.disabled = false; }
    if (!overlayActive) {
      previousFocus = document.activeElement;
      previousInert = [document.querySelector('.web-app-header'), document.querySelector('.web-app-shell')]
        .filter(Boolean).map(element => [element, element.inert]);
      previousInert.forEach(([element]) => { element.inert = true; });
      document.body.classList.add('web-app-analysis-running');
      overlayActive = true;
    }
    analysisOverlay.hidden = false;
    analysisOverlay.focus({preventScroll: true});
  }
  function hideAnalysisOverlay() {
    if (!analysisOverlay || !overlayActive) return;
    analysisOverlay.hidden = true;
    document.body.classList.remove('web-app-analysis-running');
    previousInert.forEach(([element, wasInert]) => { element.inert = wasInert; });
    previousInert = [];
    overlayActive = false;
    if (analysisStop) analysisStop.hidden = true;
    if (previousFocus && previousFocus.isConnected && typeof previousFocus.focus === 'function')
      previousFocus.focus({preventScroll: true});
    previousFocus = null;
  }
  // The original in-page status remains the fallback and source of truth.
  if (status && analysisMessage) {
    new MutationObserver(() => {
      if (overlayActive) updateAnalysisOverlay(status.textContent || 'Processing document…');
    }).observe(status, {childList:true, characterData:true, subtree:true});
  }

  let activateReviewSection = null;
  if (reviewShell) {
    const storageKey = 'fhsApplicantReviewSection';
    const sections = Array.from(reviewShell.querySelectorAll('[data-review-section]'));
    const navButtons = Array.from(reviewShell.querySelectorAll('[data-review-nav-target]'));
    const sectionMap = new Map(sections.map(section => [section.dataset.reviewSection, section]));
    activateReviewSection = (slug, scroll = false) => {
      const target = sectionMap.get(slug) || sections[0];
      if (!target) return;
      sections.forEach(section => {
        const active = section === target;
        section.hidden = !active;
        section.classList.toggle('is-active', active);
      });
      navButtons.forEach(button => {
        const active = button.dataset.reviewNavTarget === target.dataset.reviewSection;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-selected', active ? 'true' : 'false');
        button.tabIndex = active ? 0 : -1;
      });
      if (target.id) {
        if (history.replaceState) history.replaceState(null, '', '#' + target.id);
        try { sessionStorage.setItem(storageKey, target.dataset.reviewSection || ''); } catch (_) {}
      }
      if (scroll) reviewShell.scrollIntoView({behavior:'smooth', block:'start'});
    };
    // Validate only the current section when moving forward. Applicants can
    // still revisit tabs freely, but cannot continue past missing required fields.
    const validateCurrentSection = section => {
      // Documents and manual qualifications have their own optional action forms.
      // A required replacement file is only required when clicking Replace;
      // it must never block navigation to the next review section.
      // Only validate profile/qualification fields owned by the main review form.
      if (!section || !reviewForm || !reviewForm.contains(section)) return true;
      return window.FHSFormValidation.show(window.FHSFormValidation.validate(section));
    };
    navButtons.forEach(button => button.addEventListener('click', () => activateReviewSection(button.dataset.reviewNavTarget, true)));
    reviewShell.querySelectorAll('[data-review-next],[data-review-prev]').forEach(button => {
      button.addEventListener('click', () => {
        if (button.dataset.reviewNext && !validateCurrentSection(button.closest('[data-review-section]'))) return;
        activateReviewSection(button.dataset.reviewNext || button.dataset.reviewPrev, true);
      });
    });
    let initialSection = '';
    if (location.hash.startsWith('#review-')) initialSection = location.hash.replace('#review-', '');
    if (!sectionMap.has(initialSection)) {
      try { initialSection = sessionStorage.getItem(storageKey) || ''; } catch (_) {}
    }
    activateReviewSection(sectionMap.has(initialSection) ? initialSection : 'documents');
  }
  const docPdf = file => file && (/\.pdf$/i.test(file.name || '') || file.type === 'application/pdf');
  const workerUrl = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

  // PHP errors, expired sessions and web-server timeouts may return HTML rather
  // than JSON. Report an actionable error instead of an unhelpful parse failure.
  async function readAnalysisResponse(response) {
    const raw = await response.text();
    let data;
    try { data = JSON.parse(raw); }
    catch (_) {
      if (response.status === 403) throw new Error('Your application session or security token expired. Reload the page before retrying.');
      throw new Error('The extraction request returned HTTP ' + response.status + ' instead of a valid result. Check the Apache/PHP error log for a timeout or server error, then refresh the document statuses.');
    }
    if (!response.ok) throw new Error(data.error || 'The extraction request failed (HTTP ' + response.status + ').');
    return data;
  }

  async function pdfText(file, announce) {
    if (!docPdf(file) || !window.pdfjsLib || !window.crypto || !window.crypto.subtle) return null;
    if (file.size > 5 * 1024 * 1024) return null;
    window.pdfjsLib.GlobalWorkerOptions.workerSrc = workerUrl;
    let documentHandle;
    try {
      const data = await file.arrayBuffer();
      const bytes = await window.crypto.subtle.digest('SHA-256', data);
      const hash = Array.from(new Uint8Array(bytes), b => b.toString(16).padStart(2, '0')).join('');
      documentHandle = await window.pdfjsLib.getDocument({data: new Uint8Array(data)}).promise;
      const texts = [];
      let length = 0;
      // Keep very long PDFs from stalling the upload or consuming large tokens.
      for (let pageNo = 1; pageNo <= Math.min(documentHandle.numPages, 60); pageNo++) {
        announce('Reading PDF text locally (page ' + pageNo + ' of ' + documentHandle.numPages + ')…');
        const page = await documentHandle.getPage(pageNo);
        const content = await page.getTextContent();
        const pageText = content.items.map(item => typeof item.str === 'string' ? item.str : '').filter(Boolean).join(' ').trim();
        texts.push(pageText);
        length += pageText.length;
        page.cleanup();
        if (length >= 30000) break;
      }
      const text = texts.join('\n\n').slice(0, 30000).trim();
      if (text.length < 120 || text.split(/\s+/).length < 20) return null;
      if (new TextEncoder().encode(text).length > 80000) return null;
      return {hash, text};
    } finally {
      if (documentHandle) await documentHandle.destroy();
    }
  }

  function field(form, name, value) {
    let input = Array.from(form.querySelectorAll('input[type="hidden"]')).find(item => item.name === name);
    if (!input) { input = document.createElement('input'); input.type = 'hidden'; input.name = name; form.appendChild(input); }
    input.value = value;
  }

  async function prepareText(form, file, fieldPrefix, announce) {
    try {
      const extracted = await pdfText(file, announce);
      if (extracted) {
        field(form, fieldPrefix + '[hash]', extracted.hash);
        field(form, fieldPrefix + '[text]', extracted.text);
        return true;
      }
    } catch (error) {
      // PDF.js/CDN may be unavailable, or the document may be scanned. Neither
      // condition should prevent uploading or retrying the original file.
      console.warn('Local PDF text extraction unavailable; original PDF remains the fallback.', error);
    }
    return false;
  }

  if (reviewForm) {
    // An emergency contact is optional, but partial contact details should not
    // be accepted. Keep the requirement synchronized with what was entered.
    const emergencyFields = ['emergency_name', 'emergency_relationship', 'emergency_phone']
      .map(name => reviewForm.elements.namedItem(name)).filter(Boolean);
    const updateEmergencyRequirements = () => {
      const started = emergencyFields.some(control => control.value.trim() !== '');
      emergencyFields.forEach(control => { control.required = started; window.FHSFormValidation.refresh(control); });
    };
    emergencyFields.forEach(control => control.addEventListener('input', updateEmergencyRequirements));
    updateEmergencyRequirements();
    reviewForm.fhsRevealInvalid = control => {
      const section = control.closest('[data-review-section]');
      if (section && activateReviewSection) activateReviewSection(section.dataset.reviewSection, true);
    };
    reviewForm.fhsExtraValidation = () => Number(reviewForm.dataset.qualificationCount) === 0
      ? [{message:'Add at least one qualification from your documents.',control:document.querySelector('[data-review-nav-target="manual"]')}]
      : [];
  }

  // One multi-file queue. Filenames are not identity checks: the file category is
  // separately confirmed by the applicant and validated by PHP before storage.
  const startForm = document.querySelector('[data-upload-form]');
  if (startForm) {
    const input = startForm.querySelector('#web-app-documents-input');
    const dropzone = startForm.querySelector('[data-document-dropzone]');
    const selectedList = startForm.querySelector('[data-document-files]');
    const maxFileBytes = 5 * 1024 * 1024;
    const maxTotalBytes = 20 * 1024 * 1024;
    const maxFiles = 12;
    const acceptedExtensions = new Set(['pdf', 'jpg', 'jpeg', 'png', 'docx']);
    const categoryLabels = {resume:'CV / Resume',tor:'Transcript of Records (TOR)',license:'PRC License',certificate:'Certificate',other:'Other document'};
    let queued = []; // {file, kind, source: 'suggested' | 'selected' | null}

    const normalized = name => name.normalize('NFC').toLocaleLowerCase();
    const fileKey = file => normalized(file.name);
    const extensionFor = file => (file.name.split('.').pop() || '').toLowerCase();
    const formatBytes = size => {
      if (size < 1024) return size + ' B';
      if (size < 1024 * 1024) return (size / 1024).toFixed(size < 10 * 1024 ? 1 : 0) + ' KB';
      return (size / (1024 * 1024)).toFixed(2) + ' MB';
    };
    // Suggest a document type when the filename contains familiar clues. This is
    // deliberately advisory; ambiguous names require a selection, not a guess.
    const suggestKind = filename => {
      const stem = filename.replace(/\.[^.]*$/, '').replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
      const tokens = stem.split(/[^a-z0-9\u00c0-\u024f]+/).filter(Boolean);
      const contains = (...terms) => terms.some(term => tokens.includes(term));
      const found = [];
      if (contains('cv','resume','résumé') || /curriculum[\s_-]+vitae/i.test(stem)) found.push('resume');
      if (contains('tor','transcript') || /transcript[\s_-]+of[\s_-]+records/i.test(stem)) found.push('tor');
      if (contains('prc') || /professional[\s_-]+regulation/i.test(stem)) found.push('license');
      if (contains('cert','certificate','certificates','certification','certifications')) found.push('certificate');
      if (contains('other','additional','supporting')) found.push('other');
      return found.length === 1 ? found[0] : null;
    };
    const showUploadMessage = (message, isError = false) => {
      if (!uploadStatus) return;
      uploadStatus.textContent = message;
      uploadStatus.classList.toggle('is-error', isError);
    };
    function checkFiles(entries, requireMain = true) {
      const errors = [];
      const primary = new Set();
      const names = new Set();
      let size = 0;
      if (entries.length > maxFiles) errors.push('You can upload up to 12 documents.');
      entries.forEach(entry => {
        const file = entry.file;
        if (!file.size || file.size > maxFileBytes) errors.push(file.name + ': files must be greater than 0 bytes and at most 5 MB.');
        size += file.size;
        if (!acceptedExtensions.has(extensionFor(file))) errors.push(file.name + ': use PDF, JPG, JPEG, PNG or DOCX.');
        if (new TextEncoder().encode(file.name).length > 250 || /[\\/\x00-\x1f\x7f]/.test(file.name)) errors.push(file.name + ': invalid filename.');
        if (names.has(fileKey(file))) errors.push('Duplicate filename: ' + file.name + '. Remove the duplicate.');
        names.add(fileKey(file));
        if (!entry.kind) {
          if (requireMain) errors.push('Choose a document type for ' + file.name + '.');
        } else if (['resume','tor','license'].includes(entry.kind)) {
          if (primary.has(entry.kind)) errors.push('Only one ' + categoryLabels[entry.kind] + ' document is allowed.');
          primary.add(entry.kind);
        }
      });
      if (size > maxTotalBytes) errors.push('Combined document size must not exceed 20 MB.');
      if (requireMain && !primary.has('resume')) errors.push('CV / Resume is required.');
      if (requireMain && !primary.has('tor')) errors.push('Transcript of Records (TOR) is required.');
      return errors;
    }
    // Keep the file list and corresponding PHP document_types[index] in exactly
    // the same order, including after removal, adding batches or changing types.
    function syncInput() {
      const data = new DataTransfer();
      queued.forEach(entry => data.items.add(entry.file));
      input.files = data.files;
      window.FHSFormValidation.refresh(input);
      startForm.querySelectorAll('[data-document-kind-hidden]').forEach(el => el.remove());
      queued.forEach((entry, index) => {
        if (!entry.kind) return;
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'document_types[' + index + ']';
        hidden.value = entry.kind;
        hidden.dataset.documentKindHidden = '';
        startForm.appendChild(hidden);
      });
    }
    function refreshMessage() {
      if (!queued.length) return showUploadMessage('Select a CV and TOR to start. Other documents are optional.');
      const missingTypes = queued.filter(entry => !entry.kind).length;
      const errors = checkFiles(queued, false).filter(message => !message.startsWith('Choose a document type'));
      if (errors.length) return showUploadMessage(errors.join(' '), true);
      if (missingTypes) return showUploadMessage('Choose a document type for ' + missingTypes + ' unclassified file(s) before processing.', true);
      const missing = checkFiles(queued).filter(message => message.endsWith('is required.'));
      if (missing.length) return showUploadMessage(missing.join(' '), true);
      showUploadMessage(queued.length + ' document(s) ready. Please confirm that each document type is correct.');
    }
    function renderQueue() {
      selectedList.replaceChildren();
      if (!queued.length) {
        const empty = document.createElement('p');
        empty.className = 'web-app-file-empty';
        empty.textContent = 'No documents selected yet.';
        selectedList.append(empty);
        return;
      }
      const count = document.createElement('p');
      count.className = 'web-app-file-count';
      count.textContent = queued.length + ' document(s) selected · ' + formatBytes(queued.reduce((size, entry) => size + entry.file.size, 0)) + ' of 20 MB';
      selectedList.append(count);
      queued.forEach((entry, index) => {
        const item = document.createElement('div');
        item.className = 'web-app-selected-file';
        if (!entry.kind) item.classList.add('is-unclassified');
        const details = document.createElement('div');
        details.className = 'web-app-selected-file-details';
        const filename = document.createElement('strong');
        filename.textContent = entry.file.name;
        const hint = document.createElement('small');
        hint.textContent = formatBytes(entry.file.size) + ' · ' + (entry.source === 'suggested' ? 'Type suggested from filename — please confirm' : entry.kind ? 'Document type selected' : 'Select a document type below');
        details.append(filename, hint);
        const actions = document.createElement('div');
        actions.className = 'web-app-file-actions';
        const typeLabel = document.createElement('label');
        typeLabel.className = 'web-app-document-type-label';
        const typeText = document.createElement('span');
        typeText.textContent = 'Document type';
        const select = document.createElement('select');
        select.setAttribute('aria-label', 'Document type for ' + entry.file.name);
        select.required = true;
        const initial = document.createElement('option');
        initial.value = '';
        initial.textContent = 'Select document type';
        select.append(initial);
        Object.entries(categoryLabels).forEach(([value, label]) => {
          const option = document.createElement('option');
          option.value = value;
          option.textContent = label;
          select.appendChild(option);
        });
        select.value = entry.kind || '';
        select.addEventListener('change', () => {
          entry.kind = select.value || null;
          entry.source = entry.kind ? 'selected' : null;
          syncInput();
          renderQueue();
          refreshMessage();
        });
        typeLabel.append(typeText, select);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'web-app-remove-file';
        remove.textContent = 'Remove';
        remove.setAttribute('aria-label', 'Remove ' + entry.file.name);
        remove.addEventListener('click', () => {
          queued.splice(index, 1);
          syncInput();
          renderQueue();
          refreshMessage();
        });
        actions.append(typeLabel, remove);
        item.append(details, actions);
        selectedList.append(item);
      });
    }
    function addFiles(newFiles) {
      if (!newFiles.length) return;
      const candidate = [...queued, ...newFiles.map(file => {
        const kind = suggestKind(file.name);
        return {file, kind, source: kind ? 'suggested' : null};
      })];
      const errors = checkFiles(candidate, false);
      if (errors.length) {
        showUploadMessage(errors.join(' '), true);
        syncInput();
        return;
      }
      queued = candidate;
      syncInput();
      renderQueue();
      refreshMessage();
    }
    input.addEventListener('change', () => addFiles(Array.from(input.files)));
    if (dropzone) {
      let dragDepth = 0;
      dropzone.addEventListener('dragenter', event => { event.preventDefault(); dragDepth++; dropzone.classList.add('is-dragging'); });
      dropzone.addEventListener('dragover', event => { event.preventDefault(); event.dataTransfer.dropEffect = 'copy'; });
      dropzone.addEventListener('dragleave', event => { event.preventDefault(); dragDepth = Math.max(0, dragDepth - 1); if (!dragDepth) dropzone.classList.remove('is-dragging'); });
      dropzone.addEventListener('drop', event => {
        event.preventDefault();
        dragDepth = 0;
        dropzone.classList.remove('is-dragging');
        addFiles(Array.from(event.dataTransfer?.files || []));
      });
    }
    // Informational safeguard only: do not introduce OCR or alter Gemini extraction.
    // The native dialog keeps focus inside the confirmation until dismissed.
    const qualityDialog = document.querySelector('#web-app-quality-dialog');
    function confirmDocumentReadability() {
      const message = 'Please check that every image or scanned PDF is clear, complete and readable. Blurry, dark, low-resolution or cropped files may cause missing or incorrect AI-extracted details. Continue processing?';
      if (!qualityDialog || typeof qualityDialog.showModal !== 'function') return Promise.resolve(window.confirm(message));
      const continueButton = qualityDialog.querySelector('[data-quality-confirm]');
      const backButton = qualityDialog.querySelector('[data-quality-back]');
      if (!continueButton || !backButton) return Promise.resolve(window.confirm(message));
      return new Promise(resolve => {
        const finish = approved => {
          qualityDialog.removeEventListener('close', onClose);
          continueButton.removeEventListener('click', onContinue);
          backButton.removeEventListener('click', onBack);
          if (qualityDialog.open) qualityDialog.close();
          resolve(approved);
        };
        const onContinue = () => finish(true);
        const onBack = () => finish(false);
        const onClose = () => finish(false);
        continueButton.addEventListener('click', onContinue);
        backButton.addEventListener('click', onBack);
        qualityDialog.addEventListener('close', onClose);
        qualityDialog.showModal();
        backButton.focus();
      });
    }

    startForm.fhsExtraValidation = () => checkFiles(queued).map(message => ({message,control:input}));
    startForm.addEventListener('submit', async event => {
      event.preventDefault();
      if (eligibilityBlocked) { duplicateWarning?.scrollIntoView({block:'center'}); return; }
      if (startForm.dataset.submitting === '1') return;
      const errors = checkFiles(queued);
      if (errors.length) {
        showUploadMessage(errors.join(' '), true);
        selectedList.scrollIntoView({behavior:'smooth', block:'center'});
        return;
      }
      if (!startForm.reportValidity()) return;
      // Show the reminder only for valid uploads, before any document or AI processing.
      if (!await confirmDocumentReadability()) return;
      if (startForm.dataset.submitting === '1') return;
      startForm.dataset.submitting = '1';
      const submit = startForm.querySelector('[type="submit"]');
      if (submit) { submit.disabled = true; submit.textContent = 'Preparing your documents…'; }
      showAnalysisOverlay('upload', 'Preparing your documents securely…');
      const announce = message => { if (uploadStatus) uploadStatus.textContent = message; updateAnalysisOverlay(message); };
      for (const [index, file] of Array.from(input.files).entries()) {
        if (!docPdf(file)) continue;
        announce('Preparing text from ' + file.name + ' to reduce AI processing…');
        await prepareText(startForm, file, 'browser_text[' + index + ']', announce);
      }
      announce('Saving documents securely. You will review the extracted information next.');
      HTMLFormElement.prototype.submit.call(startForm);
    });
  }

  document.querySelectorAll('[data-replace-form]').forEach(form => {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (form.dataset.submitting === '1') return;
      if (reviewDirty) {
        if (status) { status.textContent = 'Save your unsaved application edits before replacing a document.'; status.classList.add('is-error'); }
        return;
      }
      form.dataset.submitting = '1';
      const button = form.querySelector('[type="submit"],button[name="action"]');
      if (button) { button.disabled = true; button.textContent = 'Replacing…'; }
      const file = form.querySelector('input[name="replacement"]')?.files?.[0];
      if (docPdf(file) && status) {
        status.textContent = 'Preparing PDF text for the replacement document…';
        await prepareText(form, file, 'browser_text', message => {status.textContent = message;});
      }
      // Programmatic form submission omits the clicked button's name/value.
      // Preserve the existing replace_document action explicitly.
      field(form, 'action', 'replace_document');
      HTMLFormElement.prototype.submit.call(form);
    });
  });

  // The applicant only has one retry control. Preserve the existing server-side
  // per-document lock and cache by making ONE request at a time for each file
  // that was failed when the button was clicked. A failed attempt is never
  // placed back into the same batch, preventing infinite reprocessing.
  const retryAllForm = document.querySelector('[data-retry-all-form]');
  if (retryAllForm) {
    const retryButton = retryAllForm.querySelector('[data-retry-all-button]');
    const stopButton = retryAllForm.querySelector('[data-stop-retries]');
    const refreshButton = retryAllForm.querySelector('[data-refresh-status]');
    if (refreshButton) refreshButton.addEventListener('click', () => location.reload());
    const failedIds = (retryAllForm.dataset.failedIds || '').split(',').map(Number).filter(id => Number.isSafeInteger(id) && id > 0);
    const pdfIds = new Set((retryAllForm.dataset.pdfIds || '').split(',').map(Number));
    const pdfSourceBase = status?.dataset.analyzeUrl || retryAllForm.action || location.href;
    // Read a protected copy of the ALREADY SAVED file, not a second upload.
    // A document with no readable text falls back to the existing server path.
    async function prepareSavedPdf(fileId, announce) {
      if (!pdfIds.has(fileId) || !window.pdfjsLib || !window.crypto?.subtle) return null;
      try {
        const url = new URL(pdfSourceBase, location.href);
        url.searchParams.set('pdf_text_source', String(fileId));
        const response = await fetch(url.toString(), {credentials:'same-origin', cache:'no-store'});
        if (!response.ok || !/^application\/pdf(?:;|$)/i.test(response.headers.get('Content-Type') || '')) return null;
        return await pdfText(await response.blob(), announce);
      } catch (error) {
        console.warn('Saved-PDF text preparation unavailable. The existing server extraction fallback remains available.', error);
        return null;
      }
    }
    let running = false;
    let stopRequested = false;
    function requestStop() {
      stopRequested = true;
      if (stopButton) stopButton.disabled = true;
      if (analysisStop) analysisStop.disabled = true;
      if (status) status.textContent = 'Stopping after the current document finishes. Completed retries will be kept.';
    }
    if (stopButton) stopButton.addEventListener('click', requestStop);
    if (analysisStop) analysisStop.addEventListener('click', requestStop);
    retryAllForm.addEventListener('submit', async event => {
      event.preventDefault();
      if (running || failedIds.length === 0) return;
      if (reviewDirty) {
        if (status) { status.textContent = 'Save your unsaved application edits before retrying analysis.'; status.classList.add('is-error'); }
        return;
      }
      running = true;
      stopRequested = false;
      showAnalysisOverlay('retry', 'Starting retries for ' + failedIds.length + ' failed document(s)…');
      if (retryButton) { retryButton.disabled = true; retryButton.textContent = 'Retrying failed analyses…'; }
      if (stopButton) { stopButton.hidden = false; stopButton.disabled = false; }
      let attempted = 0;
      let failed = 0;
      try {
        for (const fileId of failedIds) {
          if (stopRequested) break;
          const number = attempted + 1;
          if (status) {status.classList.remove('is-error');status.textContent = 'Preparing document ' + number + ' of ' + failedIds.length + '…';}
          const data = new FormData(retryAllForm);
          data.set('action', 'retry_failed');
          data.set('file_id', String(fileId));
          data.set('_ajax', '1');
          const extracted = await prepareSavedPdf(fileId, message => {if(status)status.textContent = message;});
          if (extracted) {
            data.set('browser_text[hash]', extracted.hash);
            data.set('browser_text[text]', extracted.text);
          }
          if (status) status.textContent = 'Analyzing document ' + number + ' of ' + failedIds.length + '. Please keep this tab open…';
          const response = await fetch(retryAllForm.action || location.href, {method:'POST', body:data, credentials:'same-origin'});
          const result = await readAnalysisResponse(response);
          if (result.busy) throw new Error('Another analysis is still running. Refresh the statuses after it finishes.');
          attempted++;
          if (result.errors > 0) {
            failed++;
            // If quota is exhausted, do not consume requests on the remaining files.
            if (result.quota_limited) throw new Error('The AI service has reached a rate or quota limit. Remaining files were not retried. Check availability before retrying again.');
          }
        }
        if (status) status.textContent = (stopRequested ? 'Stopped after ' : 'Finished ') + attempted + ' of ' + failedIds.length + ' retries (' + failed + ' still unsuccessful). Refreshing saved results…';
        // Reload only when the batch has completed. Successful files will no
        // longer appear in the next retry batch, and cached data is preserved.
        location.reload();
      } catch (error) {
        if (status) {
          status.textContent = (attempted ? attempted + ' document(s) attempted. ' : '') + (error.message || 'Retry interrupted.') + ' Use Refresh status to see saved results.';
          status.classList.add('is-error');
        }
        // Keep the explanation visible; do not silently reload into the same
        // three red failure labels as if no retry had happened.
        running = false;
        if (retryButton) {
          retryButton.disabled = attempted > 0;
          retryButton.textContent = attempted > 0 ? 'Refresh before retrying' : 'Retry failed analyses (' + failedIds.length + ')';
        }
        if (stopButton) stopButton.hidden = true;
        hideAnalysisOverlay();
      }
    });
  }

  // Cancellation is an explicit, destructive opt-in. The server verifies the
  // session secret and rejects submitted applications or in-flight analysis.
  document.querySelectorAll('[data-cancel-application]').forEach(form => {
    form.addEventListener('submit', event => {
      if (!window.confirm('Cancel this unfinished application and permanently remove its uploaded documents and saved details? This cannot be undone.')) event.preventDefault();
    });
  });

  if (!status || status.dataset.pending !== '1') return;
  showAnalysisOverlay('automatic', 'Starting document analysis…');
  let attempts = 0;
  let stopped = false;
  // Do not refresh away edits made while a slow AI request is in progress.
  if (reviewForm) reviewForm.addEventListener('input', () => {
    stopped = true;
    status.textContent = 'You have started editing. Save your changes and reload to refresh document analysis results.';
    hideAnalysisOverlay();
  });
  const maxAttempts = Math.max(12, (Number(status.dataset.total) || 3) * 4);
  async function work() {
    if (stopped) return;
    if (++attempts > maxAttempts) {
      status.textContent = 'Analysis is taking longer than expected. Reload to check its status, or add qualifications manually.';
      status.classList.add('is-error');
      hideAnalysisOverlay(); return;
    }
    status.textContent = 'Analyzing uploaded documents, one at a time. Please keep this tab open…';
    try {
      const body = new URLSearchParams({action:'analyze', _csrf_token:status.dataset.csrf});
      const response = await fetch(status.dataset.analyzeUrl, {
        method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body
      });
      const result = await readAnalysisResponse(response);
      if (stopped) return;
      if (result.busy) { status.textContent = 'Another analysis is finishing. Checking again…'; setTimeout(work, 1500); return; }
      if (result.pending) { setTimeout(work, 400); return; }
      // Display the persisted per-file statuses, not a success message for failures.
      location.reload();
    } catch (error) {
      status.textContent = error.message || 'Automatic analysis could not finish. Reload to check or enter information manually.';
      status.classList.add('is-error');
      hideAnalysisOverlay();
    }
  }
  work();
})();

/* Applicant intake review navigation. No changes to form submissions or server workflow. */
(function () {
  'use strict';
  var tabs = Array.prototype.slice.call(document.querySelectorAll('[data-intake-tab]'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('[data-intake-panel]'));
  if (!tabs.length || !panels.length) return;
  var valid = tabs.map(function (tab) { return tab.dataset.intakeTab; });

  // Qualification source IDs are already stored by IntakeVerificationService.
  // This filters only presentation; verification and source relationships do not change.
  function initEvidenceViewer() {
    var workspace = document.querySelector('[data-intake-evidence]');
    if (!workspace) return;
    var draftId = Number(workspace.dataset.draftId);
    if (!Number.isSafeInteger(draftId) || draftId < 1) return;
    var select = workspace.querySelector('[data-evidence-select]');
    var frame = workspace.querySelector('[data-evidence-frame]');
    var message = workspace.querySelector('[data-evidence-message]');
    var status = workspace.querySelector('[data-evidence-status]');
    var open = workspace.querySelector('[data-evidence-open]');
    var count = workspace.querySelector('[data-evidence-count]');
    var empty = workspace.querySelector('[data-evidence-empty]');
    var cards = Array.prototype.slice.call(workspace.querySelectorAll('[data-evidence-qualification]'));
    if (!select || !frame || !message || !status || !open || !count || !empty) return;

    function validId(value) {
      var id = Number(value);
      return Number.isSafeInteger(id) && id > 0 ? id : 0;
    }
    function sourceOption(value) {
      return Array.prototype.find.call(select.options, function (option) {
        return option.value === String(value);
      });
    }
    function url(id, mode) {
      return 'download.php?draft=' + draftId + '&file=' + id + '&mode=' + mode;
    }
    function clearFrame() {
      frame.hidden = true;
      frame.removeAttribute('src');
      delete frame.dataset.currentFile;
      message.hidden = false;
    }
    function showSource(value) {
      var option = sourceOption(value);
      var id = option ? validId(option.value) : 0;
      select.value = option ? option.value : '';
      open.hidden = !id;
      if (id) {
        status.textContent = option.textContent;
        open.href = url(id, 'view');
        open.textContent = 'Open original';
      } else {
        status.textContent = value === 'other' ? 'Other / unavailable sources' : 'No document selected';
      }
      if (id && option.dataset.evidencePdf === '1') {
        message.hidden = true;
        frame.hidden = false;
        // Keep the PDF's current scroll/zoom when reviewing another qualification
        // from the same original document.
        if (frame.dataset.currentFile !== String(id)) {
          frame.src = url(id, 'embed');
          frame.dataset.currentFile = String(id);
        }
      } else {
        clearFrame();
        message.textContent = id
          ? 'Inline preview is available for PDFs. Use Open original to view or download this source.'
          : value === 'other'
            ? 'These qualifications have no available PDF source. Review their recorded evidence details.'
            : 'Choose a document to review its evidence.';
      }
      var shown = 0;
      cards.forEach(function (card) {
        var cardId = validId(card.dataset.evidenceFile);
        var belongs = id
          ? cardId === id
          : value === 'other' && card.dataset.evidenceAvailable !== '1';
        card.hidden = !belongs;
        if (belongs) shown++;
      });
      count.textContent = !value
        ? 'Select a source document to view its qualifications.'
        : shown + (shown === 1 ? ' qualification' : ' qualifications') + ' from ' + (id ? option.textContent : 'other / unavailable sources');
      empty.hidden = shown > 0 || cards.length === 0 || !value;
    }
    // The source is kept in the review URL so Save all changes returns HR to
    // the same document without introducing a new session or database field.
    var urlState = new URL(location.href);
    var restored = urlState.searchParams.get('source_file');
    if (restored !== null && sourceOption(restored)) select.value = restored;
    showSource(select.value);
    select.addEventListener('change', function () {
      showSource(select.value);
      var next = new URL(location.href);
      if (select.value) next.searchParams.set('source_file', select.value);
      else next.searchParams.delete('source_file');
      history.replaceState(null, '', next.toString());
    });
  }
  initEvidenceViewer();

  // Extracted qualifications are saved by the analysis service. Edit mode
  // unlocks text fields; one confirmation control applies to all source files.
  function initQualificationBulk() {
    var form = document.querySelector('[data-qualification-bulk]');
    if (!form) return;
    var edit = form.querySelector('[data-qualification-edit]');
    var save = form.querySelector('[data-qualification-save]');
    var note = form.querySelector('[data-qualification-edit-status]');
    var fields = Array.prototype.slice.call(form.querySelectorAll('[data-qualification-edit-field]'));
    var confirmAll = form.querySelector('[data-qualification-confirm-all]');
    var verificationMode = form.querySelector('[data-qualification-verification-mode]');
    var confirmStatus = form.querySelector('[data-qualification-confirm-status]');
    if (confirmAll && verificationMode && confirmAll.dataset.partiallyConfirmed === '1') {
      confirmAll.indeterminate = true;
    }
    if (!edit || !save) return; // Final decisions are displayed read-only.
    if (confirmAll && verificationMode) {
      confirmAll.addEventListener('change', function () {
        verificationMode.value = confirmAll.checked ? 'confirm_all' : 'clear_all';
        if (confirmStatus) {
          confirmStatus.textContent = confirmAll.checked
            ? 'All qualifications will be marked HR-confirmed when you save, including other source documents.'
            : 'All qualifications will be marked unconfirmed when you save.';
        }
      });
    }
    edit.addEventListener('click', function () {
      fields.forEach(function (field) {
        if (field.tagName === 'SELECT') field.disabled = false;
        else field.readOnly = false;
      });
      form.classList.add('intake-qualifications-editing');
      edit.disabled = true;
      edit.textContent = 'Editing enabled';
      if (note) note.textContent = 'Make corrections as needed, then save all changes once.';
    });
    if (form.dataset.qualificationRestoreEdit === '1') {
      edit.click();
      if (note) note.textContent = 'Your changes were not saved. Correct the issue above and try saving again.';
      if (verificationMode && confirmStatus && verificationMode.value !== 'keep') {
        confirmStatus.textContent = verificationMode.value === 'confirm_all'
          ? 'Confirm all is selected but has not been saved. Review the error and save again.'
          : 'Clear all is selected but has not been saved. Review the error and save again.';
      }
    }
    form.addEventListener('submit', function (event) {
      // Hidden document-filter results must still be posted and saved together.
      fields.forEach(function (field) {
        if (field.tagName === 'SELECT') field.disabled = false;
      });
      if (!form.reportValidity()) {
        event.preventDefault();
        return;
      }
      save.disabled = true;
      save.textContent = 'Saving changes...';
    });
  }
  initQualificationBulk();

  // Document rows are compact until HR opens the review details. Keep only
  // one row expanded and leave the existing per-file POST handler unchanged.
  function initDocumentReview() {
    var toggles = Array.prototype.slice.call(document.querySelectorAll('[data-intake-document-toggle]'));
    if (!toggles.length) return;
    function setExpanded(toggle, expanded) {
      var details = document.getElementById(toggle.getAttribute('aria-controls'));
      if (!details) return;
      details.hidden = !expanded;
      toggle.setAttribute('aria-expanded', String(expanded));
      toggle.setAttribute('aria-label', (expanded ? 'Hide' : 'Show') + ' review details for ' + toggle.dataset.intakeDocumentName);
      var summary = toggle.closest('[data-intake-document-row]');
      if (summary) summary.classList.toggle('intake-document-summary-row--expanded', expanded);
    }
    toggles.forEach(function (toggle) {
      toggle.addEventListener('click', function () {
        var expand = toggle.getAttribute('aria-expanded') !== 'true';
        toggles.forEach(function (other) { setExpanded(other, false); });
        if (expand) setExpanded(toggle, true);
      });
      // Make the rest of the summary row expandable too; leave View and
      // Download links, and keyboard access via the button, untouched.
      var summary = toggle.closest('[data-intake-document-row]');
      if (summary) summary.addEventListener('click', function (event) {
        if (event.target.closest('button, a, input, select, textarea, label')) return;
        toggle.click();
      });
    });
    // If a document was just saved, keep its details visible after the POST.
    var reopened = toggles.find(function (toggle) { return toggle.dataset.intakeDocumentDefaultOpen === '1'; });
    if (reopened) setExpanded(reopened, true);
  }
  initDocumentReview();

  // Selecting one screening decision disables the other two forms before HR
  // submits anything. This is a UI safeguard; the existing PHP decision
  // service still validates and permanently locks finalized outcomes.
  function initScreeningDecisions() {
    var group = document.querySelector('[data-intake-decision-options]');
    var selection = document.querySelector('[data-intake-decision-selection]');
    if (!group || !selection) return;
    var selectionText = selection.querySelector('[data-intake-decision-selection-text]');
    var change = selection.querySelector('[data-intake-decision-change]');
    var forms = Array.prototype.slice.call(group.querySelectorAll('[data-intake-decision]'));
    var labels = {approve: 'Register & invite', reserve: 'Reserve — position filled', decline: 'Decline screening'};
    if (!selectionText || !change || forms.length !== 3) return;
    var controls = new Map();
    var active = null;

    forms.forEach(function (form) {
      var fields = Array.prototype.slice.call(form.querySelectorAll('input:not([type="hidden"]), textarea, select, button'));
      controls.set(form, fields.map(function (field) { return {field: field, originallyDisabled: field.disabled}; }));
    });

    function applySelection(choice) {
      active = choice;
      forms.forEach(function (form) {
        var unavailable = !!choice && form.dataset.intakeDecision !== choice;
        form.classList.toggle('intake-decision-choice--inactive', unavailable);
        form.classList.toggle('intake-decision-choice--selected', !!choice && !unavailable);
        if (unavailable) form.setAttribute('aria-disabled', 'true');
        else form.removeAttribute('aria-disabled');
        controls.get(form).forEach(function (control) {
          control.field.disabled = unavailable || control.originallyDisabled;
        });
        form.querySelectorAll('.fhs-schedule-picker').forEach(function (picker) {
          picker.inert = unavailable;
          picker.classList.toggle('fhs-schedule-inactive', unavailable);
        });
      });
      selection.hidden = !choice;
      selectionText.textContent = choice
        ? labels[choice] + ' selected. Other screening decisions are disabled until you change your selection.'
        : '';
    }

    forms.forEach(function (form) {
      function selectThis() {
        var choice = form.dataset.intakeDecision;
        if (!active || active === choice) applySelection(choice);
      }
      // Clicking the card or entering its fields selects it; the prefilled
      // venue alone does not count as a choice on initial page load.
      form.addEventListener('click', selectThis);
      form.querySelectorAll('input:not([type="hidden"]), textarea, select').forEach(function (field) {
        field.addEventListener('focus', selectThis);
        field.addEventListener('input', selectThis);
        field.addEventListener('change', selectThis);
      });
    });

    change.addEventListener('click', function () {
      // Clear unsent details from the abandoned choice; preserve the default
      // free-text venue and do not change any server-side application data.
      var form = forms.find(function (item) { return item.dataset.intakeDecision === active; });
      if (form) controls.get(form).forEach(function (control) {
        var field = control.field;
        if (field.tagName === 'BUTTON') return;
        if (field.type === 'checkbox' || field.type === 'radio') field.checked = field.defaultChecked;
        else field.value = field.name === 'proposed_venue' ? field.defaultValue : '';
      });
      // Clear the enhanced calendar whenever the existing screening choice resets.
      if (form) form.querySelectorAll('.fhs-schedule-date').forEach(function (dateInput) {
        dateInput.value = '';
        dateInput.dispatchEvent(new Event('change', {bubbles:true}));
      });
      applySelection(null);
      // Keep focus visible after hiding the Change decision control.
      var panel = document.querySelector('[data-intake-panel="decision"]');
      if (panel) {
        panel.setAttribute('tabindex', '-1');
        panel.focus({preventScroll: true});
      }
    });

    // Restore the active choice on a failed submission. A default HR Room
    // value is intentionally not enough to preselect Register & invite.
    var filled = forms.find(function (form) {
      var action = form.dataset.intakeDecision;
      var field = form.querySelector(action === 'approve' ? '[name="proposed_exam_at"]' : '[name="decision_reason"]');
      return field && field.value.trim() !== '';
    });
    applySelection(filled ? filled.dataset.intakeDecision : null);
  }
  initScreeningDecisions();

  // Tabs remain manually accessible. A form with unsaved changes asks HR to
  // confirm before leaving; the read-only Continue buttons use the same rule.
  function activate(name, focus, scroll) {
    if (valid.indexOf(name) === -1) name = 'overview';
    tabs.forEach(function (tab) {
      var active = tab.dataset.intakeTab === name;
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      if (active && focus) tab.focus();
    });
    panels.forEach(function (panel) {
      panel.hidden = panel.dataset.intakePanel !== name;
    });
    if (history.replaceState) history.replaceState(null, '', '#review-' + name);
    if (scroll) {
      var panel = panels.find(function (item) { return item.dataset.intakePanel === name; });
      if (panel) panel.scrollIntoView({block: 'start', behavior: 'smooth'});
    }
  }
  var initialHash = location.hash.indexOf('#review-') === 0 ? location.hash.slice(8) : 'overview';
  var feedback = document.querySelector('[data-intake-feedback]');
  var nav = document.querySelector('[data-intake-feedback-section]');
  var feedbackSection = nav ? nav.dataset.intakeFeedbackSection : '';
  var initial = feedback && valid.indexOf(feedbackSection) >= 0 ? feedbackSection : initialHash;
  activate(initial, false, false);

  // Compare the actual field values, rather than marking a tab dirty for any
  // interaction. Programmatic evidence/document selection is not an HR edit.
  var forms = panels.reduce(function (items, panel) {
    return items.concat(Array.prototype.slice.call(panel.querySelectorAll('form')));
  }, []);
  function formSignature(form) {
    return Array.prototype.map.call(form.querySelectorAll('input,select,textarea'), function (field) {
      if (field.hasAttribute('data-evidence-select') || field.readOnly || (field.type === 'hidden' && field.name !== 'verification_mode')) return '';
      var value = field.type === 'checkbox' || field.type === 'radio' ? String(field.checked) : field.value;
      return field.name + '=' + value;
    }).join('\u001f');
  }
  var baseline = new Map();
  forms.forEach(function (form) { baseline.set(form, formSignature(form)); });
  var submitting = false;
  var automaticAnalysisRedirect = false;
  function hasUnsavedChanges(activeOnly) {
    var selected = tabs.find(function (tab) { return tab.getAttribute('aria-selected') === 'true'; });
    return forms.some(function (form) {
      if (activeOnly) {
        var panel = form.closest('[data-intake-panel]');
        if (!panel || !selected || panel.dataset.intakePanel !== selected.dataset.intakeTab) return false;
      }
      return formSignature(form) !== baseline.get(form);
    });
  }
  function mayNavigate() {
    return !hasUnsavedChanges(true) || window.confirm('You have unsaved changes. Leave this section without saving?');
  }
  function goToSection(name, focus, scroll) {
    if (valid.indexOf(name) === -1) return false;
    if (tabs.some(function (tab) { return tab.dataset.intakeTab === name && tab.getAttribute('aria-selected') === 'true'; })) return true;
    if (!mayNavigate()) return false;
    activate(name, focus, scroll);
    return true;
  }
  tabs.forEach(function (tab, index) {
    tab.addEventListener('click', function () { goToSection(tab.dataset.intakeTab, false, true); });
    tab.addEventListener('keydown', function (event) {
      var next = event.key === 'ArrowRight' ? index + 1 : event.key === 'ArrowLeft' ? index - 1 : event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : -1;
      if (next === -1) return;
      event.preventDefault();
      goToSection(tabs[(next + tabs.length) % tabs.length].dataset.intakeTab, true, true);
    });
  });
  document.querySelectorAll('[data-intake-continue]').forEach(function (button) {
    button.addEventListener('click', function () {
      var next = button.dataset.intakeContinue;
      var pending = Number(button.dataset.intakePendingDocuments || 0);
      if (pending > 0 && !window.confirm(pending + ' attachment(s) are still unverified or unavailable. Continue to Activity & history anyway?')) return;
      goToSection(next, false, true);
    });
  });
  window.addEventListener('hashchange', function () {
    if (location.hash.indexOf('#review-') !== 0) return;
    var requested = location.hash.slice(8);
    if (!goToSection(requested, false, false)) {
      var selected = tabs.find(function (tab) { return tab.getAttribute('aria-selected') === 'true'; });
      if (selected && history.replaceState) history.replaceState(null, '', '#review-' + selected.dataset.intakeTab);
    }
  });
  forms.forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (event.defaultPrevented) return;
      var panel = form.closest('[data-intake-panel]');
      if (!panel) return;
      // Failed submissions return to this section. Successful ones receive a
      // server-directed 303 redirect and an in-section one-time message.
      form.action = location.pathname + location.search + '#review-' + panel.dataset.intakePanel;
      submitting = true;
    });
  });
  window.addEventListener('beforeunload', function (event) {
    if (submitting || automaticAnalysisRedirect || !hasUnsavedChanges(false)) return;
    event.preventDefault();
    event.returnValue = '';
  });
  // Open the section containing a newly saved result or validation error.
  // Only do so when there is a local notification; normal tab navigation is
  // left in the user's control.
  if (feedback) {
    window.requestAnimationFrame(function () { feedback.scrollIntoView({block: 'start'}); });
  }

  // PIS presentation: reflect the reviewed identity, without forcing uppercase.
  var profileForm = document.getElementById('intake-profile-form');
  if (profileForm) {
    var applicantName = profileForm.querySelector('[data-intake-applicant-name]');
    var nameFields = ['first_name', 'middle_name', 'last_name', 'suffix'];
    function nameField(field) { return profileForm.elements.namedItem(field); }
    function syncApplicantName() {
      if (!applicantName) return;
      var first = nameField('first_name');
      var last = nameField('last_name');
      if (!first || !last) return;
      if (!first.value.trim() || !last.value.trim()) {
        applicantName.value = applicantName.dataset.existingName || '';
        return;
      }
      applicantName.value = nameFields.map(function (name) {
        var field = nameField(name);
        return field ? field.value.trim() : '';
      }).filter(Boolean).join(' ');
    }
    nameFields.forEach(function (name) {
      var field = nameField(name);
      if (field) {
        field.addEventListener('input', syncApplicantName);
        field.addEventListener('change', syncApplicantName);
      }
    });
    syncApplicantName();
    // The display-only derived name is not an HR edit. Record the final
    // initial values after rendering/synchronizing the PIS form.
    baseline.set(profileForm, formSignature(profileForm));
  }

  // Automatic extraction and manual failed-file retries share the existing
  // blocking dialog, but use different endpoints/selection rules. Manual retry
  // contacts Gemini only for the chosen failed IDs, one request per document.
  var auto = document.getElementById('intake-auto-analysis');
  if (auto) {
    var layout = document.querySelector('.app-layout');
    var message = document.getElementById('intake-auto-analysis-message');
    var warning = document.getElementById('intake-analysis-interrupted');
    var title = document.getElementById('intake-analysis-title');
    var description = document.getElementById('intake-analysis-description');
    var spinner = auto.querySelector('.intake-analysis-spinner');
    var progress = auto.querySelector('.intake-analysis-progress');
    var note = auto.querySelector('.intake-analysis-note');
    var finishButton = document.getElementById('intake-analysis-finish');
    var retryButton = document.querySelector('[data-intake-retry-ai]');
    var count = 0;
    var hadErrors = false;
    var usedBackup = false;
    var busyAttempts = 0;

    // Keep the overlay outside the inert app layout, including the retry case.
    document.body.appendChild(auto);

    function status(value) { if (message) message.textContent = value; }
    function showOverlay() {
      auto.hidden = false;
      document.body.classList.add('intake-analysis-running');
      if (layout) layout.inert = true;
      auto.focus({ preventScroll: true });
    }
    function releaseOverlay() {
      document.body.classList.remove('intake-analysis-running');
      if (layout) layout.inert = false;
      auto.hidden = true;
    }
    function interrupted(value) {
      releaseOverlay();
      if (warning) {
        warning.textContent = value;
        warning.hidden = false;
      }
    }
    function refreshReview(partial, fallback, showDocuments) {
      var target = new URL(location.href);
      var automaticResult = partial ? (fallback ? 'partial_fallback' : 'partial') : (fallback ? 'fallback' : 'complete');
      var retryResult = partial ? (fallback ? 'retry_partial_fallback' : 'retry_partial') : (fallback ? 'retry_fallback' : 'retry_complete');
      target.searchParams.set('analysis', showDocuments ? retryResult : automaticResult);
      if (showDocuments) target.hash = '#review-documents';
      automaticAnalysisRedirect = true;
      releaseOverlay();
      try {
        location.replace(target.toString());
      } catch (navigationError) {
        automaticAnalysisRedirect = false;
        interrupted('Analysis results are saved. Refresh this page to view their updated statuses.');
      }
    }
    function postAnalysis(action, fileId) {
      var data = new URLSearchParams();
      data.set('action', action);
      data.set('_csrf_token', auto.dataset.csrf);
      if (fileId) data.set('file_id', String(fileId));
      return fetch(location.pathname + location.search, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        body: data.toString()
      }).then(function (response) {
        return response.text().then(function (body) {
          var result;
          try { result = JSON.parse(body); }
          catch (error) { throw new Error('Retry server returned HTTP ' + response.status + ' without a valid JSON response.'); }
          if (!response.ok) throw new Error(result.error || 'Analysis server returned HTTP ' + response.status + '.');
          if (result.error) throw new Error(result.error);
          return result;
        });
      });
    }
    function nextDocument() {
      postAnalysis('auto_analyze').then(function (result) {
        if (result.busy) {
          busyAttempts++;
          if (busyAttempts > 30) {
            interrupted('Another tab is still processing this applicant. Check that tab, then refresh this page to resume any pending analysis.');
            return;
          }
          status('Another tab is analyzing this applicant. Waiting for it to finish...');
          window.setTimeout(nextDocument, 4000);
          return;
        }
        busyAttempts = 0;
        count += Number(result.processed) || 0;
        if (Array.isArray(result.errors) && result.errors.length) hadErrors = true;
        if (result.fallback_used) usedBackup = true;
        if (result.pending) {
          status('Analyzed ' + count + ' document(s). Processing remaining documents...');
          nextDocument();
          return;
        }
        status('Analysis finished. Opening applicant review...');
        refreshReview(hadErrors, usedBackup, false);
      }).catch(function () {
        interrupted('Automatic extraction was interrupted. Refresh to continue pending documents, or use the existing manual analysis controls below.');
      });
    }

    // A manual retry is initiated only by HR, after confirming any unsaved
    // edits. Keep its results visible until HR chooses to open the refreshed
    // Documents tab; never silently retry on page load.
    if (retryButton) {
      retryButton.addEventListener('click', function () {
        var ids = (retryButton.dataset.retryFiles || '').split(',').map(Number).filter(function (id) {
          return Number.isSafeInteger(id) && id > 0;
        });
        if (!ids.length) return;
        if (hasUnsavedChanges(false) && !window.confirm('You have unsaved changes. Continuing with AI retry will refresh this page afterward. Discard those edits?')) return;
        retryButton.disabled = true;
        if (warning) warning.hidden = true;
        if (title) title.textContent = 'Retrying failed AI analysis';
        if (description) description.textContent = 'Gemini will retry only documents marked Failed. Successfully analyzed files will not be reprocessed.';
        if (note) note.textContent = 'Each document is retried separately. Keep this tab open.';
        if (spinner) spinner.hidden = false;
        if (progress) progress.hidden = false;
        if (finishButton) finishButton.hidden = true;
        showOverlay();

        var succeeded = 0;
        var failed = 0;
        var problems = [];
        var fallback = false;
        function completed() {
          if (spinner) spinner.hidden = true;
          if (progress) progress.hidden = true;
          if (title) title.textContent = 'AI retry finished';
          if (description) description.textContent = succeeded + ' of ' + ids.length + ' failed document(s) completed successfully.';
          status(problems.length ? problems.slice(0, 3).join(' | ') : 'All selected documents were analyzed. Open Documents to see their updated status.');
          if (note) note.textContent = failed ? 'Some files still need attention. Expand their rows after refreshing to view the saved errors.' : 'Successfully analyzed documents can now be reviewed.';
          if (finishButton) {
            finishButton.hidden = false;
            finishButton.onclick = function () { refreshReview(failed > 0, fallback, true); };
            finishButton.focus({ preventScroll: true });
          } else {
            refreshReview(failed > 0, fallback, true);
          }
        }
        function run(index, busyCount) {
          if (index >= ids.length) { completed(); return; }
          status('Retrying document ' + (index + 1) + ' of ' + ids.length + '...');
          postAnalysis('retry_failed_ai', ids[index]).then(function (result) {
            if (result.busy) {
              if (busyCount >= 6) {
                failed++;
                problems.push('Document ' + (index + 1) + ': another analysis is still running.');
                run(index + 1, 0);
              } else {
                status('Another tab is analyzing this applicant. Waiting before retrying document ' + (index + 1) + '...');
                window.setTimeout(function () { run(index, busyCount + 1); }, 4000);
              }
              return;
            }
            if (result.fallback_used) fallback = true;
            if (Number(result.processed) > 0 && (!Array.isArray(result.errors) || !result.errors.length)) {
              succeeded++;
            } else {
              failed++;
              var errors = Array.isArray(result.errors) ? result.errors : [];
              problems.push(errors.length ? errors.join('; ') : 'Document ' + (index + 1) + ': extraction did not complete.');
            }
            run(index + 1, 0);
          }).catch(function (error) {
            failed++;
            problems.push('Document ' + (index + 1) + ': ' + error.message);
            run(index + 1, 0);
          });
        }
        run(0, 0);
      });
    }
    if (auto.dataset.autoStart === '1') {
      showOverlay();
      nextDocument();
    }
  }
}());

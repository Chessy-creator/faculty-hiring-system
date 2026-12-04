/* Presentation-only controls for the unified HR intake queues. */
document.addEventListener('DOMContentLoaded', () => {
  const workspace = document.querySelector('[data-intake-queue-workspace]');
  if (!workspace) return;
  const tabs = Array.from(workspace.querySelectorAll('[data-intake-queue-tab]'));
  const panels = Array.from(workspace.querySelectorAll('[data-intake-queue-panel]'));
  const keys = tabs.map(tab => tab.dataset.intakeQueueTab);

  function activate(queue, focus = false) {
    if (!keys.includes(queue)) return;
    tabs.forEach(tab => {
      const active = tab.dataset.intakeQueueTab === queue;
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      if (focus && active) tab.focus();
    });
    panels.forEach(panel => { panel.hidden = panel.dataset.intakeQueuePanel !== queue; });
    if (window.history.replaceState) {
      const url = new URL(window.location.href);
      url.searchParams.set('queue', queue);
      window.history.replaceState(null, '', url.toString());
    }
  }
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', event => {
      event.preventDefault();
      activate(tab.dataset.intakeQueueTab);
    });
    tab.addEventListener('keydown', event => {
      const n = event.key === 'ArrowRight' ? index + 1 : event.key === 'ArrowLeft' ? index - 1 : event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : -1;
      if (n < 0) return;
      event.preventDefault();
      activate(tabs[(n + tabs.length) % tabs.length].dataset.intakeQueueTab, true);
    });
  });
  // Existing invitation filtering remains inside its component; simply prefer
  // actionable records on the first visit when HR has follow-ups.
  const invPanel = workspace.querySelector('[data-intake-queue-panel="invitations"]');
  const attentionCount = Number(workspace.dataset.invitationAttention || 0);
  const invitationFilter = invPanel?.querySelector('[data-inv-filter]');
  if (invitationFilter && attentionCount > 0) {
    invitationFilter.value = 'action';
    invitationFilter.dispatchEvent(new Event('change'));
  }
  // Allow HR to open a draft by clicking its row, while keeping real links
  // available for keyboard access, context-menu actions, and no-JS fallback.
  workspace.addEventListener('click', event => {
    const row = event.target.closest('[data-intake-application-row]');
    if (!row || !workspace.contains(row) || event.defaultPrevented || event.button !== 0 ||
        event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ||
        event.target.closest('a, button, input, select, textarea, label')) return;
    const target = row.dataset.intakeOpenUrl;
    if (target) window.location.assign(target);
  });
  const unknownInput = workspace.querySelector('[data-intake-unknown-search]');
  const unknownRows = Array.from(workspace.querySelectorAll('[data-intake-unknown-row]'));
  const unknownEmpty = workspace.querySelector('[data-intake-unknown-empty]');
  unknownInput?.addEventListener('input', () => {
    const query = unknownInput.value.trim().toLowerCase();
    let shown = 0;
    unknownRows.forEach(row => {
      const matched = !query || (row.dataset.intakeUnknownKey || '').includes(query);
      row.hidden = !matched;
      if (matched) shown++;
    });
    if (unknownEmpty) unknownEmpty.hidden = shown !== 0 || unknownRows.length === 0;
  });


  // Update only the application rows and counts; retain selected tab, search,
  // invitation actions, unclassified messages, and any form HR is editing.
  const body = workspace.querySelector('[data-intake-applications-body]');
  const endpoint = workspace.dataset.intakeQueueEndpoint;
  const refreshMs = 15 * 1000;
  let lastDraftId = Number(workspace.dataset.intakeLatestDraftId || 0);
  let request = null;
  let lastRows = null;

  const cell = (row, value, css = '') => {
    const td = document.createElement('td');
    if (css) td.className = css;
    td.textContent = String(value ?? '');
    row.appendChild(td);
    return td;
  };
  const linkedCell = (row, value, url, css = '') => {
    const td = document.createElement('td');
    const link = document.createElement('a');
    link.href = url;
    link.className = `intake-application-cell-link${css ? ` ${css}` : ''}`;
    link.textContent = String(value ?? '');
    td.appendChild(link);
    row.appendChild(td);
  };
  const renderRows = (rows) => {
    const fragment = document.createDocumentFragment();
    rows.forEach(item => {
      const id = Number(item.id);
      if (!Number.isSafeInteger(id) || id <= 0) return;
      const url = `?id=${id}`;
      const tr = document.createElement('tr');
      tr.className = 'intake-application-row';
      tr.dataset.intakeApplicationRow = '';
      tr.dataset.intakeId = String(id);
      tr.dataset.intakeOpenUrl = url;
      cell(tr, item.received_at);
      linkedCell(tr, item.sender_email, url);
      if (item.duplicate_source) {
        const tag = document.createElement('span');
        tag.className = 'app-duplicate-tag';
        tag.textContent = 'Potential duplicate · ' + item.duplicate_source;
        tag.title = 'Review potential matching application';
        tr.lastElementChild.appendChild(tag);
      }
      linkedCell(tr, item.subject || '(no subject)', url, 'intake-application-subject');
      cell(tr, item.file_count);
      const statusCell = document.createElement('td');
      const status = document.createElement('span');
      status.className = 'intake-queue-status';
      status.textContent = item.status;
      statusCell.appendChild(status);
      tr.appendChild(statusCell);
      const actionCell = document.createElement('td');
      const action = document.createElement('a');
      action.className = 'intake-queue-link';
      action.href = url;
      action.textContent = ['Processed', 'Reserved', 'Excluded'].includes(item.status) ? 'View application' : 'Review application';
      actionCell.appendChild(action);
      tr.appendChild(actionCell);
      fragment.appendChild(tr);
    });
    if (!fragment.childNodes.length) {
      const tr = document.createElement('tr');
      const td = cell(tr, 'No matching applications. Check the filters or sync Outlook to detect new submissions.');
      td.colSpan = 6;
      fragment.appendChild(tr);
    }
    body.replaceChildren(fragment);
  };

  const refreshQueue = () => {
    if (!endpoint || !body || document.visibilityState === 'hidden' || navigator.onLine === false) return Promise.resolve();
    if (request) return request;
    const url = new URL(endpoint, window.location.href);
    const current = new URL(window.location.href);
    url.searchParams.set('q', current.searchParams.get('q') || '');
    url.searchParams.set('status', current.searchParams.get('status') || '');
    request = fetch(url.toString(), {
      method: 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Accept': 'application/json' }
    }).then(async response => {
      if (!response.ok || !(response.headers.get('Content-Type') || '').includes('application/json')) {
        throw new Error('Intake queue refresh failed');
      }
      const data = await response.json();
      if (data.status !== 'ok' || !Array.isArray(data.rows)) throw new Error('Invalid Intake queue response');
      const signature = JSON.stringify(data.rows);
      if (signature !== lastRows) {
        renderRows(data.rows);
        lastRows = signature;
      }
      const review = workspace.querySelector('[data-intake-count="needs_review"]');
      const processed = workspace.querySelector('[data-intake-count="processed"]');
      const appTab = workspace.querySelector('[data-intake-count="application_tab"]');
      if (review) review.textContent = String(data.needs_review);
      if (processed) processed.textContent = String(data.processed);
      if (appTab) appTab.textContent = `${data.needs_review} to review`;
      const newest = Number(data.latest_draft_id);
      if (Number.isSafeInteger(newest) && newest > lastDraftId) {
        lastDraftId = newest;
        workspace.dataset.intakeLatestDraftId = String(newest);
        document.dispatchEvent(new CustomEvent('fhs:intake-queue-updated', {
          detail: { filtered: !!(current.searchParams.get('q') || current.searchParams.get('status')) }
        }));
      }
    }).catch(() => {
      // A temporary read failure must not disrupt HR's open workspace.
    }).finally(() => { request = null; });
    return request;
  };

  // This read-only check is separate from the Microsoft Graph sync
  // cooldown. It also catches imports made by another HR session/tab.
  refreshQueue();
  document.addEventListener('fhs:outlook-sync-finished', () => {
    // If the first queue read raced with Outlook sync, request a fresh read
    // after it completes instead of reusing the older in-flight response.
    if (request) request.finally(refreshQueue);
    else refreshQueue();
  });
  window.setInterval(refreshQueue, refreshMs);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') refreshQueue();
  });
  window.addEventListener('focus', refreshQueue);
});

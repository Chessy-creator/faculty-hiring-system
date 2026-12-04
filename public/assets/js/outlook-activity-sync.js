/* HR-only mailbox check while an authenticated HR page remains open, even in a background tab. */
document.addEventListener('DOMContentLoaded', () => {
  const config = document.getElementById('fhs-outlook-activity-sync');
  if (!config) return;
  const notice = document.getElementById('fhs-outlook-activity-notice');
  const message = notice?.querySelector('[data-activity-message]');
  const link = notice?.querySelector('[data-activity-link]');
  const dismiss = notice?.querySelector('[data-activity-dismiss]');
  const intervalMs = 15 * 1000;
  let running = false;
  let lastCheck = 0;

  // Session storage survives ordinary HR page navigation, but does not retain
  // dismissed errors across browser sessions or change any mailbox sync state.
  const failureStorageKey = `fhs:outlook-activity-failures:v1:${config.dataset.endpoint}`;
  const failureThreshold = 3;
  const failureWindowMs = 30 * 60 * 1000;
  const noticeRepeatMs = 60 * 60 * 1000;
  const emptyFailureState = () => ({ count: 0, lastFailureAt: 0, lastNoticeAt: 0, dismissed: false });
  const loadFailureState = () => {
    try {
      const data = JSON.parse(window.sessionStorage.getItem(failureStorageKey));
      if (data && typeof data === 'object' && Number.isFinite(data.count)
          && Number.isFinite(data.lastFailureAt) && Number.isFinite(data.lastNoticeAt)
          && typeof data.dismissed === 'boolean') return data;
    } catch (error) { /* Storage can be disabled; syncing must still run. */ }
    return emptyFailureState();
  };
  let failureState = loadFailureState();
  const saveFailureState = () => {
    try { window.sessionStorage.setItem(failureStorageKey, JSON.stringify(failureState)); }
    catch (error) { /* A storage error must never block background syncing. */ }
  };
  const clearFailures = () => {
    failureState = emptyFailureState();
    try { window.sessionStorage.removeItem(failureStorageKey); }
    catch (error) { /* Storage can be disabled. */ }
    if (notice?.dataset.kind === 'sync-failure') notice.hidden = true;
  };

  const showNotice = (text, destination, linkText, kind = 'update') => {
    if (!notice || !message || !link) return;
    message.textContent = text;
    notice.dataset.kind = kind;
    link.hidden = !destination;
    if (destination) { link.href = destination; link.textContent = linkText; }
    notice.hidden = false;
  };
  dismiss?.addEventListener('click', () => {
    if (notice?.dataset.kind === 'sync-failure') {
      // Don't repeat a dismissed failure on the next HR page. A subsequent
      // successful sync clears dismissal so a new failure can be reported.
      failureState.dismissed = true;
      saveFailureState();
    }
    if (notice) notice.hidden = true;
  });

  const reportFailure = () => {
    const now = Date.now();
    if (now - failureState.lastFailureAt > failureWindowMs) failureState.count = 0;
    failureState.count += 1;
    failureState.lastFailureAt = now;

    // A single timed-out request should never interrupt HR. Repeated failures
    // still surface, but not on each navigation/focus/periodic check.
    if (failureState.count >= failureThreshold && !failureState.dismissed
        && (!failureState.lastNoticeAt || now - failureState.lastNoticeAt >= noticeRepeatMs)
        && (notice?.hidden || notice?.dataset.kind === 'sync-failure')) {
      failureState.lastNoticeAt = now;
      showNotice('Automatic Outlook sync has failed repeatedly. You can still sync manually.',
        config.dataset.outlookUrl, 'Open Outlook', 'sync-failure');
    }
    saveFailureState();
  };

  document.addEventListener('fhs:intake-queue-updated', event => {
    showNotice(event.detail?.filtered
      ? 'New application received. Intake counts are updated; current search filters may hide it.'
      : 'New application received. Applicant Intake updated automatically.', null, '');
  });

  const check = async () => {
    // Do not skip mailbox synchronization just because HR switches tabs.
    // Browsers may still throttle or suspend background timers.
    if (running || navigator.onLine === false) return;
    if (Date.now() - lastCheck < intervalMs) return;
    running = true;
    lastCheck = Date.now();
    try {
      const response = await fetch(config.dataset.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': config.dataset.csrfToken, 'Accept': 'application/json' },
        cache: 'no-store'
      });
      if (response.status === 401 || response.status === 403) return;
      if (!response.ok) throw new Error('Background sync request failed');
      const result = await response.json();
      if (result.status === 'error') throw new Error('Background sync did not complete');
      if (result.status !== 'synced' && result.status !== 'partial') return;
      clearFailures();
      const onIntakeQueue = config.dataset.page === 'intake' && !!document.querySelector('[data-intake-queue-workspace]');
      document.dispatchEvent(new Event('fhs:outlook-sync-finished'));
      const messages = Number(result.new_messages || 0);
      const drafts = Number(result.new_intake || 0);
      const replies = Number(result.invitation_replies || 0) + Number(result.reschedule_replies || 0);
      const imports = Number(result.imported || 0);
      if (messages || drafts || replies || imports) {
        // The Intake queue displays its own 'updated automatically' notice
        // after refreshing the rows; never instruct HR to reload it.
        if (onIntakeQueue && drafts) return;
        const summary = [
          messages ? `${messages} new email${messages === 1 ? '' : 's'}` : '',
          drafts ? `${drafts} new application draft${drafts === 1 ? '' : 's'}` : '',
          replies ? `${replies} processed ${replies === 1 ? 'reply' : 'replies'}` : ''
        ].filter(Boolean).join(', ');
        showNotice(`Outlook updated: ${summary || 'new application documents imported'}.${result.status === 'partial' ? ' Some items need review.' : ''}`,
          config.dataset.intakeUrl, 'Open Applicant Intake');
      } else if (result.status === 'partial') {
        showNotice('Some Outlook items need attention. Review the mailbox or sync manually.',
          config.dataset.outlookUrl, 'Open Outlook');
      }
    } catch (error) {
      reportFailure();
    } finally {
      running = false;
    }
  };

  // Sidebar navigation to an eligible page causes the next check on arrival.
  check();
  window.setInterval(check, intervalMs);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') check(); });
  window.addEventListener('focus', check);
  window.addEventListener('online', check);
  window.addEventListener('pageshow', check);
});

document.querySelectorAll('[data-confirm-disconnect]').forEach(button => button.addEventListener('click', event => { if (!window.confirm('Disconnect Outlook and delete locally synchronized messages and attachments?')) event.preventDefault(); }));
const applyOutlookSearch = () => {
    const search = document.getElementById('outlook-search');
    if (!search) return;
    const query = search.value.trim().toLocaleLowerCase();
    let shown = 0;
    document.querySelectorAll('#outlook-message-table tbody tr').forEach(row => {
        const match = row.textContent.toLocaleLowerCase().includes(query);
        row.hidden = !match; if (match) shown++;
    });
    const empty = document.getElementById('outlook-no-results'); if (empty) empty.hidden = shown !== 0;
};
document.addEventListener('input', event => { if (event.target.id === 'outlook-search') applyOutlookSearch(); });
// Only replace read-only inbox information; do not disturb a selected message, form, or search.
let outlookRefreshing = false;
const refreshOutlook = async () => {
    if (outlookRefreshing || document.hidden || !document.getElementById('outlook-messages-heading')) return;
    outlookRefreshing = true;
    try {
        const url = new URL(location.href); url.search = '?sync_snapshot=1'; url.hash = '';
        const response = await fetch(url, {credentials:'same-origin', cache:'no-store'});
        if (!response.ok || response.redirected) return;
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const current = document.getElementById('outlook-messages-heading')?.closest('section');
        const incoming = doc.getElementById('outlook-messages-heading')?.closest('section');
        if (current && incoming) {
            const search = current.querySelector('#outlook-search');
            const text = search?.value || ''; const focused = document.activeElement === search;
            // Compare table content, not active search visibility. Replace only on a real data change.
            if (current.querySelector('tbody')?.textContent !== incoming.querySelector('tbody')?.textContent || current.querySelector('.outlook-count')?.textContent !== incoming.querySelector('.outlook-count')?.textContent) {
                current.replaceWith(incoming); const next = document.getElementById('outlook-search');
                if (next) { next.value = text; if (focused) next.focus(); } applyOutlookSearch();
            }
        }
        for (const id of ['outlook-sync-mode','outlook-connection-meta','outlook-last-error']) {
            const a=document.getElementById(id), b=doc.getElementById(id); if (a && b && (a.textContent!==b.textContent || a.hidden!==b.hidden)) a.replaceWith(b);
        }
    } catch (error) { /* Temporary network failure; next check retries. */ }
    finally { outlookRefreshing=false; }
};
document.addEventListener('fhs:outlook-sync-finished', refreshOutlook);
window.setInterval(refreshOutlook, 15000);

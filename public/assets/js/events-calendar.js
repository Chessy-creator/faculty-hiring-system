
document.addEventListener('DOMContentLoaded', function () {
  const dialog = document.getElementById('events-day-dialog');
  const title = document.getElementById('events-dialog-title');
  const list = document.getElementById('events-dialog-list');

  const dateJump = document.getElementById('events-jump-date');
  if (dateJump) dateJump.addEventListener('change', function () {
    const value = dateJump.value;
    if (!/^\d{4}-(0[1-9]|1[0-2])-[0-3]\d$/.test(value)) return;
    // Reuse the existing month query. The day is only a selection highlight;
    // no event dates or scheduling records are modified.
    const url = new URL(window.location.href);
    url.searchParams.set('month', value.slice(0, 7));
    url.searchParams.set('day', value);
    window.location.assign(url.toString());
  });

  if (!dialog || !title || !list) return;

  document.querySelectorAll('.events-day-open, .events-preview, .events-more').forEach(function (button) {
    button.addEventListener('click', function () {
      const day = button.dataset.day;
      const source = document.getElementById('events-data-' + day);

      if (!source) return;

      const date = new Date(day + 'T12:00:00');

      title.textContent = date.toLocaleDateString(undefined, {
        weekday: 'long',
        month: 'long',
        day: 'numeric',
        year: 'numeric'
      });

      list.replaceChildren(
        ...Array.from(source.children, function (node) {
          return node.cloneNode(true);
        })
      );

      if (typeof dialog.showModal === 'function') {
        dialog.showModal();
      } else {
        dialog.setAttribute('open', '');
      }
    });
  });

  dialog.querySelector('.events-dialog-close').addEventListener('click', function () {
    dialog.close();
  });

  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) {
      dialog.close();
    }
  });
});

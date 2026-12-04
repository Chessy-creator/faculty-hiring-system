/* Confirm removal of a term section before submitting the existing server-side form. */
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm-section-removal')) {
        return;
    }
    var subject = form.getAttribute('data-subject') || 'this subject';
    var section = form.getAttribute('data-section') || 'this section';
    var faculty = form.getAttribute('data-faculty') || 'this faculty member';
    if (!window.confirm('Remove ' + subject + ' — ' + section + ' from ' + faculty + '?\n\nThis removes the current-term section assignment.')) {
        event.preventDefault();
    }
});


/* Compact, independently expandable faculty cards with client-side search. */
(function () {
    var search = document.querySelector('[data-fhs-load-search]');
    if (!search) return;

    var cards = Array.from(document.querySelectorAll('[data-fhs-load-faculty]'));
    var count = document.querySelector('[data-fhs-load-count]');
    var noResults = document.querySelector('[data-fhs-load-no-results]');

    function filterFaculty() {
        var query = search.value.toLocaleLowerCase().trim();
        var shown = 0;
        cards.forEach(function (card) {
            var matches = (card.getAttribute('data-search') || '').toLocaleLowerCase().includes(query);
            card.hidden = !matches;
            if (matches) shown += 1;
        });
        if (count) count.textContent = shown + ' of ' + cards.length + ' faculty shown';
        if (noResults) noResults.hidden = shown !== 0;
    }

    function revealFaculty(id) {
        if (!/^faculty-[0-9]+$/.test(id)) return;
        var card = document.getElementById(id);
        if (!card || !card.matches('details[data-fhs-load-faculty]')) return;
        if (card.hidden) {
            search.value = '';
            filterFaculty();
        }
        card.open = true;
    }

    search.addEventListener('input', filterFaculty);
    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element)) return;
        var link = event.target.closest('a[href^="#faculty-"]');
        if (link) revealFaculty((link.getAttribute('href') || '').slice(1));
    });
    window.addEventListener('hashchange', function () { revealFaculty(window.location.hash.slice(1)); });
    filterFaculty();
    revealFaculty(window.location.hash.slice(1));
})();

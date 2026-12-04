/**
 * Module 2 JavaScript Utilities
 */
document.addEventListener('DOMContentLoaded', function() {
    // Quick search filter auto-submit debouncer
    const searchInput = document.querySelector('.applicant-search-input');
    if (searchInput) {
        let timeout = null;
        searchInput.addEventListener('keyup', function() {
            clearTimeout(timeout);
            timeout = setTimeout(function() {
                searchInput.closest('form').submit();
            }, 600);
        });
    }


});

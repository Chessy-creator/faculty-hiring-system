/**
 * Module 6 Client Interactivity
 */
document.addEventListener('DOMContentLoaded', function () {
    // Dynamic row highlight on hover
    const tableRows = document.querySelectorAll('.m6-table tbody tr');
    tableRows.forEach(row => {
        row.addEventListener('mouseenter', () => {
            row.classList.add('ex-row-highlight');
        });
        row.addEventListener('mouseleave', () => {
            row.classList.remove('ex-row-highlight');
        });
    });
});
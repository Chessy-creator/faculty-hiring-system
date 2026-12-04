/* Subject detail interactions; server-side actions and permissions are unchanged. */
document.addEventListener('DOMContentLoaded', function () {
    var statusForm = document.querySelector('[data-subject-status-confirm]');
    if (statusForm) {
        statusForm.addEventListener('submit', function (event) {
            if (!window.confirm('Change this subject status?')) {
                event.preventDefault();
            }
        });
    }

    var search = document.querySelector('[data-faculty-search]');
    var status = document.querySelector('[data-faculty-status]');
    var rows = Array.prototype.slice.call(document.querySelectorAll('[data-faculty-row]'));
    var resultCount = document.querySelector('[data-faculty-count]');
    var empty = document.querySelector('[data-faculty-empty]');
    if (!search || !status || !rows.length) return;

    function updateFacultyRows() {
        var query = search.value.trim().toLocaleLowerCase();
        var selectedStatus = status.value;
        var visible = 0;
        rows.forEach(function (row) {
            var facultyName = (row.dataset.facultyName || '').toLocaleLowerCase();
            var associationStatus = row.dataset.facultyAssociation || '';
            var show = facultyName.includes(query) && (selectedStatus === 'all' || associationStatus === selectedStatus);
            row.hidden = !show;
            if (show) visible += 1;
        });
        if (resultCount) resultCount.textContent = visible + ' of ' + rows.length + ' association record' + (rows.length === 1 ? '' : 's') + ' shown';
        if (empty) empty.hidden = visible !== 0;
    }
    search.addEventListener('input', updateFacultyRows);
    status.addEventListener('change', updateFacultyRows);
});

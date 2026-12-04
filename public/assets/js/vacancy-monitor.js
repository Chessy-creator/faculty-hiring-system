document.addEventListener('DOMContentLoaded', () => {
    // HR official vacancy editor. No database actions are performed by this script.
    const form = document.getElementById('vacancy-form');
    const editor = document.getElementById('vacancy-editor');
    if (form && editor) {
        const pair = document.getElementById('vacancy-pair');
        const position = document.getElementById('vacancy-position');
        const subject = document.getElementById('vacancy-subject');
        const vacancyId = document.getElementById('vacancy-id');
        const editorTitle = document.getElementById('vacancy-editor-title');
        const saveButton = document.getElementById('vacancy-save-button');

        const syncPair = () => {
            const parts = pair.value.split(':');
            position.value = parts[0] || '';
            subject.value = parts[1] || '';
        };
        const newVacancy = () => {
            form.reset();
            vacancyId.value = '';
            editorTitle.textContent = 'Create an official vacancy';
            saveButton.textContent = 'Save vacancy';
            syncPair();
        };
        const reveal = () => {
            editor.open = true;
            editor.scrollIntoView({ behavior: 'smooth', block: 'start' });
        };
        pair.addEventListener('change', syncPair);
        form.addEventListener('submit', syncPair);
        form.addEventListener('reset', () => {
            window.setTimeout(() => {
                vacancyId.value = '';
                editorTitle.textContent = 'Create an official vacancy';
                saveButton.textContent = 'Save vacancy';
                syncPair();
            }, 0);
        });

        document.querySelectorAll('.vacancy-create').forEach(link => {
            link.addEventListener('click', event => {
                event.preventDefault();
                newVacancy();
                reveal();
            });
        });
        document.querySelectorAll('.vacancy-edit').forEach(button => {
            button.addEventListener('click', () => {
                vacancyId.value = button.dataset.id;
                pair.value = button.dataset.position + ':' + button.dataset.subject;
                form.elements.required_slots.value = button.dataset.slots;
                form.elements.priority.value = button.dataset.priority;
                form.elements.status.value = button.dataset.status;
                form.elements.notes.value = button.dataset.notes;
                editorTitle.textContent = 'Edit official vacancy #' + button.dataset.id;
                saveButton.textContent = 'Save changes';
                syncPair();
                reveal();
            });
        });
        document.querySelectorAll('.vacancy-review').forEach(button => {
            button.addEventListener('click', () => {
                newVacancy();
                pair.value = button.dataset.position + ':' + button.dataset.subject;
                syncPair();
                reveal();
            });
        });
    }

    // Program Heads keep the same form fields and server-side department checks.
    const staffingForm = document.getElementById('staffing-request-form');
    if (staffingForm) {
        const pair = document.getElementById('staffing-pair');
        const position = document.getElementById('staffing-position');
        const subject = document.getElementById('staffing-subject');
        const syncPair = () => {
            const values = pair.value.split(':');
            position.value = values[0] || '';
            subject.value = values[1] || '';
        };
        pair.addEventListener('change', syncPair);
        staffingForm.addEventListener('submit', syncPair);
        staffingForm.addEventListener('reset', () => window.setTimeout(syncPair, 0));
        document.querySelectorAll('.vacancy-propose').forEach(button => {
            button.addEventListener('click', () => {
                staffingForm.reset();
                pair.value = button.dataset.position + ':' + button.dataset.subject;
                syncPair();
                staffingForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });
    }

    // Preserve required reasons for rejection, without requiring a note for approval.
    document.querySelectorAll('.vacancy-review-form').forEach(reviewForm => {
        const note = reviewForm.elements.review_note;
        reviewForm.addEventListener('submit', event => {
            const decision = event.submitter && event.submitter.value;
            note.setCustomValidity('');
            if (decision === 'reject' && note.value.trim().length < 5) {
                event.preventDefault();
                note.setCustomValidity('Please explain the rejection (at least 5 characters).');
                note.reportValidity();
            }
        });
        note.addEventListener('input', () => note.setCustomValidity(''));
    });

    // Local display filters. Full vacancies remain loaded; no SQL queries change.
    const filters = document.getElementById('vacancy-filters');
    if (filters) {
        filters.hidden = false;
        const rows = Array.from(document.querySelectorAll('.vacancy-filter-row'));
        const department = document.getElementById('vacancy-filter-department');
        const status = document.getElementById('vacancy-filter-status');
        const priority = document.getElementById('vacancy-filter-priority');
        const search = document.getElementById('vacancy-filter-search');
        const count = document.getElementById('vacancy-filter-count');
        const empty = document.getElementById('vacancy-filter-empty');

        const apply = () => {
            let visible = 0;
            const phrase = search.value.trim().toLowerCase();
            rows.forEach(row => {
                const matches = (!department.value || row.dataset.department === department.value) &&
                    (!status.value || row.dataset.status === status.value) &&
                    (!priority.value || row.dataset.priority === priority.value) &&
                    (!phrase || row.dataset.search.includes(phrase));
                row.hidden = !matches;
                if (matches) visible++;
            });
            count.textContent = visible + ' of ' + rows.length + ' vacancies';
            empty.hidden = rows.length === 0 || visible > 0;
        };
        [department, status, priority].forEach(select => select.addEventListener('change', apply));
        search.addEventListener('input', apply);
        apply();
    }
});

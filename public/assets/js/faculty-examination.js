/* Optional enhancement of the native evidence input. The original file input is submitted. */
(() => {
    'use strict';
    document.querySelectorAll('[data-exam-upload]').forEach(group => {
        const input = group.querySelector('input[type=file]');
        const drop = group.querySelector('[data-exam-drop]');
        const name = group.querySelector('[data-exam-file-name]');
        const status = group.querySelector('[data-exam-file-status]');
        const remove = group.querySelector('[data-exam-remove]');
        const error = group.querySelector('[data-exam-drop-error]');
        if (!input || !drop || !name || !remove || !status || !error) return;
        group.dataset.enhanced = 'true';
        const showError = message => { error.textContent = message; error.hidden = !message; };
        const sync = () => {
            showError('');
            const file = input.files?.[0];
            name.textContent = file ? file.name : 'No file selected';
            remove.hidden = !file;
            status.textContent = file ? `Selected file: ${file.name}` : 'No file selected';
        };
        input.addEventListener('change', sync);
        remove.addEventListener('click', () => {
            input.value = '';
            input.dispatchEvent(new Event('change', {bubbles:true}));
            input.focus();
        });
        // Only intercept the drop when a single-file transfer can be assigned to the native input.
        if (typeof DataTransfer === 'function') {
            drop.addEventListener('dragover', e => { if (Array.from(e.dataTransfer?.types || []).includes('Files')) { e.preventDefault(); drop.classList.add('is-dragging'); } });
            drop.addEventListener('dragleave', () => drop.classList.remove('is-dragging'));
            drop.addEventListener('drop', e => {
                drop.classList.remove('is-dragging');
                if (!e.dataTransfer?.files.length) return;
                e.preventDefault();
                if (e.dataTransfer.files.length !== 1) { showError('Choose one evidence file at a time.'); return; }
                try {
                    const transfer = new DataTransfer();
                    transfer.items.add(e.dataTransfer.files[0]);
                    input.files = transfer.files;
                    input.dispatchEvent(new Event('change', {bubbles:true}));
                } catch (_) { showError('Use the file picker to select evidence.'); }
            });
        }
        input.form?.addEventListener('reset', () => queueMicrotask(sync));
        sync();
    });
    // Phase 3 already sets required on rejection remarks; refresh only touched fields.
    document.querySelectorAll('.fhs-exam-result-form').forEach(form => {
        const result = form.elements.namedItem('result');
        const remarks = form.elements.namedItem('remarks');
        result?.addEventListener('change', () => window.FHSFormValidation?.refresh(remarks));
    });
})();

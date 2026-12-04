'use strict';
document.addEventListener('click', function (event) {
    const open = event.target.closest('[data-request-open]');
    if (open) {
        const dialog = document.getElementById(open.dataset.requestOpen);
        if (!dialog) return;
        const replace = dialog.querySelector('[name="replace_id"]');
        const category = dialog.querySelector('[name="document_type"]');
        if (replace && open.dataset.replaceId) replace.value = open.dataset.replaceId;
        if (category && open.dataset.documentType) {
            const match = Array.from(category.options).some(option => option.value === open.dataset.documentType);
            if (match) category.value = open.dataset.documentType;
        }
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
        return;
    }
    const close = event.target.closest('[data-request-close]');
    if (close) {
        const dialog = close.closest('dialog');
        if (dialog && typeof dialog.close === 'function') dialog.close();
        else if (dialog) dialog.removeAttribute('open');
    }
});
document.addEventListener('change', function (event) {
    if (!event.target.matches('[data-request-replace]')) return;
    const option = event.target.selectedOptions[0];
    const category = event.target.closest('form').querySelector('[name="document_type"]');
    if (category && option && option.dataset.type) {
        const match = Array.from(category.options).some(o => o.value === option.dataset.type);
        if (match) category.value = option.dataset.type;
    }
});

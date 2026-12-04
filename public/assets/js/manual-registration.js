// Exceptional applicant registration: preserve current/permanent address behavior.
(function () {
    const toggle = document.getElementById('permanent_same_as_current');
    const fields = document.getElementById('permanent-address-fields');
    if (!toggle || !fields) return;
    const pairs = [['address_line','permanent_address_line'],['barangay','permanent_barangay'],['city','permanent_city'],['province','permanent_province'],['postal_code','permanent_postal_code'],['country','permanent_country']];
    const sync = () => {
        fields.classList.toggle('ex-display-none-force', toggle.checked);
        if (toggle.checked) pairs.forEach(([from,to]) => {
            const a = document.getElementById(from), b = document.getElementById(to);
            if (a && b) b.value = a.value;
        });
    };
    toggle.addEventListener('change', sync);
    pairs.forEach(([from]) => {
        const el = document.getElementById(from);
        if (el) el.addEventListener('input', sync);
    });
    sync();
})();

// Optional multi-file queue, following the online registration uploader's conventions.
(function () {
    const root = document.querySelector('[data-manual-uploader]');
    if (!root) return;
    const form = root.closest('form');
    const picker = root.querySelector('#manual-documents-picker');
    const input = root.querySelector('[data-manual-document-input]');
    const count = form.querySelector('[data-manual-document-count]');
    const dropzone = root.querySelector('[data-manual-dropzone]');
    const list = root.querySelector('[data-manual-files]');
    const status = root.querySelector('#manual-upload-status');
    const maxFile = Number(root.dataset.maxFile), maxTotal = Number(root.dataset.maxTotal), maxCount = Number(root.dataset.maxCount);
    const categories = JSON.parse(root.dataset.documentTypes);
    const allowed = new Set(['pdf','docx','txt','jpg','jpeg','png']);
    let queue = [];
    const setStatus = (message, error = false) => {
        status.textContent = message;
        status.classList.toggle('is-error', error);
    };
    const bytes = size => size < 1024 ? size + ' B' : size < 1048576 ? (size / 1024).toFixed(1) + ' KB' : (size / 1048576).toFixed(2) + ' MB';
    const limit = size => String(Math.floor(size / 1048576 * 100) / 100) + ' MB';
    const key = file => file.name.normalize('NFC').toLowerCase();
    const sum = entries => entries.reduce((n, entry) => n + entry.file.size, 0);
    function suggestKind(filename) {
        const stem = filename.replace(/\.[^.]*$/, '').replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
        const tokens = stem.split(/[^a-z0-9\u00c0-\u024f]+/).filter(Boolean);
        const has = (...terms) => terms.some(term => tokens.includes(term));
        const found = [];
        if (has('cv','resume','résumé') || /curriculum[\s_-]+vitae/.test(stem)) found.push('resume');
        if (has('tor','transcript')) found.push('tor');
        if (has('prc','license','licence') || /professional[\s_-]+regulation/.test(stem)) found.push('license');
        if (has('cert','certificate','certificates','certification','certifications')) found.push('certificate');
        if (has('diploma','degree')) found.push('diploma');
        if (has('other','additional','supporting')) found.push('other');
        return found.length === 1 ? found[0] : '';
    }
    function check(entries, requireTypes) {
        const errors = [], names = new Set();
        if (entries.length > maxCount) errors.push('Select no more than ' + maxCount + ' documents.');
        if (sum(entries) > maxTotal) errors.push('Combined size cannot exceed ' + limit(maxTotal) + '.');
        entries.forEach(({file, kind}) => {
            if (!file.size || file.size > maxFile) errors.push(file.name + ': maximum ' + limit(maxFile) + ' per non-empty file.');
            if (!allowed.has(file.name.split('.').pop().toLowerCase())) errors.push(file.name + ': unsupported file format.');
            if (new TextEncoder().encode(file.name).length > 250 || /[\\/\x00-\x1f\x7f]/.test(file.name) || !file.name.replace(/\.[^.]*$/, '').trim()) errors.push(file.name + ': invalid filename.');
            if (names.has(key(file))) errors.push('Duplicate filename: ' + file.name + '.');
            names.add(key(file));
            if (requireTypes && !Object.prototype.hasOwnProperty.call(categories, kind)) errors.push('Choose a document type for ' + file.name + '.');
        });
        return errors;
    }
    function sync(entries) {
        const transfer = new DataTransfer();
        entries.forEach(entry => transfer.items.add(entry.file));
        input.files = transfer.files;
        if (input.files.length !== entries.length) throw new Error('File selection could not be synchronized.');
        count.value = String(entries.length);
    }
    function refreshStatus() {
        if (!queue.length) return setStatus('Up to ' + maxCount + ' files · ' + limit(maxTotal) + ' combined.');
        const missing = queue.filter(entry => !entry.kind).length;
        if (missing) return setStatus('Choose a document type for ' + missing + ' unclassified file(s).');
        setStatus(queue.length + ' document(s) ready. Confirm each document type before registration.');
    }
    function render() {
        list.replaceChildren();
        if (!queue.length) {
            const empty = document.createElement('p');
            empty.className = 'web-app-file-empty';
            empty.textContent = 'No documents selected. Supporting documents are optional.';
            list.append(empty);
            return;
        }
        const summary = document.createElement('p');
        summary.className = 'web-app-file-count';
        summary.textContent = queue.length + ' document(s) selected · ' + bytes(sum(queue)) + ' of ' + limit(maxTotal);
        list.append(summary);
        queue.forEach((entry, index) => {
            const item = document.createElement('div');
            item.className = 'web-app-selected-file';
            item.classList.toggle('is-unclassified', !entry.kind);
            const details = document.createElement('div');
            details.className = 'web-app-selected-file-details';
            const filename = document.createElement('strong'); filename.textContent = entry.file.name;
            const hint = document.createElement('small');
            const updateHint = () => {
                hint.textContent = bytes(entry.file.size) + ' · ' + (entry.suggested ? 'Type suggested — please confirm' : entry.kind ? 'Document type selected' : 'Select a document type');
                item.classList.toggle('is-unclassified', !entry.kind);
            };
            updateHint(); details.append(filename, hint);
            const actions = document.createElement('div'); actions.className = 'web-app-file-actions';
            const label = document.createElement('label'); label.className = 'web-app-document-type-label';
            const title = document.createElement('span'); title.textContent = 'Document type';
            const select = document.createElement('select');
            select.name = 'manual_document_types[' + index + ']';
            select.required = true;
            select.setAttribute('aria-label', 'Document type for ' + entry.file.name);
            select.add(new Option('Select document type', ''));
            Object.entries(categories).forEach(([value, name]) => select.add(new Option(name, value)));
            select.value = entry.kind;
            select.addEventListener('change', () => {
                entry.kind = select.value; entry.suggested = false;
                updateHint(); refreshStatus();
            });
            label.append(title, select);
            const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'web-app-remove-file';
            remove.textContent = 'Remove'; remove.setAttribute('aria-label', 'Remove ' + entry.file.name);
            remove.addEventListener('click', () => replaceQueue(queue.filter((_, i) => i !== index)));
            actions.append(label, remove); item.append(details, actions); list.append(item);
        });
    }
    function replaceQueue(next) {
        try { sync(next); }
        catch (_) { setStatus('Unable to update the file selection. Reload the form and select your documents again.', true); return; }
        queue = next; render(); refreshStatus();
    }
    function addFiles(files) {
        if (!files.length) return;
        const next = [...queue, ...files.map(file => { const kind = suggestKind(file.name); return {file, kind, suggested: !!kind}; })];
        const errors = check(next, false);
        if (errors.length) return setStatus('New files were not added. ' + errors.join(' '), true);
        replaceQueue(next);
    }
    try { sync([]); } catch (_) {
        setStatus('This browser does not support the multi-file uploader. Register without documents or use a current browser.', true);
        return;
    }
    picker.disabled = false;
    picker.addEventListener('change', () => { addFiles(Array.from(picker.files)); picker.value = ''; });
    let depth = 0;
    dropzone.addEventListener('dragenter', e => { e.preventDefault(); depth++; dropzone.classList.add('is-dragging'); });
    dropzone.addEventListener('dragover', e => { e.preventDefault(); if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'; });
    dropzone.addEventListener('dragleave', e => { e.preventDefault(); if (--depth <= 0) { depth = 0; dropzone.classList.remove('is-dragging'); } });
    dropzone.addEventListener('drop', e => { e.preventDefault(); depth = 0; dropzone.classList.remove('is-dragging'); addFiles(Array.from(e.dataTransfer?.files || [])); });
    form.addEventListener('submit', e => {
        const errors = check(queue, true);
        try { sync(queue); } catch (_) { errors.push('The document selection could not be synchronized. Reload the form and select your files again.'); }
        if (errors.length) { e.preventDefault(); setStatus(errors.join(' '), true); status.scrollIntoView({block:'nearest'}); }
    });
    form.addEventListener('reset', () => queueMicrotask(() => replaceQueue([])));
})();

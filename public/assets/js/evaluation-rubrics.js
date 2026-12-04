(() => {
    const editor = document.querySelector('[data-rubric-editor]');
    if (editor) {
        const body = editor.querySelector('[data-rubric-rows]');
        let next = body.rows.length;
        editor.addEventListener('click', e => {
            const remove = e.target.closest('[data-remove-row]');
            if (remove) {
                if (body.rows.length <= 1) { window.alert('At least one criterion is required.'); return; }
                remove.closest('tr').remove();
            }
            if (e.target.closest('[data-add-row]')) {
                if (body.rows.length >= 60) { window.alert('A maximum of 60 criteria is supported.'); return; }
                const tr = body.insertRow();
                for (const [key, label, max] of [['category','Category',150],['name','Criterion name',150],['description','Guidelines',500]]) {
                    const field = document.createElement(key === 'description' ? 'textarea' : 'input');
                    field.className = 'm5-input'; field.name = `rows[${next}][${key}]`;
                    field.setAttribute('aria-label', label); field.maxLength = max; field.required = key !== 'description';
                    if (key === 'description') field.rows = 2;
                    tr.insertCell().append(field);
                }
                const button = document.createElement('button');button.type = 'button';button.className = 'm5-btn m5-btn-secondary m5-btn-sm';button.dataset.removeRow = '';button.textContent = 'Remove';tr.insertCell().append(button);next++;tr.querySelector('input').focus();
            }
        });
    }
    const MAX_BYTES = 5 * 1024 * 1024;
    const TYPES = ['application/pdf', 'image/jpeg', 'image/png'];
    const EXTENSIONS = { pdf: TYPES[0], jpg: TYPES[1], jpeg: TYPES[1], png: TYPES[2] };
    function readable(text) {
        return text.trim().length >= 20;
    }
    async function withOcr(task, progress) {
        if (!window.Tesseract || typeof window.Tesseract.createWorker !== 'function') {
            throw new Error('Browser OCR unavailable');
        }
        progress('Preparing browser OCR…');
        const worker = await window.Tesseract.createWorker('eng', 1);
        try { return await task(worker); }
        finally { await worker.terminate(); }
    }
    async function recognize(worker, canvas) {
        const result = await worker.recognize(canvas);
        const text = (result?.data?.text || '').trim();
        if (!readable(text)) throw new Error('OCR could not read enough text');
        return text;
    }
    async function textFromImage(blob, progress) {
        const url = URL.createObjectURL(blob);
        const img = new Image();
        let canvas;
        try {
            img.src = url;
            await img.decode();
            if (!img.naturalWidth || !img.naturalHeight || img.naturalWidth > 12000 || img.naturalHeight > 12000 || img.naturalWidth * img.naturalHeight > 40000000) {
                throw new Error('Image dimensions too large');
            }
            const scale = Math.min(1, 4000 / Math.max(img.naturalWidth, img.naturalHeight));
            canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
            const ctx = canvas.getContext('2d', {willReadFrequently: true});
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            return await withOcr(async worker => {
                progress('Recognizing image text…');
                return await recognize(worker, canvas);
            }, progress);
        } finally {
            URL.revokeObjectURL(url);
            if (canvas) { canvas.width = 0; canvas.height = 0; }
        }
    }
    async function textFromPdf(blob, workerSrc, progress) {
        if (!window.pdfjsLib) throw new Error('PDF reader unavailable');
        window.pdfjsLib.GlobalWorkerOptions.workerSrc = workerSrc;
        const pdf = await window.pdfjsLib.getDocument({data: new Uint8Array(await blob.arrayBuffer()), isEvalSupported: false}).promise;
        try {
            if (pdf.numPages > 40) throw new Error('Too many pages; upload a shorter rubric');
            const chunks = [], scans = [];
            for (let n = 1; n <= pdf.numPages; n++) {
                progress(`Reading PDF page ${n} of ${pdf.numPages}…`);
                const page = await pdf.getPage(n);
                try {
                    const content = await page.getTextContent();
                    const text = content.items.map(item => (item.str || '') + (item.hasEOL ? '\n' : ' ')).join('').trim();
                    chunks[n-1] = text;
                    // Check each page separately so mixed text/scanned documents are supported.
                    if (text.length < 120 || text.split(/\s+/).filter(Boolean).length < 20) scans.push(n);
                } finally { page.cleanup(); }
            }
            if (scans.length) {
                await withOcr(async worker => {
                    for (const n of scans) {
                        progress(`Recognizing scanned PDF page ${n} of ${pdf.numPages}…`);
                        const page = await pdf.getPage(n);
                        const original = page.getViewport({scale: 1});
                        const scale = Math.min(2, 4000 / Math.max(original.width, original.height));
                        const viewport = page.getViewport({scale});
                        const canvas = document.createElement('canvas');
                        try {
                            canvas.width = Math.max(1, Math.ceil(viewport.width)); canvas.height = Math.max(1, Math.ceil(viewport.height));
                            await page.render({canvasContext: canvas.getContext('2d', {willReadFrequently: true}), viewport}).promise;
                            const result = await worker.recognize(canvas);
                            const text = (result?.data?.text || '').trim();
                            if (readable(text) && text.length >= chunks[n-1].length) chunks[n-1] = text;
                            else if (!readable(chunks[n-1])) throw new Error(`Unable to read page ${n}`);
                        } finally { canvas.width = 0; canvas.height = 0; page.cleanup(); }
                    }
                }, progress);
            }
            return chunks.join('\n\n').trim();
        } finally { await pdf.destroy(); }
    }
    const extractionForms = document.querySelectorAll('[data-rubric-extract]');
    if (!extractionForms.length) return;
    // Use a native modal so the entire page, including the sidebar, is inert.
    const modal = document.createElement('dialog');
    modal.className = 'rubric-analysis-overlay';
    modal.setAttribute('aria-labelledby', 'rubric-analysis-title');
    modal.setAttribute('aria-describedby', 'rubric-analysis-description');
    modal.innerHTML = `<div class="rubric-analysis-dialog">
        <span class="rubric-analysis-spinner" aria-hidden="true"></span>
        <span class="rubric-analysis-eyebrow">EVALUATION TOOLS · RUBRIC ANALYSIS</span>
        <h2 id="rubric-analysis-title">Preparing evaluation rubric</h2>
        <p id="rubric-analysis-description">The system is reading your evaluation tool and extracting its criteria for review.</p>
        <div class="rubric-analysis-progress" aria-hidden="true"><span></span></div>
        <p class="rubric-analysis-status" role="status" aria-live="polite">Starting rubric analysis…</p>
        <p class="rubric-analysis-note">This screen will become available when processing finishes. Please keep this tab open.</p>
    </div>`;
    document.body.append(modal);
    const modalStatus = modal.querySelector('.rubric-analysis-status');
    modal.addEventListener('cancel', event => event.preventDefault());
    function showModal(message) {
        modalStatus.textContent = message;
        if (!modal.open) modal.showModal();
        document.body.classList.add('rubric-analysis-running');
    }
    function hideModal() {
        if (modal.open) modal.close();
        document.body.classList.remove('rubric-analysis-running');
    }
    for (const form of extractionForms) {
        let ready = false, busy = false, submitted = false;
        const status = form.querySelector('.rubric-extract-status');
        const progress = message => {
            if (status) status.textContent = message;
            if (modal.open) modalStatus.textContent = message;
        };
        const reset = () => { busy = false; ready = false; submitted = false; hideModal(); };
        const beginSubmission = event => {
            submitted = true; busy = true;
            showModal('Gemini is extracting rubric criteria…');
            // Another form-validation listener may still cancel the native POST.
            setTimeout(() => { if (event.defaultPrevented) reset(); }, 0);
        };
        window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
        const text = form.querySelector('[name=pdf_text]');
        const fileInput = form.querySelector('input[type=file]');
        if (fileInput) fileInput.addEventListener('change', () => { text.value = ''; progress(''); });
        const sourceSelect = form.querySelector('[data-source-select]');
        if (sourceSelect) sourceSelect.addEventListener('change', () => { text.value = ''; progress(''); });
        form.addEventListener('submit', async e => {
            if (ready) { beginSubmission(e); return; }
            if (busy) { e.preventDefault(); return; }
            const submitter = e.submitter;
            const upload = form.hasAttribute('data-upload-form');
            const file = fileInput?.files[0];
            let mime = '';
            if (upload) {
                mime = EXTENSIONS[file?.name.split('.').pop().toLowerCase()] || '';
                if (!file || !file.size || file.size > MAX_BYTES || !TYPES.includes(mime) || (file.type && file.type !== mime && file.type !== 'application/octet-stream')) {
                    e.preventDefault(); progress('Select a valid PDF, JPG, JPEG or PNG file up to 5 MB.'); return;
                }
                if (submitter?.value !== 'upload_extract') return;
            } else { mime = sourceSelect?.selectedOptions[0]?.dataset.mime || ''; }
            if (!form.querySelector('[name=blank_tool]').checked) { e.preventDefault(); window.alert('Confirm that this is a blank institutional tool before AI extraction.'); return; }
            if (text.value.trim()) { beginSubmission(e); return; }
            e.preventDefault(); busy = true; submitted = false;
            showModal('Preparing evaluation tool…');
            // Lock controls while OCR is running, then restore them before submitting.
            const controls = Array.from(form.querySelectorAll('input, select, textarea, button')).filter(el => !el.disabled);
            controls.forEach(el => { el.disabled = true; });
            try {
                let blob = file;
                if (!blob) {
                    const url = sourceSelect.selectedOptions[0].dataset.url;
                    const response = await fetch(url,{credentials:'same-origin'});
                    if (!response.ok) throw new Error('Source file unavailable');
                    blob = await response.blob();
                    if (blob.type !== mime) throw new Error('Unexpected source format');
                }
                if (!TYPES.includes(mime) || !blob.size || blob.size > MAX_BYTES) throw new Error('Invalid file');
                const extracted = mime === 'application/pdf' ? await textFromPdf(blob, form.dataset.worker, progress) : await textFromImage(blob, progress);
                if (!readable(extracted) || new TextEncoder().encode(extracted).length > 100000) throw new Error('Extracted text is empty or too long');
                text.value = extracted;
                progress('Submitting extracted text for AI analysis…');
            } catch (error) {
                text.value = '';
                if (!upload && mime !== 'application/pdf') {
                    progress('Image OCR unsuccessful. Retry with a clear image or paste the rubric text manually.');
                    reset();
                    return;
                }
                progress(mime === 'application/pdf' ? 'Browser extraction unavailable; trying server PDF text extraction.' : 'Image OCR unsuccessful. Saving the tool; you can retry or paste its text.');
            } finally {
                controls.forEach(el => { el.disabled = false; });
                busy = false;
            }
            ready = true;
            try { form.requestSubmit(submitter || undefined); }
            finally {
                ready = false;
                // Native constraint validation may prevent the second submit event.
                if (!submitted) reset();
            }
        });
    }
})();

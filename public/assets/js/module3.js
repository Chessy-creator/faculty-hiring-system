/**
 * Module 3 Frontend Interactivity & Loading Animation Handlers
 */

document.addEventListener('DOMContentLoaded', function() {
    // Dropzone File Preview Handler
    const fileInput = document.getElementById('document_file');
    const filePreview = document.getElementById('filePreview');

    if (fileInput && filePreview) {
        fileInput.addEventListener('change', function() {
            if (this.files && this.files[0]) {
                const file = this.files[0];
                const sizeKb = (file.size / 1024).toFixed(2);
                filePreview.innerHTML = `
                    <div class="u-ex-a563f0dbaf">
                        📄 <strong>${file.name}</strong> (${sizeKb} KB)
                    </div>
                `;
            }
        });
    }

    // Upload PDFs with browser-side text extraction first, using OCR only when
    // the PDF has little/no embedded text. If either library fails, the existing
    // server-side Gemini PDF path remains the fallback.
    const uploadForm = document.getElementById('uploadForm');
    if (uploadForm) {
        uploadForm.addEventListener('submit', async function(event) {
            const autoExtractCheck = uploadForm.querySelector('input[name="auto_extract"]');
            const fileInput = document.getElementById('document_file');
            const file = fileInput && fileInput.files ? fileInput.files[0] : null;

            if (uploadForm.dataset.extractionPrepared === '1') return;

            if (!autoExtractCheck || !autoExtractCheck.checked) {
                showExtractionLoading(
                    'Uploading Document...',
                    'Saving file securely to applicant profile...'
                );
                return;
            }

            showExtractionLoading(
                'Preparing Document...',
                'Checking for embedded PDF text before using OCR if needed...'
            );

            if (file && (file.type === 'application/pdf' || /\.pdf$/i.test(file.name))) {
                event.preventDefault();

                const textField = document.getElementById('browser_extracted_text');

                try {
                    const result = await extractPdfTextInBrowser(file, function(message) {
                        const subtitle = document.querySelector('#m3LoadingOverlay .m3-loading-subtitle');
                        if (subtitle) subtitle.textContent = message;
                    });

                    if (result && result.text && result.text.trim().length >= 40) {
                        textField.value = result.text.slice(0, 60000);
                    } else {
                        textField.value = '';
                    }
                } catch (error) {
                    // Do not block upload because browser parsing/OCR is unavailable.
                    textField.value = '';
                    console.warn('Browser PDF extraction unavailable; using server fallback.', error);
                }

                uploadForm.dataset.extractionPrepared = '1';
                const subtitle = document.querySelector('#m3LoadingOverlay .m3-loading-subtitle');
                if (subtitle) {
                    subtitle.textContent = textField.value
                        ? 'Text prepared. Uploading document for qualification analysis...'
                        : 'Browser extraction was unavailable. Uploading for the existing PDF analysis fallback...';
                }
                HTMLFormElement.prototype.submit.call(uploadForm);
                return;
            }

            showExtractionLoading(
                'Analyzing Document Content...',
                'Extracting educational degrees, licenses, and experience records. Please wait...'
            );
        });
    }

    // Attach Submission Trigger to Manual Analysis Form
    const extractForm = document.getElementById('extractForm');
    if (extractForm) {
        extractForm.addEventListener('submit', function() {
            showExtractionLoading(
                'Analyzing Credentials...',
                'Parsing qualification details from document. This may take a few seconds...'
            );
        });
    }
});

/**
 * Extract text from a PDF in the user's browser.
 * PDF.js is preferred for normal PDFs; Tesseract.js OCR is used when embedded
 * text is insufficient. Returns null/throws on failure so PHP/Gemini can fall back.
 */
async function extractPdfTextInBrowser(file, onProgress) {
    if (!window.pdfjsLib) {
        throw new Error('PDF.js did not load.');
    }

    window.pdfjsLib.GlobalWorkerOptions.workerSrc =
        'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

    const pdf = await window.pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
    const pageTexts = [];
    let totalCharacters = 0;

    for (let pageNumber = 1; pageNumber <= pdf.numPages; pageNumber++) {
        if (onProgress) onProgress('Reading embedded PDF text (page ' + pageNumber + ' of ' + pdf.numPages + ')...');
        const page = await pdf.getPage(pageNumber);
        const content = await page.getTextContent();
        const text = content.items
            .map(function(item) { return typeof item.str === 'string' ? item.str : ''; })
            .filter(Boolean)
            .join(' ')
            .replace(/[ \t]+/g, ' ')
            .trim();
        pageTexts.push(text);
        totalCharacters += text.length;
        page.cleanup();
    }

    const embeddedText = pageTexts.join('\n\n').trim();
    const wordCount = embeddedText ? embeddedText.split(/\s+/).filter(Boolean).length : 0;

    // Use OCR only if the PDF has no meaningful text layer.
    if (totalCharacters >= 120 && wordCount >= 20) {
        return { text: embeddedText, method: 'pdfjs-text' };
    }

    if (!window.Tesseract || typeof window.Tesseract.createWorker !== 'function') {
        throw new Error('Tesseract.js did not load for scanned PDF OCR.');
    }

    if (onProgress) onProgress('No usable text layer found. Starting browser OCR...');
    const worker = await window.Tesseract.createWorker('eng', 1);
    const ocrPages = [];

    try {
        for (let pageNumber = 1; pageNumber <= pdf.numPages; pageNumber++) {
            if (onProgress) onProgress('Recognizing scanned text (page ' + pageNumber + ' of ' + pdf.numPages + ')...');
            const page = await pdf.getPage(pageNumber);
            const viewport = page.getViewport({ scale: 1.5 });
            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d', { willReadFrequently: true });
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);

            await page.render({ canvasContext: context, viewport: viewport }).promise;
            const result = await worker.recognize(canvas);
            ocrPages.push((result && result.data && result.data.text) ? result.data.text.trim() : '');

            canvas.width = 0;
            canvas.height = 0;
            page.cleanup();
        }
    } finally {
        await worker.terminate();
    }

    const ocrText = ocrPages.filter(Boolean).join('\n\n').trim();
    if (ocrText.length < 40) {
        throw new Error('OCR did not produce enough readable text.');
    }

    return { text: ocrText, method: 'tesseract-ocr' };
}

function toggleModal(modalId) {
    const modal = document.getElementById(modalId);
    if (!modal) return;

    const currentDisplay = window.getComputedStyle(modal).display;
    if (currentDisplay === 'none') {
        modal.classList.remove('ex-display-none-force'); modal.classList.add('ex-display-flex-force');
    } else {
        modal.classList.remove('ex-display-flex-force'); modal.classList.add('ex-display-none-force');
    }
}

function showExtractionLoading(titleText, subtitleText) {
    const overlay = document.getElementById('m3LoadingOverlay');
    if (!overlay) return;

    if (titleText) {
        const titleEl = overlay.querySelector('.m3-loading-title');
        if (titleEl) titleEl.textContent = titleText;
    }
    if (subtitleText) {
        const subEl = overlay.querySelector('.m3-loading-subtitle');
        if (subEl) subEl.textContent = subtitleText;
    }

    overlay.classList.add('active');
}
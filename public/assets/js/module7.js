/**
 * Module 7 - Reports & Decision Support JS
 */

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

document.addEventListener('DOMContentLoaded', function() {
    console.log('Module 7 Reporting Engine Initialized.');
});


/**
 * Display report content in a reusable modal.
 * Module 7 previously called showModal(), but that helper does not exist in
 * the existing application. Keep the implementation local to Module 7 so no
 * other module or workflow behavior is changed.
 */
function showRubricModal(title, content) {
    let modal = document.getElementById('module7-rubric-modal');

    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'module7-rubric-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'module7-rubric-modal-title');
        modal.classList.add('module7-rubric-overlay');

        modal.innerHTML = `
            <div class="u-ex-8c53b697f1">
                <div class="u-ex-883a6a2398">
                    <h3 id="module7-rubric-modal-title" class="u-ex-d760c8d875"></h3>
                    <button type="button" id="module7-rubric-modal-close" aria-label="Close rubric breakdown" class="u-ex-9a0d29a611">&times;</button>
                </div>
                <div id="module7-rubric-modal-body" class="u-ex-130e0e793b"></div>
            </div>
        `;

        document.body.appendChild(modal);

        const closeModal = () => {
            modal.classList.add('ex-display-none-force');
        };

        modal.querySelector('#module7-rubric-modal-close').addEventListener('click', closeModal);
        modal.addEventListener('click', function (event) {
            if (event.target === modal) closeModal();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.classList.contains('ex-display-none-force')) closeModal();
        });
    }

    modal.querySelector('#module7-rubric-modal-title').textContent = title;
    modal.querySelector('#module7-rubric-modal-body').innerHTML = content;
    modal.classList.remove('ex-display-none-force');
}

/**
 * View Detailed Evaluation Rubric Breakdown in Modal
 */
function viewRubricModal(teachingDemoId) {
    if (!teachingDemoId) return;

    const endpoint = document.querySelector('script[data-rubric-endpoint]')?.dataset.rubricEndpoint;
    if (!endpoint) {
        console.error('Rubric report endpoint was not configured.');
        return;
    }
    const url = new URL(endpoint, window.location.href);
    url.searchParams.set('action', 'rubric_details');
    url.searchParams.set('demo_id', String(teachingDemoId));
    fetch(url.toString())
        .then(response => response.json())
        .then(data => {
            if (data && data.length > 0) {
                let content = '<table class="report-table"><thead><tr><th>Criterion</th><th>Max Score</th><th>Score Awarded</th><th>Remarks</th></tr></thead><tbody>';
                data.forEach(item => {
                    content += `<tr>
                        <td>${escapeHtml(item.criterion_name)}</td>
                        <td>${escapeHtml(item.max_score)}</td>
                        <td><strong>${escapeHtml(item.score)}</strong></td>
                        <td>${escapeHtml(item.remarks || '-')}</td>
                    </tr>`;
                });
                content += '</tbody></table>';

                showRubricModal('Teaching Demo Rubric Breakdown', content);
            } else {
                alert('No detailed rubric scores found for this demonstration.');
            }
        })
        .catch(err => {
            console.error('Error fetching rubric details:', err);
        });
}
/**
 * Module 4 - Client Interactivity Script
 */
document.addEventListener('DOMContentLoaded', () => {
    // Auto-dismiss alert notifications after 5 seconds
    const alerts = document.querySelectorAll('.m4-alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.classList.add('ex-fade-out');
            alert.classList.add('ex-fade-out-active');
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });
});
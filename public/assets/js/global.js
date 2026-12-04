/* Shared application interactions. Keep behavior out of PHP templates. */
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.alert').forEach((alert) => {
        window.setTimeout(() => alert.classList.add('is-dismissed'), 5000);
    });


});

/* Modal helpers used by existing module templates. */
function openModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.classList.add('active');
}
function closeModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.classList.remove('active');
}

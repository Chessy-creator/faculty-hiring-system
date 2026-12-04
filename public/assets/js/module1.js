// public/assets/js/module1.js
function togglePasswordVisibility(fieldId) {
    const passwordInput = document.getElementById(fieldId);
    if (!passwordInput) return;

    const btn = passwordInput.nextElementSibling;
    if (passwordInput.type === 'password') {
        passwordInput.type = 'text';
        if (btn) btn.textContent = 'Hide';
    } else {
        passwordInput.type = 'password';
        if (btn) btn.textContent = 'Show';
    }
}
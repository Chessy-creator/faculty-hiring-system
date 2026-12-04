(function () {
    'use strict';
    document.querySelectorAll('[data-copy-guest]').forEach(button => {
        button.addEventListener('click', async () => {
            const input = button.parentElement.querySelector('input');
            try {
                if (!navigator.clipboard || !window.isSecureContext) throw new Error('Clipboard unavailable');
                await navigator.clipboard.writeText(input.value);
                button.textContent = 'Copied';
            } catch (_) {
                input.focus(); input.select();
                let copied = false;
                try { copied = document.execCommand('copy'); } catch (_) {}
                button.textContent = copied ? 'Copied' : 'Select and copy';
            }
        });
    });
    const openForm = document.getElementById('guest-link-open');
    if (openForm && /^[a-f0-9]{64}$/.test(location.hash.slice(1))) {
        openForm.elements.token.value = location.hash.slice(1);
        history.replaceState(null, '', location.pathname + location.search);
        openForm.submit();
    }
})();

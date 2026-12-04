/* Shared confirmation and account management dialogs. No authentication logic lives in the browser. */
(() => {
    'use strict';

    const dialogs = {
        logout: document.getElementById('fhsLogoutDialog'),
        profile: document.getElementById('fhsProfileDialog')
    };
    let active = null;
    let previousFocus = null;
    let profileLoad = 0;

    function focusableIn(dialog) {
        return Array.from(dialog.querySelectorAll('button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), a[href], textarea:not([disabled])'))
            .filter(el => !el.closest('[hidden]') && el.getAttribute('tabindex') !== '-1');
    }

    function openDialog(dialog) {
        if (!dialog) return;
        if (active) closeDialog();
        previousFocus = document.activeElement;
        active = dialog;
        dialog.classList.add('active');
        dialog.setAttribute('aria-hidden', 'false');
        document.body.classList.add('fhs-account-dialog-open');
        (focusableIn(dialog)[0] || dialog.querySelector('[role="dialog"]')).focus();
    }

    function closeDialog() {
        if (!active) return;
        const dialog = active;
        if (dialog === dialogs.profile) profileLoad++;
        active = null;
        dialog.classList.remove('active');
        dialog.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('fhs-account-dialog-open');
        if (previousFocus && document.contains(previousFocus)) previousFocus.focus();
        previousFocus = null;
    }

    function profileMessage(message, type = 'error') {
        const target = dialogs.profile?.querySelector('.fhs-profile-message');
        if (!target) return;
        target.hidden = !message;
        target.textContent = message || '';
        target.classList.toggle('is-success', type === 'success');
    }

    async function openProfile() {
        const dialog = dialogs.profile;
        if (!dialog) return;
        openDialog(dialog);
        const thisLoad = ++profileLoad;
        const form = document.getElementById('fhsProfileForm');
        const legacy = document.getElementById('fhsLegacyPassword');
        form.querySelector('button[type="submit"]').disabled = true;
        legacy.hidden = true;
        profileMessage('Loading profile information…', 'success');
        try {
            const endpoint = dialog.dataset.profileEndpoint;
            const response = await fetch(endpoint + '?modal=1', {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store'
            });
            if (!response.ok || response.redirected) throw new Error('Unable to load your profile. Please check your session and try again.');
            const data = await response.json();
            if (thisLoad !== profileLoad || active !== dialog) return;
            form.elements.first_name.value = data.first_name || '';
            form.elements.last_name.value = data.last_name || '';
            dialog.querySelector('#fhsEmail').value = data.email || '';
            dialog.querySelector('#fhsRole').value = data.role_name || '';
            form.elements._csrf_token.value = data.csrf_token || '';
            legacy.hidden = data.legacy_password !== true;
            dialog.querySelector('#fhsLegacyPasswordForm').reset();
            legacy.querySelector('[name="_csrf_token"]').value = data.csrf_token || '';
            profileMessage('');
            form.querySelector('button[type="submit"]').disabled = false;
            form.elements.first_name.focus();
        } catch (error) {
            if (thisLoad === profileLoad && active === dialog) profileMessage(error.message || 'Unable to load profile.');
        }
    }

    async function submitProfileForm(form) {
        const button = form.querySelector('button[type="submit"]');
        if (button.disabled) return;
        button.disabled = true;
        profileMessage('Saving changes…', 'success');
        try {
            // This form contains only small text fields. Use a normal URL-encoded
            // POST instead of multipart/form-data for reliable PHP form parsing.
            const body = new URLSearchParams(new FormData(form)).toString();
            // The form contains a hidden input named "action" for PHP routing.
            // In HTML forms, that named control may shadow the form.action URL
            // property, causing fetch() to request an invalid path (HTTP 404).
            const actionAttribute = form.getAttribute('action');
            if (!actionAttribute) throw new Error('The profile save URL is not configured.');
            const endpoint = new URL(actionAttribute, document.baseURI);
            if (endpoint.origin !== window.location.origin) {
                throw new Error('The profile save URL does not belong to this site.');
            }
            const response = await fetch(endpoint.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body
            });
            if (response.redirected) throw new Error('Your session may have expired. Please sign in again.');
            const contentType = (response.headers.get('content-type') || '').toLowerCase();
            if (!contentType.includes('application/json')) {
                const status = response.status;
                if (status === 401 || status === 403) {
                    throw new Error('Your session or permission has expired. Please sign in again.');
                }
                throw new Error('Profile save returned HTTP ' + status + ' instead of JSON. Please check the PHP/Apache error log if the problem continues.');
            }
            let data;
            try {
                data = await response.json();
            } catch (_) {
                throw new Error('The profile endpoint returned invalid JSON (HTTP ' + response.status + '). Please check the PHP/Apache error log.');
            }
            if (!response.ok || !data.success) {
                profileMessage(data.message || 'Your changes could not be saved.');
                return;
            }
            profileMessage(data.message || 'Profile updated.', 'success');
            if (form.id === 'fhsProfileForm') {
                const first = form.elements.first_name.value.trim();
                const last = form.elements.last_name.value.trim();
                const name = document.querySelector('.sidebar-user-name');
                const initials = document.querySelector('.sidebar-user-avatar');
                if (name) name.textContent = first + ' ' + last;
                if (initials) initials.textContent = (first.charAt(0) + last.charAt(0)).toUpperCase();
            } else {
                form.reset();
            }
        } catch (error) {
            profileMessage(error instanceof Error ? error.message : 'Unable to save your profile. Please try again.');
        } finally {
            button.disabled = false;
        }
    }

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-fhs-logout-open], [data-fhs-profile-open]');
        if (trigger) {
            event.preventDefault();
            if (trigger.matches('[data-fhs-logout-open]')) openDialog(dialogs.logout);
            else openProfile();
            return;
        }
        if (!active) return;
        if (event.target === active || event.target.closest('[data-fhs-dialog-close]')) closeDialog();
    });

    document.addEventListener('keydown', (event) => {
        if (!active) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeDialog();
            return;
        }
        if (event.key !== 'Tab') return;
        const items = focusableIn(active);
        if (!items.length) return;
        const first = items[0], last = items[items.length - 1];
        if (event.shiftKey && (document.activeElement === first || !active.contains(document.activeElement))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (document.activeElement === last || !active.contains(document.activeElement))) {
            event.preventDefault();
            first.focus();
        }
    });

    for (const id of ['fhsProfileForm', 'fhsLegacyPasswordForm']) {
        const form = document.getElementById(id);
        if (form) form.addEventListener('submit', (event) => {
            event.preventDefault();
            submitProfileForm(form);
        });
    }
})();

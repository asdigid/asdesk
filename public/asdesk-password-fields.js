(() => {
    'use strict';
    const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%_-+=';
    function generatePassword(cryptoSource = crypto) {
        if (!cryptoSource?.getRandomValues) throw new Error('Secure password generation is unavailable.');
        const limit = 256 - (256 % alphabet.length);
        let result = '';
        while (result.length < 24) {
            for (const value of cryptoSource.getRandomValues(new Uint8Array(48))) {
                if (value < limit && result.length < 24) result += alphabet[value % alphabet.length];
            }
        }
        return result;
    }
    if (typeof module !== 'undefined' && module.exports) module.exports = { generatePassword };
    if (typeof document === 'undefined') return;
    if (window.asdigPasswordFieldsInitialized) return;
    window.asdigPasswordFieldsInitialized = true;
    document.addEventListener('change', event => {
        const packages = event.target;
        if (!packages.matches('[data-create-account-form] select[name="hosting_package_id"]')) return;
        const backups = packages.form.querySelector('[data-reseller-backup]');
        if (!backups) return;
        const allowed = packages.selectedOptions[0]?.dataset.scheduledBackup !== '0';
        if (!allowed && !backups.disabled) backups.dataset.previous = String(backups.checked);
        if (allowed && backups.disabled) backups.checked = backups.dataset.previous !== 'false';
        backups.disabled = !allowed;
    });
    function updateMatch(fields) {
        const status = fields?.querySelector('[data-account-password-match]');
        if (!status) return;
        const password = fields.querySelector('[name="password"]');
        const confirmation = fields.querySelector('[name="password_confirmation"]');
        const mark = fields.querySelector('[data-account-password-mark]');
        const show = !confirmation.disabled && confirmation.value !== '';
        const matches = password.value === confirmation.value;
        const message = show ? (matches ? 'Passwords match.' : 'Passwords do not match.') : '';
        confirmation.setCustomValidity(show && !matches ? message : '');
        if (show && !matches) confirmation.setAttribute('aria-invalid', 'true');
        else confirmation.removeAttribute('aria-invalid');
        mark.hidden = !show;
        mark.dataset.match = String(matches);
        mark.textContent = matches ? '✓' : '×';
        if (status.textContent !== message) status.textContent = message;
    }
    for (const eventName of ['input', 'change']) {
        document.addEventListener(eventName, (event) => {
            if (!event.target.matches('[name="password"], [name="password_confirmation"]')) return;
            updateMatch(event.target.closest('[data-password-fields]'));
        });
    }
    document.addEventListener('change', (event) => {
        const checkbox = event.target;
        if (!checkbox.matches('[data-password-reveal-all]')) return;
        const fields = checkbox.closest('[data-password-fields]');
        for (const input of fields?.querySelectorAll('[data-password-reveal-field]') ?? []) {
            input.type = checkbox.checked ? 'text' : 'password';
        }
    });
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-password-generate], [data-password-toggle]');
        if (!button || button.disabled || button.closest('fieldset:disabled')) return;
        const fields = button.closest('[data-password-fields]');
        const input = fields?.querySelector('[name="password"]');
        const confirmation = fields?.querySelector('[name="password_confirmation"]');
        if (!input || !confirmation) return;
        if (button.hasAttribute('data-password-generate')) {
            try {
                input.value = confirmation.value = generatePassword();
                input.dispatchEvent(new Event('input', { bubbles: true }));
                fields.querySelector('[data-password-note]').textContent = 'Password generated. Save it securely before applying.';
            } catch { fields.querySelector('[data-password-note]').textContent = 'Generation unavailable. Enter a password manually.'; }
        } else {
            const visible = input.type === 'password';
            input.type = confirmation.type = visible ? 'text' : 'password';
            button.textContent = visible ? 'Hide password' : 'Show password';
            button.setAttribute('aria-pressed', String(visible));
        }
    });
})();

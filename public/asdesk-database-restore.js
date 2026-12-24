(() => {
    const form = document.querySelector('[data-database-restore-form]');
    if (!form) return;

    const {hosting_account_id: account, suffix, server_backup: saved} = form.elements;
    const upload = form.querySelector('[data-database-restore-upload]');
    const destination = form.querySelector('[data-database-restore-destination]');
    const submit = form.querySelector('button[type="submit"], button');

    function update() {
        const useSaved = Boolean(saved?.value);
        upload.hidden = useSaved;
        for (const input of upload.querySelectorAll('input')) {
            input.disabled = useSaved;
            input.required = !useSaved;
        }
        const owner = account.selectedOptions[0];
        destination.textContent = owner?.value && suffix.value
            ? 'Destination: ' + owner.textContent.trim() + '_' + suffix.value
            : 'Choose an account and enter a suffix to preview the destination.';
    }

    form.addEventListener('change', update);
    suffix.addEventListener('input', update);
    form.addEventListener('submit', () => { submit.disabled = true; });
    update();

    const status = document.querySelector('[data-database-restore-status]');
    if (!status) return;
    const message = status.querySelector('[role="status"]');

    async function refresh() {
        try {
            const response = await fetch(status.dataset.databaseRestoreStatus, {
                credentials: 'same-origin',
                headers: {Accept: 'application/json'},
                signal: AbortSignal.timeout(30000),
            });
            const result = await response.json();
            if (!response.ok) throw Error(result.message || 'Restore status is unavailable.');
            message.textContent = result.message;
            if (result.state === 'queued' || result.state === 'running') {
                setTimeout(refresh, 3000);
            }
        } catch (error) {
            message.textContent = 'Could not read restore status. Refresh the page to check again.';
        }
    }

    void refresh();
})();

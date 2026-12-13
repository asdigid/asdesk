(() => {
    const opener = document.querySelector('[data-modsec-install-open]');
    const dialog = document.querySelector('[data-modsec-install-dialog]');
    if (!opener || typeof dialog?.showModal !== 'function' || !window.crypto?.randomUUID) return;

    const status = dialog.querySelector('[data-modsec-install-status]');
    const output = dialog.querySelector('[data-modsec-install-output]');
    const preview = dialog.querySelector('[data-modsec-preview]');
    const apply = dialog.querySelector('[data-modsec-apply]');
    const confirmation = dialog.querySelector('[data-modsec-confirm]');
    const packageName = 'nginx-mod-modsecurity';
    let transaction;
    let reviewed = false;
    let busy = false;
    let installed = false;

    function buttons() {
        preview.disabled = busy;
        preview.hidden = installed;
        confirmation.closest('label').hidden = installed;
        apply.hidden = installed;
        apply.disabled = busy || installed || !reviewed || confirmation.value !== 'INSTALL';
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: AbortSignal.timeout(15000),
            headers: { Accept: 'application/json', ...options.headers },
        });
        if (response.redirected) throw new Error('Your session may have expired. Reload the page.');
        const body = await response.json();
        if (!response.ok) {
            throw new Error(Object.values(body.errors ?? {}).flat()[0] || body.message || 'DNF is unavailable.');
        }
        return body;
    }

    async function follow(operation) {
        const expected = 'ASDIG ModSecurity ' + operation + ' ' + transaction;
        const deadline = Date.now() + 180000;
        const startupDeadline = Date.now() + 6000;
        while (Date.now() < deadline) {
            const job = await request(dialog.dataset.statusUrl);
            if (job.transaction !== expected && Date.now() < startupDeadline) {
                await new Promise(resolve => setTimeout(resolve, 500));
                continue;
            }
            if (job.transaction !== expected) {
                throw new Error('The DNF operation could not be matched. Check DNF Package Manager before retrying.');
            }
            output.textContent = job.output || '';
            output.hidden = !output.textContent;
            if (!job.running && (job.status !== 'inactive' || Date.now() >= startupDeadline)) {
                if (operation === 'preview-install') {
                    installed = job.result === 'success' && String(job.exit_code) === '0'
                        && /^Package nginx-mod-modsecurity-.* is already installed\.\s*$/m.test(output.textContent)
                        && /^Nothing to do\.\s*$/m.test(output.textContent);
                    if (installed) {
                        status.textContent = 'Connector package already installed. Close this dialog and select Check status to verify NGINX integration.';
                        return;
                    }
                    reviewed = output.textContent.includes('Transaction Summary') && output.textContent.includes('Operation aborted.');
                    status.textContent = reviewed
                        ? 'Preview complete. Review the output and type INSTALL to proceed.'
                        : 'No install transaction was previewed. Review the DNF output.';
                } else {
                    status.textContent = job.result === 'success' && job.exit_code === '0'
                        ? 'Connector installed. Website activation is a separate step.'
                        : 'Installation did not report success. Review the DNF output.';
                }
                return;
            }
            status.textContent = operation === 'preview-install' ? 'Preview running…' : 'Installation running…';
            await new Promise(resolve => setTimeout(resolve, 2000));
        }
        throw new Error('Status polling timed out. Check DNF Package Manager before retrying.');
    }

    async function queue(operation) {
        if (busy || installed || (operation === 'install' && (!reviewed || confirmation.value !== 'INSTALL'))) return;
        if (operation === 'preview-install') transaction = crypto.randomUUID();
        reviewed = false;
        busy = true;
        buttons();
        output.hidden = true;
        status.textContent = 'Submitting request…';
        try {
            await request(dialog.dataset.actionUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': dialog.dataset.csrf },
                body: JSON.stringify({
                    operation, transaction, package: packageName,
                    confirmation: operation === 'install' ? confirmation.value : null,
                }),
            });
            await follow(operation);
        } catch (error) {
            status.textContent = error.message;
        } finally {
            busy = false;
            buttons();
        }
    }

    opener.addEventListener('click', event => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        dialog.showModal();
    });
    confirmation.addEventListener('input', buttons);
    preview.addEventListener('click', () => queue('preview-install'));
    apply.addEventListener('click', () => queue('install'));
})();

(() => {
    'use strict';
    const root = document.querySelector('[data-disk-quota]');
    if (!root) return;
    const form = root.querySelector('[data-quota-scan]');
    const note = root.querySelector('[data-quota-message]');
    const button = form.querySelector('button');
    const signal = window.asdigWorkspaceSignal?.();
    let submitting = false;
    document.addEventListener('asdig-workspace-leave', event => {
        if (submitting) event.preventDefault();
    }, {signal});

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submitting) return;
        note.hidden = false;
        if (typeof window.asdigCreationProgress !== 'function') {
            note.textContent = 'Refresh controls are unavailable. Reload this tab.';
            return;
        }
        submitting = true;
        button.disabled = true;
        note.textContent = 'Queueing a disk inventory check…';
        const timeout = AbortSignal.timeout(15000);
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', credentials: 'same-origin', body: new FormData(form),
                headers: {Accept: 'application/json'}, signal: timeout,
            });
            if (response.redirected) throw Error('Your session changed. Sign in and try again.');
            const data = await response.json();
            if (response.status !== 202 || !Number.isSafeInteger(data.operation_id) || data.operation_id < 1) {
                throw Error(data.message || 'The inventory check could not be queued.');
            }
            note.textContent = 'Disk inventory check queued.';
            window.asdigCreationProgress('/admin/server-operations/' + data.operation_id, {
                async onClose(result) {
                    if (!root.isConnected) return;
                    if (!result?.completed) {
                        note.textContent = result?.message || 'Check progress in Disk Usage, then return to this tab.';
                        return;
                    }
                    try {
                        const response = await fetch(location.href, {
                            credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'},
                            signal: AbortSignal.timeout(15000),
                        });
                        if (!response.ok || response.redirected) throw Error();
                        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                        const next = page.querySelector('[data-quota-content]');
                        if (!next) throw Error();
                        if (root.isConnected) {
                            root.querySelector('[data-quota-content]').replaceWith(next);
                            note.textContent = 'Disk inventory refreshed.';
                        }
                    } catch {
                        if (root.isConnected) note.textContent = 'Check finished. Reload this tab to see the new inventory.';
                    }
                },
            });
        } catch (error) {
            note.textContent = error.name === 'TimeoutError' ? 'The request timed out. Check Disk Usage before retrying.' : error.message;
        } finally {
            submitting = false;
            button.disabled = false;
        }
    });
})();

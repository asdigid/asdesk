(() => {
    'use strict';
    const dialog = document.querySelector('[data-dns-zone-delete-dialog]');
    if (!dialog) return;

    const form = dialog.querySelector('form');
    const input = form.elements.confirmation;
    const submit = form.querySelector('[type="submit"]');
    const close = form.querySelector('[data-dns-zone-delete-close]');
    const status = form.querySelector('[data-dns-zone-delete-status]');
    const workspace = window.asdigWorkspaceSignal?.();
    const list = dialog.hasAttribute('data-zone-list');
    let submitting = false;
    let selected;
    let opener;

    function sync() {
        submit.disabled = submitting || input.value !== 'DELETE';
        close.disabled = submitting;
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('[data-dns-zone-delete-open]');
        if (!dialog.isConnected || !button || button.disabled || submitting) return;
        if (list) {
            const {zoneAction, zoneName, zoneRevision} = button.dataset;
            if (!/^\/admin\/dns\/zones\/[1-9][0-9]*\/records$/.test(zoneAction) || !/^[a-f0-9]{64}$/.test(zoneRevision)) return;
            selected = {action: zoneAction, revision: zoneRevision};
            dialog.querySelector('[data-dns-zone-delete-heading]').textContent = 'Delete DNS zone ' + zoneName;
        } else {
            const source = document.querySelector('[data-dns-source]');
            if (!source || source.dataset.busy === '1') return;
            selected = {action: form.getAttribute('action'), revision: source.dataset.revision};
        }
        opener = button;
        form.reset();
        status.textContent = '';
        sync();
        dialog.showModal();
    }, { signal: workspace });
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => { if (submitting) event.preventDefault(); });
    dialog.addEventListener('close', () => opener?.focus());
    input.addEventListener('input', sync);

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled || !selected) return;
        submitting = true;
        sync();
        status.textContent = 'Submitting zone deletion…';
        try {
            const data = new FormData(form);
            data.set('action', 'delete_zone');
            data.set('revision', selected.revision);
            const timeout = AbortSignal.timeout(15000);
            const response = await fetch(selected.action, {
                method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' },
                body: data, signal: workspace ? AbortSignal.any([workspace, timeout]) : timeout,
            });
            if (response.redirected) throw Error('Your session changed. Sign in again.');
            const result = await response.json().catch(() => null);
            if (response.status !== 202 || !/^\/admin\/dns\/operations\/[1-9][0-9]*$/.test(result?.url)) {
                throw Error(Object.values(result?.errors || {}).flat().join(' ') || 'Zone deletion could not be confirmed. Check operation history before retrying.');
            }
            try {
                if (!window.asdigCreationProgress) {
                    location.assign(result.url);
                    return;
                }
                window.asdigCreationProgress(result.url, {
                    onClose(progress) {
                        if (!dialog.isConnected) return;
                        if (list && !progress?.completed) window.asdigRefreshDnsZone?.();
                        else if (!list && progress?.completed) location.assign(dialog.dataset.index);
                        else if (!list) window.asdigRefreshDnsZone?.();
                    },
                });
            } catch {
                location.assign(result.url);
            }
        } catch (error) {
            status.textContent = error.name === 'TimeoutError' ? 'Request timed out. Check operation history before retrying.' : error.message;
        } finally {
            submitting = false;
            sync();
        }
    });
})();
// ASDIG stacked-progress lifecycle v1.

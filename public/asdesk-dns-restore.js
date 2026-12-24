(() => {
    'use strict';
    const dialog = document.querySelector('[data-dns-restore-dialog]');
    if (!dialog) return;
    const form = dialog.querySelector('[data-dns-restore-form]');
    const signal = window.asdigWorkspaceSignal?.();
    const feedback = document.querySelector('[data-dns-feedback]');
    const description = dialog.querySelector('[data-dns-restore-description]');
    const historyDescription = description.textContent;
    let busy = false;
    let review;

    async function request(url, payload) {
        const timeout = AbortSignal.timeout(15000);
        const options = { credentials: 'same-origin', cache: 'no-store',
            signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
            headers: { Accept: 'application/json' } };
        if (payload) {
            options.method = 'POST';
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-CSRF-TOKEN'] = form.elements._token.value;
            options.body = JSON.stringify(payload);
        }
        const response = await fetch(url, options);
        if (response.redirected) throw Error('Your session changed. Reload the zone and sign in again.');
        const body = await response.json();
        if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'DNS restore request failed.');
        return body;
    }

    async function queue(payload, onClose) {
        if (busy) return;
        if (typeof window.asdigCreationProgress !== 'function') {
            feedback.textContent = 'Reload the zone to enable operation progress.';
            return;
        }
        busy = true;
        try {
            const { url } = await request(dialog.dataset.store, payload);
            window.asdigCreationProgress(url, {
                async onClose(result) {
                    try {
                        if (!dialog.isConnected) return;
                        await window.asdigRefreshDnsZone?.();
                        if (result?.completed) await onClose(result.id);
                        else feedback.textContent = result?.message || 'Check DNS operation history before retrying.';
                    } catch (error) {
                        feedback.textContent = error.message;
                    } finally {
                        busy = false;
                    }
                },
            });
        } catch (error) {
            busy = false;
            feedback.textContent = error.name === 'TimeoutError'
                ? 'Request timed out. Check DNS operation history before retrying.' : error.message;
        }
    }

    document.addEventListener('click', event => {
        const source = event.target.closest('[data-dns-restore-source], [data-dns-account-restore]');
        const state = document.querySelector('[data-dns-source]');
        if (!dialog.isConnected || !source || source.disabled || !state || state.dataset.busy === '1') return;
        const accountReview = source.dataset.dnsAccountRestore;
        const reference = accountReview ? {account_review: Number(accountReview)} : {source: Number(source.dataset.dnsRestoreSource)};
        queue({ action: 'restore_preview', ...reference, revision: state.dataset.revision }, async id => {
            description.textContent = accountReview
                ? 'Review the missing record sets that will be added. Live and protected records are preserved. ASDesk saves the current zone before reloading BIND.'
                : historyDescription;
            const result = await request(dialog.dataset.result.replace(/0\/restore-preview$/, id + '/restore-preview'));
            review = { id, revision: result.revision };
            form.reset();
            dialog.querySelector('[data-dns-restore-diff]').textContent = result.diff;
            dialog.showModal();
        });
    }, { signal });

    dialog.querySelector('[data-dns-restore-close]').addEventListener('click', () => dialog.close());
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!review || busy) return;
        const payload = { action: 'restore_zone', review: review.id, revision: review.revision, confirmation: form.elements.confirmation.value };
        review = null;
        queue(payload, () => { feedback.textContent = 'Zone records restored and verified locally.'; });
    });
})();
// ASDIG stacked-progress lifecycle v1.

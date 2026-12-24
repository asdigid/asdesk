window.asdigServerFileVerification = (trigger, dialog, {signal, onVerified, openExplorer} = {}) => {
    const content = dialog.querySelector('[data-verification-content]');
    const status = dialog.querySelector('[data-verification-status]');
    const close = dialog.querySelector('button');
    let verifying = false;

    async function verify(url, body) {
        if (verifying) return;
        verifying = true;
        close.disabled = true;
        status.textContent = 'Loading verification…';
        const form = content.querySelector('form');
        const submit = form?.querySelector('button');
        if (submit) submit.disabled = true;
        try {
            const response = await fetch(url, {
                method: body ? 'POST' : 'GET',
                body,
                cache: 'no-store',
                headers: {'X-ASDIG-Verification': 'modal'},
                signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(20000)]) : AbortSignal.timeout(20000),
            });
            if (response.redirected) throw Error('Your session changed. Reload the workspace to continue.');
            if (response.ok && response.headers.get('Content-Type')?.includes('application/json')) {
                const result = await response.json();
                if (!result.verified || !result.csrf_token) throw Error('Verification could not be confirmed.');
                const previousToken = form?.elements.namedItem('_token')?.value;
                document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', result.csrf_token);
                for (const field of document.querySelectorAll('input[name="_token"]')) {
                    if (field.value === previousToken) field.value = result.csrf_token;
                }
                if (openExplorer) {
                    content.replaceChildren();
                    openExplorer.hidden = false;
                    status.textContent = 'Server access verified.';
                    openExplorer.querySelector('a').focus();
                } else {
                    dialog.close();
                }
                await onVerified?.(result.csrf_token);
                return;
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fragment = page.querySelector('[data-server-verification]');
            if (!fragment) throw Error('Verification is unavailable. Reload the workspace to try again.');
            fragment.querySelectorAll('script').forEach(script => script.remove());
            content.replaceChildren(fragment);
            const qr = fragment.querySelector('[data-server-mfa-qr]');
            if (qr) {
                const script = document.createElement('script');
                script.src = dialog.dataset.qrScript;
                script.onload = script.onerror = () => script.remove();
                qr.after(script);
            }
            status.textContent = '';
            fragment.querySelector('input:not([type="hidden"]):not([readonly]), a')?.focus();
        } catch (error) {
            if (!signal?.aborted) status.textContent = error.name === 'TimeoutError'
                ? 'Verification timed out. Close and reopen the dialog to try again.' : error.message;
        } finally {
            verifying = false;
            close.disabled = false;
            if (submit) submit.disabled = false;
        }
    }

    trigger.addEventListener('click', event => {
        if (!dialog.showModal || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        content.replaceChildren();
        if (openExplorer) openExplorer.hidden = true;
        dialog.showModal();
        void verify(trigger.dataset.verificationUrl || trigger.href);
    });
    dialog.addEventListener('cancel', event => {
        if (verifying) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        content.replaceChildren();
        status.textContent = '';
        trigger.focus();
    });
    content.addEventListener('submit', event => {
        event.preventDefault();
        void verify(event.target.action, new FormData(event.target));
    });
    content.addEventListener('click', event => {
        const link = event.target.closest('[data-server-verification-next]');
        if (!link) return;
        event.preventDefault();
        void verify(link.href);
    });
};

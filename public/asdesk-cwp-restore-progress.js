(() => {
    const poller = document.querySelector('[data-cwp-poll]');
    if (!poller) return;
    const message = document.querySelector('[data-cwp-progress]');
    const status = document.querySelector('[data-cwp-status]');
    const url = new URL(poller.dataset.url, window.location.href);
    if (url.origin !== window.location.origin) return;

    async function refresh() {
        if (document.hidden) {
            window.setTimeout(refresh, 3000);
            return;
        }

        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) throw new Error('Progress unavailable');
            const progress = await response.json();
            if (!['queued', 'running', 'succeeded', 'failed'].includes(progress.status)) {
                throw new Error('Unexpected progress response');
            }
            status.textContent = progress.status;
            message.textContent = progress.message;
            if (['succeeded', 'failed'].includes(progress.status)) {
                window.location.replace(url.href);
                return;
            }
        } catch {
            message.textContent = 'Progress is temporarily unavailable. Retrying automatically.';
        } finally {
            window.clearTimeout(timeout);
        }
        window.setTimeout(refresh, 2000);
    }

    window.setTimeout(refresh, 1000);
})();

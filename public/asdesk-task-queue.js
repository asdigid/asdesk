(() => {
    'use strict';

    let results = document.querySelector('[data-task-queue-results]');
    if (!results) return;
    const url = location.href;
    const signal = window.asdigWorkspaceSignal?.();

    async function refresh() {
        if (!results.isConnected || signal?.aborted || location.href !== url) return;
        try {
            if (document.hidden || results.contains(document.activeElement)) return;
            const timeout = AbortSignal.timeout(10000);
            const response = await fetch(url, {
                headers: {'X-ASDesk-Queue': 'results'},
                signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
            });
            if (!response.ok || response.redirected) return;
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector('[data-task-queue-results]');
            if (next && !results.contains(document.activeElement)) {
                results.replaceWith(next);
                results = next;
            }
        } finally {
            if (results.isConnected && !signal?.aborted) setTimeout(() => void refresh().catch(() => {}), 5000);
        }
    }

    setTimeout(() => void refresh().catch(() => {}), 5000);
})();

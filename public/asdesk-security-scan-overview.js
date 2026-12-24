(() => {
    const overview = document.querySelector('[data-security-scan-overview]');
    if (!overview) return;

    const button = overview.querySelector('[data-scan-refresh]');
    const feedback = overview.querySelector('[data-scan-feedback]');
    const sequential = overview.hasAttribute('data-sequential-status');
    const cells = [...overview.querySelectorAll('[data-scan-status]')];

    async function refresh() {
        if (button.disabled) return;
        button.disabled = true;
        feedback.textContent = 'Checking status…';

        const controller = new AbortController();
        const workspace = window.asdigWorkspaceSignal?.();
        const signal = workspace && AbortSignal.any
            ? AbortSignal.any([controller.signal, workspace]) : controller.signal;
        const timer = setTimeout(() => controller.abort(), sequential ? 24000 : 12000);
        try {
            const load = async (cell) => {
                try {
                    const response = await fetch(cell.dataset.scanStatus, {
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                        signal,
                    });
                    if (!response.ok || response.redirected) throw new Error('Status unavailable');
                    const { status } = await response.json();
                    if (typeof status !== 'string') throw new Error('Unexpected status');
                    cell.textContent = status;
                } catch {
                    cell.textContent = 'Status unavailable';
                }
            };
            if (sequential) {
                for (const cell of cells) await load(cell);
            } else {
                await Promise.all(cells.map(load));
            }
            feedback.textContent = cells.some(cell => cell.textContent === 'Status unavailable')
                ? 'Some statuses could not be read.' : 'Status refreshed.';
        } finally {
            clearTimeout(timer);
            button.disabled = false;
        }
    }

    button.addEventListener('click', refresh);
    refresh();
})();

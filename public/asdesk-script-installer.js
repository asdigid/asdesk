(() => {
    const root = document.querySelector('[data-script-installer]');
    if (!root) return;
    const dialog = root.querySelector('[data-script-dialog]');
    const status = root.querySelector('[data-script-status]');
    const bar = root.querySelector('[data-script-bar]');
    const stages = {
        queued: [5, 'Waiting for the account worker…'],
        validating: [15, 'Checking hosting account and destination…'],
        website: [35, 'Downloading and verifying WordPress…'],
        database: [60, 'Creating the database and database user…'],
        verification: [80, 'Installing and verifying WordPress…'],
        complete: [95, 'Finishing installation…'],
    };
    let request;
    let refreshHistory = false;
    let initialStatus;

    async function monitor(url, signal) {
        while (!signal.aborted) {
            try {
                const response = await fetch(url, {headers: {Accept: 'application/json'}, signal, cache: 'no-store'});
                if (!response.ok) throw new Error('Installation progress is unavailable.');
                const job = await response.json();
                if (signal.aborted) return;
                if (['succeeded', 'failed'].includes(job.status)) {
                    if (job.status === 'succeeded') bar.value = 100;
                    else bar.hidden = true;
                    status.textContent = job.message || (job.status === 'succeeded' ? 'Installation complete.' : 'Installation failed.');
                    refreshHistory = initialStatus !== job.status;
                    return;
                }
                const [value, message] = stages[job.stage] || [5, 'Processing installation…'];
                bar.value = Math.max(bar.value, value);
                status.textContent = message;
            } catch {
                if (!signal.aborted) status.textContent = 'Could not load progress. Close and reopen to try again.';
                return;
            }
            await new Promise(resolve => setTimeout(resolve, 2500));
        }
    }

    function open(button) {
        bar.hidden = false;
        bar.removeAttribute('value');
        status.textContent = 'Loading progress…';
        refreshHistory = false;
        initialStatus = button.dataset.operationStatus;
        request = new AbortController();
        dialog.showModal();
        void monitor(button.dataset.scriptProgress, request.signal);
    }

    for (const button of root.querySelectorAll('[data-script-progress]')) {
        button.addEventListener('click', () => open(button));
        if (button.dataset.operationId === root.dataset.openOperation) open(button);
    }

    dialog.addEventListener('close', () => {
        request?.abort();
        if (refreshHistory) window.location.reload();
    });
})();

(() => {
    'use strict';
    const root = document.querySelector('[data-live-monitor]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';
    const signal = window.asdigWorkspaceSignal?.();
    const auto = root.querySelector('[data-monitor-auto]');
    const button = root.querySelector('[data-monitor-refresh]');
    const status = root.querySelector('[data-monitor-status]');
    const dialog = root.querySelector('#web-site-progress');
    const dialogStatus = root.querySelector('#web-site-progress-status');
    const indicator = root.querySelector('#web-site-progress-indicator');
    const search = root.querySelector('[data-process-search]');
    const sort = root.querySelector('[data-process-sort]');
    const snapshotURL = location.href;
    let pending;
    let timer;

    function filterProcesses() {
        if (!search) return;
        const rows = [...root.querySelectorAll('[data-process-row]')];
        const empty = root.querySelector('[data-process-empty]');
        if (!empty) return;
        const query = search.value.trim().toLowerCase();
        for (const row of rows.sort((a, b) => Number(b.dataset[sort.value]) - Number(a.dataset[sort.value]))) {
            row.hidden = !row.textContent.toLowerCase().includes(query);
            empty.before(row);
        }
        empty.hidden = rows.some(row => !row.hidden);
    }

    function schedule() {
        clearTimeout(timer);
        if (root.isConnected && !signal?.aborted && auto.checked && !document.hidden) {
            timer = setTimeout(() => refresh(false), 30000);
        }
    }

    async function refresh(manual) {
        if (!root.isConnected || signal?.aborted) return;
        clearTimeout(timer);
        if (manual) {
            root.querySelector('#web-site-progress-title').textContent = 'Refresh monitoring';
            dialogStatus.textContent = 'Collecting the latest server data…';
            indicator.hidden = false;
            dialog.showModal();
        }
        if (pending) return;

        pending = true;
        status.textContent = 'Refreshing server data…';
        try {
            await window.asdigLiveInventory(root, 'monitoring');
            if (!root.isConnected || signal?.aborted) return;
            const timeout = AbortSignal.timeout(12000);
            const response = await fetch(snapshotURL, {
                headers: {'X-ASDIG-Monitoring': 'snapshot'}, cache: 'no-store',
                signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
            });
            if (!response.ok || response.redirected) throw Error('The monitoring view could not be refreshed.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const snapshot = page.querySelector('[data-monitor-snapshot]');
            if (!snapshot) throw Error('The server did not return a monitoring snapshot.');
            if (!root.isConnected || signal?.aborted) return;
            root.querySelector('[data-monitor-snapshot]').replaceWith(snapshot);
            filterProcesses();
            status.textContent = '';
            dialogStatus.textContent = 'Server snapshot updated.';
        } catch (error) {
            if (!signal?.aborted && root.isConnected) {
                status.textContent = error.message;
                dialogStatus.textContent = error.message;
            }
        } finally {
            pending = false;
            indicator.hidden = true;
            schedule();
        }
    }

    button.addEventListener('click', () => refresh(true));
    auto.addEventListener('change', schedule);
    search?.addEventListener('input', filterProcesses);
    sort?.addEventListener('change', filterProcesses);
    document.addEventListener('visibilitychange', schedule, {signal});
    signal?.addEventListener('abort', () => clearTimeout(timer), {once: true});
    filterProcesses();
    if (!document.hidden) refresh(false);
    else schedule();
})();

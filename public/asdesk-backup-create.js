(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const form = document.getElementById('backup-create-form');
    const error = document.getElementById('backup-create-error');
    if (!form || !error) return;
    onWorkspace(document, 'click', event => {
        const link = event.target.closest && event.target.closest('[data-backup-progress]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0 || typeof window.asdigAccountBulkProgress !== 'function') return;
        const identifier = Number(link.dataset.operationId);
        if (!Number.isSafeInteger(identifier) || identifier < 1 || !link.dataset.accountName) return;
        event.preventDefault();
        window.asdigAccountBulkProgress([{id: identifier, username: link.dataset.accountName, status: 'queued', operation_id: identifier}], {backup: true, reloadOnClose: !['succeeded', 'failed'].includes(link.dataset.backupStatus)});
    });
    const search = form.querySelector('[data-manual-backup-search]');
    const searchStatus = form.querySelector('[data-manual-backup-search-status]');
    const accounts = [...form.querySelectorAll('[data-manual-backup-account]')];

    function filterAccounts() {
        if (!search || !searchStatus) return;
        const term = search.value.trim().toLowerCase();
        const exact = term && accounts.find(row => row.dataset.username.toLowerCase() === term);
        let visible = 0, selected = 0, hiddenSelected = 0;
        for (const row of accounts) {
            const matches = exact ? row === exact
                : row.dataset.username.toLowerCase().includes(term) || row.dataset.domain.toLowerCase().includes(term);
            row.hidden = !matches;
            if (matches) visible++;
            if (row.querySelector('input').checked) {
                selected++;
                if (!matches) hiddenSelected++;
            }
        }
        const results = visible === 0 ? 'No matching accounts.' : `${visible} account(s) shown.`;
        searchStatus.textContent = `${results} ${selected} selected.` +
            (hiddenSelected ? ` ${hiddenSelected} selected outside this search will also be backed up.` : '');
    }
    search?.addEventListener('input', filterAccounts);
    form.addEventListener('change', event => {
        if (event.target.name === 'hosting_account_ids[]') filterAccounts();
    });
    filterAccounts();

    let submitting = false;
    onWorkspace(document, 'asdig-workspace-leave', event => { if (submitting) event.preventDefault(); });
    const clearSelection = document.getElementById('backup-clear-selection');
    if (clearSelection) clearSelection.addEventListener('click', () => {
        if (submitting) return;
        form.querySelectorAll('input[name="hosting_account_ids[]"]').forEach(input => { input.checked = false; });
        error.hidden = true;
        filterAccounts();
    });
    onWorkspace(document, 'asdig-backup-list-refresh', () => {
        submitting = false;
        form.querySelectorAll('button').forEach(button => { button.disabled = false; });
    });
    form.addEventListener('submit', async event => {
        if (typeof window.asdigAccountBulkProgress !== 'function') return;
        event.preventDefault();
        if (submitting || !form.reportValidity()) return;
        const selected = [...form.querySelectorAll('input[name="hosting_account_ids[]"]:checked')];
        if (!selected.length) {
            error.textContent = 'Select at least one account to back up.';
            error.hidden = false;
            return;
        }
        const data = new FormData(form);
        const buttons = [...form.querySelectorAll('button')];
        submitting = true;
        buttons.forEach(button => { button.disabled = true; });
        error.hidden = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        let uncertain = false;
        try {
            const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body: data, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected || [401, 403, 419].includes(response.status)) throw new Error('Your session needs attention. Sign in again before creating backups.');
            if (response.status === 422 || response.status === 429) {
                const body = await response.json();
                throw new Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'The request could not be queued.');
            }
            uncertain = true;
            if (!response.ok) throw new Error('Backup submission could not be confirmed. Check the backup list before retrying.');
            const body = await response.json();
            if (!Array.isArray(body.operations) || body.operations.length !== selected.length || body.operations.some(row => !Number.isSafeInteger(row.id) || row.id < 1 || typeof row.account !== 'string')) throw new Error('Unexpected backup response. Check the backup list before retrying.');
            window.asdigAccountBulkProgress(body.operations.map(row => ({id: row.id, username: row.account, status: 'queued', operation_id: row.id})), {backup: true});
        } catch (failure) {
            uncertain = uncertain || failure.name === 'AbortError' || failure instanceof TypeError;
            error.textContent = uncertain ? 'Backups may already be queued. Check the backup list before submitting again. ' + failure.message : failure.message;
            error.hidden = false;
        } finally {
            clearTimeout(timeout);
            if (!uncertain) {
                submitting = false;
                buttons.forEach(button => { button.disabled = false; });
            }
        }
    });
})();

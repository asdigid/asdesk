(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const rows = document.getElementById('backup-history-rows');
    const open = document.getElementById('backup-delete-open');
    const dialog = document.getElementById('backup-delete-dialog');
    const form = document.getElementById('backup-delete-form');
    const selectAll = document.getElementById('backup-select-visible');
    const count = document.getElementById('backup-selected-count');
    const error = document.getElementById('backup-delete-error');
    const cancel = document.getElementById('backup-delete-cancel');
    if (!rows || !open || !dialog || !form) return;
    let selection = [];
    let busy = false;
    const available = () => Array.from(rows.querySelectorAll('[data-backup-select]:not(:disabled)'));
    function update() {
        const boxes = available();
        const selected = boxes.filter(item => item.checked);
        count.textContent = selected.length + ' selected';
        open.disabled = selected.length === 0;
        selectAll.checked = boxes.length > 0 && selected.length === boxes.length;
        selectAll.indeterminate = selected.length > 0 && selected.length < boxes.length;
    }
    rows.addEventListener('change', update);
    rows.addEventListener('click', event => {
        const link = event.target.closest('[data-backup-deletion-progress]');
        if (!link || typeof window.asdigCreationProgress !== 'function') return;
        const identifier = Number(link.dataset.backupDeletionProgress);
        if (Number.isSafeInteger(identifier) && identifier > 0) window.asdigCreationProgress('/admin/server-operations/' + identifier, {onClose: () => document.dispatchEvent(new CustomEvent('asdig-backup-list-refresh'))});
    });
    selectAll.addEventListener('change', () => { available().forEach(item => { item.checked = selectAll.checked; }); update(); });
    onWorkspace(document, 'asdig-backup-history-rendered', update);
    open.addEventListener('click', () => {
        if (typeof window.asdigCreationProgress !== 'function') return;
        selection = available().filter(item => item.checked).map(item => ({id: Number(item.value), label: item.dataset.label}));
        if (!selection.length) return;
        form.reset();
        error.hidden = true;
        const list = document.getElementById('backup-delete-selection');
        list.replaceChildren();
        for (const item of selection) {
            const row = document.createElement('li');
            row.textContent = item.label;
            list.append(row);
        }
        dialog.showModal();
    });
    dialog.addEventListener('cancel', event => event.preventDefault());
    cancel.addEventListener('click', () => { if (!busy) dialog.close(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        busy = true;
        cancel.disabled = true;
        const submit = form.querySelector('[type=submit]');
        submit.disabled = true;
        error.hidden = true;
        const payload = new FormData(form);
        for (const item of selection) payload.append('ids[]', String(item.id));
        try {
            const response = await fetch(form.action, {method: 'POST', body: payload, credentials: 'same-origin', headers: {Accept: 'application/json'}});
            const data = await response.json();
            if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join(' ') : 'Deletion could not be queued.');
            if (!Number.isSafeInteger(data.operation_id) || data.operation_id < 1) throw new Error('Unexpected deletion response. Check operation history before retrying.');
            window.asdigCreationProgress('/admin/server-operations/' + data.operation_id, {onClose: () => document.dispatchEvent(new CustomEvent('asdig-backup-list-refresh'))});
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
        } finally {
            busy = false;
            cancel.disabled = false;
            submit.disabled = false;
        }
    });
    update();
})();
// ASDIG stacked-progress lifecycle v1.

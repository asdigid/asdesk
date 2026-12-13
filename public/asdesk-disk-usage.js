(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const root = document.getElementById('disk-workspace');
    if (!root) return;
    const get = id => root.querySelector('#' + id);
    let inventory = null, busy = false, submitting = false, timer, reading = false;
    const node = (tag, text, classes = '') => {const el = document.createElement(tag); el.textContent = text; el.className = classes; return el;};
    const bytes = value => {if (!Number.isFinite(value)) return '—'; let unit = 0; while (value >= 1024 && unit < 4) {value /= 1024; unit++;} return value.toFixed(1) + ' ' + ['B', 'KiB', 'MiB', 'GiB', 'TiB'][unit];};
    const percent = value => Number.isFinite(value) ? value.toFixed(1) + '%' : '—';
    function error(message) {get('disk-error').textContent = message; get('disk-error').hidden = !message;}
    function render() {
        const rows = get('disk-rows'); rows.replaceChildren();
        const search = get('disk-search').value.trim().toLowerCase();
        for (const fs of inventory?.filesystems || []) {
            if (!(fs.mount_point + ' ' + fs.device + ' ' + fs.paths.join(' ')).toLowerCase().includes(search)) continue;
            const row = node('tr', '', 'border-b border-slate-100');
            const label = node('td', '', 'p-4');
            label.append(node('p', fs.mount_point, 'font-semibold'), node('p', fs.device + ' · ' + fs.filesystem + (fs.read_only ? ' · Read only' : ''), 'mt-1 text-xs text-slate-500'), node('p', fs.paths.join(', '), 'mt-1 text-xs text-slate-500'));
            if (root.dataset.details === 'true') label.append(node('p', 'Reserved space: ' + bytes(fs.reserved_bytes) + ' · Free inodes: ' + (fs.free_inodes ?? '—') + ' / ' + (fs.total_inodes ?? '—'), 'mt-1 text-xs text-slate-500'));
            row.append(label);
            const used = Math.max(fs.used_percent || 0, fs.inode_used_percent || 0);
            const status = fs.read_only ? 'Read only' : fs.used_percent === null && fs.inode_used_percent === null ? 'Unknown' : used >= 95 ? 'Critical' : used >= 85 ? 'Warning' : 'Healthy';
            for (const value of [bytes(fs.total_bytes), bytes(fs.used_bytes), bytes(fs.available_bytes), percent(fs.used_percent), percent(fs.inode_used_percent), status]) row.append(node('td', value, 'p-4' + (value === 'Critical' ? ' text-red-700' : '')));
            rows.append(row);
        }
        if (!rows.children.length) {const row = node('tr', ''); const cell = node('td', 'No filesystems match this filter.', 'p-4'); cell.colSpan = 7; row.append(cell); rows.append(row);}
        const unchecked = get('disk-unavailable'); unchecked.replaceChildren();
        for (const entry of inventory?.unavailable || []) unchecked.append(node('p', entry.path + ' — ' + entry.reason, 'text-sm text-slate-500'));
        if (!unchecked.children.length) unchecked.append(node('p', 'All tracked paths checked.', 'text-sm text-slate-500'));
    }
    async function load() {
        if (reading || !root.isConnected) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.status, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (!response.ok || response.redirected) throw Error('Disk status could not be loaded. Check your session.');
            const body = await response.json();
            if (!root.isConnected) return;
            if (typeof body.busy !== 'boolean' || !Array.isArray(body.operations) || (body.inventory && (!Array.isArray(body.inventory.filesystems) || !Array.isArray(body.inventory.unavailable)))) throw Error('Unexpected disk status response.');
            inventory = body.inventory; busy = body.busy; render();
            get('disk-status').textContent = inventory ? 'Last server check: ' + inventory.checked_at : body.inventory_error || 'No inventory yet. Select Refresh Usage.';
            const history = get('disk-history'); history.replaceChildren();
            for (const op of body.operations) {
                const row = node('div', '', 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm');
                row.append(node('span', '#' + op.id + ' · ' + op.status + ' · ' + op.created_at));
                const button = node('button', 'View Progress', 'text-blue-700 underline'); button.type = 'button'; button.addEventListener('click', () => progress(op.id)); row.append(button); history.append(row);
            }
        } catch (failure) {error(failure.name === 'AbortError' ? 'Disk status request timed out. Retry Refresh Usage.' : failure.message);}
        finally {reading = false; clearTimeout(timeout); get('disk-refresh').disabled = busy || submitting; if (root.isConnected) timer = setTimeout(load, busy ? 3000 : 15000);}
    }
    function progress(id) {
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load progress.'); return;}
        window.asdigCreationProgress('/admin/server-operations/' + id, {onClose: load});
    }
    get('disk-refresh').addEventListener('click', async () => {
        if (busy || submitting) return;
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load progress.'); return;}
        submitting = true; get('disk-refresh').disabled = true; error('');
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(root.dataset.store, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify({action: 'disk_scan'}), signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected) throw Error('Check your session before refreshing.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Disk check could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw Error('Unexpected check response. Inspect recent checks before retrying.');
            busy = true; progress(body.operation_id);
        } catch (failure) {error(failure.name === 'AbortError' ? 'Submission timed out. Check recent capacity checks before retrying.' : failure.message);}
        finally {clearTimeout(timeout); submitting = false; get('disk-refresh').disabled = busy; load();}
    });
    get('disk-search').addEventListener('input', render);
    onWorkspace(document, 'asdig-workspace-leave', event => { if (submitting) event.preventDefault(); });
    onWorkspace(document, 'visibilitychange', () => {if (!document.hidden) load();});
    workspaceSignal?.addEventListener('abort', () => clearTimeout(timer), {once: true});
    load();
    window.asdigRefreshOnOpen?.(root, 'storage', load);
})();

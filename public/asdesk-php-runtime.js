(() => {
    'use strict';
    const get = id => document.getElementById(id), root = get('cli-workspace');
    if (!root) return;
    let inventory, busy = false, submitting = false, reading = false, reviewed, timer;
    const dialog = get('cli-dialog');
    const node = (tag, text) => {const el = document.createElement(tag); el.textContent = text; return el;};
    const error = text => {get('cli-error').textContent = text; get('cli-error').hidden = !text;};
    function controls() {
        if (root.isConnected === false) return;
        root.dataset.submitting = String(submitting);
        get('cli-refresh').disabled = busy || submitting;
        get('cli-version').disabled = busy || submitting || dialog.open;
        get('cli-review').disabled = busy || submitting || !inventory?.editable || !get('cli-version').value;
        get('cli-apply').disabled = submitting; get('cli-cancel').disabled = submitting;
    }
    async function load() {
        if (reading || root.isConnected === false) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.status, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok || response.redirected) throw Error('CLI inventory could not be read. Check your session.');
            const body = await response.json();
            if (root.isConnected === false) return;
            if (typeof body.busy !== 'boolean' || !Array.isArray(body.operations) || body.inventory && !Array.isArray(body.inventory.versions)) throw Error('Unexpected CLI inventory.');
            inventory = body.inventory; busy = body.busy;
            get('cli-status').textContent = inventory?.error || (inventory ? 'Last server check: ' + inventory.checked_at : 'Select Refresh Inventory to read installed runtimes.');
            get('cli-current').textContent = 'Managed default: ' + (inventory?.target || 'Not configured');
            if (!dialog.open) {
                const selected = get('cli-version').value;
                get('cli-version').replaceChildren();
                for (const version of inventory?.versions || []) {
                    const option = node('option', 'PHP ' + version.id + (version.available ? ' · ' + version.version : ' · unavailable'));
                    option.value = version.id; option.disabled = !version.available;
                    get('cli-version').append(option);
                }
                const available = inventory?.versions.filter(row => row.available) || [];
                get('cli-version').value = available.some(row => row.id === selected) ? selected : available[0]?.id || '';
            }
            const history = get('cli-history'); history.replaceChildren();
            for (const op of body.operations) {
                const row = node('div', ''); row.className = 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm';
                row.append(node('span', '#' + op.id + ' · ' + op.status + ' · ' + op.message));
                const link = node('button', 'View Progress'); link.type = 'button'; link.className = 'text-blue-700 underline'; link.addEventListener('click', () => progress(op.id)); row.append(link); history.append(row);
            }
        } catch (failure) {if (root.isConnected !== false) error(failure.name === 'AbortError' ? 'CLI inventory request timed out.' : failure.message);}
        finally {reading = false; clearTimeout(timeout); controls(); if (root.isConnected !== false) timer = setTimeout(load, busy ? 3000 : 15000);}
    }
    function progress(id) {window.asdigCreationProgress('/admin/server-operations/' + id, {onClose: load});}
    async function queue(payload) {
        if (busy || submitting) return;
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load progress.'); return;}
        submitting = true; controls(); error('');
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(root.dataset.store, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload), signal: controller.signal});
            if (response.redirected) throw Error('Check your session before retrying.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'CLI operation could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw Error('Unexpected operation response. Check recent operations before retrying.');
            busy = true; progress(body.operation_id);
        } catch (failure) {error(failure.name === 'AbortError' ? 'Submission timed out. Check recent CLI operations before submitting again.' : failure.message);}
        finally {submitting = false; clearTimeout(timeout); controls(); load();}
    }
    get('cli-refresh').addEventListener('click', () => queue({action: 'php_runtime_scan'}));
    get('cli-form').addEventListener('submit', event => {
        event.preventDefault(); if (busy || submitting || !inventory?.editable) return;
        const version = inventory.versions.find(row => row.id === get('cli-version').value && row.available);
        if (!version) return;
        reviewed = {action: 'php_cli', version: version.id, revision: inventory.revision, acknowledge: true};
        get('cli-impact').textContent = (inventory.target || 'No managed CLI default') + ' → ' + version.binary + '. Website and panel PHP-FPM versions are preserved.';
        get('cli-ack').checked = false; dialog.showModal(); controls();
    });
    dialog.addEventListener('cancel', event => event.preventDefault());
    get('cli-cancel').addEventListener('click', () => {if (!submitting) {dialog.close(); controls();}});
    get('cli-confirm').addEventListener('submit', event => {event.preventDefault(); if (reviewed && get('cli-ack').checked) queue(reviewed);});
    get('cli-version').addEventListener('change', controls);
    load();
    window.asdigRefreshOnOpen?.(root, 'php-cli', load);
})();
// ASDIG stacked-progress lifecycle v1.

(() => {
    'use strict';
    const form = document.getElementById('backup-configuration-form');
    const results = document.getElementById('backup-configuration-results');
    const note = document.getElementById('backup-configuration-status');
    if (!form || !results || !note) return;
    const revision = form.querySelector('[name="expected_revision"]');
    const buttons = [...form.querySelectorAll('button[name="action"]')];
    let timer;
    let polling = false;
    let submitting = false;
    let waiting = true;
    let stopped = false;
    let dirty = false;
    let ownOperation = null;
    let ownAction = null;
    let failures = 0;

    function disable(busy) {
        buttons.forEach(button => { button.disabled = busy || !revision.value; });
        form.querySelectorAll('input:not([type="hidden"])').forEach(input => { input.disabled = busy; });
    }
    function render(rows) {
        const items = rows.map(row => {
            const item = document.createElement('div');
            item.className = 'mt-4 border-t border-slate-100 pt-3 text-sm';
            const title = document.createElement('p');
            title.className = 'font-medium';
            title.textContent = `#${row.id} · ${row.action === 'backup_config' ? 'Save configuration' : 'Test destinations'} · ${row.status}`;
            const message = document.createElement('p');
            message.className = 'mt-1 text-slate-600';
            message.textContent = row.message;
            const date = document.createElement('p');
            date.className = 'mt-1 text-xs text-slate-500';
            date.textContent = row.created_at;
            item.append(title, message, date);
            return item;
        });
        results.replaceChildren(...items);
    }
    function schedule() {
        clearTimeout(timer);
        if (!stopped && waiting && !document.hidden) timer = setTimeout(refresh, Math.min(2000 * 2 ** failures, 30000));
    }
    async function refresh() {
        if (polling || stopped || document.hidden) return;
        polling = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(form.dataset.statusUrl, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: controller.signal});
            if (response.redirected || [401, 403, 419].includes(response.status)) {
                stopped = true;
                disable(true);
                note.textContent = 'Your session needs attention. Sign in again before continuing.';
                return;
            }
            if (!response.ok) throw new Error('Status unavailable');
            const data = await response.json();
            failures = 0;
            render(data.operations);
            const own = data.operations.find(row => row.id === ownOperation);
            const completed = own && !['queued', 'running'].includes(own.status);
            if (((!dirty && ownAction !== 'backup_test') || (completed && ownAction === 'backup_config' && own.status === 'succeeded')) && data.settings.revision) {
                revision.value = data.settings.revision;
                ['local_directory', 'remote_host', 'remote_port', 'remote_user', 'remote_directory', 'deleted_account_retention_days'].forEach(name => {
                    const input = form.querySelector(`[name="${name}"]`);
                    if (input && data.settings[name] !== undefined) input.value = data.settings[name];
                });
                const remote = form.querySelector('[name="remote_enabled"][type="checkbox"]');
                if (remote) remote.checked = !!data.settings.remote_enabled;
                updateRemoteState();
            }
            const pending = document.getElementById('backup-configuration-pending');
            if (pending) pending.hidden = !!data.settings.revision;
            waiting = data.busy || !data.settings.revision || (ownOperation !== null && !completed);
            disable(data.busy || submitting || (ownOperation !== null && !completed));
            if (completed) {
                note.textContent = own.message;
                ownOperation = null;
                if (ownAction === 'backup_config' && own.status === 'succeeded') dirty = false;
                ownAction = null;
            } else if (data.configuration_error) {
                note.textContent = data.configuration_error;
            } else if (waiting) {
                note.textContent = 'Checking destinations… Results update automatically.';
            } else if (!note.textContent || note.textContent.startsWith('Connection interrupted')) {
                note.textContent = 'Results are up to date.';
            }
        } catch (_) {
            failures = Math.min(failures + 1, 4);
            waiting = true;
            note.textContent = 'Connection interrupted. Retrying automatically; your form values are preserved.';
        } finally {
            clearTimeout(timeout);
            polling = false;
            schedule();
        }
    }
    function updateRemoteState() {
        const state = form.querySelector('[data-backup-remote-state]');
        if (!state) return;
        const enabled = form.querySelector('[name="remote_enabled"][type="checkbox"]').checked;
        state.textContent = enabled ? 'ON' : 'OFF';
        state.classList.toggle('text-green-700', enabled);
        state.classList.toggle('text-red-700', !enabled);
    }

    form.addEventListener('input', () => { dirty = true; updateRemoteState(); });
    form.addEventListener('submit', async event => {
        if (!event.submitter || !['backup_config', 'backup_test'].includes(event.submitter.value)) return;
        event.preventDefault();
        if (submitting || ownOperation !== null || stopped) return;
        const body = new FormData(form);
        const action = event.submitter.value;
        body.set('action', action);
        submitting = true;
        disable(true);
        note.textContent = 'Submitting request…';
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body, signal: controller.signal});
            if (response.redirected || [401, 403, 419].includes(response.status)) {
                stopped = true;
                note.textContent = 'Your session needs attention. Sign in again before continuing.';
                return;
            }
            const data = await response.json();
            if (!response.ok) {
                note.textContent = Object.values(data.errors || {}).flat().join(' ') || data.message || 'Request could not be queued.';
                return;
            }
            ownOperation = data.operation_id;
            ownAction = action;
            waiting = true;
            note.textContent = 'Request queued. Results update automatically.';
        } catch (_) {
            waiting = true;
            note.textContent = 'Request status is uncertain. Checking automatically before you retry.';
        } finally {
            clearTimeout(timeout);
            submitting = false;
            disable(stopped || ownOperation !== null);
            if (waiting && !stopped) refresh();
        }
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && waiting) refresh(); });
    window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); });
    refresh();
})();

(() => {
    'use strict';
    const get = id => document.getElementById(id), root = get('service-monitor-workspace');
    if (!root) return;
    const startup = root.dataset.startup === 'true';
    const compact = root.dataset.compact === 'true';
    const dialog = startup ? get('startup-dialog') : null;
    let reviewed = null;
    const refresh = get('services-refresh'), error = get('services-error'), note = get('services-status');
    let inventory = null, busy = false, submitting = false, reading = false, timer = null, sort = 'name', direction = 1;
    const node = (tag, text, classes = '') => {const value = document.createElement(tag); value.textContent = text; value.className = classes; return value;};
    const state = row => !row.installed ? 'unavailable' : row.state === 'active' ? 'running' : row.state === 'inactive' ? 'stopped' : row.state === 'failed' ? 'failed' : 'other';
    const descriptions = {
        'named.service': 'Authoritative DNS',
        'mariadb.service': 'Database server',
        'nginx.service': 'Web server',
        'dovecot.service': 'IMAP server',
        'asdig-mail-redis.service': 'Mail cache',
        'asdig-sogo-cache.service': 'Webmail cache',
        'chronyd.service': 'Time synchronization',
        'postfix.service': 'SMTP mail server',
        'rspamd.service': 'Spam filtering',
        'sogod.service': 'Webmail and calendars',
        'sshd.service': 'Secure shell',
    };
    const actions = {
        start: '<path d="m8 5 12 7-12 7z"/>',
        stop: '<rect x="6" y="6" width="12" height="12" rx="1"/>',
        restart: '<path d="M4 10a8 8 0 1 1 2 8M4 4v6h6"/>',
        reload: '<path d="M20 7v5h-5M4 17v-5h5M6 8a7 7 0 0 1 12-2l2 6M4 12l2 6a7 7 0 0 0 12-2"/>',
        status: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>',
    };
    function actionButton(action, disabled = false) {
        const label = action[0].toUpperCase() + action.slice(1);
        const button = node('button', '', 'service-action service-action--' + action);
        button.type = 'button';
        button.disabled = disabled;
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('aria-hidden', 'true');
        icon.setAttribute('fill', 'none');
        icon.setAttribute('stroke', 'currentColor');
        icon.setAttribute('stroke-width', '2');
        icon.innerHTML = actions[action];
        button.append(icon, label);
        return button;
    }
    function serviceNotes(service, allowed) {
        if (!service.installed) return 'Service not installed.';
        if (!service.runtime_revision) return service.revision ? 'Runtime controls unavailable.' : 'Unit settings unavailable for review.';
        const notes = [];
        if (service.runtime_note?.startsWith('Stop is protected')) {
            notes.push(service.startup_note?.startsWith('Required for') ? 'Stop and boot settings protected' : 'Stop protected');
        }
        if (service.state === 'active' && !allowed.includes('reload')) notes.push('Reload unavailable');
        if (service.state === 'active' && !allowed.includes('restart')) notes.push('Restart unavailable');
        if (service.state === 'active' && !allowed.includes('stop') && !notes.some(note => note.startsWith('Stop'))) notes.push('Stop unavailable');
        if (['inactive', 'failed'].includes(service.state) && !allowed.includes('start')) notes.push('Start unavailable');
        if (!allowed.length && !notes.length) notes.push('Runtime controls unavailable');
        return notes.length ? notes.join(' · ') : '—';
    }
    function showServiceDetails(service, status, memory) {
        const details = get('service-details-fields');
        details.replaceChildren();
        get('service-details-title').textContent = service.name + ' status';
        for (const [label, value] of Object.entries({
            Unit: service.id, State: status, Startup: service.startup,
            Memory: memory, PID: service.pid, 'Active since': service.active_since,
        })) {
            const field = node('div', '', 'flex justify-between gap-4');
            field.append(node('dt', label, 'text-slate-500'), node('dd', value || '—', 'text-right break-all'));
            details.append(field);
        }
        get('service-details').showModal();
    }
    function render() {
        const all = inventory?.services || [];
        if (!compact) for (const key of ['running', 'stopped', 'failed', 'unavailable']) {
            const count = all.filter(row => state(row) === key).length;
            const total = get('services-count-' + key);
            total.textContent = inventory ? count : '—';
            total.toggleAttribute('data-muted', !inventory || count === 0);
        }
        const search = get('services-search')?.value.trim().toLowerCase() || '', group = get('services-group')?.value, selected = get('services-state')?.value;
        const filtered = all.filter(row => (!compact || row.installed) && (!search || (row.name + ' ' + row.id).toLowerCase().includes(search)) && (!group || row.group === group) && (!selected || state(row) === selected));
        filtered.sort((a, b) => {
            if (sort === 'memory_bytes') {
                if (a[sort] === null && b[sort] !== null) return 1;
                if (b[sort] === null && a[sort] !== null) return -1;
            }
            const compared = sort === 'memory_bytes' ? (a[sort] ?? 0) - (b[sort] ?? 0) : String(a[sort]).localeCompare(String(b[sort]));
            return direction * compared || a.id.localeCompare(b.id);
        });
        const rows = get('services-rows'); rows.replaceChildren();
        for (const service of filtered) {
            const row = node('tr', '', 'border-b border-slate-100');
            const padding = compact ? 'p-3' : 'px-3 py-2';
            const label = node('td', '', padding + ' font-medium');
            label.append(node('span', service.name));
            if (!compact) label.append(node('span', service.id, 'mt-1 block text-xs text-slate-500'));
            if (compact) {
                const description = descriptions[service.id] || (service.group === 'PHP' ? 'Website PHP runtime' : service.group);
                if (description) label.append(node('span', description, 'block text-xs font-normal text-slate-500'));
            }
            row.append(label);
            if (!compact) row.append(node('td', service.group, padding));
            const status = node('td', !service.installed ? 'Not installed' : (compact ? service.state : service.state + ' / ' + service.substate), padding);
            if (service.state === 'failed') status.className += ' text-red-700';
            row.append(status);
            const memory = service.memory_bytes === null ? '—' : (service.memory_bytes / 1048576).toFixed(1) + ' MiB';
            if (compact) row.append(node('td', service.startup, padding));
            else for (const text of [memory, service.startup, service.pid || '—', service.active_since || '—']) row.append(node('td', String(text), padding));
            if (startup) {
                const runtime = node('td', '', padding);
                const controls = node('div', '', 'service-actions');
                const allowed = service.runtime_actions || [];
                for (const operation of ['start', 'stop', 'restart', 'reload']) {
                    const button = actionButton(operation, busy || submitting || !allowed.includes(operation));
                    button.addEventListener('click', () => {
                        if (busy || submitting) return;
                        reviewed={action:'service_runtime',service:service.id,operation,revision:service.runtime_revision,confirmation:operation.toUpperCase(),acknowledge:true};
                        get('startup-summary').textContent=service.name+': '+operation+'.';
                        get('startup-impact').textContent='This changes the service now and can interrupt applications using it. Automatic startup remains unchanged. Systemd state will be verified; application reachability is checked separately.';
                        get('startup-runtime-label').hidden=false; get('startup-runtime-action').textContent='Type '+operation.toUpperCase();
                        get('startup-runtime-confirmation').value=''; get('startup-runtime-confirmation').required=true; get('startup-runtime-confirmation').pattern=operation.toUpperCase();
                        get('startup-acknowledge').checked=false; dialog.showModal();
                    });
                    controls.append(button);
                }
                const details = actionButton('status');
                details.addEventListener('click', () => showServiceDetails(service, status.textContent, memory));
                controls.append(details);
                runtime.append(controls);
                row.append(runtime);
                if (compact) {
                    rows.append(row);
                    continue;
                }
                const cell = node('td', '', padding);
                if (service.can_enable || service.can_disable) {
                    const enable = service.can_enable;
                    const action = node('button', enable ? 'Enable at boot' : 'Disable at boot', 'text-blue-700 underline'); action.type = 'button'; action.disabled = busy || submitting;
                    action.addEventListener('click', () => {
                        if (busy || submitting) return;
                        if(get('startup-runtime-label')) {get('startup-runtime-label').hidden=true;get('startup-runtime-confirmation').required=false;get('startup-impact').textContent='Changes automatic startup only. The running service is not started or stopped.';}
                        reviewed = {action: 'service_startup', service: service.id, enabled: enable, revision: service.revision, acknowledge: true};
                        get('startup-summary').textContent = service.name + ': ' + service.startup + ' → ' + (enable ? 'enabled' : 'disabled') + '.';
                        get('startup-acknowledge').checked = false; dialog.showModal();
                    });
                    cell.append(action);
                }
                if (!cell.childElementCount) cell.textContent = '—';
                row.append(cell, node('td', serviceNotes(service, allowed), padding + ' text-xs text-slate-500'));
            }
            rows.append(row);
        }
        if (!filtered.length) {const row = node('tr', ''); const cell = node('td', compact ? 'No installed-service inventory is available yet.' : 'No services match these filters.', 'p-6 text-slate-500'); cell.colSpan = compact ? 4 : startup ? 10 : 7; row.append(cell); rows.append(row);}
        if (!compact) get('services-visible').textContent = filtered.length + ' of ' + all.length + ' services shown.';
    }
    function progress(identifier) {
        if (typeof window.asdigCreationProgress !== 'function') {error.textContent = 'Reload this page to load the progress interface.'; error.hidden = false; return;}
        window.asdigCreationProgress('/admin/server-operations/' + identifier, {onClose: () => load()});
    }
    const overviewClock = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Jakarta', day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    });
    function checkedTime(value) {
        const date = new Date(value);
        if (!compact || !Number.isFinite(date.getTime())) return value;
        const parts = Object.fromEntries(overviewClock.formatToParts(date).map(part => [part.type, part.value]));
        return parts.day + ' ' + parts.month + ', ' + parts.hour + ':' + parts.minute + ':' + parts.second + ' WIB';
    }
    async function load() {
        if (reading || document.hidden || !root.isConnected) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.statusUrl, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok || response.redirected) throw new Error('Service status could not be read. Check your session and retry.');
            const body = await response.json();
            if (typeof body.busy !== 'boolean' || !Array.isArray(body.operations) || (body.inventory && !Array.isArray(body.inventory.services))) throw new Error('Unexpected service status response.');
            if (!root.isConnected) return;
            inventory = body.inventory; busy = body.busy;
            if (busy || !get('services-rows').contains(document.activeElement)) render();
            note.textContent = inventory ? 'Last server check: ' + checkedTime(inventory.checked_at) : 'No service inventory yet. Click Refresh Status.';
            if (compact && inventory) {
                const checked = Date.parse(inventory.checked_at);
                note.dataset.dashboardChecked = Number.isFinite(checked) ? String(checked / 1000) : '';
                const stale = node('span', ' · Stale', 'font-semibold text-amber-800');
                stale.dataset.dashboardStale = '';
                stale.hidden = !(Number.isFinite(checked) && Date.now() - checked > 60000);
                note.append(stale);
            }
            if (!compact && !inventory && body.inventory_error) note.textContent = body.inventory_error;
            if (!compact) {
                const history = get('services-history');
                history.replaceChildren();
                for (const operation of body.operations) {
                    const row = node('div', '', 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm');
                    row.append(node('span', '#' + operation.id + ' · ' + operation.status + ' · ' + operation.message));
                    const button = node('button', 'View Progress', 'text-blue-700 underline'); button.type = 'button'; button.addEventListener('click', () => progress(operation.id)); row.append(button); history.append(row);
                }
                if (!body.operations.length) history.append(node('p', 'No service checks yet.', 'text-sm text-slate-500'));
            }
            timer = setTimeout(load, busy ? 3000 : (compact ? 10000 : 15000));
        } catch (failure) {error.textContent = failure.name === 'AbortError' ? 'Service status request timed out. Retry Refresh Status.' : failure.message; error.hidden = false; timer = setTimeout(load, 5000);}
        finally {reading = false; clearTimeout(timeout); refresh.disabled = busy || submitting;}
    }
    async function queue(payload) {
        if (busy || submitting) return;
        if (typeof window.asdigCreationProgress !== 'function') {error.textContent = 'Reload this page to load the progress interface.'; error.hidden = false; return;}
        submitting = true; refresh.disabled = true; error.hidden = true;
        if (startup) {get('startup-apply').disabled = true; get('startup-cancel').disabled = true;}
        let uncertain = false;
        const controller=new AbortController(), timeout=setTimeout(()=>controller.abort(),20000);
        try {
            const response = await fetch(root.dataset.storeUrl, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload), signal:controller.signal});
            if(response.redirected) throw new Error('Check your session before retrying.');
            uncertain = response.ok || response.status >= 500;
            const body = await response.json();
            if (!response.ok) throw new Error(body.errors ? Object.values(body.errors).flat().join(' ') : body.message || 'Service check could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw new Error('Unexpected operation response. Check recent service checks before retrying.');
            busy = true; progress(body.operation_id); load();
        } catch (failure) {if (failure instanceof TypeError || failure.name === 'AbortError') uncertain = true; error.textContent = (uncertain ? 'The check may already be queued. Check recent service checks before retrying. ' : '') + failure.message; error.hidden = false; if (uncertain) load();}
        finally {
            clearTimeout(timeout); submitting = false; refresh.disabled = busy;
            if (startup) {get('startup-apply').disabled = false; get('startup-cancel').disabled = false;}
            render();
        }
    }
    refresh.addEventListener('click', () => queue({action: startup ? 'startup_scan' : 'services_scan'}));
    if (startup) {
        dialog.addEventListener('cancel', event => event.preventDefault());
        get('startup-cancel').addEventListener('click', () => {if (!submitting) dialog.close();});
        get('startup-confirm').addEventListener('submit', event => {
            event.preventDefault(); if (!reviewed || !get('startup-acknowledge').checked || (reviewed.action === 'service_runtime' && get('startup-runtime-confirmation').value !== reviewed.confirmation)) return;
            const payload = reviewed;
            dialog.close();
            queue(payload);
        });
    }
    get('services-search')?.addEventListener('input', render);
    get('services-group')?.addEventListener('change', render);
    get('services-state')?.addEventListener('change', render);
    get('services-filters')?.addEventListener('submit', event => event.preventDefault());
    get('services-filters')?.addEventListener('reset', () => setTimeout(render, 0));
    document.querySelectorAll('[data-service-sort]').forEach(header => header.addEventListener('click', () => {
        direction = sort === header.dataset.serviceSort ? -direction : 1; sort = header.dataset.serviceSort;
        document.querySelectorAll('[data-service-sort]').forEach(item => {const selected = item === header; item.closest('th').setAttribute('aria-sort', selected ? (direction === 1 ? 'ascending' : 'descending') : 'none'); item.querySelector('[data-sort-indicator]').textContent = selected ? (direction === 1 ? '↑' : '↓') : '↕';});
        render();
    }));
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    workspaceSignal?.addEventListener('abort', () => clearTimeout(timer), {once: true});
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else load();
    }, {signal: workspaceSignal});
    load();
    window.asdigRefreshOnOpen?.(root, 'services', load);
})();
// ASDIG stacked-progress lifecycle v1.

(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const root = document.getElementById('date-time-workspace');
    if (!root) return;
    const get = id => root.querySelector('#' + id);
    const zone = get('time-zone'), search = get('time-zone-search'), refresh = get('time-refresh');
    const error = get('time-error'), dialog = get('time-dialog'), note = get('time-status');
    let clock = null, baseline = null, desired = '', dirty = false, busy = false, submitting = false, reading = false, reviewed = null;
    let clockEpoch = null, clockTick = 0, timer = null;
    const node = (tag, text, classes = '') => {const value = document.createElement(tag); value.textContent = text; value.className = classes; return value;};
    function controls() {
        refresh.disabled = busy || submitting;
        zone.disabled = busy || submitting || !clock;
        search.disabled = busy || submitting || !clock;
        get('time-review').disabled = busy || submitting || !dirty || !clock;
        get('time-discard').disabled = busy || submitting || !dirty;
        get('time-apply').disabled = submitting;
        get('time-cancel').disabled = submitting;
    }
    function options() {
        if (!clock) return;
        const query = search.value.trim().toLowerCase();
        zone.replaceChildren();
        for (const choice of clock.timezones.filter(item => item === desired || item.toLowerCase().includes(query))) {
            const option = node('option', choice); option.value = choice; zone.append(option);
        }
        zone.value = desired;
    }
    function tick() {
        if (!clock || clockEpoch === null) return;
        const time = new Date((clockEpoch + (performance.now() - clockTick) / 1000) * 1000);
        get('time-utc').textContent = time.toISOString().replace('T', ' ').slice(0, 19) + ' UTC';
        try {
            get('time-local').textContent = new Intl.DateTimeFormat('en-GB', {timeZone: clock.timezone, dateStyle: 'medium', timeStyle: 'medium'}).format(time);
        } catch {get('time-local').textContent = clock.local_time;}
    }
    async function load() {
        if (reading || !root.isConnected) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.statusUrl, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (!response.ok || response.redirected) throw new Error('Clock status could not be read. Check your session and retry.');
            const body = await response.json();
            if (!root.isConnected) return;
            if (typeof body.busy !== 'boolean' || !Array.isArray(body.operations) || !Number.isFinite(body.server_now) || (body.clock && (!Array.isArray(body.clock.timezones) || typeof body.clock.timezone !== 'string' || typeof body.clock.revision !== 'string'))) throw new Error('Unexpected clock status response.');
            clock = body.clock; busy = body.busy; clockEpoch = body.server_now; clockTick = performance.now();
            if (clock) {
                if (!dirty) {baseline = {...clock}; desired = clock.timezone;}
                options();
                get('time-current-zone').textContent = clock.timezone;
                get('time-ntp').textContent = clock.ntp_enabled ? 'Enabled' : 'Disabled';
                get('time-synchronized').textContent = clock.synchronized ? 'Yes' : 'No';
                get('time-rtc').textContent = clock.local_rtc ? 'Local time' : 'UTC';
                get('time-checked').textContent = clock.checked_at;
                note.textContent = dirty ? 'Your unsaved timezone selection is preserved.' : 'Clock status loaded.';
                tick();
            } else note.textContent = body.clock_error || 'No clock status yet. Click Refresh Status.';
            const history = get('time-history'); history.replaceChildren();
            for (const operation of body.operations) {
                const row = node('div', '', 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm');
                row.append(node('span', '#' + operation.id + ' · ' + operation.status + ' · ' + operation.message));
                const button = node('button', 'View Progress', 'text-blue-700 underline'); button.type = 'button'; button.addEventListener('click', () => progress(operation.id)); row.append(button); history.append(row);
            }
            if (!body.operations.length) history.append(node('p', 'No date and time operations yet.', 'text-sm text-slate-500'));
            if (busy) timer = setTimeout(load, 3000);
        } catch (failure) {error.textContent = failure.name === 'AbortError' ? 'Clock status request timed out. Retry Refresh Status.' : failure.message; error.hidden = false; if (root.isConnected) timer = setTimeout(load, 5000);}
        finally {reading = false; clearTimeout(timeout); controls();}
    }
    function progress(identifier, changed = false) {
        if (typeof window.asdigCreationProgress !== 'function') {error.textContent = 'Reload this page to load the progress interface.'; error.hidden = false; return;}
        window.asdigCreationProgress('/admin/server-operations/' + identifier, {onClose: async body => {if (changed && body?.completed) dirty = false; await load();}});
    }
    async function queue(payload) {
        if (busy || submitting) return;
        if (typeof window.asdigCreationProgress !== 'function') {error.textContent = 'Reload this page to load the progress interface.'; error.hidden = false; return;}
        submitting = true; error.hidden = true; controls();
        let uncertain = false;
        try {
            const response = await fetch(root.dataset.storeUrl, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload)});
            uncertain = response.ok || response.status >= 500;
            const body = await response.json();
            if (!response.ok) throw new Error(body.errors ? Object.values(body.errors).flat().join(' ') : body.message || 'Date and time request could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw new Error('Unexpected operation response. Check recent operations before retrying.');
            busy = true; progress(body.operation_id, payload.action === 'timezone'); load();
        } catch (failure) {if (failure instanceof TypeError) uncertain = true; dialog.close(); error.textContent = (uncertain ? 'The request may already be queued. Check recent operations before retrying. ' : '') + failure.message; error.hidden = false; if (uncertain) load();}
        finally {submitting = false; controls();}
    }
    refresh.addEventListener('click', () => queue({action: 'time_scan'}));
    search.addEventListener('input', options);
    zone.addEventListener('change', () => {desired = zone.value; dirty = desired !== baseline?.timezone; controls();});
    get('time-discard').addEventListener('click', () => {dirty = false; baseline = clock ? {...clock} : null; desired = clock?.timezone || ''; search.value = ''; options(); controls();});
    get('time-form').addEventListener('submit', event => {
        event.preventDefault(); if (busy || submitting || !dirty || !baseline || !get('time-form').reportValidity()) return;
        reviewed = {action: 'timezone', timezone: desired, revision: baseline.revision, acknowledge: true};
        get('time-change-summary').textContent = baseline.timezone + ' → ' + desired + '. The system clock instant stays the same; local timestamps and scheduled jobs use the new timezone.';
        get('time-acknowledge').checked = false; dialog.showModal();
    });
    dialog.addEventListener('cancel', event => event.preventDefault());
    get('time-cancel').addEventListener('click', () => {if (!submitting) dialog.close();});
    get('time-confirm').addEventListener('submit', event => {event.preventDefault(); if (reviewed && get('time-acknowledge').checked) queue(reviewed);});
    onWorkspace(document, 'asdig-workspace-leave', event => { if (dirty || submitting) event.preventDefault(); });
    onWorkspace(document, 'visibilitychange', () => {if (!document.hidden) load();});
    const ticker = setInterval(tick, 1000);
    workspaceSignal?.addEventListener('abort', () => { clearInterval(ticker); clearTimeout(timer); }, {once: true});
    load();
    window.asdigRefreshOnOpen?.(root, 'clock', load);
})();
// ASDIG stacked-progress lifecycle v1.

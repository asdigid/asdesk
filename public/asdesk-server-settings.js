(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    if (!document.getElementById('asdig-server-settings')) return;
    let busy = false, pending = null, refreshing = false, settingsEdited = false;
    const dialog = document.createElement('dialog');
    dialog.className = 'asdig-modal'; dialog.setAttribute('closedby', 'none'); dialog.setAttribute('aria-labelledby', 'server-change-title');
    dialog.innerHTML = '<div class="p-6"><h2 id="server-change-title" class="text-lg font-semibold">Review change</h2><p data-hostname-review class="mt-4 text-sm leading-6"></p><div class="mt-6 flex justify-end gap-3"><button type="button" data-hostname-cancel class="rounded-lg border border-slate-300 px-4 py-2">Cancel</button><button type="button" data-hostname-apply class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Confirm</button></div></div>';
    document.body.append(dialog);
    workspaceSignal?.addEventListener('abort', () => dialog.remove(), {once: true});
    const note = text => { const element = document.querySelector('[data-server-message]'); if (element) element.textContent = text; };
    const field = selector => document.querySelector(selector);
    async function refresh(result, quiet = false) {
        if (workspaceSignal?.aborted || refreshing) return;
        refreshing = true;
        const abort = new AbortController(), timeout = setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch('/admin/server-settings', {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, abort.signal]) : abort.signal});
            if (response.redirected || !response.ok) throw Error('Settings could not be refreshed. Reload the page.');
            const next = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('asdig-server-settings');
            if (!next) throw Error('Unexpected settings response.');
            if (workspaceSignal?.aborted) return;
            document.getElementById('asdig-server-settings').replaceWith(next);
            if (!quiet) note(result?.message || 'Server settings refreshed.');
        } catch (error) { if (!workspaceSignal?.aborted) note(error.message); }
        finally { clearTimeout(timeout); refreshing = false; }
    }
    onWorkspace(document, 'asdig-server-settings-refresh', event => { if (event.detail && !event.detail.busy) refresh(event.detail); });
    async function completed(result, job) {
        if (!result || result.busy) {
            note('The operation continues. ');
            const button = document.createElement('button'); button.type = 'button'; button.dataset.serverProgress = String(job.id); button.className = 'font-semibold text-blue-600'; button.textContent = 'View Progress'; field('[data-server-message]')?.append(button);
            return;
        }
        settingsEdited = false;
        if (result.failed) { if (['ssl', 'service_proxy_apply'].includes(result.action)) await refresh(result); else note(result.message); return; }
        await refresh(result);
    }
    function progress(id) { window.asdigCreationProgress('/admin/server-operations/' + id, {onClose: completed}); }
    async function submit(form, action = null) {
        if (busy) return;
        busy = true;
        const data = new FormData(form); if (action) data.set('action', action);
        const kind = data.get('action');
        if (['hostname','create_dns','pin_mail','ssl','service_proxy_apply'].includes(kind)) data.set('acknowledge', '1');
        const buttons = [...document.querySelectorAll('[data-server-setting] button, [data-hostname-readiness] button')], disabled = buttons.map(button => button.disabled);
        buttons.forEach(button => { button.disabled = true; });
        note(kind === 'preflight' ? 'Checking DNS readiness…' : 'Queueing reviewed change…');
        const abort = new AbortController(), timeout = setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch('/admin/server-settings/operations', {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body: data, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, abort.signal]) : abort.signal});
            if (response.redirected) throw Error('Session expired. Reload the page.');
            const result = await response.json();
            if (!response.ok) throw Error(Object.values(result.errors || {}).flat().join(' ') || 'Request could not be confirmed.');
            if (response.status !== 202 || !Number.isSafeInteger(result.operation_id) || result.operation_id < 1) throw Error('Unexpected operation response. Check recent operations before retrying.');
            note('Operation #' + result.operation_id + ' queued. Reload settings to track it if progress does not open.');
            if (typeof window.asdigCreationProgress === 'function') progress(result.operation_id);
        } catch (error) { note(error.name === 'AbortError' ? 'Submission timed out. Check recent operations before retrying.' : error.message); }
        finally { clearTimeout(timeout); busy = false; buttons.forEach((button, index) => { button.disabled = disabled[index]; }); }
    }
    onWorkspace(document, 'submit', event => {
        const form = event.target; if (!form.matches('[data-server-setting]')) return;
        event.preventDefault(); if (busy || !form.reportValidity()) return;
        const kind = form.querySelector('[name="action"]').value;
        if (['check','ssl_scan'].includes(kind)) { submit(form); return; }
        if (kind === 'ssl') {
            const selected = [...form.querySelectorAll('[name="services[]"]:checked')];
            if (!selected.length) { note('Select at least one service for SSL installation.'); return; }
            pending = form;
            dialog.querySelector('[data-hostname-review]').textContent = 'Apply SSL for: ' + selected.map(input => input.getAttribute('aria-label').replace(/^Select /, '')).join(', ') + '. Suitable certificates are reused; renewal or issuance happens only when needed. Active services are reloaded and their live TLS certificate verified. Stopped services remain stopped. Hostnames do not change.';
            dialog.showModal(); return;
        }
        if (kind === 'service_proxy_apply' && form.querySelector('[name="proxy_service"]')?.value === 'webmail') {
            dialog.querySelector('[data-hostname-review]').textContent = 'Apply HTTPS Webmail proxies for ready hosted domains. webmail.customer-domain will open the canonical Webmail service on port 443 while keeping the customer hostname. Missing A records are created only where ASDesk is the verified DNS provider; existing records are preserved. External DNS changes must be made at the DNS provider. Certificates are issued only after DNS resolves to this server. Existing Mail and Manage proxies are preserved.';
            pending = form;
            dialog.showModal(); return;
        }
        if (kind === 'service_proxy_apply' && form.querySelector('[name="proxy_service"]')?.value === 'mail') {
            dialog.querySelector('[data-hostname-review]').textContent = 'Apply HTTPS Mail proxies for every ready hosted domain. mail.customer-domain will open the same SOGo webmail service on port 443, keeping the customer hostname. Only Mail DNS is required. The worker will issue Mail certificates, validate NGINX and reload it. Existing Manage proxies on ports 2083 and 2087 are preserved.';
            pending = form;
            dialog.showModal(); return;
        }
        if (kind === 'service_proxy_apply') {
            dialog.querySelector('[data-hostname-review]').textContent = 'Apply white-label HTTPS proxies for every active hosted domain. manage.customer-domain:2083 and :2087 will proxy to the matching local panel ports while keeping the customer hostname. Only manage.customer-domain must point to this server. Website DNS, mail DNS and SOGo are not prerequisites. Certificates include only Manage hostnames. The worker will check DNS, issue certificates, validate NGINX, and then reload it. Domains with missing DNS or conflicting hostnames will be skipped.';
            pending = form;
            dialog.showModal(); return;
        }
        pending = form;
        const name = form.querySelector('[name="hostname"]').value;
        const current = form.querySelector('[name="expected_hostname"]').value;
        dialog.querySelector('[data-hostname-review]').textContent = kind === 'hostname'
            ? 'Change system hostname from ' + current + ' to ' + name + '. The current mail identity and panel URL are preserved. Afterward, ASDesk creates a missing A record in an approved managed zone. DNS conflicts are reported without overwriting records. rDNS/PTR is checked separately.'
            : 'Retry A record setup for ' + name + '. Existing records will not be overwritten. The system hostname and provider PTR records will not change.';
        dialog.showModal();
    });
    onWorkspace(document, 'click', event => {
        const button = event.target.closest('[data-server-progress]');
        if (button) progress(Number(button.dataset.serverProgress));
    });
    onWorkspace(document, 'click', async event => {
        const button = event.target.closest('[data-server-load-history]');
        if (!button || button.disabled) return;
        const container = button.closest('#asdig-server-settings');
        const list = container.querySelector('[data-server-history-list]');
        const message = container.querySelector('[data-server-history-message]');
        const url = new URL(button.dataset.historyUrl, location.href);
        if (url.origin !== location.origin || !/^[1-9][0-9]*$/.test(button.dataset.before)) return;
        url.searchParams.set('before', button.dataset.before);
        button.disabled = true; message.textContent = 'Loading older operations…';
        const abort = new AbortController(), timeout = setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch(url.href, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, abort.signal]) : abort.signal});
            if (response.redirected || !response.ok) throw Error('History could not be loaded. Try again.');
            const data = await response.json();
            if (!Array.isArray(data.operations)) throw Error('Unexpected history response.');
            if (!button.isConnected) return;
            const labels = {hostname: 'Hostname change', preflight: 'Hostname readiness', create_dns: 'Create hostname A record', pin_mail: 'Preserve mail identity', check: 'Identity / DNS check', ssl: 'Service SSL', ssl_scan: 'Service certificate inventory', service_proxy_apply: 'Customer service proxies'};
            for (const operation of data.operations) {
                const id = Number(operation.id);
                if (!Number.isSafeInteger(id) || id < 1) throw Error('Unexpected history record.');
                if (list.querySelector('[data-history-id="' + id + '"]')) continue;
                const row = document.createElement('li'); row.dataset.historyId = String(id); row.className = 'flex flex-wrap items-start justify-between gap-3 py-4 text-sm';
                const content = document.createElement('div');
                const link = document.createElement('button'); link.type = 'button'; link.dataset.serverProgress = String(id); link.className = 'font-medium text-blue-600'; link.textContent = (labels[operation.action] || operation.action) + ' #' + id;
                const detail = document.createElement('p'); detail.className = 'mt-2 text-xs text-slate-500'; detail.textContent = operation.message || '';
                const status = document.createElement('span'); status.className = 'text-xs text-slate-500'; status.textContent = operation.status + ' · ' + operation.created_at + ' UTC';
                content.append(link, detail); row.append(content, status); list.append(row);
            }
            const last = data.operations.at(-1);
            if (last) button.dataset.before = String(last.id);
            button.hidden = !data.has_more || !last;
            message.textContent = data.has_more ? 'Older operations loaded. Scroll down to view them.' : 'All operations loaded.';
        } catch (error) { message.textContent = error.name === 'AbortError' ? 'History request timed out. Try again.' : error.message; }
        finally { clearTimeout(timeout); button.disabled = false; }
    });
    dialog.addEventListener('cancel', event => event.preventDefault());
    dialog.querySelector('[data-hostname-cancel]').addEventListener('click', () => { pending = null; dialog.close(); });
    dialog.querySelector('[data-hostname-apply]').addEventListener('click', () => {
        const form = pending; pending = null; dialog.close(); if (form) submit(form);
    });
    const initial = Number(field('#asdig-server-settings').dataset.operationId);
    if (Number.isSafeInteger(initial) && initial > 0) {
        if (document.readyState === 'loading') onWorkspace(document, 'DOMContentLoaded', () => progress(initial), {once: true});
        else progress(initial);
    }
    onWorkspace(document, 'asdig-workspace-leave', event => { if (busy) event.preventDefault(); });
    onWorkspace(document, 'input', event => {
        if (event.target.closest('#asdig-server-settings [data-server-setting]')) settingsEdited = true;
    });
    onWorkspace(document, 'change', event => {
        if (event.target.closest('#asdig-server-settings [data-server-setting]')) settingsEdited = true;
    });
    function refreshOverview() {
        if (document.hidden || busy || settingsEdited || dialog.open) return;
        refresh(null, true);
    }
    const refreshTimer = setInterval(refreshOverview, 30_000);
    workspaceSignal?.addEventListener('abort', () => clearInterval(refreshTimer), {once: true});
    onWorkspace(document, 'visibilitychange', () => { if (!document.hidden) refreshOverview(); });
})();
// ASDIG stacked-progress lifecycle v1.

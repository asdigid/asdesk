(() => {
    'use strict';
    const dialog = document.getElementById('asdig-account-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const body = dialog.querySelector('[data-dialog-body]');
    const message = dialog.querySelector('[data-dialog-message]');
    const closeButton = dialog.querySelector('[data-dialog-close]');
    const footer = document.createElement('footer');
    footer.dataset.accountDetailsFooter = '';
    footer.hidden = true;
    dialog.append(footer);
    const baseDisabled = new WeakMap();
    let selected = null;
    let controller = null;
    let timer = null;
    let epoch = 0;
    let posting = false;
    let dirty = false;
    let editing = false;
    let pollFailures = 0;
    let operationURL = null;
    let operationID = null;

    function url(value) {
        const target = new URL(value, location.href);
        if (target.origin !== location.origin || !target.pathname.startsWith('/admin/')) throw new Error('Invalid account URL.');
        return target.href;
    }
    function content() { return body.querySelector('#asdig-account-dialog-content'); }
    function errors(text) {
        const box = body.querySelector('[data-dialog-errors]');
        if (box) { box.textContent = text; box.hidden = !text; }
        else message.textContent = text;
    }
    function controls() {
        for (const button of dialog.querySelectorAll('button[type="submit"], [data-edit-start]')) {
            if (!baseDisabled.has(button)) baseDisabled.set(button, button.disabled);
            button.disabled = baseDisabled.get(button) || posting || Boolean(operationURL) || button.closest('fieldset:disabled') !== null;
        }
    }
    async function request(target, options = {}) {
        const local = new AbortController();
        controller = local;
        const timeout = setTimeout(() => local.abort(), 15000);
        try {
            const response = await fetch(url(target), { credentials: 'same-origin', cache: 'no-store', ...options, signal: local.signal });
            if (response.redirected || response.status === 401 || response.status === 403 || response.status === 419) {
                throw new Error('Your session expired or access was refused. Reload this page before continuing.');
            }
            return response;
        } finally {
            clearTimeout(timeout);
            if (controller === local) controller = null;
        }
    }
    function refreshRow(fragment) {
        if (!selected) return;
        const row = document.querySelector(`[data-account-row="${selected.id}"]`);
        const status = row?.querySelector('[data-account-row-status]');
        const label = fragment.querySelector('[data-modal-account-status]');
        if (status && label) status.replaceChildren(label.cloneNode(true));
        // Reload the server-rendered row so PHP, contact and status all reflect applied settings.
        request(location.href, { headers: { Accept: 'text/html' } }).then(async (response) => {
            if (!response.ok || !row?.isConnected) return;
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = html.querySelector(`[data-account-row="${fragment.dataset.accountId}"]`);
            if (fresh) {
                const selected = row.querySelector('[data-select-account]')?.checked;
                const checkbox = fresh.querySelector('[data-select-account]');
                if (checkbox && selected !== undefined) checkbox.checked = selected;
                row.replaceWith(fresh);
                if (selected !== undefined) document.dispatchEvent(new CustomEvent('asdig-account-row-refreshed'));
            }
        }).catch(() => {});
    }
    async function load(successMessage = '') {
        const generation = epoch;
        const account = { ...selected };
        const response = await request(account.href, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!response.ok) throw new Error('Unable to load account details. Close and try again.');
        const html = new DOMParser().parseFromString(await response.text(), 'text/html');
        const fragment = html.getElementById('asdig-account-dialog-content');
        if (!fragment || fragment.dataset.accountId !== account.id) throw new Error('Unexpected account response. Reload the page.');
        if (generation !== epoch || !dialog.open) return;
        const overviewActions = fragment.querySelector('[data-account-overview-actions]');
        const settingsActions = fragment.querySelector('[data-settings-actions]');
        const save = settingsActions.querySelector('button[type="submit"]');
        save.setAttribute('form', settingsActions.closest('form').id);
        body.replaceChildren(fragment);
        footer.replaceChildren(overviewActions, settingsActions);
        footer.hidden = false;
        message.textContent = successMessage;
        dirty = editing = false;
        refreshRow(fragment);
        controls();
        if (['pending', 'provisioning', 'ssl_pending'].includes(fragment.dataset.accountState) && !operationURL) {
            timer = setTimeout(() => {
                timer = null;
                if (!dirty && !editing && dialog.open && !document.hidden) load().catch((error) => { message.textContent = error.message; });
            }, 5000);
        }
    }
    function cancelTimers() { clearTimeout(timer); timer = null; }
    async function open(row) {
        if (posting) return;
        if (dirty && !await window.asdigConfirmDiscard(dialog)) return false;
        epoch += 1;
        cancelTimers(); controller?.abort();
        selected = { id: row.dataset.accountRow, href: row.dataset.dialogUrl };
        operationURL = operationID = null;
        posting = dirty = editing = false;
        footer.replaceChildren();
        footer.hidden = true;
        body.scrollTop = 0;
        body.replaceChildren(); message.textContent = 'Loading account details…';
        if (!dialog.open) dialog.showModal();
        try { await load(); } catch (error) { if (error.name !== 'AbortError') message.textContent = error.message; }
    }
    async function close() {
        if (posting) { message.textContent = 'Submitting changes. Please wait for confirmation.'; return false; }
        if (dirty && !await window.asdigConfirmDiscard(dialog)) return false;
        epoch += 1;
        cancelTimers(); controller?.abort();
        // Clearing removes any password values from the page after closing.
        body.replaceChildren(); footer.replaceChildren(); footer.hidden = true;
        dialog.close(); dirty = false;
        const row = selected && document.querySelector(`[data-account-row="${selected.id}"]`);
        row?.focus();
        return true;
    }
    window.asdigCloseAccountDialog = close;
    async function tab(name, focus = false) {
        cancelTimers();
        if (dirty && !await window.asdigConfirmDiscard(dialog)) return;
        if (dirty) {
            for (const form of body.querySelectorAll('form')) form.reset();
            dirty = false;
        }
        for (const button of body.querySelectorAll('[data-account-tab]')) {
            const active = button.dataset.accountTab === name;
            button.setAttribute('aria-selected', String(active)); button.tabIndex = active ? 0 : -1;
            button.classList.toggle('border-blue-600', active); button.classList.toggle('text-blue-700', active);
            button.classList.toggle('border-transparent', !active);
            if (active && focus) button.focus();
        }
        for (const panel of body.querySelectorAll('[data-account-panel]')) panel.hidden = panel.dataset.accountPanel !== name;
        footer.hidden = name !== 'overview';
        body.scrollTop = 0;
    }
    function edit(enabled) {
        editing = enabled;
        cancelTimers();
        const form = body.querySelector('[data-account-settings]');
        if (!enabled) { form?.reset(); dirty = false; }
        body.querySelector('[data-account-overview]').hidden = enabled;
        body.querySelector('[data-account-editor]').hidden = !enabled;
        body.querySelector('[data-settings-fields]').disabled = !enabled;
        footer.querySelector('[data-account-overview-actions]').hidden = enabled;
        footer.querySelector('[data-settings-actions]').hidden = !enabled;
        body.scrollTop = 0;
        if (enabled) form.querySelector('input:not([type="hidden"])')?.focus();
    }
    async function poll() {
        timer = null;
        if (!dialog.open || !operationURL || document.hidden) return;
        const generation = epoch;
        try {
            const response = await request(operationURL, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Unable to check the operation. Open the full account page to inspect progress.');
            const operation = await response.json();
            if (generation !== epoch || !dialog.open) return;
            if (operation.id !== operationID || String(operation.account_id) !== selected.id || !['queued','running','succeeded','failed'].includes(operation.status)) throw new Error('Unexpected operation response.');
            pollFailures = 0;
            const labels = { queued: 'Queued — waiting for the root worker…', validating: 'Checking account identity…', php: 'Applying PHP settings…', website: 'Updating website settings…', verification: 'Verifying changes…', ssl: 'Checking SSL…', complete: 'Changes applied.' };
            message.textContent = operation.message || labels[operation.stage] || 'Applying account changes…';
            if (['succeeded', 'failed'].includes(operation.status)) {
                const result = operation.message || (operation.status === 'succeeded' ? 'Changes applied.' : 'Operation stopped. Inspect its journal before retrying.');
                operationURL = operationID = null;
                await load(result);
                if (operation.status === 'failed') errors(result);
                return;
            }
        } catch (error) {
            if (generation !== epoch) return;
            pollFailures += 1; message.textContent = error.message;
            if (pollFailures >= 3) { operationURL = operationID = null; controls(); return; }
        }
        if (dialog.open && operationURL) timer = setTimeout(poll, Math.min(3000 * 2 ** pollFailures, 15000));
    }
    document.addEventListener('click', (event) => {
        const row = event.target.closest('[data-account-row]');
        if (!row || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (event.target.closest('a, input, select, textarea') || (event.target.closest('button') && !event.target.closest('[data-open-account]'))) return;
        if (window.getSelection()?.toString()) return;
        event.preventDefault(); open(row);
    });
    document.addEventListener('keydown', (event) => {
        const row = event.target.closest('[data-account-row]');
        if (row && event.target === row && ['Enter', ' '].includes(event.key)) { event.preventDefault(); open(row); }
    });
    dialog.addEventListener('cancel', (event) => { event.preventDefault(); });
    closeButton.addEventListener('click', close);
    dialog.addEventListener('click', (event) => {
        const target = event.target.closest('button');
        if (!target) return;
        if (target.hasAttribute('data-account-tab') && !posting && !operationURL) tab(target.dataset.accountTab);
        if (target.hasAttribute('data-edit-start')) edit(true);
        if (target.hasAttribute('data-edit-cancel') || target.hasAttribute('data-dialog-cancel')) close();
    });
    dialog.addEventListener('keydown', (event) => {
        if (!event.target.matches('[data-account-tab]') || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault(); tab(['ArrowRight','End'].includes(event.key) ? 'credentials' : 'overview', true);
    });
    dialog.addEventListener('input', (event) => { if (event.target.closest('form')) { dirty = true; cancelTimers(); } });
    dialog.addEventListener('change', (event) => { if (event.target.closest('form')) { dirty = true; cancelTimers(); } });
    dialog.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!form.matches('[data-account-settings], [data-account-credentials]')) return;
        event.preventDefault();
        if (posting || operationURL || !form.reportValidity()) return;
        const password = form.querySelector('[name="password"]');
        const confirmation = form.querySelector('[name="password_confirmation"]');
        if (password && password.value !== confirmation.value) { errors('Password confirmation does not match.'); return; }
        cancelTimers(); posting = true; controls(); errors('');
        const generation = epoch;
        const data = new FormData(form);
        try {
            const response = await request(form.action, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: data });
            const result = await response.json();
            if (generation !== epoch) return;
            if (!response.ok) {
                if (response.status === 422) throw new Error(Object.values(result.errors || {}).flat().join(' ') || 'Check the highlighted fields.');
                throw new Error('The request could not be confirmed. Check the account before retrying.');
            }
            if (response.status !== 202 || String(result.account_id) !== selected.id || !Number.isInteger(result.operation_id)) throw new Error('Unexpected save response. Check the account before retrying.');
            operationURL = url(result.progress_url); operationID = result.operation_id;
            dirty = false;
            for (const field of body.querySelectorAll('[name="password"], [name="password_confirmation"]')) field.value = '';
            if (window.asdigCreationProgress) {
                const operation = operationID;
                operationURL = operationID = null;
                window.asdigCreationProgress('/admin/account-operations/' + operation, {onClose: async (result) => {
                    if (result?.failed) {
                        if(!dialog.open)dialog.showModal();
                        dirty = true;
                        controls();
                        errors(result.message || 'Changes could not be applied. Review the values before retrying.');
                        return;
                    }
                    body.replaceChildren();
                    footer.replaceChildren();
                    footer.hidden = true;
                    if (window.asdigRefreshAccountContext) await window.asdigRefreshAccountContext(result);
                    else document.dispatchEvent(new CustomEvent('asdig-account-list-refresh'));
                    document.querySelector(`[data-account-row="${selected.id}"]`)?.focus();
                }});
                return;
            }
            message.textContent = 'Changes queued. Waiting for the root worker…';
            pollFailures = 0;
            timer = setTimeout(poll, 1000);
        } catch (error) {
            if (generation === epoch) errors(error.name === 'AbortError' ? 'Submission timed out. The operation may already be queued; inspect the account before retrying.' : error.message);
        } finally { posting = false; controls(); }
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && dialog.open && operationURL && !timer) poll(); });
})();
// ASDIG stacked-progress lifecycle v1.

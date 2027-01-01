(() => {
    'use strict';
    function initialize() {
    if (window.asdigAccountBulkInitialized) return true;
    const reseller = document.body.dataset.customerRole === 'reseller';
    const toolbar = document.querySelector('[data-bulk-toolbar]');
    const dialog = document.getElementById('asdig-bulk-dialog');
    if (!toolbar) return false;
    window.asdigAccountBulkInitialized = true;
    const count = toolbar.querySelector('[data-selected-count]');
    const review = toolbar.querySelector('[data-bulk-review]');
    const boxes = () => [...document.querySelectorAll('[data-select-account]')];
    let selection = [];
    function updateSelection() {
        const current = boxes();
        selection = current.filter(box => box.checked).map(box => Number(box.value));
        count.textContent = `${selection.length} selected`;
        review.disabled = !selection.length;
        const all = document.querySelector('[data-select-page]');
        if (all) {
            all.checked = current.length > 0 && selection.length === current.length;
            all.indeterminate = selection.length > 0 && selection.length < current.length;
        }
    }
    function clearSelection() {
        for (const box of boxes()) box.checked = false;
        updateSelection();
    }
    document.addEventListener('change', event => {
        if (event.target.matches('[data-select-account]')) updateSelection();
        if (event.target.matches('[data-select-page]')) {
            for (const box of boxes()) box.checked = event.target.checked;
            updateSelection();
        }
    }, true);
    toolbar.querySelector('[data-selection-clear]').addEventListener('click', clearSelection);
    document.querySelector('[data-account-filters]')?.addEventListener('change', clearSelection);
    document.addEventListener('asdig-account-row-refreshed', updateSelection);
    document.addEventListener('asdig-account-list-updated', clearSelection);
    document.addEventListener('asdig-account-selection-clear', clearSelection);
    updateSelection();
    if (!dialog || typeof dialog.showModal !== 'function') return true;
    const title = dialog.querySelector('[data-bulk-title]');
    const closeButton = dialog.querySelector('[data-bulk-close]');
    const action = toolbar.querySelector('[data-bulk-action]');
    const message = dialog.querySelector('[data-bulk-message]');
    const results = dialog.querySelector('[data-bulk-results]');
    const progress = dialog.querySelector('[data-bulk-progress]');
    const apply = dialog.querySelector('[data-bulk-apply]');
    const acknowledgement = dialog.querySelector('[data-bulk-ack]');
    const confirmation = dialog.querySelector('[data-bulk-confirm]');
    const phpField = dialog.querySelector('[data-bulk-php-field]');
    const phpPicker = dialog.querySelector('[data-bulk-php]');
    let reviewedIds = [], targetPhp = '';
    let token = '', selectedAction = '', submitting = false, timer = null, outcomes = [], generation = 0, completed = false;
    function validURL(value) {
        const target = new URL(value, location.href);
        if (target.origin !== location.origin || !(reseller ? /^\/reseller\/accounts(?:\/bulk(?:\/preview)?|\/[1-9][0-9]*)$/.test(target.pathname) : target.pathname.startsWith('/admin/'))) throw new Error('Invalid bulk action URL.');
        return target.href;
    }
    async function request(value, data = null) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(validURL(value), { method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { Accept:'application/json', ...(data ? {'Content-Type':'application/json','X-CSRF-TOKEN':toolbar.querySelector('[name="_token"]').value} : {}) }, body: data ? JSON.stringify(data) : undefined, signal:controller.signal });
            if (response.redirected || [401,403,419].includes(response.status)) throw new Error('Session expired or access refused. Reload the page.');
            const body = await response.json();
            if (!response.ok) throw new Error(Object.values(body.errors || {}).flat().join(' ') || 'The request could not be confirmed. Inspect account operations before retrying.');
            return body;
        } finally { clearTimeout(timeout); }
    }
    function render() {
        results.replaceChildren();
        for (const result of outcomes) {
            const item = document.createElement('li');
            item.className = 'rounded-lg border border-slate-200 p-3';
            item.textContent = `${result.username}: ${result.status}${result.message ? ' — '+result.message : ''}`;
            results.append(item);
        }
        updateProgress();
    }
    function updateProgress() {
        if (!progress) return;
        const processing = title.textContent === 'Processing accounts';
        progress.hidden = !processing;
        if (!processing || outcomes.length === 0) return;
        const settled = outcomes.filter(result => !['queued','running'].includes(result.status)).length;
        progress.setAttribute('aria-valuetext', `${settled} of ${outcomes.length} accounts finished`);
        if (settled === 0) {
            progress.removeAttribute('value');
            return;
        }
        progress.value = Math.min(99, Math.floor(settled / outcomes.length * 100));
    }
    function enabled() {
        apply.textContent = completed ? 'Done' : submitting ? 'Processing…' : targetPhp ? `Apply PHP ${targetPhp}` : 'Confirm and queue action';
        apply.disabled = !completed && (submitting || !token || (targetPhp && !outcomes.some(row => row.status === 'will change')) || (selectedAction === 'delete' && (!acknowledgement.checked || confirmation.value !== 'DELETE')));
    }
    function finish() {
        completed = true;
        title.textContent = 'Bulk action result'; closeButton.textContent = 'Done';
        const succeeded = outcomes.filter(result => result.status === 'completed').length;
        if (succeeded === outcomes.length && succeeded > 0) {
            const labels = { suspend:'suspended', resume:'reactivated', delete:'deleted' };
            message.textContent = selectedAction === 'ssl'
                ? 'SSL processing finished. Check each account result; issuance can remain pending while DNS is checked.'
                : `${succeeded === 1 ? 'Account' : succeeded+' accounts'} ${labels[selectedAction] || 'updated'} successfully.`;
        } else {
            message.textContent = `Processing finished: ${succeeded} completed, ${outcomes.length-succeeded} skipped, failed or unconfirmed. Review each result below.`;
        }
        dialog.querySelector('[data-bulk-delete]').hidden = true;
        if (progress) {
            progress.hidden = false;
            progress.value = 100;
            progress.setAttribute('aria-valuetext', 'Account action finished');
        }
        clearSelection(); enabled();
    }
    async function poll() {
        timer = null;
        if (!dialog.open || document.hidden) return;
        const current = generation;
        for (const result of outcomes.filter(r => ['queued','running'].includes(r.status))) {
            try {
                const state = await request(result.progress_url);
                if (current !== generation) return;
                if (reseller && state.status === 'completed') state.status = 'succeeded';
                if (state.id !== result.operation_id || !['queued','running','succeeded','failed'].includes(state.status)) throw new Error('Unexpected operation response.');
                if (!reseller && state.account_id !== null && state.account_id !== result.id) throw new Error('Account identity changed.');
                result.status = state.status === 'succeeded' ? 'completed' : state.status;
                result.message = state.message || state.stage;
                result.failures = 0;
            } catch (error) {
                result.failures = (result.failures || 0) + 1;
                result.message = error.message;
                if (result.failures >= 3) { result.status = 'unknown — check account operations'; }
            }
        }
        render();
        if (outcomes.some(r => ['queued','running'].includes(r.status))) timer = setTimeout(poll, 5000);
        else finish();
    }
    acknowledgement.addEventListener('change', enabled); confirmation.addEventListener('input', enabled);
    async function preview(version = '') {
        const current = ++generation;
        token = ''; outcomes = []; targetPhp = '';
        message.textContent = 'Checking selected accounts…'; render(); enabled();
        try {
            const response = await request(toolbar.dataset.previewUrl, {
                ids: reviewedIds, action: selectedAction, ...(version ? {php_version: version} : {}),
            });
            if (!dialog.open || current !== generation) return;
            token = response.confirmation_token;
            targetPhp = response.php_version || '';
            if (targetPhp) {
                phpPicker.replaceChildren(...response.php_versions.map(value =>
                    new Option(`PHP ${value}${value === response.php_default ? ' (server default)' : ''}`, value)));
                phpPicker.value = targetPhp;
                phpField.hidden = false;
            }
            outcomes = reviewedIds.map(id => {
                const account = response.php_accounts?.[id];
                const username = response.accounts[id] || `Account #${id}`;
                if (!targetPhp) return {id, username, status: 'selected'};
                const skip = account ? account.skip : 'Account no longer exists.';
                return {id, username, status: skip ? 'skipped' : 'will change',
                    message: skip || `PHP ${account.current} → ${targetPhp}`};
            });
            render();
            message.textContent = targetPhp
                ? `${outcomes.filter(row => row.status === 'will change').length} of ${outcomes.length} accounts will change to PHP ${targetPhp}.`
                : `Review ${selectedAction} for ${outcomes.length} selected accounts. Ineligible accounts will be skipped.`;
            enabled();
        } catch (error) {
            if (dialog.open && current === generation) message.textContent = error.message;
        }
    }
    phpPicker.addEventListener('change', () => preview(phpPicker.value));
    review.addEventListener('click', () => {
        if (!selection.length) return;
        clearTimeout(timer); timer = null;
        reviewedIds = [...selection];
        selectedAction = action.value; submitting = false; completed = false;
        title.textContent = 'Review bulk action'; closeButton.textContent = 'Close';
        acknowledgement.checked = false; confirmation.value = '';
        phpField.hidden = true; phpPicker.replaceChildren();
        dialog.querySelector('[data-bulk-delete]').hidden = selectedAction !== 'delete';
        dialog.showModal();
        void preview();
    });
    apply.addEventListener('click', async () => {
        if (apply.disabled) return;
        if (completed) { close(); return; }
        submitting = true; phpPicker.disabled = true; enabled(); message.textContent = 'Submitting bulk request…';
        try {
            const response = await request(toolbar.dataset.applyUrl, { ids:outcomes.map(r=>r.id), action:selectedAction, confirmation_token:token, ...(targetPhp ? {php_version: targetPhp} : {}), delete_confirmation:confirmation.value, acknowledge:acknowledgement.checked ? '1' : '0' });
            phpField.hidden = true; outcomes = response.results; token = ''; render(); title.textContent = 'Processing accounts'; message.textContent = 'Requests queued. Root-worker checks and backups run per account.';
            updateProgress();
            if (window.asdigAccountBulkProgress) {
                window.asdigAccountBulkProgress(outcomes, {reseller});
                return;
            }
            if (outcomes.some(r=>r.status==='queued')) timer = setTimeout(poll, 2000); else finish();
        } catch (error) { token = ''; completed = true; title.textContent = 'Result needs review'; closeButton.textContent = 'Done'; message.textContent = `${error.message} Review the account operations before submitting again.`; }
        finally { submitting = false; phpPicker.disabled = false; enabled(); }
    });
    function close() { if (submitting) return; generation += 1; clearTimeout(timer); timer = null; dialog.close(); clearSelection(); if (completed) document.dispatchEvent(new CustomEvent('asdig-account-list-refresh')); }
    dialog.querySelector('[data-bulk-close]').addEventListener('click', close);
    dialog.addEventListener('close',()=>{generation++;clearTimeout(timer);timer=null;clearSelection();});
    dialog.addEventListener('cancel', event => {event.preventDefault();});
    document.addEventListener('visibilitychange', () => {if(!document.hidden && dialog.open && !document.querySelector('.asdig-creation-dialog[open]') && !timer && outcomes.some(r=>['queued','running'].includes(r.status)))poll();});
    return true;
    }
    if (!initialize()) {
        const observer = new MutationObserver(() => {
            if (initialize()) observer.disconnect();
        });
        observer.observe(document.documentElement, {childList: true, subtree: true});
    }
})();
// ASDIG stacked-progress lifecycle v1.

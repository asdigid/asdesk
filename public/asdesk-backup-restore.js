(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    let workspace = document.getElementById('restore-workspace');
    const dialog = document.getElementById('restore-dialog');
    if (!workspace || !dialog || !window.HTMLDialogElement) return;
    const content = document.getElementById('restore-dialog-content');
    const close = document.getElementById('restore-close');
    const dialogError = document.getElementById('restore-dialog-error');
    let submitting = false, reading = false, focus = null, pickerVersion = 0;
    onWorkspace(document, 'asdig-workspace-leave', event => { if (submitting) event.preventDefault(); });
    const message = (text, inDialog = dialog.open) => {
        const error = inDialog ? dialogError : document.getElementById('restore-error');
        error.textContent = text; error.hidden = !text;
    };
    function checked(value, pattern, query = false) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.username || url.password || url.hash || !pattern.test(url.pathname) || (!query && url.search)) throw new Error('Unexpected restore URL. Refresh the restore list.');
        for (const [key, value] of url.searchParams) {
            const valid = key === 'type'
                ? ['daily', 'weekly', 'monthly', 'manual'].includes(value)
                : ['review', 'page', 'account', 'backup'].includes(key) && /^[1-9][0-9]*$/.test(value);
            if (key === 'mode' && ['account', 'date'].includes(value)) continue;
            if (key === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(value)) continue;
            if (!valid) throw new Error('Invalid restore reference.');
        }
        return url;
    }
    async function read(url) {
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'text/html'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (!response.ok || response.redirected) throw new Error('Restore information could not be loaded. Check your session and retry.');
            return new DOMParser().parseFromString(await response.text(), 'text/html');
        } finally {clearTimeout(timeout);}
    }
    function show(report) {
        content.replaceChildren(report);
        dialogError.hidden = true;
        if (!dialog.open) {focus = document.activeElement; dialog.showModal();}
    }
    async function report(value) {
        if (workspaceSignal?.aborted) return;
        if (reading) return;
        reading = true;
        const finishLoading = window.asdigContentLoading?.(dialog.open ? content : workspace, 'Loading restore report…') || (() => {});
        close.disabled = true;
        try {
            const url = checked(value, /^\/admin\/restore-backup$/, true);
            const page = await read(url.href), section = page.querySelector('[data-restore-report]');
            if (!section) throw new Error('The restore review is not ready. Check its progress first.');
            show(section);
        } catch (error) {message(error.message);}
        finally {reading = false; close.disabled = false; finishLoading();}
    }
    async function refresh() {
        if (workspaceSignal?.aborted) return;
        try {
            const url = checked(location.href, /^\/admin\/restore-backup$/, true);
            url.searchParams.delete('review');
            const page = await read(url.href), next = page.getElementById('restore-workspace');
            if (!next) throw new Error('Restore list could not be refreshed.');
            pickerVersion++;
            workspace.replaceWith(next); workspace = next;
        } catch (error) {message(error.message, false);}
    }
    async function loadChoices(url, push) {
        const current = ++pickerVersion;
        const choices = workspace.querySelector('[data-restore-choices]');
        const filters = workspace.querySelector('[data-restore-filters]');
        if (!choices || !filters) return;

        choices.hidden = true;
        filters.setAttribute('aria-busy', 'true');
        message('', false);
        try {
            const target = checked(url, /^\/admin\/restore-backup$/, true);
            const page = await read(target.href);
            const next = page.querySelector('[data-restore-choices]');
            if (!next) throw new Error('Backup choices could not be loaded.');
            if (current !== pickerVersion || !choices.isConnected) return;
            choices.replaceWith(next);
            if (push && target.href !== location.href) history.pushState(null, '', target.href);
        } catch (error) {
            if (current === pickerVersion) message(error.message + ' Select a filter again to retry.', false);
        } finally {
            if (current === pickerVersion) filters.removeAttribute('aria-busy');
        }
    }

    function applyFilters(form) {
        const url = new URL(form.getAttribute('action'), location.href);
        for (const [key, value] of new FormData(form)) {
            if (value) url.searchParams.set(key, value);
        }
        loadChoices(url.href, true);
    }

    function syncRestoreSelectAll(form, type) {
        const selectAll = form.querySelector(`[data-restore-select-all="${type}"]`);
        const selector = type === 'databases' ? '[data-restore-database-as-is]' : '[data-restore-mailbox]';
        const choices = [...form.querySelectorAll(selector)].filter(choice => !choice.disabled);
        if (!selectAll) return;
        selectAll.checked = choices.length > 0 && choices.every(choice => choice.checked);
        selectAll.indeterminate = choices.some(choice => choice.checked) && !selectAll.checked;
    }

    function selectDomainStep(button) {
        if (button.disabled) return;
        const stepper = button.closest('[data-domain-stepper]');
        if (!stepper) return;
        const selected = button.dataset.domainStep;
        for (const step of stepper.querySelectorAll('[data-domain-step]')) {
            const active = step === button;
            step.toggleAttribute('aria-current', active);
            if (active) step.setAttribute('aria-current', 'step');
            step.classList.toggle('border-blue-600', active);
            step.classList.toggle('bg-blue-50', active);
        }
        for (const panel of stepper.querySelectorAll('[data-domain-panel]')) {
            panel.hidden = panel.dataset.domainPanel !== selected;
        }
    }

    function updateDatabaseSuffix(choice) {
        const field = choice.closest('div')?.querySelector('[data-restore-database-suffix]');
        if (!field) return;
        if (choice.checked) field.value = '';
        field.disabled = choice.checked;
    }

    onWorkspace(document, 'input', event => {
        if (!event.target.matches('[data-restore-account-search]')) return;
        const term = event.target.value.trim().toLowerCase();
        const account = event.target.form.elements.namedItem('account');
        const options = [...account.options].filter(option => option.value);
        const exact = term && options.find(option => option.dataset.username.toLowerCase() === term);
        for (const option of options) {
            const matches = exact ? option === exact
                : option.dataset.username.toLowerCase().includes(term) || option.dataset.domain.toLowerCase().includes(term);
            option.hidden = !matches;
        }
    });

    onWorkspace(document, 'change', event => {
        const target = event.target;
        if (target.matches('[data-restore-filters] select')) {
            applyFilters(target.form);
            return;
        }
        const selectAll = target.closest?.('[data-restore-select-all]');
        if (selectAll) {
            const form = selectAll.closest('form');
            const type = selectAll.dataset.restoreSelectAll;
            const selector = type === 'databases' ? '[data-restore-database-as-is]' : '[data-restore-mailbox]';
            for (const choice of form.querySelectorAll(selector)) {
                choice.checked = selectAll.checked;
                if (type === 'databases') updateDatabaseSuffix(choice);
            }
            syncRestoreSelectAll(form, type);
            return;
        }
        if (target.matches('[data-restore-database-as-is]')) {
            updateDatabaseSuffix(target);
            syncRestoreSelectAll(target.form, 'databases');
            return;
        }
        if (target.matches('[data-restore-database-suffix]')) {
            if (target.value.trim()) {
                const originalName = target.name.match(/^databases\[([^\]]+)\]$/)?.[1];
                const originalChoice = originalName
                    ? target.form.querySelector(`[data-restore-database-as-is][value="${CSS.escape(originalName)}"]`)
                    : null;
                if (originalChoice) {
                    originalChoice.checked = false;
                    updateDatabaseSuffix(originalChoice);
                }
                syncRestoreSelectAll(target.form, 'databases');
            }
            return;
        }
        if (target.matches('[data-restore-mailbox]')) syncRestoreSelectAll(target.form, 'mailboxes');
    });

    onWorkspace(window, 'popstate', () => {
        const url = new URL(location.href);
        if (url.pathname !== '/admin/restore-backup') return;
        const filters = workspace.querySelector('[data-restore-filters]');
        if (!filters) return;
        if ((url.searchParams.get('mode') || 'account') !== filters.elements.namedItem('mode').value) {
            location.reload();
            return;
        }
        for (const key of ['account', 'type', 'date']) {
            const field = filters.elements.namedItem(key);
            if (field) field.value = url.searchParams.get(key) || '';
        }
        loadChoices(url.href, false);
    });

    function progress(url, review = false) {
        if (typeof window.asdigCreationProgress !== 'function') throw new Error('Reload this page to load the progress interface.');
        window.asdigCreationProgress(url, {onClose: async body => {
            await refresh();
            const completedReviewId = review && body?.completed ? body.id : null;
            const componentReviewId = body?.action === 'restore_components' && !body.busy ? body.restore_review_id : null;
            const reviewId = completedReviewId || componentReviewId;
            if (Number.isSafeInteger(reviewId) && reviewId > 0) await report('/admin/restore-backup?review=' + reviewId);
        }});
    }
    close.addEventListener('click', () => {if (!submitting) {dialog.close(); focus?.focus?.();}});
    dialog.addEventListener('cancel', event => event.preventDefault());
    onWorkspace(document, 'click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        const domainStep = event.target.closest?.('[data-domain-step]');
        if (domainStep) {
            selectDomainStep(domainStep);
            return;
        }
        const pagination = event.target.closest?.('[data-restore-pagination] a');
        if (pagination && !submitting) {
            event.preventDefault();
            loadChoices(pagination.href, true);
            return;
        }
        const link = event.target.closest?.('[data-restore-open], [data-restore-progress]');
        if (!link || submitting) return;
        event.preventDefault();
        if (link.hasAttribute('data-restore-open')) report(link.href);
        else {
            try {if (dialog.open) dialog.close(); progress(checked(link.href, /^\/admin\/account-operations\/[1-9][0-9]*$/).pathname, link.dataset.restoreReview === 'true');}
            catch (error) {message(error.message);}
        }
    });
    onWorkspace(document, 'submit', async event => {
        if (event.target.matches('[data-restore-filters]')) {
            event.preventDefault();
            applyFilters(event.target);
            return;
        }
        const form = event.target.closest?.('[data-restore-action]');
        if (!form) return;
        event.preventDefault();
        if (submitting || form.dataset.restoreUncertain === 'true' || !form.reportValidity()) return;
        let url;
        try {
            if (typeof window.asdigCreationProgress !== 'function') throw new Error('Reload this page to load the progress interface.');
            url = checked(form.getAttribute('action'), form.dataset.restoreAction === 'review' ? /^\/admin\/backups\/[1-9][0-9]*\/review$/ : /^\/admin\/restore-backup\/[1-9][0-9]*\/(?:files|database|mailbox|components)$/);
        } catch (error) {message(error.message); return;}
        const data = new FormData(form), buttons = [...form.querySelectorAll('button')];
        submitting = true; close.disabled = true; buttons.forEach(button => {button.disabled = true;}); message('');
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        let uncertain = false;
        try {
            const response = await fetch(url.href, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body: data, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected || [401, 403, 419].includes(response.status)) throw new Error('Your session needs attention. Sign in again before restoring.');
            uncertain = response.ok || response.status >= 500;
            const body = await response.json();
            if (!response.ok) throw new Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Restore request could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw new Error('Unexpected restore response.');
            progress('/admin/account-operations/' + body.operation_id, form.dataset.restoreAction === 'review');
        } catch (error) {
            uncertain ||= error.name === 'AbortError' || error instanceof TypeError;
            const timedOut = error.name === 'AbortError' || error.name === 'TimeoutError' || controller.signal.aborted;
            uncertain ||= timedOut;
            message(timedOut ? 'The restore submission timed out. It may already be queued. Open Recent restore operations and View Progress before submitting again.' : (uncertain ? 'The operation may already be queued. Check Recent restore operations and progress before retrying. ' : '') + error.message);
            if (uncertain) {form.dataset.restoreUncertain = 'true'; await refresh();}
        } finally {
            clearTimeout(timeout); submitting = false; close.disabled = false;
            // An uncertain POST must not be submitted again from the same form.
            if (!uncertain) buttons.forEach(button => {button.disabled = false;});
        }
    });
    const initial = workspace.querySelector('[data-restore-report]');
    if (initial) show(initial);
})();
// ASDIG stacked-progress lifecycle v1.

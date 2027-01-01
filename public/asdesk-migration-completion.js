(() => {
    'use strict';

    const dialog = document.getElementById('migration-complete-dialog');
    const content = document.getElementById('migration-complete-content');
    const status = document.getElementById('migration-complete-status');
    const close = document.getElementById('migration-complete-close');
    const reviewButton = document.getElementById('migration-complete-review');
    if (!dialog || !content || !status || !close || !window.HTMLDialogElement) return;

    let activeReportUrl = '';
    let activeReviewId = null;
    let activeMigrationButton = null;
    let submitting = false;

    function message(text, error = false) {
        status.textContent = text;
        status.className = error
            ? 'border-b border-red-200 bg-red-50 p-5 text-sm text-red-800'
            : 'border-b border-slate-200 bg-slate-50 p-5 text-sm text-slate-600';
    }

    function localUrl(value, pathname) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.username || url.password || !pathname.test(url.pathname)) {
            throw new Error('This migration action has an invalid address. Refresh the page and retry.');
        }
        return url;
    }

    async function loadReport(reviewId) {
        activeReviewId = reviewId;
        const url = localUrl(activeReportUrl, /^\/admin\/restore-backup$/);
        url.searchParams.set('review', String(reviewId));
        url.searchParams.set('migration', '1');
        message('Loading the verified backup details…');
        const response = await fetch(url.href, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'text/html' },
        });
        if (!response.ok || response.redirected) {
            throw new Error('The verified backup details could not be loaded. Check your session and retry.');
        }
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const report = page.querySelector('[data-restore-report]');
        if (!report) {
            throw new Error('The backup check has not produced a review yet. Check its progress before retrying.');
        }
        content.replaceChildren(report);
        message('Choose what to copy to this server, then confirm the selected items.');
    }

    function trackOperation(operationId, review, hasNextDomain = false) {
        if (typeof window.asdigCreationProgress !== 'function') {
            message('The progress interface did not load. Refresh Migration before continuing.', true);
            return;
        }
        if (dialog.open) dialog.close();
        window.asdigCreationProgress(`/admin/account-operations/${operationId}`, {
            completionActionLabel: review ? 'Choose what to copy' : (operation) =>
                operation?.completed && !operation.failed && !operation.attention
                    ? (hasNextDomain ? 'Continue' : 'Finish / Close')
                    : null,
            completionActionNote: review ? 'The backup check finished. Choose what to copy.' : (operation) =>
                operation?.completed && !operation.failed && !operation.attention
                    ? (hasNextDomain ? 'The domain copy finished. Continue to the next domain.' : 'All domain copies are complete.')
                    : null,
            onClose: async (operation) => {
                if (operation?.completed && !operation.failed && !operation.attention && !review && !hasNextDomain) {
                    message('All domain copies are complete.');
                    return;
                }
                if (!dialog.open) dialog.showModal();
                if (operation?.completed) {
                    try {
                        await loadReport(review ? operation.id : activeReviewId);
                    } catch (error) {
                        message(error.message, true);
                    }
                } else if (review) {
                    message('Backup checking is still running or needs attention. Review its progress, then try this account again.', true);
                } else {
                    message('Copy operation finished. Reopen Complete migration to refresh the account report.');
                }
            },
        });
    }

    async function startReview(button) {
        const url = localUrl(button.dataset.reviewUrl, /^\/admin\/backups\/[1-9][0-9]*\/review$/);
        activeReportUrl = button.dataset.reportUrl || '';
        localUrl(activeReportUrl, /^\/admin\/restore-backup$/);
        content.replaceChildren();
        document.getElementById('migration-complete-account').textContent =
            `${button.dataset.accountName || 'Account'} · staged backup #${button.dataset.backupId || ''}`;
        message('Checking the staged backup and its contents…');
        if (!dialog.open) dialog.showModal();
        const token = button.dataset.csrf;
        const response = await fetch(url.href, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !Number.isSafeInteger(result.operation_id) || result.operation_id < 1) {
            throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Backup checking could not be started.');
        }
        trackOperation(result.operation_id, true);
    }

    function prepareMigration(button) {
        activeMigrationButton = button;
        activeReviewId = null;
        activeReportUrl = button.dataset.reportUrl || '';
        document.getElementById('migration-complete-account').textContent =
            `${button.dataset.accountName || 'Account'} · staged backup #${button.dataset.backupId || ''}`;
        content.replaceChildren();
        const description = document.createElement('p');
        description.className = 'text-sm text-slate-600';
        description.textContent = 'The backup will be checked and its contents shown here. You can then select what to copy to this server.';
        content.append(description, reviewButton);
        message('Checking the staged backup and its contents…');
        if (!dialog.open) dialog.showModal();
        reviewButton.click();
    }

    document.addEventListener('click', async (event) => {
        const button = event.target.closest?.('[data-migration-complete]');
        if (!button || submitting) return;
        event.preventDefault();
        prepareMigration(button);
    });

    reviewButton.addEventListener('click', async () => {
        if (!activeMigrationButton || submitting) return;
        reviewButton.disabled = true;
        try {
            await startReview(activeMigrationButton);
        } catch (error) {
            message(error.message, true);
            const description = document.createElement('p');
            description.className = 'text-sm text-slate-600';
            description.textContent = 'The backup will be checked and its contents shown here. You can then select what to copy to this server.';
            content.replaceChildren(description, reviewButton);
        } finally {
            reviewButton.disabled = false;
        }
    });

    content.addEventListener('click', (event) => {
        const step = event.target.closest?.('[data-domain-step]');
        if (!step || step.disabled) return;
        const stepper = step.closest('[data-domain-stepper]');
        if (!stepper) return;
        const selected = step.dataset.domainStep;
        for (const item of stepper.querySelectorAll('[data-domain-step]')) {
            const active = item === step;
            if (active) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
            item.classList.toggle('border-blue-600', active);
            item.classList.toggle('bg-blue-50', active);
        }
        for (const panel of stepper.querySelectorAll('[data-domain-panel]')) {
            panel.hidden = panel.dataset.domainPanel !== selected;
        }
    });

    content.addEventListener('change', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement)) return;
        const selectAll = target.closest('[data-restore-select-all]');
        if (selectAll) {
            const type = selectAll.dataset.restoreSelectAll;
            const selector = type === 'databases' ? '[data-restore-database-as-is]' : '[data-restore-mailbox]';
            for (const choice of content.querySelectorAll(selector)) {
                choice.checked = selectAll.checked;
                if (type === 'databases') {
                    const suffix = choice.closest('div')?.querySelector('[data-restore-database-suffix]');
                    if (suffix) suffix.disabled = choice.checked;
                }
            }
            return;
        }
        if (target.matches('[data-restore-database-as-is]')) {
            const suffix = target.closest('div')?.querySelector('[data-restore-database-suffix]');
            if (suffix) {
                suffix.disabled = target.checked;
                if (target.checked) suffix.value = '';
            }
        }
        if (target.matches('[data-restore-database-suffix]') && target.value.trim()) {
            const database = target.name.match(/^databases\[([^\]]+)\]$/)?.[1];
            const original = database
                ? content.querySelector(`[data-restore-database-as-is][value="${CSS.escape(database)}"]`)
                : null;
            if (original) original.checked = false;
        }
    });

    content.addEventListener('submit', async (event) => {
        const form = event.target.closest?.('[data-restore-action]');
        if (!form) return;
        event.preventDefault();
        if (submitting || !form.reportValidity()) return;
        submitting = true;
        const buttons = [...form.querySelectorAll('button')];
        buttons.forEach((button) => { button.disabled = true; });
        message('Queuing the selected copy operation…');
        try {
            const url = localUrl(form.action, /^\/admin\/restore-backup\/[1-9][0-9]*\/(?:files|database|mailbox|components)$/);
            const response = await fetch(url.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            if (response.redirected || [401, 403, 419].includes(response.status)) {
                throw new Error('Your session needs attention. Sign in again before continuing.');
            }
            const result = await response.json().catch(() => ({}));
            if (!response.ok || !Number.isSafeInteger(result.operation_id) || result.operation_id < 1) {
                throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'The copy operation could not be queued.');
            }
            const panel = form.closest('[data-domain-panel]');
            const currentIndex = Number(panel?.dataset.domainPanel);
            const stepper = panel?.closest('[data-domain-stepper]');
            const hasNextDomain = [...(stepper?.querySelectorAll('[data-domain-step]') || [])]
                .some((step) => Number(step.dataset.domainStep) > currentIndex && step.dataset.domainStatus !== 'completed');
            trackOperation(result.operation_id, false, hasNextDomain);
        } catch (error) {
            message(error.message, true);
        } finally {
            submitting = false;
            buttons.forEach((button) => { button.disabled = false; });
        }
    });

    close.addEventListener('click', () => {
        if (!submitting) dialog.close();
    });
})();

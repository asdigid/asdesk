(() => {
    'use strict';

    const dialog = document.getElementById('migration-complete-dialog');
    const content = document.getElementById('migration-complete-content');
    const status = document.getElementById('migration-complete-status');
    const close = document.getElementById('migration-complete-close');
    const reviewButton = document.getElementById('migration-complete-review');
    const clearResultDialog = document.getElementById('migration-clear-result-dialog');
    const clearResultCancel = document.getElementById('migration-clear-result-cancel');
    const clearResultConfirm = document.getElementById('migration-clear-result-confirm');
    const selectAllDialog = document.getElementById('migration-select-all-dialog');
    const selectAllCancel = document.getElementById('migration-select-all-cancel');
    const selectAllConfirm = document.getElementById('migration-select-all-confirm');
    const bulkDialog = document.getElementById('migration-bulk-dialog');
    const bulkStart = document.getElementById('migration-bulk-start');
    const bulkCancel = document.getElementById('migration-bulk-cancel');
    const bulkConfirm = document.getElementById('migration-bulk-confirm');
    const finalResult = document.getElementById('migration-final-result');
    const resultsSection = document.getElementById('migration-results');
    const accountResultCards = document.getElementById('migration-account-result-cards');
    const finalResultTitle = document.getElementById('migration-final-result-title');
    const finalResultMessage = document.getElementById('migration-final-result-message');
    const finalResultReview = document.getElementById('migration-final-result-review');
    const finalResultAction = document.getElementById('migration-final-result-action');
    if (!dialog || !content || !status || !close || !window.HTMLDialogElement) return;

    let activeReportUrl = '';
    let activeReviewId = null;
    let activeMigrationButton = null;
    let submitting = false;
    let bulkMigrationActive = false;
    const totalMigrationAccounts = Number(document.getElementById('migration-step-5')?.dataset.migrationAccountTotal)
        || document.querySelectorAll('[data-migration-complete], [data-migration-account-completed]').length;
    const completedMigrationAccounts = [...document.querySelectorAll('[data-migration-account-completed]')]
        .map((account) => account.dataset.accountName)
        .filter((accountName) => typeof accountName === 'string' && accountName !== '');

    function message(text, error = false) {
        status.textContent = text;
        status.className = error
            ? 'border-b border-red-200 bg-red-50 p-5 text-sm text-red-800'
            : 'border-b border-slate-200 bg-slate-50 p-5 text-sm text-slate-600';
    }

    function showCompletedMigration() {
        if (!finalResult || !resultsSection || !accountResultCards || !activeMigrationButton) return;
        const completedAccount = activeMigrationButton.dataset.accountName || 'Account';
        activeMigrationButton.removeAttribute('data-migration-complete');
        activeMigrationButton.disabled = true;
        activeMigrationButton.className = 'inline-flex cursor-default rounded-lg bg-emerald-100 px-3 py-2 font-semibold text-emerald-800';
        activeMigrationButton.textContent = 'Migration completed';
        activeMigrationButton.setAttribute('aria-label', `${completedAccount}: migration completed`);
        activeMigrationButton = null;

        const remainingAccounts = document.querySelectorAll('[data-migration-complete]').length;
        completedMigrationAccounts.push(completedAccount);
        if (remainingAccounts > 0) {
            resultsSection.hidden = true;
            document.querySelector('[data-migration-current-step]').textContent =
                `Step 4 of 4 · Complete migration · ${remainingAccounts} account${remainingAccounts === 1 ? '' : 's'} remaining`;
            return;
        }

        accountResultCards.replaceChildren();
        for (const accountName of completedMigrationAccounts) {
            const accountCard = document.createElement('article');
            accountCard.className = 'rounded-xl border border-emerald-200 bg-white p-4';
            const accountTitle = document.createElement('h3');
            accountTitle.className = 'font-semibold text-emerald-800';
            accountTitle.textContent = `${accountName} · Complete`;
            const accountMessage = document.createElement('p');
            accountMessage.className = 'mt-1 text-sm text-slate-600';
            accountMessage.textContent = 'The selected account content was copied successfully.';
            accountCard.append(accountTitle, accountMessage);
            accountResultCards.prepend(accountCard);
        }
        resultsSection.hidden = false;
        finalResultTitle.textContent = 'Migration complete';
        finalResultMessage.textContent = `${completedMigrationAccounts.length} of ${totalMigrationAccounts} accounts and their selected domains were copied successfully.`;
        finalResultAction.textContent = 'Run another migration';
        finalResultAction.dataset.resultAction = 'another';
        finalResult.hidden = false;
        const completionStep = document.getElementById('migration-step-5');
        if (completionStep) {
            completionStep.open = false;
            completionStep.classList.remove('border-blue-300');
            completionStep.classList.add('border-slate-200');
        }
        document.querySelector('[data-migration-current-step]').textContent = 'Migration complete';
        const stepOne = document.querySelector('[data-migration-step][data-step-number="1"]');
        if (stepOne) stepOne.open = false;
        resultsSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function showAccountCompletionChoice(accountName, nextMigrationButton) {
        const remainingAccounts = document.querySelectorAll('[data-migration-complete]').length;
        const summary = document.createElement('p');
        summary.className = 'text-sm leading-6 text-slate-600';
        summary.textContent = `${accountName} is complete. ${remainingAccounts} account${remainingAccounts === 1 ? '' : 's'} remain.`;
        const actions = document.createElement('div');
        actions.className = 'flex flex-wrap gap-3';
        const closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700';
        closeButton.textContent = 'Close';
        closeButton.addEventListener('click', () => dialog.close());
        const continueButton = document.createElement('button');
        continueButton.type = 'button';
        continueButton.className = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800';
        continueButton.textContent = 'Continue to next migration';
        continueButton.addEventListener('click', () => prepareMigration(nextMigrationButton));
        actions.append(closeButton, continueButton);
        content.replaceChildren(summary, actions);
        message('This account migration completed successfully.');
        if (!dialog.open) dialog.showModal();
    }

    function updateRestoreSubmit(form) {
        const button = form.querySelector('[data-restore-submit]');
        const hasSelection = [...form.querySelectorAll('input[type="checkbox"]')].some((input) =>
            input.checked && !input.matches('[data-restore-select-all], [name="acknowledge"], [name="replace_credentials"]'))
            || [...form.querySelectorAll('[data-restore-database-suffix]')].some((input) =>
                input.value.trim() !== '' && !input.disabled && input.checkValidity());
        if (button) button.disabled = submitting || !form.checkValidity() || !hasSelection;
    }

    function localUrl(value, pathname) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.username || url.password || !pathname.test(url.pathname)) {
            throw new Error('This migration action has an invalid address. Refresh the page and retry.');
        }
        return url;
    }

    async function persistCompletedMigration(button) {
        const url = localUrl(button.dataset.completeUrl, /^\/admin\/migration\/asdesk\/backups\/[1-9][0-9]*\/complete-account$/);
        const token = button.dataset.csrf;
        const response = await fetch(url.href, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            },
            body: JSON.stringify({ job: button.dataset.job }),
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || result.completed !== true) {
            throw new Error(result.message || 'The completion state could not be saved.');
        }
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
        if (report.querySelector('input[name="migration"][value="1"]')) {
            const selectAllPanel = document.createElement('div');
            selectAllPanel.className = 'mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-blue-200 bg-blue-50 p-3';
            const selectAllNote = document.createElement('p');
            selectAllNote.className = 'text-sm text-blue-900';
            selectAllNote.textContent = 'Choose each copy option yourself, or select all available options for this account.';
            const selectAllButton = document.createElement('button');
            selectAllButton.type = 'button';
            selectAllButton.dataset.migrationSelectAll = 'true';
            selectAllButton.className = 'rounded-lg border border-blue-300 bg-white px-3 py-2 text-sm font-semibold text-blue-800 hover:bg-blue-100';
            selectAllButton.textContent = 'Select all copy options';
            selectAllPanel.append(selectAllNote, selectAllButton);
            report.prepend(selectAllPanel);
        }
        content.replaceChildren(report);
        content.querySelectorAll('[data-restore-action]').forEach(updateRestoreSubmit);
        message('Choose what to copy to this server, then confirm the selected items.');
    }

    function queueBulkDomain() {
        const form = content.querySelector('[data-restore-action="components"]');
        if (!form) {
            bulkMigrationActive = false;
            message('Bulk migration stopped because the next domain has no available copy form. Review this account before continuing.', true);
            return;
        }

        for (const input of form.querySelectorAll('input[type="checkbox"]')) {
            input.checked = true;
            if (input.matches('[data-restore-database-as-is]')) {
                const suffix = input.closest('div')?.querySelector('[data-restore-database-suffix]');
                if (suffix) {
                    suffix.value = '';
                    suffix.disabled = true;
                }
            }
        }
        const confirmation = form.querySelector('[name="confirmation"]');
        const acknowledge = form.querySelector('[name="acknowledge"]');
        if (confirmation) confirmation.value = 'COPY';
        if (acknowledge) acknowledge.checked = true;
        updateRestoreSubmit(form);

        const hasSelection = [...form.querySelectorAll('input[type="checkbox"]')].some((input) =>
            input.checked && !input.matches('[data-restore-select-all], [name="acknowledge"], [name="replace_credentials"]'))
            || [...form.querySelectorAll('[data-restore-database-suffix]')].some((input) =>
                input.value.trim() !== '' && !input.disabled && input.checkValidity());
        if (!hasSelection) {
            bulkMigrationActive = false;
            message('Bulk migration stopped because this domain has no available copy options. Review this account before continuing.', true);
            return;
        }

        message('Bulk migration is copying the selected options for this domain…');
        form.requestSubmit();
    }

    function trackOperation(operationId, review, hasNextDomain = false) {
        if (typeof window.asdigCreationProgress !== 'function') {
            message('The progress interface did not load. Refresh Migration before continuing.', true);
            return;
        }
        if (dialog.open) dialog.close();
        window.asdigCreationProgress(`/admin/account-operations/${operationId}`, {
            dialogMaxWidth: '60rem',
            onSuccess: bulkMigrationActive ? async () => {} : undefined,
            completionActionLabel: review ? 'Choose what to copy' : (operation) => {
                if (!operation?.completed || operation.failed || operation.attention) return null;
                if (hasNextDomain) return 'Continue';
                if (!bulkMigrationActive && document.querySelectorAll('[data-migration-complete]').length > 1) {
                    return 'Finish account';
                }
                return document.querySelectorAll('[data-migration-complete]').length > 1
                    ? 'Continue to next migration'
                    : 'Finish migration';
            },
            completionActionNote: review ? 'The backup check finished. Choose what to copy.' : (operation) => {
                if (!operation?.completed || operation.failed || operation.attention) return null;
                if (hasNextDomain) return 'The domain copy finished. Continue to the next domain.';
                const remainingAccounts = document.querySelectorAll('[data-migration-complete]').length - 1;
                return remainingAccounts > 0
                    ? `This account is complete. ${remainingAccounts} account${remainingAccounts === 1 ? '' : 's'} remain in Step 4.`
                    : 'This was the last account. Finish to see the completed migration summary.';
            },
            onClose: async (operation) => {
                if (operation?.completed && !operation.failed && !operation.attention && !review && !hasNextDomain) {
                    try {
                        const completedAccount = activeMigrationButton?.dataset.accountName || 'Account';
                        await persistCompletedMigration(activeMigrationButton);
                        showCompletedMigration();
                        const nextMigrationButton = document.querySelector('[data-migration-complete]');
                        if (nextMigrationButton) {
                            if (bulkMigrationActive) {
                                prepareMigration(nextMigrationButton);
                            } else {
                                showAccountCompletionChoice(completedAccount, nextMigrationButton);
                            }
                        }
                    } catch (error) {
                        bulkMigrationActive = false;
                        if (!dialog.open) dialog.showModal();
                        message(`The account copy completed, but its completion state could not be saved. ${error.message}`, true);
                    }
                    return;
                }
                if (!dialog.open) dialog.showModal();
                if (operation?.completed && !operation.failed && !operation.attention) {
                    try {
                        await loadReport(review ? operation.id : activeReviewId);
                        if (bulkMigrationActive) {
                            queueBulkDomain();
                        }
                    } catch (error) {
                        bulkMigrationActive = false;
                        message(error.message, true);
                    }
                } else if (review) {
                    bulkMigrationActive = false;
                    message('Backup checking is still running or needs attention. Review its progress, then try this account again.', true);
                } else {
                    bulkMigrationActive = false;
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
            bulkMigrationActive = false;
            message(error.message, true);
            const description = document.createElement('p');
            description.className = 'text-sm text-slate-600';
            description.textContent = 'The backup will be checked and its contents shown here. You can then select what to copy to this server.';
            content.replaceChildren(description, reviewButton);
        } finally {
            reviewButton.disabled = false;
        }
    });

    bulkStart?.addEventListener('click', () => {
        if (bulkDialog && !bulkDialog.open) bulkDialog.showModal();
    });

    bulkCancel?.addEventListener('click', () => bulkDialog?.close());

    bulkConfirm?.addEventListener('click', () => {
        const firstMigrationButton = document.querySelector('[data-migration-complete]');
        if (!firstMigrationButton) {
            bulkDialog?.close();
            message('There are no remaining accounts to migrate.', true);
            return;
        }
        bulkMigrationActive = true;
        bulkDialog?.close();
        prepareMigration(firstMigrationButton);
    });

    finalResultAction?.addEventListener('click', () => {
        if (clearResultDialog && !clearResultDialog.open) clearResultDialog.showModal();
    });

    finalResultReview?.addEventListener('click', () => {
        const step = document.getElementById('migration-step-5');
        if (step) {
            step.open = true;
            step.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
        const form = target.closest('[data-restore-action]');
        if (form) updateRestoreSubmit(form);
        const selectAll = target.closest('[data-restore-select-all]');
        if (selectAll) {
            const type = selectAll.dataset.restoreSelectAll;
            const selector = type === 'databases' ? '[data-restore-database-as-is]' : '[data-restore-mailbox]';
            const selectionScope = selectAll.closest('fieldset') || form || content;
            for (const choice of selectionScope.querySelectorAll(selector)) {
                choice.checked = selectAll.checked;
                if (type === 'databases') {
                    const suffix = choice.closest('div')?.querySelector('[data-restore-database-suffix]');
                    if (suffix) {
                        suffix.disabled = choice.checked;
                        if (choice.checked) suffix.value = '';
                    }
                }
            }
            if (form) updateRestoreSubmit(form);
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

    content.addEventListener('click', (event) => {
        if (!event.target.closest?.('[data-migration-select-all]')) return;
        if (selectAllDialog && !selectAllDialog.open) selectAllDialog.showModal();
    });

    selectAllCancel?.addEventListener('click', () => selectAllDialog.close());
    selectAllConfirm?.addEventListener('click', () => {
        for (const form of content.querySelectorAll('[data-restore-action]')) {
            for (const input of form.querySelectorAll('input[type="checkbox"]')) {
                if (input.disabled || input.name === 'acknowledge') continue;
                input.checked = true;
                if (input.matches('[data-restore-database-as-is]')) {
                    const suffix = input.closest('div')?.querySelector('[data-restore-database-suffix]');
                    if (suffix) {
                        suffix.value = '';
                        suffix.disabled = true;
                    }
                }
            }
            updateRestoreSubmit(form);
        }
        selectAllDialog.close();
    });

    content.addEventListener('input', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement)) return;
        const form = target.closest('[data-restore-action]');
        if (form) updateRestoreSubmit(form);
    });

    content.addEventListener('submit', async (event) => {
        const form = event.target.closest?.('[data-restore-action]');
        if (!form) return;
        event.preventDefault();
        if (submitting || !form.reportValidity()) return;
        submitting = true;
        updateRestoreSubmit(form);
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
                .some((step) => Number(step.dataset.domainStep) > currentIndex);
            trackOperation(result.operation_id, false, hasNextDomain);
        } catch (error) {
            bulkMigrationActive = false;
            message(error.message, true);
        } finally {
            submitting = false;
            updateRestoreSubmit(form);
        }
    });

    close.addEventListener('click', () => {
        if (!submitting) dialog.close();
    });

    clearResultCancel?.addEventListener('click', () => clearResultDialog.close());
    clearResultConfirm?.addEventListener('click', () => {
        const url = new URL(location.href);
        url.searchParams.delete('job');
        url.searchParams.set('new_migration', '1');
        url.hash = 'migration-step-1';
        location.assign(url.href);
    });
})();

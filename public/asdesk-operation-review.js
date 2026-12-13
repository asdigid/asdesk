(() => {
    const workspace = document.querySelector('[data-operation-review]');
    if (!workspace) return;

    const panel = () => workspace.querySelector('[data-review-panel]');
    const results = () => panel().querySelector('[data-review-results]');
    const dialog = workspace.querySelector('[data-review-dialog]');
    const confirmation = dialog.querySelector('form');
    const confirmButton = confirmation.querySelector('[type="submit"]');
    const feedback = workspace.querySelector('[data-review-feedback]');
    const modalError = dialog.querySelector('[data-review-error]');
    let pending;
    let debounce;
    let submission;
    let detailRequest;
    const detailDialog = workspace.querySelector('[data-review-detail-dialog]');
    const detailBody = detailDialog.querySelector('[data-review-detail-body]');

    async function showDetail(link) {
        const request = new AbortController();
        detailRequest = request;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        status.textContent = 'Loading operation details…';
        detailBody.replaceChildren(status);
        detailDialog.showModal();

        try {
            const response = await fetch(link.dataset.reviewDetail, {
                signal: request.signal,
                headers: { Accept: 'text/html' },
            });
            if (!response.ok || response.redirected) throw new Error();
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const detail = fragment.querySelector('[data-operation-detail-content]');
            if (!detail) throw new Error();
            if (!request.signal.aborted) detailBody.replaceChildren(detail);
        } catch {
            if (!request.signal.aborted) status.textContent = 'Could not load operation details. Close and try again.';
        }
    }

    detailDialog.addEventListener('close', () => {
        detailRequest?.abort();
        refresh(new URL(window.location.href), { keepFilters: true, firstPageIfEmpty: true })
            .catch(() => message(feedback, 'Could not refresh the review list. Reload the page to try again.'));
    });

    function message(element, text) {
        element.textContent = text;
        element.hidden = !text;
    }

    function cancelPending() {
        clearTimeout(debounce);
        debounce = undefined;
        pending?.abort();
        pending = undefined;
        panel().removeAttribute('aria-busy');
    }

    async function refresh(url, { keepFilters = false, historyMode, firstPageIfEmpty = false, showLoader = false } = {}) {
        cancelPending();
        const request = new AbortController();
        pending = request;
        panel().setAttribute('aria-busy', 'true');
        const stopLoader = showLoader
            ? window.asdigTableLoading?.(panel(), 'Updating operations')
            : null;
        try {
            const response = await fetch(url, {
                signal: request.signal,
                headers: { 'X-Operation-Review': 'results', Accept: 'text/html' },
            });
            if (!response.ok || response.redirected) throw new Error('Could not load the review list.');

            const documentFragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (pending !== request) return;
            const updated = documentFragment.querySelector('[data-review-panel]');
            if (!updated) throw new Error('Could not load the review list.');
            if (firstPageIfEmpty && url.searchParams.has('page') && !updated.querySelector('[data-review-row]')) {
                url.searchParams.delete('page');
                return refresh(url, { historyMode: 'replace' });
            }

            if (keepFilters) {
                panel().querySelector('[data-review-tabs]').replaceWith(updated.querySelector('[data-review-tabs]'));
                results().replaceWith(updated.querySelector('[data-review-results]'));
            } else {
                panel().replaceWith(updated);
            }
            if (historyMode === 'push') history.pushState(null, '', url);
            if (historyMode === 'replace') history.replaceState(null, '', url);
        } catch (error) {
            if (error.name === 'AbortError') return;
            throw error;
        } finally {
            stopLoader?.();
            if (pending === request) {
                pending = undefined;
                panel().removeAttribute('aria-busy');
            }
        }
    }

    function filter(form) {
        const url = new URL(form.action, window.location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        message(feedback, '');
        refresh(url, { keepFilters: true, historyMode: 'replace' })
            .catch(() => message(feedback, 'Could not update the filters. Change a filter to try again.'));
    }

    function updateSelection() {
        const checked = results().querySelectorAll('[data-review-select]:checked').length;
        const total = results().querySelectorAll('[data-review-select]').length;
        const selectPage = results().querySelector('[data-review-select-page]');
        selectPage.checked = checked === total;
        selectPage.indeterminate = checked > 0 && checked < total;
        results().querySelector('[data-review-selected]').textContent = `${checked} selected`;
        results().querySelector('[data-review-bulk]').disabled = checked === 0;
    }

    function openModal(checkboxes) {
        if (pending || debounce !== undefined) return;
        const action = panel().dataset.reviewAction;
        const operations = Array.from(checkboxes, (checkbox) => ({
            id: checkbox.value,
            ...(checkbox.dataset.reviewModule ? {module: checkbox.dataset.reviewModule} : {}),
            resolved_at: checkbox.dataset.resolvedAt,
        }));
        if (operations.length === 0) return;

        submission = { url: panel().dataset.bulkUrl, action, operations };
        const verb = action === 'resolve' ? 'Mark resolved' : 'Reopen review';
        dialog.querySelector('h2').textContent = verb;
        dialog.querySelector('[data-review-summary]').textContent = operations.length === 1
            ? `Operation #${operations[0].id}`
            : `${operations.length} selected operations. This action applies to each selected operation.`;
        confirmation.reset();
        confirmation.querySelector('[data-review-note]').hidden = action !== 'resolve';
        confirmButton.textContent = verb;
        message(modalError, '');
        dialog.showModal();
    }

    workspace.addEventListener('input', (event) => {
        if (!event.target.matches('[data-review-filters] input[type="search"]')) return;
        cancelPending();
        debounce = setTimeout(() => filter(event.target.form), 250);
    });

    workspace.addEventListener('change', (event) => {
        const target = event.target;
        if (target.matches('[data-review-filters] select')) filter(target.form);
        if (target.matches('[data-review-select-page]')) {
            results().querySelectorAll('[data-review-select]').forEach((checkbox) => {
                checkbox.checked = target.checked;
            });
        }
        if (target.matches('[data-review-select], [data-review-select-page]')) updateSelection();
    });

    workspace.addEventListener('submit', (event) => {
        if (!event.target.matches('[data-review-filters]')) return;
        event.preventDefault();
        filter(event.target);
    });

    workspace.addEventListener('click', (event) => {
        const target = event.target;
        if (target.closest('[data-review-bulk]')) {
            openModal(results().querySelectorAll('[data-review-select]:checked'));
            return;
        }
        if (target.closest('[data-review-single]')) {
            openModal([target.closest('[data-review-row]').querySelector('[data-review-select]')]);
            return;
        }

        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = target.closest('[data-review-navigation], [data-review-pagination] a');
        if (link) {
            event.preventDefault();
            message(feedback, '');
            refresh(new URL(link.href), { historyMode: 'push', showLoader: true })
                .catch(() => window.location.assign(link.href));
            return;
        }

        const row = target.closest('[data-review-row]');
        const detailLink = target.closest('[data-review-detail]');
        if (detailLink || (row && !target.closest('a, button, input, label') && !window.getSelection()?.toString())) {
            event.preventDefault();
            void showDetail(detailLink ?? row.querySelector('[data-review-detail]'));
        }
    });

    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        message(feedback, '');
        refresh(url, { showLoader: true }).catch(() => window.location.reload());
    });

    const cancelButton = dialog.querySelector('[data-review-cancel]');
    cancelButton.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', (event) => {
        if (confirmButton.disabled) event.preventDefault();
    });

    confirmation.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (confirmButton.disabled) return;
        confirmButton.disabled = true;
        cancelButton.disabled = true;
        message(modalError, '');
        const { url, action, operations } = submission;
        const form = new FormData(confirmation);

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.get('_token'),
                },
                body: JSON.stringify({ action, operations, resolution_note: form.get('resolution_note') }),
            });
            const data = await response.json();
            if (!response.ok) {
                message(modalError, data.message || 'Could not save the operation review.');
                return;
            }
            dialog.close();
            message(feedback, data.message);
            await refresh(new URL(window.location.href), { firstPageIfEmpty: true })
                .catch(() => window.location.reload());
        } catch {
            message(modalError, 'Could not confirm the update. Check your connection and refresh the list.');
        } finally {
            confirmButton.disabled = false;
            cancelButton.disabled = false;
        }
    });
})();

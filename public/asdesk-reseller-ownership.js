(() => {
    'use strict';

    let previousResults;
    let pending;
    let timer;
    let submitting = false;

    function selection(results, action) {
        const boxes = [...results.querySelectorAll('input[name="accounts[]"]:enabled')];
        const all = results.querySelector('[data-ownership-all]');
        if (action === 'all' || action === 'clear') {
            const checked = action === 'all' && all.checked;
            for (const box of boxes) box.checked = checked;
        }
        const count = boxes.filter(box => box.checked).length;
        all.hidden = boxes.length === 0;
        all.checked = boxes.length > 0 && count === boxes.length;
        all.indeterminate = count > 0 && count < boxes.length;
        results.querySelector('[data-ownership-count]').textContent = count + ' selected';
        results.querySelector('[data-ownership-clear]').hidden = count === 0;
        results.querySelector('[data-ownership-preview]').disabled = count === 0 || submitting || results.hasAttribute('aria-busy');
    }

    function prepare() {
        const results = document.querySelector('[data-ownership-results]');
        if (results && results !== previousResults) {
            previousResults = results;
            selection(results);
        }
    }

    function filterUrl(form) {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) {
            if (value !== '') url.searchParams.set(key, value);
        }
        return url;
    }

    function restoreFilters(form, url) {
        for (const name of ['q', 'owner', 'status', 'sort', 'direction']) {
            const fallback = {sort: 'username', direction: 'asc'};
            form.elements.namedItem(name).value = url.searchParams.get(name) ?? fallback[name] ?? '';
        }
    }

    async function refresh(form, url) {
        const finishFilteredTable = window.asdigTableLoading?.(document.querySelector('[data-ownership-results]'), "Updating accounts") || (() => {});
        try {
        clearTimeout(timer);
        const results = document.querySelector('[data-ownership-results]');
        const feedback = document.querySelector('[data-ownership-feedback]');
        if (!results || !feedback || url.origin !== location.origin || url.pathname !== new URL(form.action).pathname) return;
        pending?.abort();
        const request = new AbortController();
        pending = request;
        results.setAttribute('aria-busy', 'true');
        selection(results);
        feedback.textContent = 'Loading accounts…';
        feedback.hidden = false;
        try {
            const response = await fetch(url, {signal: AbortSignal.any([request.signal, AbortSignal.timeout(15000)]), cache: 'no-store', headers: {Accept: 'text/html'}});
            if (!response.ok || response.redirected) throw Error('Could not load accounts.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const replacement = page.querySelector('[data-ownership-results]');
            if (!replacement) throw Error('Account results are missing.');
            if (pending !== request || !results.isConnected) return;
            const destination = results.querySelector('select[name="reseller_id"]').value;
            const nextDestination = replacement.querySelector('select[name="reseller_id"]');
            if ([...nextDestination.options].some(option => option.value === destination)) nextDestination.value = destination;
            results.replaceWith(replacement);
            restoreFilters(form, url);
            history.replaceState(history.state, '', url);
            feedback.textContent = '';
            feedback.hidden = true;
            prepare();
        } catch (error) {
            if (pending !== request || request.signal.aborted || !results.isConnected) return;
            restoreFilters(form, new URL(location.href));
            feedback.textContent = 'Could not refresh the accounts. Try the filter again.';
        } finally {
            if (pending === request) {
                pending = undefined;
                if (results.isConnected) {
                    results.removeAttribute('aria-busy');
                    selection(results);
                }
            }
        }
    
        } finally { finishFilteredTable(); }
    }

    document.addEventListener('input', event => {
        const form = event.target.closest?.('[data-ownership-filters]');
        if (!form || event.target.name !== 'q') return;
        clearTimeout(timer);
        if (pending) {
            pending.abort();
            pending = undefined;
        }
        const results = document.querySelector('[data-ownership-results]');
        results?.setAttribute('aria-busy', 'true');
        if (results) selection(results);
        timer = setTimeout(() => { if (form.isConnected) refresh(form, filterUrl(form)); }, 300);
    });

    document.addEventListener('change', event => {
        const target = event.target;
        const form = target.closest?.('[data-ownership-filters]');
        if (form && target.matches('select')) refresh(form, filterUrl(form));
        const results = target.closest?.('[data-ownership-results]');
        if (results && target.matches('input[type="checkbox"]')) selection(results, target.hasAttribute('data-ownership-all') ? 'all' : undefined);
    });

    async function submitOwnership(form) {
        if (submitting) return;
        const dialog = document.querySelector('[data-ownership-dialog]');
        if (!dialog) return;
        const confirming = form.matches('[data-ownership-confirm]');
        const feedback = document.querySelector(confirming ? '[data-ownership-review-error]' : '[data-ownership-feedback]');
        const button = form.querySelector('button');
        const results = document.querySelector('[data-ownership-results]');
        submitting = true;
        button.disabled = true;
        feedback.hidden = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'},
                signal: AbortSignal.timeout(20000),
            });
            if (response.redirected) throw Error('Your session changed. Sign in again and check the account list.');
            if (!response.ok) {
                const body = await response.json().catch(() => ({}));
                throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'The ownership request could not be processed.');
            }
            if (!form.isConnected) return;
            if (confirming) {
                const outcome = await response.json();
                dialog.close();
                showProgress(outcome);
            } else {
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const review = page.querySelector('[data-ownership-review]');
                if (!review) throw Error('The ownership preview could not be loaded.');
                dialog.querySelector('[data-ownership-review-content]').replaceChildren(review);
                dialog.showModal();
            }
        } catch (error) {
            feedback.textContent = confirming && (error.name === 'TimeoutError' || error instanceof TypeError)
                ? 'The request result is uncertain. Check the account list before trying again.'
                : error.message;
            feedback.hidden = false;
        } finally {
            submitting = false;
            button.disabled = false;
            if (results?.isConnected) selection(results);
        }
    }

    function refreshCurrentList() {
        const form = document.querySelector('[data-ownership-filters]');
        if (form) return refresh(form, new URL(location.href));
    }

    async function showProgress(outcome) {
        const container = document.querySelector('[data-ownership-operations]');
        const template = document.querySelector('[data-ownership-operation-template]');
        if (!container || !template) return;
        const panel = template.content.firstElementChild.cloneNode(true);
        const message = panel.querySelector('[data-ownership-operation-message]');
        const links = panel.querySelector('[data-ownership-operation-links]');
        const operations = outcome.operations.map(operation => {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = operation.details_url;
            link.textContent = operation.username;
            link.className = 'text-blue-700 underline';
            const status = document.createElement('span');
            status.textContent = ' · Queued';
            item.append(link, status);
            return {...operation, item, label: status, state: 'queued'};
        });
        links.replaceChildren(...operations.map(operation => operation.item));
        message.textContent = outcome.message;
        container.prepend(panel);
        refreshCurrentList();
        if (!operations.length) return;
        for (let attempt = 0; attempt < 60; attempt++) {
            await new Promise(resolve => setTimeout(resolve, 3000));
            if (!panel.isConnected || !operations[0].item.isConnected) return;
            const active = operations.filter(operation => ['queued', 'running'].includes(operation.state));
            await Promise.all(active.map(async operation => {
                try {
                    const response = await fetch(operation.progress_url, {
                        headers: {Accept: 'application/json'}, cache: 'no-store', signal: AbortSignal.timeout(10000),
                    });
                    if (!response.ok || response.redirected) return;
                    const progress = await response.json();
                    operation.state = progress.status;
                    operation.label.textContent = ' · ' + progress.status + (progress.message ? ' · ' + progress.message : '');
                } catch {
                    // Retry on the next check.
                }
            }));
            if (!panel.isConnected || !operations[0].item.isConnected) return;
            if (operations.every(operation => !['queued', 'running'].includes(operation.state))) {
                const succeeded = operations.filter(operation => operation.state === 'succeeded').length;
                message.textContent = succeeded + ' of ' + operations.length + ' ownership changes completed successfully.';
                refreshCurrentList();
                return;
            }
        }
        if (panel.isConnected && operations[0].item.isConnected) {
            message.textContent = 'Some ownership changes are still awaiting confirmation. Open an operation to check its status.';
            refreshCurrentList();
        }
    }

    document.addEventListener('submit', event => {
        const form = event.target;
        if (form.matches('[data-ownership-filters]')) {
            event.preventDefault();
            refresh(form, filterUrl(form));
        } else if (form.matches('[data-ownership-bulk], [data-ownership-confirm]')) {
            if (!document.querySelector('[data-ownership-dialog]')?.showModal) return;
            event.preventDefault();
            if (!form.querySelector('button').disabled) submitOwnership(form);
        }
    });

    document.addEventListener('cancel', event => {
        if (submitting && event.target.matches('[data-ownership-dialog]')) event.preventDefault();
    }, true);

    document.addEventListener('click', event => {
        const dismiss = event.target.closest?.('[data-ownership-dialog] [data-ownership-dismiss]');
        if (dismiss) {
            event.preventDefault();
            if (!submitting) dismiss.closest('dialog').close();
            return;
        }
        const clear = event.target.closest?.('[data-ownership-clear]');
        if (clear) selection(clear.closest('[data-ownership-results]'), 'clear');
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const row = event.target.closest?.('[data-ownership-select-row]');
        if (row && !event.target.closest('a, button, input, label, select')) {
            row.querySelector('input[name="accounts[]"]:enabled')?.click();
            return;
        }
        const link = event.target.closest?.('[data-ownership-link], [data-ownership-pages] a');
        const form = document.querySelector('[data-ownership-filters]');
        if (!link || !form) return;
        event.preventDefault();
        const url = new URL(link.href);
        if (link.closest('[data-ownership-results]') && !link.closest('[data-ownership-pages]')) {
            const current = filterUrl(form);
            for (const key of ['q', 'owner', 'status']) {
                if (current.searchParams.has(key)) url.searchParams.set(key, current.searchParams.get(key));
                else url.searchParams.delete(key);
            }
        }
        refresh(form, url);
    });

    const main = document.getElementById('main-content');
    if (main) new MutationObserver(prepare).observe(main.parentNode, {childList: true, subtree: true});
    prepare();
})();

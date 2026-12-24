(() => {
    'use strict';

    const root = document.querySelector('[data-fix-account-issues]');
    const dialog = root?.querySelector('[data-fix-account-dialog]');
    if (!dialog?.showModal) return;

    const get = name => root.querySelector('[data-fix-account-' + name + ']');
    const picker = get('picker');
    const select = picker.elements.namedItem('account');
    const search = get('search');
    const searchStatus = get('search-status');
    const close = get('close');
    const error = get('error');
    const progress = get('progress');
    const bar = get('bar');
    const reviewPanel = get('review-panel');
    const result = get('result');
    const last = get('last');
    let accountRequest;
    let searchRequest;
    let searchTimer;
    let polling;
    let sending = false;

    async function request(target, options = {}) {
        const url = new URL(target, location.href);
        if (url.origin !== location.origin) throw Error('Unexpected operation URL.');
        const response = await fetch(url, {cache: 'no-store', ...options});
        if (response.redirected || [401, 403, 419].includes(response.status)) {
            throw Error('Your session changed. Reload the page and sign in if needed.');
        }
        return response;
    }

    get('search-field').hidden = false;
    search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchRequest?.abort();
        select.disabled = true;
        searchStatus.textContent = 'Searching…';
        searchTimer = setTimeout(loadAccountMatches, 250);
    });

    async function loadAccountMatches() {
        const controller = new AbortController();
        searchRequest = controller;
        const url = new URL(picker.action);
        url.searchParams.set('q', search.value.trim());

        try {
            const response = await request(url, {
                headers: {Accept: 'application/json'},
                signal: AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]),
            });
            if (!response.ok) throw Error('Could not search hosting accounts.');
            const accounts = await response.json();
            if (controller.signal.aborted) return;

            const previous = select.value;
            select.replaceChildren(new Option(accounts.length ? 'Choose an account' : 'No matching accounts', ''));
            for (const account of accounts) {
                select.add(new Option(account.username + ' · ' + account.primary_domain, account.id));
            }
            if (accounts.some(account => String(account.id) === previous)) select.value = previous;
            select.disabled = accounts.length === 0;
            searchStatus.textContent = accounts.length ? accounts.length + ' matching account(s).' : 'No matching accounts.';
            if (previous && !select.value) void reviewAccount();
        } catch (failure) {
            if (controller.signal.aborted) return;
            searchStatus.textContent = 'Could not load matches. Edit the search to retry.';
        }
    }

    async function reviewAccount() {
        accountRequest?.abort();
        const controller = new AbortController();
        accountRequest = controller;
        const url = new URL(picker.action);
        if (select.value) url.searchParams.set('account', select.value);
        const current = get('options');
        reviewPanel.replaceChildren();
        current.hidden = true;
        get('status').textContent = 'Loading account…';
        try {
            const response = await request(url, {
                headers: {Accept: 'text/html'},
                signal: AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]),
            });
            if (!response.ok) throw Error('Could not load account options.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const options = page.querySelector('[data-fix-account-options]');
            if (!options) throw Error('Could not read account options.');
            if (accountRequest !== controller) return;
            current.replaceWith(options);
            history.replaceState(history.state, '', url);
            get('status').textContent = '';
        } catch (failure) {
            if (!controller.signal.aborted) get('status').textContent = failure.message + ' Choose the account again to retry.';
        }
    }

    function showError(message) {
        error.textContent = message;
        error.hidden = !message;
    }

    async function monitor(operation) {
        polling?.abort();
        const controller = new AbortController();
        polling = controller;
        for (let attempt = 0; attempt < 90 && !controller.signal.aborted; attempt++) {
            const response = await request(operation.progress_url, {
                headers: {Accept: 'application/json'},
                signal: AbortSignal.any([controller.signal, AbortSignal.timeout(12000)]),
            });
            if (!response.ok) throw Error('Could not read progress. Open View last operation for the result.');
            const state = await response.json();
            if (controller.signal.aborted) return;
            progress.textContent = state.message || (state.status === 'queued' ? 'Waiting for the account worker…' : 'Checking website files…');
            if (['failed', 'succeeded'].includes(state.status)) {
                bar.hidden = true;
                const details = await request(operation.details_url, {
                    headers: {Accept: 'text/html'},
                    signal: AbortSignal.any([controller.signal, AbortSignal.timeout(12000)]),
                });
                if (!details.ok) throw Error('Could not load the result. Open View last operation.');
                const page = new DOMParser().parseFromString(await details.text(), 'text/html');
                const summary = page.querySelector('[data-fix-account-summary]');
                if (!summary) throw Error('Could not read the result. Open View last operation.');
                const review = page.querySelector('[data-fix-account-review]');
                if (controller.signal.aborted) return;
                await reviewAccount();
                if (controller.signal.aborted) return;
                reviewPanel.replaceChildren(summary);
                if (review) reviewPanel.append(review);
                const continuation = review?.querySelector('[data-fix-account-continue]');
                if (continuation) return continuation;
                dialog.close();
                reviewPanel.tabIndex = -1;
                reviewPanel.focus();
                return;
            }
            await new Promise(resolve => setTimeout(resolve, 2000));
        }
        if (!controller.signal.aborted) {
            bar.hidden = true;
            progress.textContent = 'The worker is still running. Open View last operation to check later.';
        }
    }

    picker.addEventListener('submit', event => { event.preventDefault(); void reviewAccount(); });
    select.addEventListener('change', () => { void reviewAccount(); });
    close.addEventListener('click', () => { if (!sending) dialog.close(); });
    dialog.addEventListener('cancel', event => { if (sending) event.preventDefault(); });
    dialog.addEventListener('close', () => { polling?.abort(); });

    root.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-fix-account-submit]')) return;
        event.preventDefault();
        if (sending) return;
        const data = new FormData(form, event.submitter);
        if (form.matches('[data-fix-account-choices]') && !data.has('repairs[]')) {
            get('status').textContent = 'Select at least one repair.';
            form.querySelector('[name="repairs[]"]').focus();
            return;
        }
        const button = event.submitter || form.querySelector('button');
        sending = true;
        if (button) button.disabled = true;
        close.disabled = true;
        showError('');
        progress.textContent = 'Submitting…';
        bar.hidden = false;
        bar.removeAttribute('value');
        result.replaceChildren();
        if (!dialog.open) dialog.showModal();
        let operation;
        try {
            const response = await request(form.getAttribute('action'), {
                method: 'POST', headers: {Accept: 'application/json'}, body: data,
                signal: AbortSignal.timeout(20000),
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                const detail = response.status === 429
                    ? 'Too many account requests. Wait a minute before trying again.'
                    : Object.values(body.errors || {}).flat().join(' ');
                throw Error(detail || 'Could not queue the repair (HTTP ' + response.status + ').');
            }
            if (response.status !== 202 || !body.details_url || !body.progress_url) {
                throw Error('The request result is uncertain. Check the account operation history before retrying.');
            }
            operation = body;
            reviewPanel.replaceChildren();
            last.href = operation.details_url;
            last.hidden = false;
            result.replaceChildren();
            const link = last.cloneNode(true);
            link.removeAttribute('data-fix-account-last');
            link.textContent = 'Open operation page';
            result.append(link);
        } catch (failure) {
            progress.textContent = '';
            bar.hidden = true;
            showError(failure.name === 'TimeoutError' || failure instanceof TypeError
                ? 'The request result is uncertain. Check the account operation history before retrying.'
                : failure.message);
        }
        let continuation;
        try {
            if (operation) continuation = await monitor(operation);
        } catch (failure) {
            bar.hidden = true;
            showError(failure.message);
        } finally {
            sending = false;
            if (button) button.disabled = false;
            close.disabled = false;
        }
        if (continuation) continuation.form.requestSubmit(continuation);
    });
})();

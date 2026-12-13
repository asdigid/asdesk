(() => {
    'use strict';
    const kinds = {
        package: {path: '/admin/packages', field: 'hosting_package_id', title: 'Add Hosting Package'},
        reseller: {path: '/admin/resellers', field: 'reseller_id', title: 'Add Reseller'},
    };
    document.addEventListener('change', event => {
        const select = event.target;
        if (select.matches?.('[data-reseller-account]')) {
            const account = select.selectedOptions[0];
            for (const [field, key] of [['name', 'resellerName'], ['contact_email', 'resellerEmail']]) {
                const input = select.form?.elements.namedItem(field);
                if (!input || (input.value && input.value !== input.dataset.resellerSuggestion)) continue;
                input.value = account?.dataset[key] || '';
                input.dataset.resellerSuggestion = input.value;
            }
            return;
        }
        if (!select.matches?.('select[name="hosting_package_id"]')) return;
        const backup = select.form?.querySelector('input[type="checkbox"][name="scheduled_backup"]');
        if (!backup) return;
        const enabled = select.selectedOptions[0]?.dataset.scheduledBackup === '1';
        if (backup.checked !== enabled) {
            backup.checked = enabled;
            backup.dispatchEvent(new Event('change', {bubbles: true}));
        }
    });

    let open = false;
    document.addEventListener('click', async event => {
        const trigger = event.target.closest('[data-account-choice-create]');
        if (!trigger || open || event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const kind = kinds[trigger.dataset.accountChoiceCreate];
        const select = kind && trigger.closest('form')?.elements.namedItem(kind.field);
        const listingType = trigger.hasAttribute('data-package-list-create') ? 'package'
            : trigger.hasAttribute('data-reseller-list-create') ? 'reseller' : null;
        const listing = listingType && location.pathname === kind?.path
            ? document.querySelector('[data-' + listingType + '-list]') : null;
        if (!(select instanceof HTMLSelectElement) && !listing) return;

        const createUrl = new URL(trigger.dataset.createUrl, location.href);
        if (createUrl.origin !== location.origin || createUrl.pathname !== kind.path + '/create' || createUrl.search || createUrl.hash) return;
        event.preventDefault();
        open = true;

        const dialog = document.createElement('dialog');
        dialog.className = 'asdig-modal';
        dialog.setAttribute('aria-labelledby', 'asdig-account-choice-title');
        dialog.innerHTML = '<header class="sticky top-0 z-10 flex items-center justify-between gap-4 border-b border-slate-200 bg-white px-5 py-4"><h2 id="asdig-account-choice-title" class="text-lg font-semibold"></h2><button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm">Close</button></header><div class="space-y-3 p-5"><p data-choice-status role="status">Loading form…</p><p data-choice-error role="alert" class="text-sm text-red-700" hidden></p><div data-choice-body></div></div>';
        const close = dialog.querySelector('button');
        const status = dialog.querySelector('[data-choice-status]');
        const error = dialog.querySelector('[data-choice-error]');
        const request = new AbortController();
        let saving = false;
        let completed = false;
        function showError(message) {
            error.textContent = message;
            error.hidden = false;
        }
        dialog.querySelector('h2').textContent = kind.title;
        close.addEventListener('click', () => { if (!saving) dialog.close(); });
        dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
        dialog.addEventListener('close', () => {
            request.abort();
            dialog.remove();
            open = false;
            const focus = completed && select ? select : trigger;
            if (focus.isConnected) focus.focus();
        }, {once: true});
        document.body.append(dialog);
        dialog.showModal();
        try {
            const response = await fetch(createUrl, {headers: {Accept: 'text/html'}, cache: 'no-store', signal: request.signal});
            if (!response.ok || response.redirected) throw Error('Could not load the create form.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = Array.from(page.querySelectorAll('#main-content form[method="POST"]')).find(candidate => {
                const url = new URL(candidate.getAttribute('action') || '', createUrl);
                return url.origin === location.origin && url.pathname === kind.path && !url.search && !url.hash;
            });
            if (!form || !dialog.open) throw Error('Unexpected create form.');
            for (const node of form.querySelectorAll('script, link, style, a')) node.remove();
            for (const node of form.querySelectorAll('[id]')) node.id = 'asdig-choice-' + node.id;
            for (const node of form.querySelectorAll('label[for]')) node.htmlFor = 'asdig-choice-' + node.htmlFor;
            if (select) for (const input of form.querySelectorAll('[name="is_active"]')) {
                if (input.type === 'checkbox') input.closest('label')?.remove();
                else input.remove();
            }

            form.addEventListener('submit', async submit => {
                submit.preventDefault();
                if (saving) return;
                const data = new FormData(form);
                if (select) data.set('is_active', '1');
                saving = true;
                close.disabled = true;
                const save = form.querySelector('button:not([type]), button[type="submit"]');
                if (save) save.disabled = true;
                error.hidden = true;
                status.textContent = 'Saving…';
                try {
                    const result = await fetch(kind.path, {method: 'POST', headers: {Accept: 'application/json'}, body: data, signal: AbortSignal.timeout(20000)});
                    if (result.redirected) throw Error('Your session changed. Check the list before retrying.');
                    const record = await result.json();
                    if (!result.ok) throw Error(Object.values(record.errors || {}).flat().join(' ') || record.message || 'Could not save this record.');
                    if ((select && !record.active) || !Number.isSafeInteger(Number(record.id)) || Number(record.id) < 1 || typeof record.name !== 'string') {
                        throw Error('Could not confirm the saved record. Check the list before retrying.');
                    }
                    if (listing) {
                        const notice = document.querySelector('[data-' + listingType + '-list-status]');
                        if (notice) {
                            notice.textContent = record.name + ' created.';
                            notice.hidden = false;
                        }
                        try {
                            const response = await fetch(location.href, {headers: {Accept: 'text/html'}, cache: 'no-store', signal: AbortSignal.timeout(12000)});
                            if (!response.ok || response.redirected) throw Error('List refresh failed.');
                            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                            const next = page.querySelector('[data-' + listingType + '-list]');
                            if (!next) throw Error('Unexpected management list.');
                            if (listing.isConnected) listing.replaceWith(next);
                        } catch {
                            if (notice) notice.textContent += ' Reload the page to refresh the list.';
                        }
                        completed = true;
                        dialog.close();
                        return;
                    }
                    const label = kind.field === 'hosting_package_id'
                        ? record.name + ' — ' + record.php_max_children + ' PHP workers / ' + record.process_limit + ' total processes configured'
                        : record.name;
                    const option = new Option(label, String(record.id), false, true);
                    if (kind.field === 'hosting_package_id') {
                        option.dataset.scheduledBackup = record.backup_enabled ? '1' : '0';
                    }
                    select.add(option);
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', {bubbles: true}));
                    completed = true;
                    dialog.close();
                } catch (failure) {
                    showError(failure.name === 'TimeoutError' || failure instanceof TypeError
                        ? 'The result is uncertain. Check the management list before retrying.'
                        : failure.message);
                } finally {
                    saving = false;
                    close.disabled = false;
                    if (save) save.disabled = false;
                    status.textContent = '';
                }
            });
            dialog.querySelector('[data-choice-body]').append(form);
            status.textContent = '';
            form.querySelector('[name="name"]')?.focus();
        } catch (failure) {
            if (dialog.open) {
                status.textContent = '';
                showError(failure.message);
            }
        }
    });
})();

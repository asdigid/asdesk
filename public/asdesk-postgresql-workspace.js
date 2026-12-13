(() => {
    'use strict';

    const filter = document.querySelector('[data-postgresql-filter]');
    if (!filter) return;

    const workspace = filter.closest('section');
    const feedback = workspace.querySelector('[data-postgresql-feedback]');
    const detailsDialog = workspace.querySelector('#postgresql-details-dialog');
    const manageFields = detailsDialog.querySelector('[data-postgresql-manage-fields]');
    const dialog = workspace.querySelector('[data-postgresql-bulk-dialog]');
    const bulkForm = dialog.querySelector('form');
    const list = dialog.querySelector('[data-postgresql-bulk-items]');
    const bulkStatus = dialog.querySelector('[data-postgresql-bulk-status]');
    const confirmation = bulkForm.elements.confirm_bulk;
    const submit = bulkForm.querySelector('[type=submit]');
    const close = bulkForm.querySelector('[data-postgresql-bulk-close]');
    const lifetime = window.asdigWorkspaceSignal?.();
    const results = () => workspace.querySelector('[data-postgresql-results]');
    const eligible = () => Array.from(results().querySelectorAll('[data-postgresql-select]:enabled'));
    let pending;
    let timer;
    let batch = [];
    let running = false;

    function updateSelection() {
        const rows = eligible();
        const count = rows.filter(input => input.checked).length;
        const all = results().querySelector('[data-postgresql-select-all]');
        all.checked = count > 0 && count === rows.length;
        all.indeterminate = count > 0 && count < rows.length;
        all.disabled = rows.length === 0;
        results().querySelector('[data-postgresql-selected]').textContent = count + ' selected';
        results().querySelector('[data-postgresql-bulk-review]').disabled = count === 0;
        results().querySelector('[data-postgresql-clear]').disabled = count === 0;
    }

    function filterUrl() {
        const url = new URL(filter.action);
        for (const [key, value] of new FormData(filter)) {
            if (value !== '') url.searchParams.set(key, value);
        }
        return url;
    }

    async function refresh(url, showGlobalLoader = false) {
        clearTimeout(timer);
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        results().inert = true;
        const stopLoader = showGlobalLoader
            ? window.asdigContentLoading?.(workspace, 'Updating PostgreSQL inventory…', {tab: true})
            : null;
        feedback.textContent = stopLoader ? '' : 'Updating PostgreSQL inventory…';
        try {
            const response = await fetch(url, {
                credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
                signal: controller.signal,
            });
            if (response.redirected || !response.ok) throw Error('Could not refresh PostgreSQL inventory.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector('[data-postgresql-results]');
            if (!fresh) throw Error('PostgreSQL inventory is unavailable. Reload the page to check its status.');
            if (pending !== controller || lifetime?.aborted || !filter.isConnected) return;
            results().replaceWith(fresh);
            filter.elements.sort.value = url.searchParams.get('sort') || 'name';
            filter.elements.direction.value = url.searchParams.get('direction') || 'asc';
            history.replaceState(history.state, '', url);
            feedback.textContent = '';
            updateSelection();
        } catch (error) {
            if (pending === controller && filter.isConnected) {
                feedback.textContent = error.name === 'AbortError'
                    ? 'The inventory update timed out. Try again.'
                    : error.message;
            }
        } finally {
            stopLoader?.();
            clearTimeout(timeout);
            if (pending === controller) {
                pending = null;
                results().inert = false;
            }
        }
    }

    lifetime?.addEventListener('abort', () => {
        clearTimeout(timer);
        pending?.abort();
    }, {once: true});

    filter.addEventListener('input', event => {
        if (event.target.name !== 'q') return;
        clearTimeout(timer);
        const previous = pending;
        pending = null;
        previous?.abort();
        results().inert = true;
        if (!event.isComposing) timer = setTimeout(() => refresh(filterUrl(), true), 300);
    });
    filter.addEventListener('change', event => {
        if (event.target.matches('select')) void refresh(filterUrl(), true);
    });
    filter.addEventListener('submit', event => {
        event.preventDefault();
        void refresh(filterUrl(), true);
    });

    workspace.addEventListener('change', event => {
        if (event.target.matches('[data-postgresql-select-all]')) {
            eligible().forEach(input => { input.checked = event.target.checked; });
        } else if (!event.target.matches('[data-postgresql-select]')) {
            return;
        }
        updateSelection();
    });

    function showManageAction(trigger, action) {
        manageFields.replaceChildren();
        if (!action) return;
        const form = document.getElementById(action.selectedOptions[0].dataset.form).content.firstElementChild.cloneNode(true);
        form.elements.operation.value = action.value;
        form.elements.hosting_account_id.value = trigger.dataset.account;
        form.elements.suffix.value = trigger.dataset.suffix;
        const resource = detailsDialog.querySelector('[data-postgresql-resource-field]').content.cloneNode(true);
        resource.querySelector('input').value = trigger.dataset.name;
        form.querySelector('[data-postgresql-field-grid]').prepend(resource);
        const authSubmit = form.querySelector('[data-postgresql-auth-submit]');
        if (authSubmit) authSubmit.textContent = action.selectedOptions[0].textContent;
        if (form.hasAttribute('data-postgresql-schema-preview')) {
            enableSchemaAccess(form, trigger);
        } else if (form.elements.current_owner) {
            form.elements.current_owner.value = trigger.dataset.owner;
            form.querySelector('[data-postgresql-ownership-current]').textContent = trigger.dataset.owner;
            const select = form.elements.sql_user;
            for (const option of select.options) {
                if (!option.value) continue;
                option.hidden = option.disabled = option.dataset.account !== trigger.dataset.account
                    || option.value === trigger.dataset.owner;
            }
            select.disabled = !Array.from(select.options).some(option => option.value && !option.disabled);
            form.querySelector('[data-postgresql-ownership-empty]').hidden = !select.disabled;
        } else if (form.elements.sql_user) {
            form.dataset.owner = trigger.dataset.owner;
            form.dataset.access = trigger.dataset.access;
            form.dispatchEvent(new Event('change'));
        }
        manageFields.append(form);
    }

    function renderTablePrivileges(container, result) {
        const privileges = result.table_privileges ?? result.tables?.map(name => ({name})) ?? [];
        const rows = privileges.map(table => {
            const row = document.createElement('tr');
            row.className = 'border-t border-slate-100';
            for (const field of ['name', 'read', 'insert', 'update', 'delete']) {
                const cell = document.createElement(field === 'name' ? 'th' : 'td');
                if (field === 'name') cell.scope = 'row';
                cell.className = 'px-3 py-2';
                const value = table[field];
                cell.textContent = field === 'name' ? value : value === true ? 'Yes' : value === false ? 'No' : '—';
                row.append(cell);
            }
            return row;
        });
        container.querySelector('tbody').replaceChildren(...rows);
        container.hidden = rows.length === 0;
        const caption = container.querySelector('caption');
        caption.textContent = 'Current table privileges' + (rows.length < result.table_count
            ? ' (first ' + rows.length + ' of ' + result.table_count + ')' : '');
    }

    function enableSchemaAccess(form, trigger) {
        const role = form.elements.sql_user;
        const schema = form.elements.schema;
        const status = form.querySelector('[data-postgresql-schema-status]');
        const permissions = form.querySelector('[data-postgresql-schema-permissions]');
        const apply = form.querySelector('[type=submit]');
        let request;
        for (const option of role.options) {
            if (!option.value) continue;
            option.hidden = option.disabled = option.dataset.account !== trigger.dataset.account
                || option.value === trigger.dataset.owner;
        }
        if (!Array.from(role.options).some(option => option.value && !option.disabled)) {
            role.disabled = true;
            status.textContent = 'Create a separate SQL user for this hosting account first.';
        }

        async function preview(loadSchemas) {
            request?.abort();
            const controller = new AbortController();
            request = controller;
            apply.disabled = true;
            form.elements.preview_token.value = '';
            permissions.hidden = true;
            if (loadSchemas) {
                schema.replaceChildren(new Option('Select schema', ''));
                schema.disabled = true;
            }
            if (!role.value || (!loadSchemas && !schema.value)) {
                status.textContent = role.value ? 'Choose a schema to preview its tables.' : 'Choose a SQL user to load schemas.';
                return;
            }
            status.textContent = loadSchemas ? 'Loading schemas…' : 'Loading table preview…';
            try {
                const response = await fetch(form.dataset.postgresqlSchemaPreview, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                    signal: controller.signal,
                    body: new URLSearchParams({
                        _token: form.elements._token.value,
                        operation: 'preview-postgresql-schema-access',
                        hosting_account_id: trigger.dataset.account,
                        suffix: trigger.dataset.suffix,
                        sql_user: role.value,
                        ...(loadSchemas ? {} : {schema: schema.value}),
                    }),
                });
                if (response.redirected) throw Error('Reload the page and try again.');
                const result = await response.json();
                if (!response.ok) throw Error(result.message || 'Could not load PostgreSQL schema access.');
                if (request !== controller || !form.isConnected) return;
                if (loadSchemas) {
                    schema.append(...result.schemas.map(name => new Option(name, name)));
                    schema.disabled = result.schemas.length === 0;
                    status.textContent = schema.disabled ? 'No eligible schemas found.' : 'Choose a schema to preview its tables.';
                    return;
                }
                renderTablePrivileges(permissions, result);
                status.textContent = result.table_count + (result.table_count === 1 ? ' table' : ' tables')
                    + ' and ' + result.sequence_count + (result.sequence_count === 1 ? ' owned sequence' : ' owned sequences') + ' covered.';
                form.elements.preview_token.value = result.preview_token;
                apply.disabled = false;
            } catch (error) {
                if (request === controller && form.isConnected && error.name !== 'AbortError') status.textContent = error.message;
            }
        }
        role.addEventListener('change', () => void preview(true));
        schema.addEventListener('change', () => void preview(false));
        form.addEventListener('submit', event => {
            if (!form.elements.preview_token.value) event.preventDefault();
            else apply.disabled = true;
        });
    }

    workspace.addEventListener('click', event => {
        const exportLink = event.target.closest('[data-postgresql-export]');
        if (exportLink && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            void exportInventory(exportLink);
            return;
        }
        const link = event.target.closest('[data-postgresql-reset], [data-postgresql-sort]');
        if (link) {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (link.hasAttribute('data-postgresql-reset')) {
                for (const key of ['q', 'account', 'state']) filter.elements[key].value = '';
                void refresh(new URL(link.href), true);
            } else {
                const url = filterUrl();
                const sort = new URL(link.href).searchParams;
                url.searchParams.set('sort', sort.get('sort'));
                url.searchParams.set('direction', sort.get('direction'));
                void refresh(url);
            }
            return;
        }
        if (event.target.closest('[data-postgresql-clear]')) {
            eligible().forEach(input => { input.checked = false; });
            updateSelection();
        } else if (event.target.closest('[data-postgresql-bulk-review]')) {
            batch = eligible().filter(input => input.checked).map(input => ({
                name: input.value,
                account: input.dataset.account,
                suffix: input.dataset.suffix,
            }));
            if (batch.length === 0) return;
            bulkForm.reset();
            bulkStatus.textContent = '';
            confirmation.closest('label').hidden = false;
            confirmation.disabled = false;
            submit.hidden = false;
            submit.disabled = false;
            close.textContent = 'Cancel';
            list.replaceChildren(...batch.map(item => {
                const entry = document.createElement('li');
                entry.textContent = item.name;
                return entry;
            }));
            dialog.showModal();
        } else if (event.target.closest('[data-postgresql-open-details]') || !event.target.closest('a, button, input, label')) {
            const row = event.target.closest('[data-postgresql-row]');
            if (!row) return;
            const trigger = row.querySelector('[data-postgresql-open-details]');
            const template = row.querySelector('[data-postgresql-details-template]');
            detailsDialog.querySelector('h2').textContent = trigger.dataset.name;
            detailsDialog.querySelector('[data-postgresql-details-content]').replaceChildren(template.content.cloneNode(true));
            const action = detailsDialog.querySelector('[data-postgresql-manage-action]');
            action?.addEventListener('change', () => showManageAction(trigger, action));
            showManageAction(trigger, action);
            trigger.focus({preventScroll: true});
            detailsDialog.showModal();
        }
    });
    detailsDialog.addEventListener('close', () => {
        if (!detailsDialog.open) manageFields.replaceChildren();
    });

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !form.matches('[data-postgresql-operation]')) return;
        const modal = form.closest('dialog');
        if (!modal?.open) return;
        event.preventDefault();
        if (form.inert || form.hidden) return;

        const requestBody = new FormData(form);
        const result = workspace.querySelector('[data-postgresql-operation-result]').content.firstElementChild.cloneNode(true);
        const previous = form.nextElementSibling;
        if (previous?.matches('[data-postgresql-live-result]')) previous.remove();
        result.dataset.postgresqlLiveResult = '';
        form.after(result);
        const message = result.querySelector('[data-postgresql-result-message]');
        const done = result.querySelector('[data-postgresql-result-done]');
        const save = form.querySelector('[type=submit]');
        const action = modal.querySelector('[data-postgresql-manage-action]');
        const closeButtons = Array.from(modal.querySelectorAll('button[type="button"]'))
            .filter(button => !form.contains(button) && button !== done && !button.disabled);
        const preventClose = event => event.preventDefault();
        modal.addEventListener('cancel', preventClose);
        closeButtons.forEach(button => { button.disabled = true; });
        if (action) action.disabled = true;
        form.inert = true;
        message.textContent = 'Applying PostgreSQL operation…';

        function resetResult() {
            form.hidden = false;
            if (action) action.disabled = false;
            result.remove();
        }

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {Accept: 'application/json'},
                body: requestBody,
                signal: lifetime,
            });
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) {
                throw Error('The result could not be confirmed. Check the inventory before retrying.');
            }
            const body = await response.json();
            if (!response.ok) throw Error(body.errors ? Object.values(body.errors).flat().join(' ') : body.message);
            message.classList.replace('border-slate-200', 'border-green-200');
            message.classList.replace('bg-slate-50', 'bg-green-50');
            message.textContent = body.message;
            const permissions = form.querySelector('[data-postgresql-schema-permissions]');
            if (permissions && Array.isArray(body.table_privileges)) {
                const current = permissions.cloneNode(true);
                renderTablePrivileges(current, body);
                done.before(current);
            }
            form.reset();
            form.dispatchEvent(new Event('input'));
            form.hidden = true;
            done.hidden = false;
            done.addEventListener('click', () => modal.close());
            modal.addEventListener('close', resetResult, {once: true});
            done.focus();
            void refresh(filterUrl());
        } catch (error) {
            if (action) action.disabled = false;
            message.classList.replace('border-slate-200', 'border-red-200');
            message.classList.replace('bg-slate-50', 'bg-red-50');
            message.setAttribute('role', 'alert');
            message.textContent = error.message || 'The operation could not be confirmed.';
            message.focus();
            modal.addEventListener('close', resetResult, {once: true});
        } finally {
            form.inert = false;
            save.disabled = false;
            modal.removeEventListener('cancel', preventClose);
            closeButtons.forEach(button => { button.disabled = false; });
        }
    }, {signal: lifetime});

    async function exportInventory(link) {
        if (link.getAttribute('aria-disabled') === 'true') return;
        link.setAttribute('aria-disabled', 'true');
        const format = link.dataset.postgresqlExport;
        const contentType = format === 'csv' ? 'text/csv' : 'spreadsheetml';
        try {
            const response = await fetch(link.href, {credentials: 'same-origin', signal: lifetime});
            if (response.status === 422) throw Error('Refine your filters to export 200 or fewer resources.');
            if (response.redirected || !response.ok || !response.headers.get('Content-Type')?.includes(contentType)) {
                throw Error('Could not export PostgreSQL inventory. Try again.');
            }
            const file = URL.createObjectURL(await response.blob());
            const download = document.createElement('a');
            download.href = file;
            const disposition = response.headers.get('Content-Disposition') || '';
            download.download = disposition.match(/filename="?([\w.-]+\.(?:xlsx|csv))/i)?.[1] || 'asdig-postgresql.' + format;
            document.body.append(download);
            download.click();
            download.remove();
            setTimeout(() => URL.revokeObjectURL(file), 1000);
        } catch (error) {
            if (!lifetime?.aborted) feedback.textContent = error.message;
        } finally {
            link.removeAttribute('aria-disabled');
        }
    }

    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (running) event.preventDefault();
    });
    bulkForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (running || confirmation.value !== 'DELETE') return;

        running = true;
        confirmation.disabled = submit.disabled = close.disabled = true;
        let succeeded = 0;
        let failed = 0;
        let stopped = false;
        for (const [index, item] of batch.entries()) {
            bulkStatus.textContent = 'Deleting ' + (index + 1) + ' of ' + batch.length + '…';
            const entry = list.children[index];
            try {
                const response = await fetch(bulkForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                    body: new URLSearchParams({
                        _token: bulkForm.elements._token.value,
                        operation: bulkForm.elements.operation.value,
                        hosting_account_id: item.account,
                        suffix: item.suffix,
                        confirmation: confirmation.value,
                    }),
                });
                if (response.redirected || ![200, 422].includes(response.status)) throw Error();
                const result = await response.json();
                if (response.ok) succeeded++;
                else failed++;
                entry.textContent = item.name + ' — ' + (response.ok ? 'Deleted' : result.message);
                if (response.ok && result.message.includes('Verified backup:')) {
                    entry.textContent += '. ' + result.message.split('Verified backup: ')[1];
                }
            } catch {
                stopped = true;
                entry.textContent = item.name + ' — Outcome unavailable. Check the refreshed inventory.';
                for (const [remaining, skipped] of batch.entries()) {
                    if (remaining > index) list.children[remaining].textContent = skipped.name + ' — Not attempted';
                }
                break;
            }
        }
        running = false;
        close.disabled = false;
        close.textContent = 'Done';
        confirmation.closest('label').hidden = true;
        submit.hidden = true;
        bulkStatus.textContent = succeeded + ' deleted, ' + failed + ' refused.' + (stopped ? ' Batch stopped early.' : '');
        await refresh(filterUrl());
    });
    updateSelection();
})();

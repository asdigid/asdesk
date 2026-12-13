(() => {
    'use strict';

    const workspace = document.querySelector('[data-mongodb-workspace]');
    if (!workspace) return;

    const filter = workspace.querySelector('[data-mongodb-filter]');
    const dialog = workspace.querySelector('[data-mongodb-dialog]');
    const form = dialog.querySelector('form');
    const fields = form.elements;
    const summary = dialog.querySelector('[data-mongodb-summary]');
    const previewName = dialog.querySelector('[data-mongodb-preview]');
    const createIntro = dialog.querySelector('[data-mongodb-create-intro]');
    const matchingNote = dialog.querySelector('[data-mongodb-matching-note]');
    const passwordTools = dialog.querySelector('[data-mongodb-password-tools]');
    const revealPassword = dialog.querySelector('[data-mongodb-show-password]');
    const choiceStatus = dialog.querySelector('[data-mongodb-choice-status]');
    const controls = dialog.querySelector('[data-mongodb-controls]');
    const note = dialog.querySelector('[data-mongodb-note]');
    const output = dialog.querySelector('[data-mongodb-result]');
    const done = dialog.querySelector('[data-mongodb-done]');
    const submit = form.querySelector('[type=submit]');
    const signal = window.asdigWorkspaceSignal?.();
    const csrf = fields._token.value;
    const labels = {
        connect: 'Connect MongoDB Management',
        'create-database': 'Create Database',
        'create-user': 'Create Database User',
        'change-password': 'Change Database User Password',
        'set-access': 'Grant / Change Database Access',
        'revoke-access': 'Revoke Database Access',
        'delete-user': 'Delete Database User',
        'delete-database': 'Delete Database (with Backup)',
        backup: 'Back Up Database',
        collections: 'Browse Collections',
    };
    let items = [];
    let busy = false;
    let changed = false;
    let timer;
    let request;
    let choiceRequest = 0;

    const results = () => workspace.querySelector('[data-mongodb-results]');
    const selectable = () => Array.from(results().querySelectorAll('[data-mongodb-select]:enabled'));
    const selected = () => selectable().filter(input => input.checked);
    const deletion = action => action.startsWith('delete-');

    function updateSelection() {
        const all = results().querySelector('[data-mongodb-select-all]');
        const count = selected().length;
        all.disabled = !selectable().length;
        all.checked = count > 0 && count === selectable().length;
        all.indeterminate = count > 0 && !all.checked;
        results().querySelector('[data-mongodb-count]').textContent = count + ' selected';
        results().querySelectorAll('[data-mongodb-bulk], [data-mongodb-clear]').forEach(button => { button.disabled = !count; });
    }

    function filterUrl() {
        const url = new URL(filter.action);
        for (const [name, value] of new FormData(filter)) {
            if (value) url.searchParams.set(name, value);
        }
        return url;
    }

    async function refresh(url, loader = true) {
        clearTimeout(timer);
        request?.abort();
        const controller = new AbortController();
        request = controller;
        const timeout = setTimeout(() => controller.abort(), 28000);
        const feedback = workspace.querySelector('[data-mongodb-feedback]');
        const stop = loader ? window.asdigContentLoading?.(workspace, 'Updating MongoDB inventory…', {tab: true}) : null;
        results().inert = true;
        feedback.textContent = loader && !stop ? 'Updating MongoDB inventory…' : '';
        try {
            const response = await fetch(url, {
                credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) throw Error('MongoDB inventory could not be refreshed.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector('[data-mongodb-results]');
            if (!fresh) throw Error('MongoDB inventory is unavailable. Reload to see the engine status.');
            if (request !== controller || signal?.aborted) return;
            results().replaceWith(fresh);
            for (const name of ['account', 'state', 'q', 'sort', 'direction']) {
                fieldsForFilter(name, page.querySelector('[data-mongodb-filter]').elements[name].value);
            }
            history.replaceState(history.state, '', url);
            feedback.textContent = '';
            updateSelection();
        } catch (error) {
            if (request === controller && !signal?.aborted) {
                feedback.textContent = error.name === 'AbortError' ? 'The inventory refresh timed out.' : error.message;
            }
        } finally {
            clearTimeout(timeout);
            stop?.();
            if (request === controller) {
                request = null;
                results().inert = false;
            }
        }
    }

    function fieldsForFilter(name, value) {
        if (filter.elements[name].value !== value) filter.elements[name].value = value;
    }

    function updateNamePreview() {
        const action = fields.operation.value;
        const isDatabase = action === 'create-database';
        previewName.hidden = !isDatabase && action !== 'create-user';
        if (previewName.hidden) return;
        const owner = fields.hosting_account_id.selectedOptions[0];
        const suffixField = fields[isDatabase ? 'database_suffix' : 'user_suffix'];
        if (previewName.parentElement !== suffixField.parentElement) {
            suffixField.parentElement.append(previewName);
        }
        const suffix = suffixField.value;
        previewName.textContent = owner?.value
            ? owner.textContent.trim() + '_' + (suffix || 'suffix') + (isDatabase ? '' : '@admin')
            : 'Select an owner to preview the full name.';
    }

    function showPassword(show) {
        fields.password.type = show ? 'text' : 'password';
        revealPassword.textContent = show ? 'Hide' : 'Show';
        revealPassword.setAttribute('aria-pressed', String(show));
    }

    async function loadAccessChoices(item, action, choice) {
        const requestId = choiceRequest;
        choiceStatus.textContent = 'Loading account resources…';
        choiceStatus.hidden = false;
        choice.disabled = submit.disabled = true;
        const options = {hosting_account_id: item.account, [item.kind + '_suffix']: item.suffix};
        try {
            const result = await send({
                ...options, operation: item.kind === 'database' ? 'database-user-options' : 'user-database-options',
            });
            if (requestId !== choiceRequest) return;
            const eligible = result.choices.filter(entry => action !== 'revoke-access' || entry.role);
            eligible.sort((first, second) => first.name.localeCompare(second.name));
            for (const entry of eligible) {
                const option = new Option(entry.name, entry.suffix);
                if (entry.role) option.dataset.role = entry.role;
                choice.add(option);
            }
            choiceStatus.textContent = eligible.length ? '' : 'No eligible resources for this action.';
            choiceStatus.hidden = Boolean(eligible.length);
            choice.disabled = submit.disabled = !eligible.length;
        } catch (error) {
            if (requestId === choiceRequest) choiceStatus.textContent = error.message;
        }
    }

    function configureForm(clear = true, preserveSuffix = false) {
        const action = fields.operation.value;
        const item = items.length === 1 ? items[0] : null;
        const access = Boolean(item?.account) && ['set-access', 'revoke-access'].includes(action);
        const editing = Boolean(item?.account);
        ++choiceRequest;
        choiceStatus.hidden = true;
        submit.disabled = false;
        controls.classList.toggle('mt-5', editing);
        const createDatabase = action === 'create-database';
        const createUser = action === 'create-user';
        const matchingUser = createDatabase && fields.creation_mode.value === 'matching_user';
        const hasPassword = matchingUser || ['connect', 'create-user', 'change-password'].includes(action);
        createIntro.hidden = !createDatabase && !createUser;
        matchingNote.hidden = !matchingUser;
        passwordTools.hidden = action === 'connect' || !hasPassword;
        fields.database_suffix.parentElement.classList.toggle('sm:col-span-2', createDatabase);
        const enabled = {
            operation: Boolean(action),
            creation_mode: createDatabase,
            hosting_account_id: Boolean(action) && action !== 'connect' && items.length < 2,
            username: action === 'connect',
            database_suffix: createDatabase,
            user_suffix: createUser,
            database_choice: editing && (item.kind === 'database' || access),
            user_choice: editing && (item.kind === 'user' || access),
            password: hasPassword,
            password_confirmation: hasPassword && action !== 'connect',
            profile: action === 'set-access',
            confirmation: deletion(action),
        };
        if (clear) {
            fields.password.value = fields.password_confirmation.value = fields.confirmation.value = '';
            showPassword(false);
            output.replaceChildren();
        }
        for (const field of form.querySelectorAll('[data-mongodb-field]')) {
            const name = field.dataset.mongodbField;
            field.hidden = !enabled[name];
            fields[name].disabled = !enabled[name] || (name === 'hosting_account_id' && Boolean(item?.account));
        }
        for (const kind of ['database', 'user']) {
            const input = fields[kind + '_suffix'];
            if (!preserveSuffix) input.value = '';
            const select = fields[kind + '_choice'];
            const fixed = editing && item.kind === kind;
            select.replaceChildren(fixed
                ? new Option(item.name, item.suffix)
                : new Option(kind === 'database' ? 'Select database' : 'Select database user', ''));
            if (fixed) select.disabled = true;
            if (access && !fixed) void loadAccessChoices(item, action, select);
        }
        note.textContent = action === 'delete-database'
            ? 'Revoke database-specific roles and stop writes first. ASDesk verifies a local backup archive before deletion.'
            : action === 'set-access' ? 'Grant access only to an eligible database owned by this account.'
            : action === 'revoke-access' ? 'Choose a resource with an existing database grant.'
            : matchingUser ? 'Save the password before continuing. The matching user signs in against the admin authentication database.'
            : createUser ? 'Save the password before continuing. The user is created without database access and signs in against the admin authentication database.'
            : action === 'change-password' ? 'Update applications using this MongoDB user with the new password.'
            : action === 'delete-user' ? 'Deleting this user removes its access. Applications using the login will lose access. Databases and their data are preserved.'
            : '';
        const warn = access || matchingUser || createUser || action === 'change-password' || deletion(action);
        note.classList.toggle('text-amber-800', warn);
        note.classList.toggle('text-slate-600', !warn);
        note.hidden = !note.textContent;
        submit.textContent = matchingUser ? 'Create Database & MongoDB User'
            : action === 'set-access' ? 'Apply Database Access'
            : (labels[action] || '');
        submit.classList.toggle('bg-red-700', deletion(action));
        submit.classList.toggle('bg-blue-600', !deletion(action));
        updateNamePreview();
        form.hidden = !action;
    }

    function open(title, actions, records = []) {
        items = records;
        changed = false;
        form.reset();
        done.hidden = true;
        const record = records.length === 1 && title === records[0].name ? records[0] : null;
        const userDetail = record?.kind === 'user';
        dialog.querySelector('h2').textContent = userDetail && record.authDatabase ? title + '@' + record.authDatabase : title;
        fields.operation.replaceChildren(...actions.map(action => new Option(labels[action], action)));
        fields.hosting_account_id.value = records.length === 1 ? records[0].account : '';
        dialog.style.setProperty('--asdig-dialog-max-width', records.length && actions.length === 1
            && ['backup', 'delete-user', 'delete-database'].includes(actions[0]) ? '640px' : '1200px');
        summary.textContent = record
            ? [
                record.account ? (userDetail ? 'Managed database user.' : 'Managed database.') : 'Read-only inventory.',
                'Owner: ' + (record.owner || 'Unassigned / System'),
                userDetail && record.authDatabase ? 'Authentication database: ' + record.authDatabase : '',
                !userDetail && record.storage ? 'Storage: ' + record.storage : '',
                userDetail ? record.userRoles || 'No database roles.' : record.access,
            ].filter(Boolean).join('\n')
            : records.map(item => item.name).join('\n');
        summary.hidden = !summary.textContent;
        configureForm();
        dialog.showModal();
    }

    async function send(data) {
        const response = await fetch(workspace.dataset.operationUrl, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
            body: JSON.stringify(data), signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(28000)]) : AbortSignal.timeout(28000),
        });
        if (response.status === 429) throw Error('Too many MongoDB requests. Wait briefly and try again.');
        const result = await response.json();
        if (!response.ok || result.failed) {
            throw Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'The MongoDB operation failed.');
        }
        return result;
    }

    async function complete(data) {
        let result = await send(data);
        if (!result.job) return result;
        const job = result.job;
        do {
            await new Promise(resolve => setTimeout(resolve, 5000));
            if (signal?.aborted) throw Error('The backup is still running on the server.');
            result = await send({operation: 'job', job});
        } while (result.pending);
        return result;
    }

    function message(text, failure = false) {
        const panel = document.createElement('p');
        panel.className = 'rounded-lg border px-4 py-3 text-black ' + (failure ? 'border-red-200 bg-red-50' : 'border-green-200 bg-green-50');
        panel.textContent = text;
        output.append(panel);
    }

    function showCollections(item, collections, limited) {
        if (!collections.length) {
            message('No application collections.');
            return;
        }
        const label = document.createElement('label');
        const choose = document.createElement('select');
        const preview = document.createElement('pre');
        label.textContent = 'Collection';
        choose.className = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2';
        choose.append(new Option('Select a collection', ''), ...collections.map(name => new Option(name, name)));
        label.append(choose);
        preview.className = 'max-h-80 overflow-auto whitespace-pre-wrap rounded-lg border border-slate-200 p-3';
        preview.hidden = true;
        output.append(label, preview);
        if (limited) message('Showing the first 200 collections.');
        choose.addEventListener('change', async () => {
            const collection = choose.value;
            preview.hidden = !collection;
            if (!collection) return;
            preview.textContent = 'Loading documents…';
            try {
                const result = await send({operation: 'documents', collection, hosting_account_id: item.account, database_suffix: item.suffix});
                if (choose.value !== collection) return;
                const documents = result.documents.join('\n');
                preview.textContent = documents || (result.limited ? 'The first document exceeds the preview size limit.' : 'No documents.');
                if (documents && result.limited) preview.textContent += '\n\nPreview limit reached.';
            } catch (error) {
                if (choose.value === collection) preview.textContent = error.message;
            }
        });
    }

    function close() {
        if (busy) return;
        dialog.close();
    }

    dialog.addEventListener('close', () => {
        ++choiceRequest;
        form.reset();
        output.replaceChildren();
        if (!changed) return;
        if (filter) void refresh(filterUrl(), false);
        else location.reload();
    });
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    fields.operation.addEventListener('change', () => configureForm());
    for (const choice of [fields.database_choice, fields.user_choice]) {
        choice.addEventListener('change', () => {
            if (fields.operation.value === 'set-access') {
                fields.profile.value = choice.selectedOptions[0]?.dataset.role || 'read';
            }
        });
    }
    fields.creation_mode.addEventListener('change', () => configureForm(true, true));
    revealPassword.addEventListener('click', () => showPassword(fields.password.type === 'password'));
    form.querySelector('[data-mongodb-generate-password]').addEventListener('click', () => {
        const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%+-';
        const bytes = crypto.getRandomValues(new Uint8Array(24));
        const password = Array.from(bytes, byte => alphabet[byte % alphabet.length]).join('');
        fields.password.value = fields.password_confirmation.value = password;
        showPassword(true);
    });
    form.addEventListener('input', updateNamePreview);
    fields.hosting_account_id.addEventListener('change', updateNamePreview);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || submit.disabled) return;
        busy = true;
        submit.disabled = true;
        fields.operation.disabled = true;
        output.replaceChildren();
        const action = fields.operation.value;
        const data = Object.fromEntries(new FormData(form));
        data.operation = action === 'create-database' && data.creation_mode === 'matching_user'
            ? 'create-database-with-user' : action;
        if (data.database_choice) data.database_suffix = data.database_choice;
        if (data.user_choice) data.user_suffix = data.user_choice;
        delete data.database_choice;
        delete data.user_choice;
        delete data.creation_mode;
        delete data._token;
        const targets = items.length ? items : [null];
        let failures = 0;
        try {
            for (const item of targets) {
                const payload = {...data};
                if (item) {
                    payload.hosting_account_id = item.account;
                    payload[item.kind + '_suffix'] = item.suffix;
                }
                const progress = document.createElement('p');
                progress.textContent = item ? 'Processing ' + item.name + '…' : 'Processing…';
                output.append(progress);
                try {
                    const result = await complete(payload);
                    if (result.collections) {
                        showCollections(item, result.collections, result.limited);
                    } else {
                        const text = [result.message, result.backup].filter(Boolean).join(' ');
                        message((targets.length > 1 ? item.name + ' · ' : '') + text);
                    }
                    if (action !== 'collections' && action !== 'backup') changed = true;
                } catch (error) {
                    failures++;
                    if (data.operation === 'create-database-with-user') changed = true;
                    message((targets.length > 1 ? item.name + ' · ' : '') + error.message, true);
                } finally {
                    progress.remove();
                }
                if (signal?.aborted) break;
            }
            if (!failures || targets.length > 1) {
                form.hidden = true;
                done.hidden = false;
                done.focus();
            }
        } finally {
            busy = false;
            submit.disabled = false;
            fields.operation.disabled = false;
            fields.password.value = fields.password_confirmation.value = fields.confirmation.value = '';
            showPassword(false);
        }
    });

    workspace.addEventListener('click', event => {
        const opener = event.target.closest('[data-mongodb-open]');
        const details = event.target.closest('[data-mongodb-details]');
        const row = event.target.closest('[data-mongodb-row]');
        const bulk = event.target.closest('[data-mongodb-bulk]');
        const filterLink = event.target.closest('[data-mongodb-sort], [data-mongodb-reset]');
        if (opener) {
            const action = opener.dataset.mongodbOpen;
            open(labels[action], [action]);
        } else if (details || (row && !event.target.closest('button, a, input, label, details'))) {
            const item = (details || row.querySelector('[data-mongodb-details]')).dataset;
            const actions = !item.account ? [] : item.kind === 'database'
                ? ['set-access', 'revoke-access', 'collections', 'backup', 'delete-database']
                : ['change-password', 'set-access', 'revoke-access', 'delete-user'];
            open(item.name, actions, [item]);
        } else if (bulk) {
            const records = selected().map(input => input.closest('tr').querySelector('[data-mongodb-details]').dataset);
            open(bulk.textContent, [bulk.dataset.mongodbBulk], records);
        } else if (event.target.closest('[data-mongodb-close], [data-mongodb-done]')) {
            close();
        } else if (event.target.closest('[data-mongodb-clear]')) {
            selectable().forEach(input => { input.checked = false; });
            updateSelection();
        } else if (filterLink) {
            event.preventDefault();
            const url = new URL(filterLink.href);
            if (filterLink.hasAttribute('data-mongodb-sort')) {
                const current = filterUrl();
                for (const name of ['sort', 'direction']) current.searchParams.set(name, url.searchParams.get(name));
                void refresh(current);
            } else {
                void refresh(url);
            }
        }
    });

    if (filter) {
        updateSelection();
        filter.addEventListener('input', event => {
            if (event.target.name !== 'q') return;
            clearTimeout(timer);
            request?.abort();
            if (!event.isComposing) timer = setTimeout(() => refresh(filterUrl()), 300);
        });
        filter.addEventListener('change', event => {
            if (event.target.matches('select')) void refresh(filterUrl());
        });
        filter.addEventListener('submit', event => {
            event.preventDefault();
            void refresh(filterUrl());
        });
        workspace.addEventListener('change', event => {
            if (event.target.matches('[data-mongodb-select-all]')) {
                selectable().forEach(input => { input.checked = event.target.checked; });
            } else if (!event.target.matches('[data-mongodb-select]')) return;
            updateSelection();
        });
    }
    signal?.addEventListener('abort', () => {
        clearTimeout(timer);
        request?.abort();
    }, {once: true});
})();

(() => {
    'use strict';

    const root = document.querySelector('[data-mongo-browser]');
    if (!root) return;
    const node = name => root.querySelector(`[data-${name}]`);
    const connect = node('connect');
    const filter = node('filter');
    const editor = node('editor');
    const edit = node('edit');
    const fields = connect.elements;
    const collection = filter.elements.collection;
    const open = connect.querySelector('[type=submit]');
    let connected = false;
    let working = false;
    let page = 1;
    let more = false;
    let canWrite = false;
    let pendingEdit = null;

    function report(message, failed = false) {
        node('status').textContent = message;
        node('status').classList.toggle('text-red-700', failed);
    }

    async function send(operation, payload = {}) {
        const request = {operation, account: fields.account.value, ...payload};
        if (operation !== 'databases') {
            Object.assign(request, {
                database: fields.database.value,
                username: fields.username.value,
                password: fields.password.value,
            });
        }
        const response = await fetch(root.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf},
            body: JSON.stringify(request),
        });
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw Error('The panel session may have expired. Refresh and sign in again.');
        }
        const result = await response.json();
        if (!response.ok || !result.ok) {
            throw Error(result.errors ? Object.values(result.errors).flat()[0] : result.message || 'MongoDB could not complete this request.');
        }
        return result;
    }

    function syncControls() {
        fields.account.disabled = connected || working;
        fields.database.disabled = connected || working || fields.database.options.length < 2;
        fields.username.disabled = connected || working;
        fields.password.disabled = connected || working;
        open.disabled = connected || working || !fields.database.value;
        node('disconnect').hidden = !connected;
        node('disconnect').disabled = working;
        node('prev').disabled = working || page <= 1;
        node('next').disabled = working || !more;
        node('add').hidden = !canWrite || !collection.value;
        node('add').disabled = working;
        node('page').textContent = collection.value ? `Page ${page}` : '';
        node('commit').disabled = working;
        node('cancel').disabled = working;
        Array.from(filter.elements).forEach(control => {
            if (control !== node('add')) control.disabled = working || !collection.value;
        });
        node('documents').querySelectorAll('button').forEach(button => { button.disabled = working; });
    }

    async function run(task, errorTarget = null) {
        if (working) return;
        working = true;
        syncControls();
        try {
            await task();
        } catch (error) {
            if (errorTarget) errorTarget.textContent = error.message;
            else report(error.message, true);
        } finally {
            working = false;
            syncControls();
        }
    }

    function option(label, value = label) {
        return new Option(label, value);
    }

    function disconnect() {
        connected = false;
        canWrite = false;
        more = false;
        page = 1;
        fields.password.value = '';
        fields.username.value = '';
        filter.reset();
        collection.replaceChildren();
        node('documents').replaceChildren();
        node('workspace').hidden = true;
        report('');
        syncControls();
    }

    function editorFor(operation, original = '') {
        if (working || !canWrite) return;
        pendingEdit = {operation, original, collection: collection.value};
        const deleting = operation === 'delete';
        edit.querySelector('h2').textContent = deleting ? 'Delete Document' : operation === 'replace' ? 'Edit Document' : 'New Document';
        node('confirm').hidden = !deleting;
        edit.elements.confirmation.required = deleting;
        node('json').hidden = deleting;
        edit.elements.document.required = !deleting;
        edit.elements.document.value = deleting ? '' : original || '{}';
        edit.elements.confirmation.value = '';
        node('editor-status').textContent = '';
        node('commit').textContent = deleting ? 'Delete Document' : 'Save Document';
        editor.showModal();
    }

    function render(documents) {
        const container = node('documents');
        container.replaceChildren();
        if (!documents.length) {
            container.textContent = 'No documents on this page.';
            return;
        }
        for (const documentText of documents) {
            const row = document.createElement('article');
            row.className = 'space-y-2 rounded-lg border border-slate-200 p-3';
            const preview = document.createElement('pre');
            preview.className = 'overflow-auto whitespace-pre-wrap break-all text-xs';
            preview.textContent = documentText
                ? JSON.stringify(JSON.parse(documentText), null, 2)
                : 'Document exceeds the preview limit.';
            row.append(preview);
            if (canWrite && documentText) {
                for (const [label, action] of [['Edit', 'replace'], ['Delete', 'delete']]) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'mr-3 text-sm underline ' + (action === 'delete' ? 'text-red-700' : 'text-blue-700');
                    button.textContent = label;
                    button.addEventListener('click', () => editorFor(action, documentText));
                    row.append(button);
                }
            }
            container.append(row);
        }
    }

    async function loadDocuments(targetPage = 1, notice = '') {
        const finishFilteredTable = window.asdigTableLoading?.(node('documents'), "Updating documents") || (() => {});
        try {
        more = false;
        canWrite = false;
        node('documents').replaceChildren();
        if (!collection.value) return;
        report('Loading documents…');
        const result = await send('documents', {
            collection: collection.value,
            page: targetPage,
            field: filter.elements.field.value,
            value: filter.elements.value.value,
        });
        page = targetPage;
        more = result.more;
        canWrite = result.canWrite;
        render(result.documents);
        report(notice);
    
        } finally { finishFilteredTable(); }
    }

    connect.addEventListener('submit', event => {
        event.preventDefault();
        if (connected) return;
        void run(async () => {
            report('Opening database…');
            const result = await send('collections');
            connected = true;
            collection.replaceChildren(...result.collections.map(name => option(name)));
            node('workspace').hidden = !result.collections.length;
            if (!result.collections.length) {
                report('No application collections were found.');
                return;
            }
            await loadDocuments(1, result.limited ? 'Showing the first 200 collections.' : '');
        });
    });

    fields.account.addEventListener('change', () => {
        disconnect();
        fields.database.replaceChildren(option('Select database', ''));
        if (!fields.account.value) {
            syncControls();
            return;
        }
        void run(async () => {
            report('Loading databases…');
            const result = await send('databases');
            fields.database.append(...result.databases.map(name => option(name)));
            if (result.databases.length === 1) fields.database.value = result.databases[0];
            report(!result.databases.length ? 'No managed databases are available.' : result.limited ? 'Showing up to 200 databases.' : '');
        });
    });
    fields.database.addEventListener('change', syncControls);
    node('disconnect').addEventListener('click', disconnect);
    filter.addEventListener('submit', event => {
        event.preventDefault();
        void run(() => loadDocuments());
    });
    collection.addEventListener('change', () => void run(() => loadDocuments()));
    node('prev').addEventListener('click', () => void run(() => loadDocuments(page - 1)));
    node('next').addEventListener('click', () => void run(() => loadDocuments(page + 1)));
    node('add').addEventListener('click', () => editorFor('insert'));
    node('cancel').addEventListener('click', () => editor.close());
    editor.addEventListener('cancel', event => { if (working) event.preventDefault(); });
    editor.addEventListener('close', () => { pendingEdit = null; });
    edit.addEventListener('submit', event => {
        event.preventDefault();
        if (!pendingEdit) return;
        const {operation, ...data} = pendingEdit;
        void run(async () => {
            node('editor-status').textContent = 'Saving…';
            const result = await send(operation, {
                ...data,
                document: edit.elements.document.value,
                confirmation: edit.elements.confirmation.value,
            });
            editor.close();
            try {
                await loadDocuments(page, result.message);
            } catch (_) {
                report(result.message + ' Refresh the collection to see the change.', true);
            }
        }, node('editor-status'));
    });
    window.addEventListener('pagehide', disconnect);
    if (fields.account.options.length > 1) {
        connect.hidden = false;
        if (fields.account.options.length === 2) {
            fields.account.selectedIndex = 1;
            fields.account.dispatchEvent(new Event('change'));
        }
    }
    syncControls();
})();

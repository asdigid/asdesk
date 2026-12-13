(() => {
    const root = document.querySelector('[data-web-conf-editor]');
    if (!root) return;

    const get = (name) => root.querySelector('[data-conf-' + name + ']');
    const service = get('service');
    const directory = get('directory');
    const search = get('search');
    const size = get('size');
    const status = get('status');
    const unlock = get('unlock');
    const rows = get('rows');
    const previous = get('previous');
    const next = get('next');
    const dialog = get('dialog');
    const content = get('content');
    const message = get('message');
    const save = get('save');
    const panelSettings = get('panel-settings');
    const panelLimit = get('panel-limit');
    const textEditor = get('text-editor');
    const workspace = root.closest('#web-workspace');
    const signal = window.asdigWorkspaceSignal?.();
    const domainHostnames = JSON.parse(root.dataset.domainHostnames || '{}');
    let files = [];
    let page = 0;
    let generation = 0;
    let file;
    let saving = false;

    async function request(action, folder, fields = {}) {
        const response = await fetch(root.dataset.endpoint, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': workspace.dataset.csrf},
            body: JSON.stringify({scope: 'server', action, directory: folder, ...fields}),
            signal,
        });
        if (response.status === 403) unlock.hidden = false;
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw Error(result.errors?.file?.[0] || result.message || 'The file request failed.');
        return result;
    }

    function render() {
        const query = search.value.trim().toLowerCase();
        const filtered = files.filter(({name, hostname}) =>
            (directory.value + '/' + name).toLowerCase().includes(query)
            || hostname?.toLowerCase().includes(query));
        const perPage = Number(size.value);
        const start = page * perPage;
        rows.replaceChildren();
        for (const {name, hostname} of filtered.slice(start, start + perPage)) {
            const row = rows.insertRow();
            row.className = 'border-b border-slate-200 even:bg-slate-50';
            const filename = row.insertCell();
            filename.textContent = hostname || name;
            if (hostname) {
                const label = document.createElement('span');
                label.className = 'block break-all text-xs text-slate-500';
                filename.classList.add('font-semibold');
                label.classList.add('font-normal');
                label.textContent = name;
                filename.append(label);
            }
            row.insertCell().textContent = '/' + directory.value + '/' + name;
            const edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'rounded-lg border border-blue-200 px-3 py-1.5 text-sm font-medium text-blue-700 hover:bg-blue-50';
            edit.textContent = 'Edit';
            edit.setAttribute('aria-label', 'Edit ' + name);
            edit.addEventListener('click', () => open(name));
            row.insertCell().append(edit);
        }
        get('count').textContent = filtered.length ? (start + 1) + '–' + Math.min(start + perPage, filtered.length) + ' of ' + filtered.length : '0 entries';
        previous.disabled = page === 0;
        next.disabled = start + perPage >= filtered.length;
    }

    async function load() {
        const finishFilteredTable = window.asdigTableLoading?.(root, "Updating configuration files") || (() => {});
        try {
        const current = ++generation;
        page = 0;
        files = [];
        render();
        status.textContent = 'Loading configuration files…';
        try {
            const folder = directory.value;
            const result = await request('list', folder);
            const inventoryNames = new Map();
            if (folder === 'etc/nginx/conf.d') {
                try {
                    const response = await fetch(workspace.dataset.status, {
                        headers: {Accept: 'application/json'}, cache: 'no-store', signal: AbortSignal.timeout(5000),
                    });
                    if (response.ok && !response.redirected) {
                        const snapshot = await response.json();
                        for (const site of snapshot.inventory?.sites ?? []) {
                            if (site.path === '/' + folder + '/' + site.name && Array.isArray(site.server_names)) {
                                inventoryNames.set(site.name, site.server_names.join(', '));
                            }
                        }
                    }
                } catch {
                    // The file list can still use hostnames returned by the file service.
                }
            }
            if (current !== generation || !root.isConnected) return;
            unlock.hidden = true;
            files = result.entries.filter(entry => entry.kind === 'file' && /\.conf$/i.test(entry.name))
                .map(({name, hostnames}) => {
                    const numbered = folder === 'etc/nginx/conf.d' && /^asdig-domain-([1-9][0-9]*)\.conf$/.exec(name);
                    return {name, hostname: numbered ? (hostnames?.join(', ') || inventoryNames.get(name) || domainHostnames[numbered[1]]) : undefined};
                })
                .sort((first, second) => first.name.localeCompare(second.name));
            status.textContent = files.length ? '' : 'No configuration files in this directory.';
            render();
        } catch (error) {
            if (current === generation && !signal?.aborted) status.textContent = error.message;
        }
    
        } finally { finishFilteredTable(); }
    }

    function panelLimitEdit(draft) {
        const listener = [...draft.matchAll(/^([ \t]+)listen[ \t]+2087[ \t]+ssl;[ \t]*$/gm)];
        if (listener.length !== 1) throw Error('Could not identify the Manage panel server. Use the advanced text editor.');
        const [line] = listener;
        const start = [...draft.slice(0, line.index).matchAll(/^server\s*\{/gm)].pop()?.index ?? 0;
        const tail = draft.slice(line.index);
        const boundary = tail.search(/^\s*(?:location\b|server\s*\{|\})/m);
        const end = boundary < 0 ? draft.length : line.index + boundary;
        const header = draft.slice(start, end);
        const limits = [...header.matchAll(/^([ \t]+)client_max_body_size[ \t]+([0-9]+)m;[ \t]*$/gmi)];
        const directives = header.match(/^\s*client_max_body_size[ \t]+/gm) ?? [];
        if (limits.length !== directives.length || limits.length > 1) {
            throw Error('This limit uses a custom directive. Edit it in the advanced text editor.');
        }
        const limit = limits[0];
        const insertAt = line.index + line[0].length;
        const offset = limit ? start + limit.index : insertAt;
        return {
            value: limit?.[2] ?? '',
            replace(value) {
                const directive = `${limit?.[1] ?? line[1]}client_max_body_size ${value}m;`;
                return limit
                    ? draft.slice(0, offset) + directive + draft.slice(offset + limit[0].length)
                    : draft.slice(0, offset) + '\n' + directive + draft.slice(offset);
            },
        };
    }

    async function open(name, folder = directory.value, editPanelLimit = false) {
        if (dialog.open) return;
        file = undefined;
        panelSettings.hidden = true;
        panelLimit.disabled = true;
        textEditor.hidden = false;
        dialog.querySelector('h2').textContent = '/' + folder + '/' + name;
        content.value = '';
        content.readOnly = true;
        save.disabled = true;
        message.textContent = 'Loading file…';
        dialog.showModal();
        const opening = new AbortController();
        dialog.addEventListener('close', () => opening.abort(), {once: true});
        try {
            const result = await request('read', folder, {name});
            if (opening.signal.aborted || !root.isConnected) return;
            const bytes = Uint8Array.from(atob(result.data), character => character.charCodeAt(0));
            const draft = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(bytes);
            if (draft.includes('\0')) throw Error('This file is not editable text.');
            content.value = draft;
            file = {folder, name, etag: result.etag, original: content.value, crlf: draft.includes('\r\n') && !/(^|[^\r])\n/.test(draft)};
            content.readOnly = false;
            message.textContent = '';
            if (editPanelLimit) {
                file.panelLimit = panelLimitEdit(content.value);
                panelLimit.value = file.panelLimit.value;
                panelLimit.disabled = false;
                panelSettings.hidden = false;
                textEditor.hidden = true;
                panelLimit.focus();
            }
        } catch (error) {
            if (!opening.signal.aborted) message.textContent = error.message;
        }
    }

    function close() {
        if (saving || (file && content.value !== file.original && !window.confirm('Discard unsaved changes?'))) return;
        dialog.close();
    }

    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    get('close').addEventListener('click', close);
    content.addEventListener('input', () => { save.disabled = !file || content.value === file.original; });
    panelLimit.addEventListener('input', () => {
        const value = panelLimit.value;
        if (!file?.panelLimit) return;
        const valid = value !== '' && panelLimit.validity.valid;
        content.value = valid && value !== file.panelLimit.value ? file.panelLimit.replace(value) : file.original;
        save.disabled = !valid || content.value === file.original;
    });
    get('advanced').addEventListener('click', () => {
        panelSettings.hidden = true;
        panelLimit.disabled = true;
        textEditor.hidden = false;
        save.disabled = !file || content.value === file.original;
        content.focus();
    });
    dialog.querySelector('form').addEventListener('submit', async event => {
        event.preventDefault();
        if (!file || saving || save.disabled) return;
        const draft = content.value;
        saving = true;
        content.readOnly = true;
        save.disabled = true;
        message.textContent = 'Saving…';
        try {
            const bytes = new TextEncoder().encode(file.crlf ? draft.replace(/\n/g, '\r\n') : draft);
            if (bytes.length > 4 * 1024 * 1024) throw Error('Configuration files must be 4 MiB or smaller.');
            const data = btoa(Array.from(bytes, byte => String.fromCharCode(byte)).join(''));
            const result = await request('edit', file.folder, {name: file.name, etag: file.etag, data});
            if (!result.etag) throw Error('The save could not be verified. Reopen the file before retrying.');
            file.etag = result.etag;
            file.original = draft;
            if (file.panelLimit && !panelSettings.hidden) file.panelLimit = panelLimitEdit(draft);
            message.textContent = 'Saved. Reload the service when ready to apply the change.';
        } catch (error) {
            message.textContent = error.message;
        } finally {
            saving = false;
            content.readOnly = false;
            save.disabled = content.value === file.original;
        }
    });

    window.asdigServerFileVerification(unlock, get('verification'), {
        signal,
        onVerified: async token => {
            workspace.dataset.csrf = token;
            await load();
        },
    });

    function selectService() {
        for (const option of directory.options) {
            option.hidden = option.disabled = option.dataset.service !== service.value;
        }
        directory.value = [...directory.options].find(option => !option.disabled).value;
        void load();
    }

    service.addEventListener('change', selectService);
    directory.addEventListener('change', load);
    get('refresh').addEventListener('click', load);
    get('panel-upload').addEventListener('click', async () => {
        const button = get('panel-upload');
        const folder = 'etc/nginx/conf.d';
        button.disabled = true;
        try {
            const result = await request('list', folder);
            const name = ['asdesk-manage-panel.conf', 'asdig-manage-panel.conf'].find(candidate =>
                result.entries.some(entry => entry.kind === 'file' && entry.name === candidate));
            if (!name) throw Error('The Manage panel configuration was not found.');
            unlock.hidden = true;
            await open(name, folder, true);
        } catch (error) {
            if (!signal?.aborted) status.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });
    search.addEventListener('input', () => { page = 0; render(); });
    size.addEventListener('change', () => { page = 0; render(); });
    previous.addEventListener('click', () => { page--; render(); });
    next.addEventListener('click', () => { page++; render(); });
    document.addEventListener('asdig-workspace-leave', event => {
        if (get('verification').open || saving || (dialog.open && file && content.value !== file.original)) event.preventDefault();
    }, {signal});
    selectService();
})();

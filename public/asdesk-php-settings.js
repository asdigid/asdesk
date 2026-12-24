(() => {
    'use strict';
    const root = document.getElementById('php-settings-workspace');
    if (!root) return;
    const get = id => document.getElementById(id);
    const selector = get('php-version');
    const form = get('php-settings-form');
    const dialog = get('php-review-dialog');
    const status = get('php-status');
    const error = get('php-error');
    const refresh = get('php-refresh');
    const fields = ['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time', 'max_input_time', 'max_input_vars', 'display_errors', 'log_errors', 'expose_php'];
    let infoLimit = 100;
    let textMode = false;
    const textEditor = get('php-ini-text');
    const formValues = () => Object.fromEntries(fields.map(key => [key, form.elements.namedItem(key).value]));
    function textValues() {
        if (!window.asdigPhpIni) throw Error('Reload this page to load the INI text editor.');
        return window.asdigPhpIni.parse(textEditor.value);
    }
    let inventory = {versions: []};
    let version = '';
    let dirty = false;
    let busy = false;
    let submitting = false;
    let selection = null;
    let baseline = null;
    let timer = null;
    let reading = false;
    const entry = () => inventory.versions.find(item => item.id === version);
    function element(tag, text, className = '') {
        const node = document.createElement(tag);
        node.textContent = text;
        node.className = className;
        return node;
    }
    function controls() {
        if (root.isConnected === false) return;
        root.dataset.submitting = String(submitting);
        root.dataset.busy = String(busy);
        root.dataset.dirty = String(dirty);
        refresh.disabled = busy || submitting;
        if (selector) selector.disabled = busy || submitting || dirty || !inventory.versions.some(item => item.installed && !item.error);
        if (form) {
            form.querySelectorAll('input,select,textarea,button').forEach(item => { item.disabled = busy || submitting; });
            if (textEditor) {
                for (const key of fields) form.elements.namedItem(key).disabled = busy || submitting || textMode;
                get('php-form-fields').hidden = textMode;
                get('php-text-panel').hidden = !textMode;
                get('php-mode-form').setAttribute('aria-pressed', String(!textMode));
                get('php-mode-text').setAttribute('aria-pressed', String(textMode));
            }
            get('php-discard').disabled = busy || submitting || !dirty;
            get('php-review').disabled = busy || submitting || !dirty;
        }
    }
    function renderInformation() {
        if (!get('php-info-output')) return;
        const report = entry()?.information;
        const query = (get('php-info-search').value || '').toLowerCase().trim();
        const lines = (report?.text || '').split(/\r?\n/).filter(line => !query || line.toLowerCase().includes(query));
        const visible = lines.slice(0, infoLimit);
        get('php-info-output').textContent = report?.error || (!report?.text ? 'Refresh Inventory to collect detailed PHP information.' : visible.join('\n'));
        get('php-info-count').textContent = report?.text ? visible.length + ' of ' + lines.length + ' matching lines.' + (report.truncated ? ' Report size limit reached; this snapshot is truncated.' : '') : 'No detailed report available.';
        get('php-info-more').disabled = !report?.text || visible.length >= lines.length;
        get('php-info-all').disabled = !report?.text || visible.length >= lines.length;
        get('php-info-less').disabled = infoLimit === 100;
    }
    function renderSelected() {
        const selected = entry();
        if (!selector) return;
        get('php-runtime-note').textContent = selected?.error || (selected?.installed ? 'PHP ' + selected.version + ' · FPM ' + (selected.active ? 'active' : 'inactive') : 'Select an installed runtime.');
        if (form) {
            form.hidden = !selected?.settings || !selected.active;
            if (!dirty && selected?.settings) {
                baseline = JSON.parse(JSON.stringify(selected));
                fields.forEach(key => { form.elements.namedItem(key).value = selected.settings[key]; });
                if (textEditor && window.asdigPhpIni) textEditor.value = window.asdigPhpIni.format(selected.settings);
                if (get('php-ini-file')) get('php-ini-file').textContent = selected.override;
            }
        }
        if (get('php-extensions')) get('php-extensions').textContent = (selected?.extensions || []).join(' · ');
        const extensionRows = get('php-extension-rows');
        if (extensionRows) {
            extensionRows.replaceChildren();
            const loaded = new Set((selected?.extensions || []).map(name => name.toLowerCase()));
            for (const name of ['curl', 'fileinfo', 'gd', 'imagick', 'intl', 'mbstring', 'mysqli', 'openssl', 'pdo_mysql', 'redis', 'soap', 'xml', 'zip', 'Zend OPcache', 'ionCube Loader']) {
                const row = element('tr', '', 'border-b border-slate-100');
                row.append(element('td', name, 'p-3'), element('td', !selected?.extensions ? 'Runtime unavailable' : loaded.has(name.toLowerCase()) ? 'Loaded' : 'Not loaded', 'p-3'));
                extensionRows.append(row);
            }
        }
        const info = get('php-information');
        if (info) {
            info.replaceChildren();
            if (selected?.settings) {
                for (const [label, value] of Object.entries({'Version': selected.version, 'FPM service': selected.active ? 'Active' : 'Inactive', 'Main INI': selected.ini, 'ASDesk override': selected.managed ? selected.override : 'No override saved', ...selected.settings})) {
                    const item = element('div', '');
                    item.append(element('dt', label, 'font-medium'), element('dd', String(value), 'mt-1 break-words text-slate-600'));
                    info.append(item);
                }
            }
        }
        renderInformation();
        const pools = get('php-pools');
        if (pools) {
            pools.replaceChildren();
            for (const pool of selected?.pools || []) {
                const row = element('tr', '', 'border-b border-slate-100');
                for (const value of [pool.name, pool.limits?.user || '—', pool.limits?.pm || '—', pool.limits?.['pm.max_children'] || '—', pool.limits?.request_terminate_timeout || 'Not set', pool.overrides.join(', ') || 'None']) row.append(element('td', value, 'p-3'));
                pools.append(row);
            }
            if (!pools.children.length) { const row = element('tr', ''); const cell = element('td', 'No pools available.', 'p-3 text-slate-500'); cell.colSpan = 6; row.append(cell); pools.append(row); }
        }
    }
    function renderInventory() {
        const table = get('php-runtime-rows');
        if (table) {
            table.replaceChildren();
            for (const item of inventory.versions) {
                const row = element('tr', '', 'border-b border-slate-100');
                for (const text of [item.id, item.version || (item.installed ? 'Needs review' : 'Not installed'), item.error || (item.installed ? (item.active ? 'Active' : 'Inactive') : '—'), item.extensions?.length ?? '—', item.pools?.length ?? '—']) row.append(element('td', String(text), 'p-4'));
                const cell = element('td', '', 'p-4');
                if (item.settings && item.active) {
                    const link = element('a', 'Edit defaults', 'text-blue-700 underline');
                    const url = new URL(location.href); url.searchParams.set('section', 'configuration'); url.searchParams.set('version', item.id); link.href = url.href;
                    cell.append(link);
                }
                row.append(cell); table.append(row);
            }
        }
        if (selector && !dirty) {
            selector.replaceChildren();
            for (const item of inventory.versions.filter(item => item.installed)) { const option = element('option', 'PHP ' + item.id + (item.error ? ' · needs review' : '')); option.value = item.id; selector.append(option); }
            if (!inventory.versions.some(item => item.id === version && item.installed)) version = inventory.versions.find(item => item.installed && !item.error)?.id || '';
            selector.value = version;
            renderSelected();
        }
        controls();
    }
    async function load() {
        if (reading || root.isConnected === false) return;
        reading = true;
        clearTimeout(timer);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.statusUrl + (get('php-info-output') ? '?information=1' : ''), {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok || response.redirected) throw new Error('PHP inventory could not be read. Check your session and retry.');
            const body = await response.json();
            if (root.isConnected === false) return;
            if (!Array.isArray(body.inventory?.versions) || typeof body.busy !== 'boolean' || !Array.isArray(body.operations)) throw new Error('Unexpected PHP inventory response.');
            inventory = body.inventory;
            busy = body.busy;
            status.textContent = (dirty ? 'Unsaved changes are preserved. ' : '') + (inventory.checked_at ? 'Inventory checked: ' + inventory.checked_at : 'No PHP inventory yet. Click Refresh Inventory.');
            renderInventory();
            document.dispatchEvent?.(new Event('asdig-php-inventory-loaded'));
            const history = get('php-history'); history.replaceChildren();
            for (const operation of body.operations) {
                const row = element('div', '', 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm');
                row.append(element('span', '#' + operation.id + ' · ' + operation.status + ' · ' + operation.message));
                const button = element('button', 'View Progress', 'text-blue-700 underline'); button.type = 'button'; button.addEventListener('click', () => progress(operation.id, false, operation.action)); row.append(button); history.append(row);
            }
            if (!body.operations.length) history.append(element('p', 'No PHP operations yet.', 'text-sm text-slate-500'));
            if (busy) timer = setTimeout(load, 3000);
        } catch (failure) {
            if (root.isConnected === false) return;
            error.textContent = failure.name === 'AbortError' ? 'PHP inventory request timed out. Retry Refresh Inventory.' : failure.message;
            error.hidden = false;
        } finally { reading = false; clearTimeout(timeout); controls(); }
    }
    function progress(identifier, applied = false, action = null) {
        if (typeof window.asdigCreationProgress !== 'function') throw new Error('Progress interface is unavailable. Reload this page.');
        window.asdigCreationProgress('/admin/server-operations/' + identifier, {onClose: async body => {
            if (applied && body?.completed) dirty = false;
            await load();
            if (body?.completed && action === 'ioncube_plan') document.dispatchEvent?.(new CustomEvent('asdig-ioncube-review', {detail: {id: identifier}}));
        }});
    }
    async function queue(payload) {
        if (submitting || busy) return;
        if (typeof window.asdigCreationProgress !== 'function') {error.textContent = 'Reload this page to load the progress interface.'; error.hidden = false; return;}
        submitting = true; error.hidden = true; controls();
        let uncertain = false;
        try {
            const response = await fetch(root.dataset.storeUrl, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload)});
            uncertain = response.ok || response.status >= 500;
            const body = await response.json();
            if (!response.ok) throw new Error(body.errors ? Object.values(body.errors).flat().join(' ') : body.message || 'PHP request could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw new Error('Unexpected PHP operation response. Check Recent PHP operations before retrying.');
            busy = true;
            progress(body.operation_id, payload.action === 'php_config');
            load();
        } catch (failure) {
            if (failure instanceof TypeError) uncertain = true;
            error.textContent = (uncertain ? 'The request may already be queued. Check Recent PHP operations before retrying. ' : '') + failure.message;
            error.hidden = false;
            if (dialog.open) dialog.close();
            if (uncertain) load();
        } finally {submitting = false; controls();}
    }
    get('php-info-search')?.addEventListener('input', () => {infoLimit = 100; renderInformation();});
    get('php-info-more')?.addEventListener('click', () => {infoLimit += 100; renderInformation();});
    get('php-info-all')?.addEventListener('click', () => {infoLimit = Number.MAX_SAFE_INTEGER; renderInformation();});
    get('php-info-less')?.addEventListener('click', () => {infoLimit = 100; renderInformation();});
    refresh.addEventListener('click', () => queue({action: 'php_scan'}));
    if (selector) {
        version = new URL(location.href).searchParams.get('version') || '';
        selector.addEventListener('change', () => {version = selector.value; infoLimit = 100; renderSelected();});
    }
    if (form) {
        get('php-mode-text')?.addEventListener('click', () => {
            if (textMode || busy || submitting) return;
            if (!window.asdigPhpIni) {error.textContent = 'Reload this page to load the INI editor.'; error.hidden = false; return;}
            textEditor.value = window.asdigPhpIni.format(formValues());
            textMode = true; controls(); textEditor.focus();
        });
        get('php-mode-form')?.addEventListener('click', () => {
            if (!textMode || busy || submitting) return;
            try {
                const values = textValues();
                for (const key of fields) form.elements.namedItem(key).value = values[key];
                textMode = false; error.hidden = true; controls();
            } catch (failure) {error.textContent = failure.message; error.hidden = false;}
        });
        form.addEventListener('input', () => {dirty = true; controls();});
        form.addEventListener('change', () => {dirty = true; controls();});
        get('php-discard').addEventListener('click', () => {dirty = false; renderInventory();});
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (busy || submitting || !form.reportValidity() || !baseline?.revision) return;
            let settings;
            try {settings = textMode ? textValues() : formValues();}
            catch (failure) {error.textContent = failure.message; error.hidden = false; return;}
            error.hidden = true;
            selection = {action: 'php_config', version, revision: baseline.revision, settings, acknowledge: true};
            const list = get('php-review-values'); list.replaceChildren();
            for (const key of fields) if (settings[key] !== baseline.settings[key]) list.append(element('li', key + ': ' + baseline.settings[key] + ' → ' + settings[key]));
            if (!list.children.length) {dirty = false; controls(); return;}
            get('php-review-impact').textContent = 'Reload every PHP ' + version + ' FPM pool.' + (version === '8.4' ? ' This includes the ASDesk if it uses PHP 8.4.' : '') + ' Pool overrides remain in effect.';
            get('php-acknowledge').checked = false;
            dialog.showModal();
        });
    }
    dialog.addEventListener('cancel', event => event.preventDefault());
    get('php-review-cancel').addEventListener('click', () => {if (!submitting) dialog.close();});
    get('php-confirm-form').addEventListener('submit', event => {event.preventDefault(); if (!submitting && get('php-acknowledge').checked) queue(selection);});
    document.addEventListener('visibilitychange', () => {if (!document.hidden) load();});
    document.addEventListener('asdig-php-refresh', load);
    if (get('ioncube-workspace') && !get('ioncube-workspace').dataset.initialized) {
        const script = document.createElement('script'); script.src = '/asdesk-ioncube.js?v=2'; document.body.append(script);
    }
    load();
    window.asdigRefreshOnOpen?.(root, 'php', load);
})();
// ASDIG stacked-progress lifecycle v1.

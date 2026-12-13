(() => {
    'use strict';
    const get = id => document.getElementById(id), root = get('versions-workspace');
    if (!root) return;
    let inventory = {versions: []}, busy = false, submitting = false, reading = false, reviewed = null, runtimeInventory = {versions: []}, extensionControls = null, toggleReviewed = null, togglePage = 1, catalog = {}, timer;
    const installSelection = new Set(), scanAttempts = new Set(), pendingSettings = new Map();
    let visibleMissing = [], selectionVersion = null;
    const dialog = get('versions-dialog'), toggleDialog = get('extension-controls-dialog');
    const node = (tag, text) => {const el = document.createElement(tag); el.textContent = text; return el;};
    const error = text => {get('versions-error').textContent = text; get('versions-error').hidden = !text; if (get('extension-controls-error')) {get('extension-controls-error').textContent = text; get('extension-controls-error').hidden = !text;}};
    function controls() {
        for (const id of ['extensions-version', 'extensions-submit', 'extensions-clear', 'extensions-missing', 'extensions-refresh']) {if (get(id)) get(id).disabled = submitting || busy || !inventory.versions.some(version => version.complete_paths);}
        for (const option of root.querySelectorAll('[data-extension-option]')) option.disabled = submitting || busy || option.dataset.installed === 'true';
        root.dataset.submitting = String(submitting);
        root.dataset.busy = String(busy);
        if (document.dispatchEvent) document.dispatchEvent(new Event('asdig-php-inventory-loaded'));
        if (get('extension-controls-refresh')) get('extension-controls-refresh').disabled = submitting || busy || !get('extensions-version')?.value;
        if (get('extension-controls-apply')) get('extension-controls-apply').disabled = submitting || busy;
        if (get('extension-controls-cancel')) get('extension-controls-cancel').disabled = submitting;
        for (const id of ['extension-controls-install','extension-controls-clear','extension-controls-select-missing']) if (get(id)) get(id).disabled = submitting || busy || (id.endsWith('install') && !installSelection.size && !pendingSettings.size);
        root.dataset.dirty = String(installSelection.size + pendingSettings.size > 0);
        get('versions-apply').disabled = submitting || busy;
        get('versions-cancel').disabled = submitting;
        get('versions-open-plan').disabled = busy || submitting;
    }
    const descriptions = {
        redis:'Client for Redis caching and data storage.', soap:'SOAP web service client and server support.',
        ldap:'Connect to LDAP directory services.', apcu:'Cache application data in shared memory.',
        imagick:'Create and transform images with ImageMagick.', memcached:'Client for Memcached caching servers.',
        mongodb:'MongoDB database driver.', xdebug:'Debugger, profiler and code coverage tools.',
        igbinary:'Compact binary serialization for PHP values.', msgpack:'MessagePack serialization support.',
        intl:'Internationalization, locale and Unicode tools.', gd:'Image creation and processing.',
        zip:'Read and write ZIP archives.', bcmath:'Arbitrary precision arithmetic.', pgsql:'PostgreSQL database access.',
        core:'Core PHP language functionality.', date:'Date, time and timezone operations.', json:'Encode and decode JSON data.',
        ctype:'Character classification functions.', curl:'HTTP and other network protocol requests.',
        dom:'Read and modify XML and HTML documents.', exif:'Read image metadata.', fileinfo:'Detect file MIME types.',
        filter:'Validate and filter input.', ftp:'FTP file transfer functions.', gettext:'Message translation support.',
        hash:'Cryptographic hashing functions.', iconv:'Character encoding conversion.', libxml:'XML library integration.',
        mbstring:'Multibyte string processing.', mysqli:'MySQL database access.', mysqlnd:'Native MySQL driver.',
        openssl:'TLS and cryptography support.', pcntl:'Process control functions for CLI applications.',
        pcre:'Regular expression matching.', pdo:'Database abstraction layer.', pdo_mysql:'PDO driver for MySQL.',
        pdo_pgsql:'PDO driver for PostgreSQL.', pdo_sqlite:'PDO driver for SQLite.',
        phar:'PHP application archives.', posix:'POSIX system functions.', random:'Random number generation.',
        readline:'Interactive CLI input editing.', reflection:'Inspect PHP classes and functions.',
        session:'Session data management.', simplexml:'Read and write XML documents.', sockets:'Low-level socket communication.',
        sodium:'Modern cryptographic functions.', spl:'Standard PHP interfaces and data structures.', sqlite3:'SQLite database support.',
        standard:'Standard PHP functions.', tokenizer:'Parse PHP source into tokens.', xml:'XML parser.',
        xmlreader:'Streaming XML reader.', xmlwriter:'Streaming XML writer.', xsl:'Transform XML using XSLT.',
        zlib:'Compression and decompression.', bz2:'Bzip2 compression support.', calendar:'Calendar conversions.',
        'zend opcache':'Cache compiled PHP bytecode.'
    };
    function reviewStagedChanges() {
        if (busy || submitting) return;
        const version = get('extensions-version').value;
        if (installSelection.size) {
            queue({action:'php_version_plan', version, extensions:[...installSelection].sort()}, true);
            return;
        }
        if (!pendingSettings.size) return;
        const changes = [];
        for (const [name, enabled] of pendingSettings) {
            const row = extensionControls?.version === version && extensionControls.rows?.find(item => item.extension === name);
            if (!row?.manageable) {error('Refresh extension controls before reviewing these settings. Your selections are retained.'); return;}
            if (row.enabled !== enabled) changes.push({extension:name, enabled, revision:row.revision});
        }
        if (!changes.length) {renderExtensionControls(); controls(); return;}
        toggleReviewed = {version, changes};
        get('extension-controls-impact').textContent = 'PHP ' + version + ': ' + changes.map(change => change.extension + ' → ' + (change.enabled ? 'ON' : 'OFF')).join('; ') + '. Changes affect every website using this runtime.';
        get('extension-controls-label').textContent = 'Type APPLY'; get('extension-controls-confirmation').value = ''; get('extension-controls-confirmation').pattern = 'APPLY';
        get('extension-controls-ack').checked = false; error(''); toggleDialog.showModal(); controls();
    }
    function renderExtensionControls() {
        const table = get('extension-controls-rows');
        if (!table) return;
        table.replaceChildren();
        const version = get('extensions-version')?.value;
        const runtime = runtimeInventory.versions?.find(item => item.id === version);
        const checked = extensionControls?.version === version && (!extensionControls.runtime_revision || extensionControls.runtime_revision === runtime?.revision);
        if (selectionVersion !== version) {installSelection.clear(); pendingSettings.clear(); selectionVersion = version;}
        get('extension-controls-status').textContent = checked ? 'PHP ' + version + ' · Controls checked: ' + extensionControls.checked_at : 'Checking controls for PHP ' + (version || 'runtime') + '. Built-in modules remain read-only; other rows explain any restriction.';
        if (!checked && scanAttempts.has(version + ':' + runtime?.revision) && !busy && get('extension-controls-status')) get('extension-controls-status').textContent = 'Controls are not available yet. Review recent operations or use Refresh Status to check again.';
        const loaded = runtimeInventory.versions?.find(item => item.id === version)?.extensions || [];
        const builtIn = new Set((checked ? extensionControls.built_in || [] : []).map(name => name.toLowerCase()));
        const items = new Map(loaded.map(name => [name.toLowerCase(), {extension:name, enabled:true, manageable:false, reason:builtIn.has(name.toLowerCase()) ? 'Built into PHP — cannot be disabled separately' : checked ? 'Module loaded — switching is not supported for this module or INI layout' : 'Checking package controls…'}]));
        for (const [name, source] of Object.entries(catalog)) {
            const item = items.get(name) || {extension:name, enabled:false, manageable:false};
            item.source = source; item.packageInstalled = inventory.package_status?.[version]?.[name];
            item.installable = !item.enabled && item.packageInstalled === false;
            if (!item.enabled) item.reason = item.installable ? 'Not installed — switch ON to review installation' : 'Configuration check required before switching';
            items.set(name, item);
        }
        if (checked) for (const control of extensionControls.rows || []) {
            const previous = items.get(control.extension.toLowerCase()) || {};
            items.set(control.extension.toLowerCase(), {...previous, ...control, enabled:control.manageable ? control.enabled : previous.enabled, installable:previous.installable && !control.manageable});
        }
        for (const [name, desired] of pendingSettings) if (items.get(name)?.manageable && items.get(name).enabled === desired) pendingSettings.delete(name);
        for (const name of installSelection) if (!items.get(name)?.installable) installSelection.delete(name);
        const search = (get('extension-controls-search')?.value || '').trim().toLowerCase();
        const filter = get('extension-controls-filter')?.value || 'all';
        const source = get('extension-controls-type')?.value || 'all';
        const rows = [...items.values()].sort((a,b) => a.extension.localeCompare(b.extension)).filter(item => {
            const state = item.installable ? 'missing' : item.enabled === true ? 'on' : item.manageable ? 'off' : 'unavailable';
            return (item.extension + ' ' + (descriptions[item.extension.toLowerCase()] || '')).toLowerCase().includes(search) && (filter === 'all' || filter === state) && (source === 'all' || (item.source || 'PHP') === source);
        });
        const limit = get('extension-controls-limit')?.value || '50';
        const size = limit === 'all' ? Math.max(rows.length, 1) : Number(limit);
        const pages = Math.max(1, Math.ceil(rows.length / size)); togglePage = Math.min(togglePage, pages);
        const start = (togglePage - 1) * size;
        visibleMissing = rows.slice(start, start + size).filter(item => item.installable).map(item => item.extension);
        for (const item of rows.slice(start, start + size)) {
            const pending = item.installable ? installSelection.has(item.extension) : pendingSettings.has(item.extension);
            const desired = item.installable ? installSelection.has(item.extension) : pendingSettings.has(item.extension) ? pendingSettings.get(item.extension) : item.enabled;
            const row = node('tr', ''); row.className = 'border-b border-slate-100' + (pending ? ' asdig-extension-row-pending' : '');
            const cell = node('td', ''); cell.className = 'p-3';
            if (item.manageable || item.installable) {
                const button = node('button', desired ? 'ON' : 'OFF'); button.type = 'button';
                button.className = 'asdig-extension-switch'; button.dataset.state = desired ? 'on' : 'off';
                button.setAttribute?.('role', 'switch'); button.setAttribute?.('aria-checked', String(!!desired)); button.setAttribute?.('aria-label', item.extension + ': ' + (desired ? 'ON' : 'OFF') + (pending ? ' pending review' : ''));
                button.disabled = busy || submitting;
                button.addEventListener('click', () => {
                    if (busy || submitting) return;
                    if (item.installable) {if (installSelection.has(item.extension)) installSelection.delete(item.extension); else installSelection.add(item.extension);}
                    else {const next = !desired; if (next === item.enabled) pendingSettings.delete(item.extension); else pendingSettings.set(item.extension, next);}
                    renderExtensionControls(); controls();
                }); cell.append(button);
            } else {
                const badge = node('span', item.enabled === true ? 'ON' : 'Unavailable'); badge.className = 'asdig-extension-switch asdig-extension-readonly'; badge.dataset.state = item.enabled === true ? 'on' : 'unknown';
                badge.title = item.reason || 'Read-only module'; cell.append(badge);
            }
            row.append(cell);
            const nameCell = node('td', ''); nameCell.className = 'p-3';
            if (item.installable) {
                const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.checked = installSelection.has(item.extension); checkbox.disabled = busy || submitting;
                checkbox.setAttribute?.('aria-label', 'Select ' + item.extension + ' for installation');
                checkbox.addEventListener('change', () => {if (checkbox.checked) installSelection.add(item.extension); else installSelection.delete(item.extension); renderExtensionControls(); controls();});
                nameCell.append(checkbox);
            }
            nameCell.append(node('span', item.extension + (item.source ? ' · ' + item.source : ''))); row.append(nameCell);
            for (const text of [descriptions[item.extension.toLowerCase()] || 'Additional module supplied by this PHP runtime.', pending ? (item.installable ? 'Pending installation — click Review Changes' : 'Pending ' + (desired ? 'enable' : 'disable') + ' — currently ' + (item.enabled ? 'ON' : 'OFF')) : item.installable ? 'Not installed — switch ON to select installation' : item.manageable ? 'Switch to stage a change, then click Review Changes' : item.reason || 'Built-in or managed by runtime/package configuration']) {
                const detail = node('td', text); detail.className = 'p-3'; row.append(detail);
            }
            table.append(row);
        }
        if (get('extension-controls-selected')) get('extension-controls-selected').textContent = (installSelection.size + pendingSettings.size) + ' changes selected · ' + installSelection.size + ' installations · ' + pendingSettings.size + ' settings';
        if (get('extension-controls-count')) get('extension-controls-count').textContent = rows.length ? 'Showing ' + (start + 1) + '–' + Math.min(start + size, rows.length) + ' of ' + rows.length + ' matching extensions' : 'No matching extensions. Refresh inventory or adjust filters.';
        if (get('extension-controls-previous')) get('extension-controls-previous').disabled = togglePage <= 1;
        if (get('extension-controls-next')) get('extension-controls-next').disabled = togglePage >= pages;
    }
    function extensionStates() {
        const version = get('extensions-version')?.value;
        const runtime = runtimeInventory.versions?.find(item => item.id === version);
        const loaded = Array.isArray(runtime?.extensions) ? new Set(runtime.extensions.map(name => name.toLowerCase())) : null;
        const packages = inventory.package_status?.[version] || {};
        const search = (get('extensions-search')?.value || '').trim().toLowerCase();
        const filter = get('extensions-filter')?.value || 'all';
        const source = get('extensions-type')?.value || 'all';
        let visible = 0;
        for (const option of root.querySelectorAll('[data-extension-option]')) {
            const row = option.closest?.('label');
            if (!row) continue;
            const installed = packages[option.value];
            const state = loaded?.has(option.value) ? 'loaded' : installed === true && loaded ? 'not-loaded' : installed === false ? 'missing' : 'unknown';
            const present = installed === true || !!loaded?.has(option.value);
            if (present) option.checked = true;
            else if (option.dataset.installed === 'true') option.checked = false;
            option.dataset.installed = String(present);
            option.disabled = submitting || busy || present;
            option.dataset.extensionState = state;
            const label = row.querySelector('[data-extension-state]');
            if (label) label.textContent = {loaded:'Loaded in CLI', 'not-loaded':'Installed — not loaded in CLI', missing:'Package missing', unknown:'Status unavailable'}[state];
            row.hidden = !option.value.includes(search) || (filter !== 'all' && filter !== state) || (source !== 'all' && option.dataset.extensionSource !== source);
            if (!row.hidden) visible++;
        }
        if (get('extensions-loaded')) get('extensions-loaded').textContent = runtime?.extensions?.join(', ') || 'Loaded extension inventory unavailable. Refresh Status to collect it.';
        if (get('extensions-note')) get('extensions-note').textContent = visible + ' extensions shown. CLI loading and package presence are separate checks; FPM loading and application compatibility are not proven by this list.';
    }
    function render() {
        const table = get('versions-rows'); table?.replaceChildren();
        for (const version of table ? inventory.versions : []) {
            const row = node('tr', ''); row.className = 'border-b border-slate-100';
            for (const text of ['PHP ' + version.id, version.present ? version.complete_paths ? 'Installed paths present' : 'Partial runtime — administrator review required' : 'Not installed']) {const cell = node('td', text); cell.className = 'p-4'; row.append(cell);}
            const cell = node('td', ''); cell.className = 'p-4'; cell.id = 'versions-actions-' + version.id.replace('.', '');
            if (!version.present) {const button = node('button', 'Review Installation'); button.type = 'button'; button.className = 'text-blue-700 underline'; button.disabled = busy || submitting; button.addEventListener('click', () => queue({action: 'php_version_plan', version: version.id}, true)); cell.append(button);}
            row.append(cell); table.append(row);
        }
        const selector = get('extensions-version');
        if (selector) {
            const selected = selector.value; selector.replaceChildren();
            for (const version of inventory.versions.filter(version => version.complete_paths)) {const option = node('option', 'PHP ' + version.id); option.value = version.id; selector.append(option);}
            if (inventory.versions.some(version => version.id === selected && version.complete_paths)) selector.value = selected;
        }
        get('versions-open-plan').hidden = !inventory.plan || !!inventory.plan.noop;
        extensionStates();
        renderExtensionControls();
        controls();
    }
    async function load() {
        if (reading || root.isConnected === false) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.status, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok || response.redirected) throw Error('PHP version inventory could not be loaded.');
            const body = await response.json(); if (root.isConnected === false) return;
            if (!Array.isArray(body.inventory?.versions) || !Array.isArray(body.operations) || typeof body.busy !== 'boolean') throw Error('Unexpected PHP version inventory.');
            root.phpState = body; inventory = body.inventory; runtimeInventory = body.runtime_inventory || {versions: []}; extensionControls = body.extension_controls || null; catalog = body.extension_catalog || {}; busy = body.busy;
            get('versions-status').textContent = inventory.checked_at ? 'Last check: ' + inventory.checked_at : 'Runtime paths inventoried. Review installation to check repository availability.';
            render();
            const history = get('versions-history'); history.replaceChildren();
            for (const op of body.operations) {const row = node('div', ''); row.className = 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm'; row.append(node('span', '#' + op.id + ' · ' + op.status + ' · ' + op.message)); const button = node('button', 'View Progress'); button.type = 'button'; button.className = 'text-blue-700 underline'; button.addEventListener('click', () => progress(op.id, op.action === 'php_version_plan', op.action)); row.append(button); history.append(row);}
        } catch (failure) {if (root.isConnected !== false) error(failure.name === 'AbortError' ? 'Version inventory request timed out.' : failure.message);}
        finally {reading = false; clearTimeout(timeout); if (root.isConnected !== false) {controls(); timer = setTimeout(load, busy ? 3000 : 15000); maybeScan();}}
    }
    function maybeScan() {
        if (root.dataset.unifiedExtensions !== 'true' || busy || submitting || root.isConnected === false) return;
        const version = get('extensions-version')?.value;
        const runtime = runtimeInventory.versions?.find(item => item.id === version);
        if (!runtime?.active || !runtime?.installed || !runtime.revision) return;
        if (extensionControls?.version === version && extensionControls.runtime_revision === runtime.revision) return;
        const key = version + ':' + runtime.revision;
        if (scanAttempts.has(key)) return;
        scanAttempts.add(key);
        queue({action:'php_extensions_scan', version}, false, true);
    }
    function showPlan() {
        if (!inventory.plan || busy || submitting) return;
        if (inventory.plan.noop) {
            reviewed = null;
            if (dialog.open) dialog.close();
            get('versions-status').textContent = 'Selected extensions are already installed. No installation is needed.';
            return;
        }
        reviewed = JSON.parse(JSON.stringify(inventory.plan));
        get('versions-impact').textContent = 'PHP ' + reviewed.version + ((reviewed.extensions || (reviewed.extension ? [reviewed.extension] : [])).length ? ' · ' + (reviewed.extensions || [reviewed.extension]).join(', ') + ' extensions' : '') + ' · ' + reviewed.packages.length + ' packages · ' + (reviewed.download_bytes / 1048576).toFixed(1) + ' MiB download. No package changes have been made yet.';
        if (pendingSettings.size) get('versions-impact').textContent += ' ' + pendingSettings.size + ' enable/disable settings remain staged. Review them after installation finishes.';
        const existing = reviewed.already_installed || [];
        if (existing.length) get('versions-impact').textContent += ' Already installed and skipped: ' + existing.join(', ') + '.';
        if (reviewed.noop) get('versions-impact').textContent = 'Selected extension packages are already installed. No installation is needed. If an extension is not loaded, check its configuration.';
        get('versions-apply').hidden = !!reviewed.noop;
        get('versions-confirmation').disabled = !!reviewed.noop;
        get('versions-ack').disabled = !!reviewed.noop;
        const rows = get('versions-packages'); rows.replaceChildren();
        for (const pkg of reviewed.packages) {const row = node('tr', ''); for (const text of [pkg.nevra, pkg.repository]) {const cell = node('td', text); cell.className = 'p-3'; row.append(cell);} rows.append(row);}
        get('versions-confirmation').value = ''; get('versions-ack').checked = false; dialog.showModal(); controls();
    }
    function progress(id, review, action = null) {
        window.asdigCreationProgress('/admin/server-operations/' + id, {onClose: async result => {if (root.isConnected === false) return; await load(); if (review && result?.completed && inventory.plan?.plan_id === id) showPlan(); if (action === 'php_release_plan' && result?.completed) document.dispatchEvent(new CustomEvent('asdig-php-release-review', {detail: {id}})); if (action === 'ioncube_plan' && result?.completed) document.dispatchEvent(new CustomEvent('asdig-ioncube-review', {detail: {id}}));}});
    }
    async function queue(payload, review = false, background = false) {
        if (busy || submitting) return;
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load progress.'); return;}
        submitting = true; controls(); render(); error('');
        const finish = () => {};
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(['php_extensions_scan', 'php_extension_toggle', 'php_extension_batch'].includes(payload.action) ? root.dataset.extensionsStore : payload.action === 'php_scan' ? root.dataset.refresh : root.dataset.store, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload), signal: controller.signal});
            if (response.redirected) throw Error('Check your session before retrying.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'PHP operation could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw Error('Unexpected operation response. Check recent operations before retrying.');
            busy = true; if (background) {if (dialog.open) dialog.close();if (toggleDialog?.open) toggleDialog.close();} if (!background) progress(body.operation_id, review);
        } catch (failure) {error(failure.name === 'AbortError' ? 'Submission timed out. Check recent operations before submitting again.' : failure.message);}
        finally {finish(); clearTimeout(timeout); submitting = false; controls(); load();}
    }
    dialog.addEventListener('cancel', event => event.preventDefault());
    get('versions-cancel').addEventListener('click', () => {if (!submitting) dialog.close();});
    get('versions-open-plan').addEventListener('click', showPlan);
    get('extensions-version')?.addEventListener('change', async () => {
        const selector = get('extensions-version');
        if (selectionVersion && selector.value !== selectionVersion && (installSelection.size || pendingSettings.size)) {
            if (typeof window.asdigConfirmDiscard !== 'function' || !await window.asdigConfirmDiscard()) {selector.value = selectionVersion; return;}
        }
        for (const option of root.querySelectorAll('[data-extension-option]')) option.checked = false;
        extensionStates();
        togglePage = 1; renderExtensionControls();
        controls();
        maybeScan();
    });
    get('extensions-search')?.addEventListener('input', extensionStates);
    get('extensions-filter')?.addEventListener('change', extensionStates);
    get('extensions-type')?.addEventListener('change', extensionStates);
    get('extensions-refresh')?.addEventListener('click', () => queue({action: 'php_scan'}));
    get('extensions-missing')?.addEventListener('click', () => {
        for (const option of root.querySelectorAll('[data-extension-option]')) {
            if (!option.closest?.('label')?.hidden && option.dataset.extensionState === 'missing') option.checked = true;
        }
    });
    get('extensions-clear')?.addEventListener('click', () => {for (const option of root.querySelectorAll('[data-extension-option]')) {if (option.dataset.installed !== 'true') option.checked = false;}});
    get('extensions-review')?.addEventListener('submit', event => {
        event.preventDefault();
        const version = get('extensions-version').value, extensions = [...root.querySelectorAll('[data-extension-option]')].filter(option => option.checked && option.dataset.installed !== 'true').map(option => option.value).sort();
        if (!extensions.length) {error('Select at least one additional extension to install. Checked installed extensions are already present.'); return;}
        if (version) queue({action: 'php_version_plan', version, extensions}, true);
    });
    for (const id of ['extension-controls-search', 'extension-controls-filter', 'extension-controls-limit', 'extension-controls-type']) get(id)?.addEventListener(id.endsWith('search') ? 'input' : 'change', () => {togglePage = 1; renderExtensionControls();});
    get('extension-controls-select-missing')?.addEventListener('click', () => {for (const name of visibleMissing) installSelection.add(name); renderExtensionControls(); controls();});
    get('extension-controls-clear')?.addEventListener('click', () => {installSelection.clear(); pendingSettings.clear(); renderExtensionControls(); controls();});
    get('extension-controls-install')?.addEventListener('click', reviewStagedChanges);
    get('extension-controls-previous')?.addEventListener('click', () => {togglePage = Math.max(1, togglePage - 1); renderExtensionControls();});
    get('extension-controls-next')?.addEventListener('click', () => {togglePage++; renderExtensionControls();});
    get('extension-controls-refresh')?.addEventListener('click', () => {const version = get('extensions-version')?.value; if (version) queue({action:'php_extensions_scan', version});});
    toggleDialog?.addEventListener('cancel', event => event.preventDefault());
    get('extension-controls-cancel')?.addEventListener('click', () => {if (!submitting) toggleDialog.close();});
    get('extension-controls-confirm')?.addEventListener('submit', event => {
        event.preventDefault();
        if (!toggleReviewed?.changes || !get('extension-controls-ack').checked || get('extension-controls-confirmation').value !== 'APPLY') return;
        queue({action:'php_extension_batch', ...toggleReviewed, batch_confirmation:'APPLY', acknowledge:true});
    });
    get('versions-confirm').addEventListener('submit', event => {event.preventDefault(); if (!reviewed || reviewed.noop || !get('versions-ack').checked || get('versions-confirmation').value !== 'INSTALL') return; queue({action: 'php_install', ...(reviewed.extensions ? {extensions: reviewed.extensions} : reviewed.extension ? {extension: reviewed.extension} : {}), version: reviewed.version, plan_id: reviewed.plan_id, revision: reviewed.revision, confirmation: 'INSTALL', acknowledge: true});});
    document.addEventListener?.('asdig-php-refresh', load);
    if (get('php-releases') && !get('php-releases').dataset.initialized) {const script = document.createElement('script'); script.src = '/asdesk-php-releases.js?v=1'; document.body.append(script);}
    if (get('ioncube-workspace') && !get('ioncube-workspace').dataset.initialized) {
        const script = document.createElement('script'); script.src = '/asdesk-ioncube.js?v=2'; document.body.append(script);
    }
    load();
    window.asdigRefreshOnOpen?.(root, 'php', load);
})();
// ASDIG stacked-progress lifecycle v1.

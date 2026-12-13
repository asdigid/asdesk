(() => {
    'use strict';
    const root = document.getElementById('web-workspace');
    if (!root) return;
    const get = id => root.querySelector('#' + id);
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const tabs = Array.from(root.querySelectorAll('[data-web-tab]'));
    const review = get('web-review'), details = get('web-details');
    const settingsForm = get('web-settings-form'), limit = get('web-body-limit'), acknowledge = get('web-settings-acknowledge');
    const redirectSite = get('web-redirect-site'), redirectRules = get('web-redirect-rules');
    const redirectAck = get('web-redirect-acknowledge'), redirectFields = get('web-redirect-fields');
    const hostSite = get('web-host-site'), hostFields = get('web-host-fields'), hostAck = get('web-host-ack');
    const hostMailPath = get('web-host-mail-path');
    const globalMailForm = get('web-mail-global-form'), globalMailFields = get('web-mail-global-fields');
    const globalMailEnabled = get('web-mail-global-enabled'), globalMailAck = get('web-mail-global-ack');
    let globalMailDirty = false, globalMailReport = null;
    const hostManagePath = get('web-host-manage-path');
    const hostLitePath = get('web-host-lite-path');
    const globalLiteForm = get('web-lite-global-form'), globalLiteFields = get('web-lite-global-fields');
    const globalLiteEnabled = get('web-lite-global-enabled'), globalLiteAck = get('web-lite-global-ack');
    let globalLiteDirty = false, globalLiteReport = null;
    const globalManageForm = get('web-manage-global-form'), globalManageFields = get('web-manage-global-fields');
    const globalManageEnabled = get('web-manage-global-enabled'), globalManageAck = get('web-manage-global-ack');
    let globalManageDirty = false, globalManageReport = null;

    const hostInputs = Array.from(hostFields?.querySelectorAll('[data-host-setting]') ?? []);
    const hostApply = hostFields?.querySelector('[type="submit"]'), hostReset = get('web-host-reset');
    const domainConfig = get('web-domain-config');
    const accounts = JSON.parse(domainConfig?.dataset.accounts ?? '[]');
    let selectedWebsite;
    let selectedSiteFile;
    let hostRevision = null, hostDirty = false;
    const liveSites = new Map();
    let liveInventoryLoading = typeof window.asdigRefreshOnOpen === 'function';
    function readSelectedSite(name) {
        if (!name || liveSites.has(name) || liveInventoryLoading || busy || submitting) return;
        const state = {loading: true};
        liveSites.set(name, state);
        window.asdigLiveInventory(root, 'website', name).then(response => {
            if (!response.site || response.site.name !== name || !response.site.redirect_revision) {
                throw Error('The worker did not return editable website settings.');
            }
            state.site = response.site;
        }).catch(error => {
            if (error.name !== 'AbortError') state.error = error.message;
        }).finally(() => {
            state.loading = false;
            if (root.isConnected && !workspaceSignal?.aborted) render();
        });
    }
    function selectedSiteStatus(state, fallback) {
        return state?.error || (state?.site ? fallback : 'Loading current website settings…');
    }
    let redirectRevision = null, redirectDirty = false;
    let settingsRevision = null, settingsDirty = false, statusTimeouts = 0;
    let inventory = null, busy = false, submitting = false, reading = false, timer, returnFocus, submissionError = '';
    const initial = new URL(location.href).searchParams;
    let sort = ['name', 'kind', 'status', 'modified_at'].includes(initial.get('sort')) ? initial.get('sort') : 'name';
    let direction = initial.get('direction') === 'desc' ? 'desc' : 'asc';
    get('web-search').value = (initial.get('q') || '').slice(0, 320);
    get('web-kind').value = ['account', 'domain'].includes(initial.get('kind')) ? initial.get('kind') : '';
    get('web-state').value = ['inspected', 'unavailable'].includes(initial.get('state')) ? initial.get('state') : '';
    const node = (tag, text, classes = '') => {const element = document.createElement(tag); element.textContent = String(text ?? 'Unavailable'); element.className = classes; return element;};
    function error(message) {get('web-error').textContent = message; get('web-error').hidden = !message;}
    function remember() {
        const url = new URL(location.href);
        for (const [key, value] of Object.entries({sort, direction, q: get('web-search').value, kind: get('web-kind').value, state: get('web-state').value})) {
            if (value) url.searchParams.set(key, value); else url.searchParams.delete(key);
        }
        history.replaceState(null, '', url.href);
        for (const link of tabs) {
            const target = new URL(url);
            target.searchParams.set('tab', link.dataset.webTab);
            link.href = target.href;
        }
    }
    function describe(container, row) {
        container.replaceChildren();
        const values = row ? {'Path': row.path, 'Inspection': row.status === 'inspected' ? 'Inspected (read-only)' : 'Needs review', 'Server names declared': row.server_names.join(', ') || 'None extracted', 'Size (bytes)': row.bytes, 'Modified': row.modified_at, 'SHA-256': row.sha256, 'Guidance': row.message || 'No configuration changes made.'} : {'Status': 'Not collected. Run Check Web Server.'};
        for (const [label, value] of Object.entries(values)) {const entry = node('div', '', 'break-all'); entry.append(node('dt', label, 'font-semibold'), node('dd', value ?? 'Unavailable', 'mt-1 text-slate-600')); container.append(entry);}
    }
    function redirectRow(rule = {}) {
        const row = node('div', '', 'flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 p-3');
        for (const [key, label, placeholder] of [['source', 'Source path', '/old-page'], ['target', 'Destination path', '/new-page']]) {
            const field = node('label', label, 'block text-sm');
            const input = node('input', '', 'mt-1 block rounded-lg border border-slate-300 px-3 py-2');
            input.dataset.rule = key;
            input.placeholder = placeholder;
            input.required = true;
            input.maxLength = 160;
            input.value = rule[key] || '';
            field.append(input);
            row.append(field);
        }
        const label = node('label', 'Type', 'block text-sm');
        const type = node('select', '', 'mt-1 block rounded-lg border border-slate-300 px-3 py-2');
        type.dataset.rule = 'code';
        for (const [code, title] of [[302, '302 Temporary'], [301, '301 Permanent']]) {
            const option = node('option', title);
            option.value = code;
            type.append(option);
        }
        type.value = rule.code || 302;
        label.append(type);
        const remove = node('button', 'Remove', 'rounded-lg border border-slate-200 px-3 py-2 text-sm');
        remove.type = 'button';
        remove.addEventListener('click', () => {
            redirectDirty = true;
            row.remove();
            render();
        });
        row.append(label, remove);
        return row;
    }
    function renderRedirects() {
        if (!redirectSite) return;
        const candidate = selectedSiteFile;
        const state = liveSites.get(candidate);
        const current = state?.site;
        get('web-redirect-retry').hidden = !state?.error;
        if (!redirectDirty) {
            redirectRevision = current?.redirect_revision ?? null;
            redirectRules.replaceChildren(...(current?.redirect_rules || []).map(redirectRow));
        }
        const stale = redirectDirty && redirectRevision !== current?.redirect_revision;
        redirectSite.disabled = redirectDirty || busy || submitting;
        get('web-redirect-reset').disabled = !redirectDirty || busy || submitting;
        redirectFields.disabled = !current || busy || submitting || hostDirty || globalMailDirty || globalLiteDirty || globalManageDirty;
        get('web-redirect-add').disabled = stale || redirectRules.childElementCount >= 8;
        redirectFields.querySelector('[type="submit"]').disabled = stale || !redirectDirty || hostDirty;
        get('web-redirect-status').textContent = stale ? 'Website configuration changed. Reset the draft to load the latest rules.'
            : candidate ? selectedSiteStatus(state, redirectRules.childElementCount + ' of 8 rules') : 'No editable websites available.';
    }
    function hostCandidate(site) {
        if (site.status !== 'inspected' || site.server_names.length !== 1) return false;
        if (site.kind !== 'account' && site.kind !== 'domain') return false;
        return Boolean(hostSiteRevision(site));
    }
    function hostSiteRevision(site) {
        return site?.redirect_revision || (!inventory?.host_picker_ready ? site?.sha256 : null);
    }
    function currentHost() {
        return liveSites.get(hostSite.value)?.site;
    }
    function renderHost() {
        if (!hostFields) return;
        if (!hostDirty) {
            const current = currentHost();
            hostRevision = hostSiteRevision(current) || null;
            for (const input of hostInputs) input.value = current?.host_overrides?.[input.dataset.hostSetting] ?? '';
            if (hostMailPath) hostMailPath.value = current?.host_overrides?.webmail_path === undefined ? '' : String(current.host_overrides.webmail_path);
            if (hostManagePath) hostManagePath.value = current?.host_overrides?.manage_path === undefined ? '' : String(current.host_overrides.manage_path);
            if (hostLitePath) hostLitePath.value = current?.host_overrides?.webmail_lite_path === undefined ? '' : String(current.host_overrides.webmail_lite_path);
        }
        const candidate = selectedSiteFile;
        if (candidate && !get('web-panel-domains').hidden) readSelectedSite(candidate);
        const state = liveSites.get(candidate);
        const current = state?.site;
        get('web-host-retry').hidden = !state?.error;
        const stale = hostDirty && hostSiteRevision(current) !== hostRevision;
        hostSite.disabled = hostDirty || busy || submitting;
        hostFields.disabled = !current || busy || submitting || redirectDirty || globalMailDirty || globalLiteDirty || globalManageDirty;
        hostApply.disabled = !hostDirty || stale;
        hostReset.disabled = !hostDirty || busy || submitting;
        get('web-host-status').textContent = stale ? 'Website configuration changed. Reset the draft to refresh.'
            : candidate ? selectedSiteStatus(state, current?.name || '') : 'Run Check Web Server to inspect this site’s managed configuration.';
    }
    function renderAccountSites() {
        if (!domainConfig) return;
        const picker = get('web-account-picker');
        const account = accounts.find(item => String(item.id) === picker.value);
        const subdomains = get('web-account-site-type').value === 'subdomains';
        const sites = account ? [
            {name: account.primary_domain, kind: 'primary', php_version: account.php_version},
            ...account.sites,
        ].filter(site => (site.kind === 'subdomain') === subdomains) : [];
        const rows = get('web-account-sites');
        rows.replaceChildren();
        for (const site of sites) {
            const row = node('tr', '', 'even:bg-slate-50');
            const kind = {primary: 'Primary domain', addon: 'Addon domain', subdomain: 'Subdomain'}[site.kind];
            for (const value of [site.name, kind, site.php_version || 'Inherited']) row.append(node('td', value, 'p-3'));
            const cell = node('td', '', 'p-3');
            const configure = node('button', 'Configure', 'rounded-lg border border-blue-200 px-3 py-2 text-blue-700');
            configure.type = 'button';
            configure.disabled = busy || submitting || hostDirty || redirectDirty;
            configure.setAttribute('aria-pressed', String(selectedWebsite?.name === site.name));
            configure.addEventListener('click', () => {
                selectedWebsite = site;
                render();
                get('web-selected-site-heading').focus();
            });
            cell.append(configure);
            row.append(cell);
            rows.append(row);
        }
        if (!sites.length) {
            const row = node('tr', '');
            const cell = node('td', 'No websites match this selection.', 'p-3 text-slate-600');
            cell.colSpan = 4;
            row.append(cell);
            rows.append(row);
        }

        for (const id of ['web-account-search', 'web-account-picker', 'web-account-site-type']) {
            get(id).disabled = hostDirty || redirectDirty || busy || submitting;
        }
        get('web-selected-site').hidden = !selectedWebsite;
        if (!selectedWebsite) return;
        get('web-selected-site-heading').textContent = selectedWebsite.name + ' · NGINX → PHP-FPM' +
            (selectedWebsite.php_version ? ' ' + selectedWebsite.php_version : '');
        const matches = (inventory?.sites || []).filter(site => hostCandidate(site) && site.server_names[0] === selectedWebsite.name);
        if (!hostDirty && !redirectDirty) selectedSiteFile = matches.length === 1 ? matches[0].name : undefined;
        for (const picker of [hostSite, redirectSite]) {
            if (picker.value === (selectedSiteFile ?? '')) continue;
            const option = node('option', selectedSiteFile ?? '');
            option.value = selectedSiteFile ?? '';
            picker.replaceChildren(option);
        }
    }

    function renderShortcutReport(container, report, shortcut) {
        container.replaceChildren();
        if (!report) return;
        if (report.counts && Object.hasOwn(report.counts, 'skipped')) {
            const {updated, unchanged, override, skipped} = report.counts;
            const summary = [updated + ' updated', unchanged + ' unchanged', override + ' overrides kept', skipped + ' skipped'];
            if (report.remaining > 0) summary.push(report.remaining + ' remaining');
            container.append(node('p', summary.join(' · ')));
        } else if (report.message) {
            container.append(node('p', report.message));
        }

        const shortReasons = {
            'Website configuration was customized; automatic changes are refused.': 'Custom configuration.',
            'Managed website configuration is unchanged.': 'No changes needed.',
            'Managed website configuration saved and NGINX reloaded.': 'Configuration saved.',
        };

        const rows = report.rows || [];
        if (rows.length) {
            const table = node('table', '', 'web-shortcut-results w-full text-left text-sm');
            table.setAttribute('aria-label', '/' + shortcut + ' results by domain');
            const headings = table.createTHead().insertRow();
            for (const label of ['Domain', 'Status', 'Details']) {
                const heading = node('th', label);
                heading.scope = 'col';
                headings.append(heading);
            }

            const body = table.createTBody();
            for (const result of rows) {
                const row = body.insertRow();
                const domain = node('th', result.domain);
                domain.scope = 'row';
                row.append(domain, node('td', result.status, 'capitalize'), node('td', Object.hasOwn(shortReasons, result.reason) ? shortReasons[result.reason] : result.reason));
            }
            container.append(table);
        }

        if (report.truncated) {
            container.append(node('p', 'Showing ' + rows.length + ' of ' + report.total + ' domains.'));
        }
    }

    function renderGlobalMail() {
        if (!globalMailForm) return;
        if (!globalMailDirty) globalMailEnabled.checked = Boolean(inventory?.webmail_default?.enabled);
        globalMailFields.disabled = !inventory?.webmail_default || busy || submitting || hostDirty || redirectDirty || settingsDirty;
        const status = get('web-mail-global-status');
        status.textContent = !inventory?.webmail_default ? 'Run Check Web Server to load the default.'
            : globalMailDirty ? 'Unsaved change.'
            : inventory.webmail_default.enabled ? 'Enabled. Per-domain overrides apply.' : 'Disabled. Per-domain overrides apply.';
        renderShortcutReport(get('web-mail-global-report'), globalMailReport, 'mail');
    }
    function renderGlobalLite() {
        if (!globalLiteForm) return;
        if (!globalLiteDirty) globalLiteEnabled.checked = Boolean(inventory?.webmail_lite_default?.enabled);
        globalLiteFields.disabled = !inventory?.webmail_lite_default || busy || submitting || hostDirty || redirectDirty || settingsDirty;
        const status = get('web-lite-global-status');
        status.textContent = !inventory?.webmail_lite_default ? 'Run Check Web Server to load the default.'
            : globalLiteDirty ? 'Unsaved change.'
            : inventory.webmail_lite_default.enabled ? 'Enabled. Per-domain overrides apply.' : 'Disabled. Per-domain overrides apply.';
        renderShortcutReport(get('web-lite-global-report'), globalLiteReport, 'webmail');
    }

    function renderGlobalManage() {
        if (!globalManageForm) return;
        const policy = inventory?.manage_default;
        if (!globalManageDirty) globalManageEnabled.checked = Boolean(policy?.enabled);
        globalManageFields.disabled = !policy || busy || submitting || hostDirty || redirectDirty || settingsDirty;
        const status = get('web-manage-global-status');
        status.textContent = !policy ? 'Run Check Web Server to load the default.'
            : globalManageDirty ? 'Unsaved change.'
            : policy.enabled ? 'Enabled. Per-domain overrides apply.'
            : 'Disabled. Per-domain overrides apply.';
        renderShortcutReport(get('web-manage-global-report'), globalManageReport, 'manage');
    }

    function render() {
        renderAccountSites();
        renderHost();
        renderRedirects();
        renderGlobalMail();
        renderGlobalLite();
        renderGlobalManage();
        if (settingsForm) {
            const defaults = inventory?.defaults;
            if (!settingsDirty) {
                settingsRevision = defaults?.revision ?? null;
                limit.value = defaults?.body_size_mb ?? '';
            }
            const stale = settingsDirty && settingsRevision !== defaults?.revision;
            get('web-settings-status').textContent = !defaults
                ? 'Run Check Web Server to load settings. If this persists, review the managed file over SSH.'
                : stale ? 'The saved setting changed. Reopen this tab to load the current value.'
                : defaults.body_size_mb === null ? 'ASDesk upload limit is unset.' : 'Saved ASDesk limit: ' + defaults.body_size_mb + ' MiB.';
            get('web-settings-fields').disabled = !defaults || stale || busy || submitting || liveInventoryLoading;
        }
        for (const mode of ['http', 'https']) {
            const template = get('web-template-' + mode);
            if (template) template.textContent = inventory?.templates?.[mode] || 'Run Check Web Server to load the template.';
        }
        const redirectList = get('web-redirect-list');
        if (redirectList) {
            const redirects = (inventory?.sites || []).filter(item => item.https_redirect);
            redirectList.replaceChildren(...redirects.map(item => node('li', item.https_redirect + ' · HTTP → HTTPS (301)')));
            if (!redirects.length) redirectList.append(node('li', inventory?.templates ? 'No matching redirects in the inspected files.' : 'Run Check Web Server to collect the redirect inventory.'));
            if (inventory?.limited) redirectList.append(node('li', 'The configuration inventory is partial.', 'text-amber-800'));
        }
        const runtimeList = get('web-runtime-list');
        if (runtimeList) {
            runtimeList.replaceChildren(...(inventory?.runtimes || []).map(row => node('li', row.label + ' · ' + (row.version || 'RPM package not detected') + (row.unit ? ' · ' + (row.state || 'unknown') : ''))));
            if (!runtimeList.childElementCount) runtimeList.append(node('li', 'Run Check Web Server to collect runtime diagnostics.'));
        }
        const service = inventory?.service;
        const state = service?.state;
        const card = get('web-card-service');
        card.textContent = state === 'active' ? 'ON · ' + service.substate : ['inactive', 'failed'].includes(state) ? 'OFF · ' + state : 'Unknown' + (state ? ' · ' + state : '');
        card.className = 'mt-3 font-semibold ' + (state === 'active' ? 'text-green-700' : ['inactive', 'failed'].includes(state) ? 'text-red-700' : 'text-slate-500');
        get('web-card-version').textContent = inventory?.version || 'Not checked';
        get('web-card-validation').textContent = inventory?.validation.status || 'Not checked';
        get('web-validation').textContent = inventory?.validation.message || 'Run Check Web Server to collect diagnostics.';
        get('web-card-count').textContent = inventory ? inventory.sites.filter(row => row.status === 'inspected').length + ' / ' + inventory.sites.length + (inventory.limited ? ' (partial)' : '') : 'Not checked';
        get('web-coverage').textContent = inventory?.coverage || '';
        describe(get('web-main'), inventory?.main);
        const rows = get('web-rows'); rows.replaceChildren();
        const search = get('web-search').value.trim().toLowerCase(), kind = get('web-kind').value, inspection = get('web-state').value;
        const visible = (inventory?.sites || []).filter(row => (!kind || row.kind === kind) && (!inspection || row.status === inspection) && (row.name + ' ' + row.server_names.join(' ')).toLowerCase().includes(search));
        visible.sort((a, b) => (String(a[sort] ?? '').localeCompare(String(b[sort] ?? '')) || a.name.localeCompare(b.name)) * (direction === 'desc' ? -1 : 1));
        for (const item of visible) {
            const row = node('tr', '', 'border-b border-slate-100');
            const name = node('td', '', 'p-4'); name.append(node('p', item.server_names.join(', ') || item.name, 'font-semibold')); if (item.server_names.length) name.append(node('p', item.name, 'mt-1 text-xs text-slate-500')); row.append(name);
            for (const text of [item.kind === 'account' ? 'Primary account' : 'Additional domain', item.status === 'inspected' ? 'Inspected' : 'Needs review', item.modified_at || 'Unavailable']) row.append(node('td', text, 'p-4'));
            const cell = node('td', '', 'p-4'), button = node('button', 'Details', 'text-blue-700 underline'); button.type = 'button';
            button.addEventListener('click', () => {returnFocus = button; describe(get('web-details-body'), item); details.showModal(); get('web-details-close').focus();}); cell.append(button); row.append(cell); rows.append(row);
        }
        if (!visible.length) {const row = node('tr', ''); const cell = node('td', inventory ? 'No configuration files match this filter.' : 'No snapshot collected yet.', 'p-4'); cell.colSpan = 5; row.append(cell); rows.append(row);}
        get('web-visible').textContent = visible.length + ' of ' + (inventory?.sites.length || 0) + ' configuration files shown.';
        const warning = [inventory?.sites_error, inventory?.limited ? 'Partial inventory: inspection or enumeration limit reached. Inspect remaining files over SSH.' : ''].filter(Boolean).join(' ');
        get('web-sites-warning').textContent = warning; get('web-sites-warning').hidden = !warning;
        for (const heading of root.querySelectorAll('[data-web-sort-heading]')) heading.setAttribute('aria-sort', heading.dataset.webSortHeading === sort ? (direction === 'asc' ? 'ascending' : 'descending') : 'none');
    }
    const validFile = row => row && typeof row.name === 'string' && typeof row.path === 'string' && typeof row.status === 'string' && Array.isArray(row.server_names) && row.server_names.every(name => typeof name === 'string');
    function validate(body) {
        if (!body || typeof body.busy !== 'boolean' || !Array.isArray(body.operations)) throw Error('Unexpected web server status response. Reopen this page.');
        const value = body.inventory;
        if (value && (!value.service || typeof value.service.state !== 'string' || !value.validation || typeof value.validation.status !== 'string' || !Array.isArray(value.sites) || !value.sites.every(validFile) || !validFile(value.main))) throw Error('Incomplete web server snapshot. Run Check Web Server again.');
        for (const op of body.operations) if (!Number.isSafeInteger(op.id) || op.id < 1) throw Error('Unexpected operation history response.');
    }
    function progress(id, onClose = load) {window.asdigCreationProgress('/admin/server-operations/' + id, {onClose, onSuccess: load});}
    const historyList = get('web-history');
    function renderHistory(operations) {
        historyList.replaceChildren();
        const badges = {
            succeeded: ['Succeeded', 'success'],
            failed: ['Failed', 'danger'],
            running: ['Running', 'running'],
            queued: ['Queued', 'neutral'],
        };
        for (const operation of operations) {
            const [label, tone] = badges[operation.status] || [operation.status, 'neutral'];
            const badge = node('span', label, 'asdesk-status-badge');
            badge.dataset.tone = tone;
            const row = node('li', '', 'asdig-web-check-row');
            const meta = node('div', '', 'asdig-web-check-meta');
            meta.append(badge,
                node('span', '#' + operation.id), node('span', operation.created_at + ' UTC'));
            const summary = node('span', operation.message, 'asdig-web-check-summary');
            summary.title = operation.message || '';
            const link = node('a', 'View progress', 'asdig-web-check-progress text-blue-700 hover:underline focus-visible:underline');
            const url = new URL(window.location.href);
            url.searchParams.set('check', operation.id);
            url.hash = 'web-checks';
            link.href = url.href;
            link.setAttribute('aria-label', 'View progress for job #' + operation.id);
            link.addEventListener('click', event => {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                if (typeof window.asdigCreationProgress === 'function') progress(operation.id);
                else error('Reload this page to load progress controls.');
            });
            row.append(meta, summary, link);
            historyList.append(row);
        }
        if (!operations.length) historyList.append(node('li', 'No web server operations yet.', 'text-sm text-slate-500'));
    }
    if (historyList.hasAttribute('data-history-page')) renderHistory(JSON.parse(historyList.dataset.historyPage));
    const requestedCheck = Number(new URLSearchParams(location.search).get('check'));
    if (Number.isSafeInteger(requestedCheck) && requestedCheck > 0) {
        const showProgress = () => {
            if (root.isConnected && !workspaceSignal?.aborted && typeof window.asdigCreationProgress === 'function') progress(requestedCheck);
        };
        if (document.readyState === 'complete') showProgress();
        else window.addEventListener('DOMContentLoaded', showProgress, {once: true});
    }

    async function load() {
        if (reading || document.hidden || !root.isConnected || workspaceSignal?.aborted) return;
        reading = true; clearTimeout(timer);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 25000);
        let retry = false;
        try {
            const response = await fetch(root.dataset.status, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (!response.ok || response.redirected) throw Error('Web server status could not be loaded. Check your session, then reopen this page.');
            const body = await response.json();
            if (!root.isConnected) return; validate(body); inventory = body.inventory; busy = body.busy; globalMailReport = body.webmail_report || null; globalLiteReport = body.webmail_lite_report || null; globalManageReport = body.manage_report || null; render(); statusTimeouts = 0; error(submissionError);
            get('web-status').textContent = liveInventoryLoading ? 'Reading current web server data…'
                : inventory ? 'Last read: ' + inventory.checked_at : body.inventory_error || 'No web server data available.';
            if (!historyList.hasAttribute('data-history-page')) renderHistory(body.operations.slice(0, 5));
        } catch (failure) {
            if (workspaceSignal?.aborted || !root.isConnected) return;
            if (controller.signal.aborted) {
                retry = true;
                statusTimeouts++;
                if (!inventory || statusTimeouts > 1) {
                    error(submissionError || 'Status refresh timed out. Retrying automatically.');
                }
            } else {
                statusTimeouts = 0;
                error(submissionError || failure.message);
            }
        } finally {
            reading = false;
            clearTimeout(timeout);
            if (root.isConnected && !workspaceSignal?.aborted) {
                get('web-refresh').disabled = busy || submitting;
                timer = setTimeout(load, busy || (retry && statusTimeouts === 1) ? 3000 : 15000);
            }
        }
    }
    get('web-refresh').addEventListener('click', () => {if (!busy && !submitting) {review.showModal(); get('web-review-cancel').focus();}});
    get('web-review-cancel').addEventListener('click', () => {review.close(); get('web-refresh').focus();});
    for (const dialog of [review, details]) dialog.addEventListener('cancel', event => event.preventDefault());
    get('web-details-close').addEventListener('click', () => {details.close(); if (returnFocus?.isConnected) returnFocus.focus(); else get('web-refresh').focus();});
    async function submit(payload) {
        if (submitting || busy) return;
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load progress controls.'); return;}
        submissionError = ''; submitting = true; get('web-refresh').disabled = true; if (settingsForm) get('web-settings-fields').disabled = true; if (redirectFields) redirectFields.disabled = true; if (globalMailFields) globalMailFields.disabled = true; renderHost(); error('');
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(root.dataset.store, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf}, body: JSON.stringify(payload), signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected) throw Error('Your session changed. Check recent operations before retrying.');
            const body = await response.json();
            if (!root.isConnected) return;
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Web server check could not be queued.');
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw Error('Unexpected check response. Inspect recent checks before retrying.');
            if (payload.action === 'web_settings_apply') {
                settingsDirty = false;
                acknowledge.checked = false;
            }
            if (payload.action === 'web_redirect_apply') {
                redirectDirty = false;
                redirectAck.checked = false;
            }
            if (payload.action === 'web_mail_path_apply') {
                if (payload.shortcut === 'manage') {
                    globalManageDirty = false;
                    globalManageAck.checked = false;
                } else if (payload.shortcut === 'webmail') {
                    globalLiteDirty = false;
                    if (globalLiteAck) globalLiteAck.checked = false;
                } else {
                    globalMailDirty = false;
                    if (globalMailAck) globalMailAck.checked = false;
                }
                liveSites.clear();
            }
            if (payload.action === 'web_host_apply') {
                hostDirty = false;
                hostAck.checked = false;
            }
            busy = true;
            if (payload.site) liveSites.delete(payload.site);
            if (payload.action === 'web_scan') liveSites.clear();
            render();
            progress(body.operation_id, payload.action === 'retired_config_cleanup' ? result => {
                void load();
                if (result?.completed || result?.failed) {
                    const outcomes = result.result?.retirements ?? [];
                    for (const item of outcomes) {
                        if (!item.ok) retiredOutcomes.set(String(item.id), item.message);
                        else retiredOutcomes.delete(String(item.id));
                    }
                    if (result.failed && payload.retirement_id && !outcomes.length) {
                        retiredOutcomes.set(String(payload.retirement_id), result.message || 'Removal could not be completed.');
                    }
                    retirementPanel.querySelector('[data-retired-feedback]').textContent = outcomes.length
                        ? 'Cleanup finished. Review the status of any remaining configurations.'
                        : result.message;
                    void refreshRetirements(retiredPage);
                    root.querySelector('[data-conf-refresh]')?.click();
                }
            } : load);
        } catch (failure) {submissionError = failure.name === 'AbortError' ? 'Submission timed out. Check recent web server checks before retrying.' : failure.message; error(submissionError);}
        finally {clearTimeout(timeout); submitting = false; get('web-refresh').disabled = busy; renderHost(); load();}
    }
    const retirementPanel = get('web-retired-configs');
    const retiredConfirm = retirementPanel?.querySelector('[data-retired-confirm]');
    const retiredOutcomes = new Map();
    let retiredPayload;
    retiredConfirm?.addEventListener('close', () => {
        const payload = retiredPayload;
        retiredPayload = undefined;
        if (retiredConfirm.returnValue !== 'remove' || !payload) return;
        retirementPanel.querySelector('[data-retired-feedback]').textContent = '';
        void submit(payload);
    });
    let retiredPage = new URL(location.href).searchParams.get('retired_page') || '1';
    let retiredRequest;
    let retiredSearchTimer;

    async function refreshRetirements(page = '1') {
        const finishFilteredTable = window.asdigTableLoading?.(retirementPanel, "Updating retired websites") || (() => {});
        try {
        if (!retirementPanel) return;
        clearTimeout(retiredSearchTimer);
        retiredRequest?.abort();
        const request = new AbortController();
        retiredRequest = request;
        const signal = workspaceSignal ? AbortSignal.any([workspaceSignal, request.signal]) : request.signal;
        const url = new URL(location.href);
        url.searchParams.set('tab', 'conf-editor');
        url.searchParams.set('retired_q', retirementPanel.querySelector('[data-retired-search]').value);
        url.searchParams.set('retired_size', retirementPanel.querySelector('[data-retired-size]').value);
        url.searchParams.set('retired_page', page);
        retirementPanel.setAttribute('aria-busy', 'true');
        retirementPanel.querySelector('[data-retired-bulk]').disabled = true;
        try {
            const response = await fetch(url, {headers: {'X-ASDIG-Retired-Table': '1'}, cache: 'no-store', signal});
            if (!response.ok || response.redirected) throw Error('Could not refresh retired configurations.');
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const results = fragment.querySelector('[data-retired-results]');
            if (!results) throw Error('Could not refresh retired configurations.');
            if (signal.aborted || !retirementPanel.isConnected) return;
            if (page !== '1' && !results.querySelector('[data-retired-select]')) {
                return refreshRetirements();
            }
            retirementPanel.querySelector('[data-retired-results]').replaceWith(results);
            for (const row of results.querySelectorAll('[data-retired-row]')) {
                const outcome = retiredOutcomes.get(row.dataset.retiredRow);
                if (outcome) row.querySelector('[data-retired-row-status]').textContent = outcome;
            }
            retiredPage = page;
            history.replaceState(null, '', url);
        } catch (failure) {
            if (!signal.aborted) retirementPanel.querySelector('[data-retired-feedback]').textContent = failure.message;
        } finally {
            if (retiredRequest === request) {
                retiredRequest = undefined;
                retirementPanel.removeAttribute('aria-busy');
                updateRetiredSelection();
            }
        }
    
        } finally { finishFilteredTable(); }
    }

    function updateRetiredSelection() {
        const boxes = [...retirementPanel.querySelectorAll('[data-retired-select]')];
        const selected = boxes.filter(box => box.checked).length;
        const all = retirementPanel.querySelector('[data-retired-select-all]');
        all.checked = selected > 0 && selected === boxes.length;
        all.indeterminate = selected > 0 && selected < boxes.length;
        const unavailable = !selected || Boolean(retiredRequest);
        retirementPanel.querySelector('[data-retired-bulk]').disabled = unavailable;
        const help = retirementPanel.querySelector('[data-retired-bulk-help]');
        help.tabIndex = unavailable ? 0 : -1;
        help.title = retiredRequest ? 'Wait for the list to finish updating.' : selected ? '' : 'Select at least one configuration to remove.';
    }

    retirementPanel?.addEventListener('input', event => {
        if (!event.target.matches('[data-retired-search]')) return;
        clearTimeout(retiredSearchTimer);
        retiredRequest?.abort();
        retiredSearchTimer = setTimeout(() => {
            retiredSearchTimer = undefined;
            void refreshRetirements();
        }, 250);
    });
    retirementPanel?.addEventListener('change', event => {
        if (event.target.matches('[data-retired-size]')) void refreshRetirements();
        if (event.target.matches('[data-retired-select-all]')) {
            retirementPanel.querySelectorAll('[data-retired-select]').forEach(box => { box.checked = event.target.checked; });
        }
        if (event.target.matches('[data-retired-select-all], [data-retired-select]')) updateRetiredSelection();
    });
    retirementPanel?.addEventListener('click', event => {
        const page = event.target.closest('[data-retired-results] a[href]');
        if (page && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            void refreshRetirements(new URL(page.href).searchParams.get('retired_page') || '1');
            return;
        }
        const button = event.target.closest('[data-retired-config-cleanup], [data-retired-bulk]');
        if (!button || busy || submitting || retiredRequest || retiredSearchTimer) return;
        const id = button.dataset.retiredConfigCleanup;
        const ids = id ? [id] : [...retirementPanel.querySelectorAll('[data-retired-select]:checked')].map(box => box.value);
        if (!ids.length || retiredConfirm.open) return;
        retiredPayload = {action: 'retired_config_cleanup', ...(id ? {retirement_id: id} : {retirement_ids: ids})};
        retiredConfirm.querySelector('[data-retired-confirm-summary]').textContent = id
            ? 'Remove the retired NGINX configuration for ' + button.dataset.domain + ', retired ' + button.dataset.retiredAt + ' UTC?'
            : 'Remove the ' + ids.length + ' selected retired NGINX configurations?';
        retiredConfirm.returnValue = '';
        retiredConfirm.showModal();
    });
    workspaceSignal?.addEventListener('abort', () => clearTimeout(retiredSearchTimer), {once: true});
    get('web-review-confirm').addEventListener('click', () => {
        submit({action: 'web_scan'});
    });
    settingsForm?.addEventListener('input', () => {settingsDirty = true;});
    settingsForm?.addEventListener('submit', event => {
        event.preventDefault();
        if (!settingsRevision || get('web-settings-fields').disabled) return;
        submit({
            action: 'web_settings_apply',
            revision: settingsRevision,
            body_size_mb: limit.value === '' ? null : limit.valueAsNumber,
            acknowledge: acknowledge.checked,
        });
    });
    hostSite?.addEventListener('change', () => {
        hostAck.checked = false;
        liveSites.delete(hostSite.value);
        renderHost();
    });
    get('web-host-retry')?.addEventListener('click', () => { liveSites.delete(hostSite.value); renderHost(); });
    for (const input of hostInputs) input.addEventListener('input', () => {
        hostDirty = true;
        hostAck.checked = false;
        render();
    });
    globalMailEnabled?.addEventListener('change', () => {
        globalMailDirty = true;
        globalMailAck.checked = false;
        render();
    });
    get('web-mail-global-reset')?.addEventListener('click', () => {
        globalMailDirty = false;
        globalMailAck.checked = false;
        render();
    });
    globalMailForm?.addEventListener('submit', event => {
        event.preventDefault();
        if (globalMailFields.disabled || !globalMailAck.checked) return;
        submit({action: 'web_mail_path_apply', enabled: globalMailEnabled.checked ? 1 : 0, acknowledge: true});
    });
    globalLiteEnabled?.addEventListener('change', () => {
        globalLiteDirty = true;
        globalLiteAck.checked = false;
        render();
    });
    get('web-lite-global-reset')?.addEventListener('click', () => {
        globalLiteDirty = false;
        globalLiteAck.checked = false;
        render();
    });
    globalLiteForm?.addEventListener('submit', event => {
        event.preventDefault();
        if (globalLiteFields.disabled || !globalLiteAck.checked) return;
        submit({action: 'web_mail_path_apply', shortcut: 'webmail', enabled: globalLiteEnabled.checked ? 1 : 0, acknowledge: true});
    });
    globalManageEnabled?.addEventListener('change', () => {
        globalManageDirty = true;
        globalManageAck.checked = false;
        render();
    });
    get('web-manage-global-reset')?.addEventListener('click', () => {
        globalManageDirty = false;
        globalManageAck.checked = false;
        render();
    });
    globalManageForm?.addEventListener('submit', event => {
        event.preventDefault();
        if (globalManageFields.disabled || !globalManageAck.checked) return;
        submit({action: 'web_mail_path_apply', shortcut: 'manage', enabled: globalManageEnabled.checked ? 1 : 0, acknowledge: true});
    });
    hostMailPath?.addEventListener('change', () => {
        hostDirty = true;
        hostAck.checked = false;
        render();
    });
    hostManagePath?.addEventListener('change', () => {
        hostDirty = true;
        hostAck.checked = false;
        render();
    });
    hostLitePath?.addEventListener('change', () => {
        hostDirty = true;
        hostAck.checked = false;
        render();
    });
    hostReset?.addEventListener('click', () => {
        hostDirty = false;
        hostAck.checked = false;
        render();
    });
    get('web-host-form')?.addEventListener('submit', event => {
        event.preventDefault();
        if (!hostDirty || hostApply.disabled || hostFields.disabled || hostRevision !== hostSiteRevision(currentHost())) return;
        const overrides = Object.fromEntries(hostInputs.filter(input => input.value !== '').map(input => [input.dataset.hostSetting, input.valueAsNumber]));
        if (hostMailPath && hostMailPath.value !== '') overrides.webmail_path = Number(hostMailPath.value);
        if (hostLitePath && hostLitePath.value !== '') overrides.webmail_lite_path = Number(hostLitePath.value);
        if (hostManagePath && hostManagePath.value !== '') overrides.manage_path = Number(hostManagePath.value);
        submit({action: 'web_host_apply', site: hostSite.value, revision: hostRevision, overrides, acknowledge: hostAck.checked});
    });
    redirectSite?.addEventListener('change', () => {
        redirectAck.checked = false;
        liveSites.delete(redirectSite.value);
        renderRedirects();
    });
    get('web-redirect-retry')?.addEventListener('click', () => { liveSites.delete(redirectSite.value); renderRedirects(); });
    redirectRules?.addEventListener('input', () => {
        redirectDirty = true;
        render();
    });
    get('web-redirect-add')?.addEventListener('click', () => {
        redirectDirty = true;
        const row = redirectRow();
        redirectRules.append(row);
        render();
        row.querySelector('input').focus();
    });
    get('web-redirect-reset')?.addEventListener('click', () => {
        redirectDirty = false;
        redirectAck.checked = false;
        render();
    });
    get('web-redirect-form')?.addEventListener('submit', event => {
        event.preventDefault();
        const current = liveSites.get(redirectSite.value)?.site;
        if (!redirectDirty || !current || current.redirect_revision !== redirectRevision || redirectFields.disabled) return;
        const rules = Array.from(redirectRules.children, row => ({
            source: row.querySelector('[data-rule="source"]').value,
            target: row.querySelector('[data-rule="target"]').value,
            code: Number(row.querySelector('[data-rule="code"]').value),
        }));
        submit({action: 'web_redirect_apply', site: redirectSite.value, revision: redirectRevision, rules, acknowledge: redirectAck.checked});
    });
    for (const id of ['web-search', 'web-kind', 'web-state']) get(id).addEventListener(id === 'web-search' ? 'input' : 'change', () => {remember(); render();});
    for (const button of root.querySelectorAll('[data-web-sort]')) button.addEventListener('click', () => {direction = sort === button.dataset.webSort && direction === 'asc' ? 'desc' : 'asc'; sort = button.dataset.webSort; remember(); render();});
    if (domainConfig) {
        const picker = get('web-account-picker');
        const search = get('web-account-search');
        function selectAccount() {
            selectedWebsite = undefined;
            selectedSiteFile = undefined;
            render();
        }
        function filterAccounts() {
            const query = search.value.trim().toLowerCase();
            const previous = picker.value;
            const options = accounts.filter(account =>
                (account.username + ' ' + account.primary_domain).toLowerCase().includes(query)
            ).map(account => {
                const option = node('option', account.username + ' · ' + account.primary_domain);
                option.value = account.id;
                return option;
            });
            picker.replaceChildren(...options);
            if (options.some(option => option.value === previous)) picker.value = previous;
            if (picker.value !== previous) selectAccount();
            else renderAccountSites();
        }
        search.addEventListener('input', filterAccounts);
        picker.addEventListener('change', selectAccount);
        get('web-account-site-type').addEventListener('change', selectAccount);
        filterAccounts();
    }
    root.addEventListener('asdig-web-site-operation-closed', load);
    document.addEventListener('visibilitychange', () => {if (!document.hidden) load();}, {signal: workspaceSignal});
    document.addEventListener('asdig-workspace-leave', event => {
        if (submitting || ((hostDirty || redirectDirty || globalMailDirty || globalLiteDirty || globalManageDirty) && !window.confirm('Discard unsaved website settings?'))) event.preventDefault();
    }, {signal: workspaceSignal});
    workspaceSignal?.addEventListener('abort', () => clearTimeout(timer), {once: true});
    remember();
    load();
    window.asdigRefreshOnOpen?.(root, 'web', () => {
        liveInventoryLoading = false;
        load();
    }, () => {
        liveInventoryLoading = false;
        load();
    });
})();
// ASDIG stacked-progress lifecycle v1.

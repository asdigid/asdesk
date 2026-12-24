(() => {
    const dialog = document.querySelector('[data-dnf-dialog]');
    if (!dialog?.showModal) return;

    const workspace = dialog.closest('#main-content');
    const modalForm = dialog.querySelector('form');
    const title = dialog.querySelector('h2');
    const status = dialog.querySelector('[data-dnf-status]');
    const progress = dialog.querySelector('[data-dnf-progress]');
    const output = dialog.querySelector('[data-dnf-live-output]');
    const confirm = dialog.querySelector('[data-dnf-confirm]');
    const input = confirm.querySelector('input');
    const run = dialog.querySelector('[data-dnf-run]');
    const close = dialog.querySelector('[data-dnf-close]');
    const confirmationWidth = dialog.style.getPropertyValue('--asdig-dialog-max-width');
    const confirmations = {
        upgrade: 'UPGRADE', install: 'INSTALL', remove: 'REMOVE',
        'install-postgresql': 'INSTALL', 'install-mongodb': 'INSTALL',
        'uninstall-postgresql': 'UNINSTALL', 'uninstall-mongodb': 'UNINSTALL',
        'automatic-enable': 'ENABLE', 'automatic-disable': 'DISABLE',
    };
    const panel = () => workspace.querySelector('[data-dnf-panel]');
    const engineInstaller = panel().hasAttribute('data-dnf-status-url');
    let completionUrl;
    let action;
    let busy = false;
    const params = new URLSearchParams(location.search);
    let view = params.get('view') || (params.has('package') ? 'packages' : 'updates');

    function selectView(selected) {
        view = selected;
        for (const section of panel().querySelectorAll('[data-dnf-view]')) {
            section.hidden = section.dataset.dnfView !== selected;
        }
        for (const button of panel().querySelectorAll('[data-dnf-tab]')) {
            const active = button.dataset.dnfTab === selected;
            if (active) button.setAttribute('aria-current', 'page');
            else button.removeAttribute('aria-current');
            button.classList.toggle('bg-blue-50', active);
            button.classList.toggle('text-blue-700', active);
        }
    }

    function prepareTable(table) {
        const search = table.querySelector('[data-dnf-search]');
        const size = table.querySelector('[data-dnf-page-size]');
        const previous = table.querySelector('[data-dnf-prev]');
        const next = table.querySelector('[data-dnf-next]');
        const count = table.querySelector('[data-dnf-count]');
        const rows = [...table.querySelectorAll('[data-dnf-package-row]')].map(row => ({
            row, text: row.textContent.toLowerCase(),
        }));
        let page = 0;

        function render() {
            const query = search.value.trim().toLowerCase();
            const pageSize = Number(size.value);
            const start = page * pageSize;
            let matched = 0;
            for (const {row, text} of rows) {
                if (!text.includes(query)) {
                    row.hidden = true;
                    continue;
                }
                row.hidden = matched < start || matched >= start + pageSize;
                matched++;
            }
            previous.disabled = page === 0;
            next.disabled = start + pageSize >= matched;
            count.textContent = matched
                ? (start + 1) + '–' + Math.min(start + pageSize, matched) + ' of ' + matched + ' packages'
                : 'No matching packages.';
        }

        function reset() {
            page = 0;
            render();
        }
        search.addEventListener('input', reset);
        size.addEventListener('change', reset);
        previous.addEventListener('click', () => { page--; render(); });
        next.addEventListener('click', () => { page++; render(); });
        table.querySelector('[data-dnf-filters]').hidden = false;
        table.querySelector('[data-dnf-pagination]').hidden = false;
        for (const button of table.querySelectorAll('[data-dnf-package]')) button.hidden = false;
        render();
    }

    function preparePanel() {
        for (const field of panel().querySelectorAll('[name="confirmation"]')) {
            field.disabled = true;
            field.closest('label').hidden = true;
        }
        for (const form of panel().querySelectorAll('[data-dnf-uninstall]')) form.hidden = false;
        const tabs = panel().querySelector('[data-dnf-tabs]');
        if (tabs) tabs.hidden = false;
        for (const table of panel().querySelectorAll('[data-dnf-table]')) prepareTable(table);
        if (action?.packageName && action.body) {
            const output = panel().querySelector('[data-dnf-package-output]');
            output.textContent = panel().querySelector('[data-dnf-log]').textContent;
            output.hidden = false;
        }
        selectView(view);
    }

    function show(label, details) {
        action = details;
        modalForm.reset();
        completionUrl = null;
        close.textContent = 'Close';
        dialog.style.setProperty('--asdig-dialog-max-width', confirmationWidth);
        title.textContent = label;
        status.textContent = details.packageName ? 'Package: ' + details.packageName : '';
        confirm.hidden = !details.keyword;
        confirm.querySelector('span').textContent = details.keyword ? 'Type ' + details.keyword + ' to confirm' : '';
        input.required = Boolean(details.keyword);
        run.hidden = false;
        progress.hidden = output.hidden = true;
        output.textContent = '';
        dialog.showModal();
    }

    function showProgress(result, operation) {
        const log = (result.output || '').replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, '');
        if (log && output.textContent !== log) {
            output.textContent = log;
            output.hidden = false;
            output.scrollTop = output.scrollHeight;
        }

        progress.hidden = !result.running;
        progress.removeAttribute('value');
        if (result.running) {
            const lines = log.split(/[\r\n]+/).map(line => line.trim()).filter(Boolean);
            const latest = lines.at(-1);
            const count = latest?.match(/^(Installing|Upgrading|Reinstalling|Downgrading|Cleanup|Erasing|Verifying|Running scriptlet)\b.*?\s(\d+)\s*\/\s*(\d+)$/i);
            if (count && Number(count[3]) > 0 && Number(count[2]) <= Number(count[3])) {
                progress.max = Number(count[3]);
                progress.value = Number(count[2]);
                status.textContent = count[1] + ' · ' + count[2] + ' of ' + count[3] + ' transaction steps';
            } else {
                const stage = lines.findLast(line => /^(Downloading Packages|Running transaction(?: check| test)?|Transaction test succeeded|Dependencies resolved)[:.]?$/i.test(line));
                status.textContent = stage || (operation === 'setup-postgresql' ? latest || 'Completing PostgreSQL setup…' : 'DNF is running…');
            }
            return;
        }

        const exitCode = String(result.exit_code ?? '');
        if (operation === 'setup-postgresql') {
            status.textContent = result.result === 'success' && exitCode === '0'
                ? 'PostgreSQL setup completed successfully.'
                : 'PostgreSQL setup failed. Review the output below.';
            return;
        }
        if (operation === 'check' && exitCode === '100') {
            status.textContent = 'Update check complete. Updates are available.';
        } else if (operation.startsWith('preview-') && exitCode === '1' && log.includes('Operation aborted.')) {
            status.textContent = 'Preview complete. Review the transaction output.';
        } else if (result.result === 'success' && exitCode === '0') {
            status.textContent = 'DNF operation completed successfully.';
        } else {
            status.textContent = 'DNF operation did not complete successfully' + (exitCode ? ' (exit code ' + exitCode + ').' : '.');
        }
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {cache: 'no-store', signal: AbortSignal.timeout(30000), ...options});
        if (response.redirected) throw Error('Your session changed. Reload the page and try again.');
        return response;
    }

    async function refresh(url) {
        const response = await request(url, {headers: {Accept: 'text/html'}});
        if (!response.ok) throw Error('Could not refresh DNF status.');
        const documentFragment = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = documentFragment.querySelector('[data-dnf-panel]');
        if (!next) throw Error('DNF status is unavailable. Try Refresh status again.');
        panel().replaceWith(next);
        preparePanel();
    }

    workspace.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.closest('[data-dnf-panel]') || !event.submitter) return;
        event.preventDefault();
        if (busy || dialog.open) return;
        const button = event.submitter;
        const body = new FormData(form, button);
        const details = {
            body, endpoint: form.action, packageName: body.get('package'),
            keyword: confirmations[button.value], trigger: button,
        };
        show(button.textContent.trim(), details);
        if (!form.hasAttribute('data-dnf-uninstall')) return;

        busy = true;
        run.hidden = confirm.hidden = true;
        status.textContent = 'Preparing removal preview…';
        try {
            const previewBody = new FormData(form);
            previewBody.set('operation', 'preview-' + button.value);
            const response = await request(details.endpoint, {method: 'POST', body: previewBody, headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (!dialog.open || action !== details) return;
            if (!response.ok) throw Error(Object.values(result.errors || {}).flat()[0] || 'Could not preview removal.');
            if (!Array.isArray(result.packages) || !result.packages.length || !/^[0-9a-f]{64}$/.test(result.preview)) {
                throw Error('The package removal preview is unavailable.');
            }
            body.set('uninstall_preview', result.preview);
            output.textContent = result.packages.join('\n');
            output.hidden = false;
            status.textContent = 'Review the packages below. Database data is kept.';
            run.hidden = confirm.hidden = false;
            input.focus();
        } catch (error) {
            if (dialog.open && action === details) status.textContent = error.message;
        } finally {
            busy = false;
        }
    });

    workspace.addEventListener('click', async event => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const linkToView = event.target.closest('[data-dnf-tab], [data-dnf-history]');
        if (linkToView) {
            event.preventDefault();
            if (busy) return;
            const url = new URL(linkToView.href);
            const selected = url.searchParams.get('view');
            if (!url.searchParams.has('history_id') &&
                (['updates', 'packages'].includes(selected) || panel().dataset.dnfLoaded === selected)) {
                selectView(selected);
                return;
            }
            busy = true;
            const stop = window.asdigContentLoading?.(workspace, 'Loading DNF view…', {tab: true});
            try {
                await refresh(url);
                selectView(selected);
                panel().querySelector('[data-dnf-tab="' + selected + '"]').focus();
            } catch (error) {
                panel().querySelector('[data-dnf-view-error]').textContent = error.message;
            } finally {
                stop?.();
                busy = false;
            }
            return;
        }
        const packageButton = event.target.closest('[data-dnf-package]');
        if (packageButton) {
            selectView('packages');
            const field = panel().querySelector('[name="package"]');
            field.value = packageButton.dataset.dnfPackage;
            field.focus();
        }
        const link = event.target.closest('[data-dnf-refresh]');
        if (!link) return;
        event.preventDefault();
        if (busy) return;
        show('Refresh status', {trigger: link});
        modalForm.requestSubmit(run);
    });

    modalForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        if (action.keyword && input.value !== action.keyword) {
            status.textContent = 'Type ' + action.keyword + ' to confirm.';
            input.focus();
            return;
        }

        busy = true;
        close.disabled = run.disabled = true;
        let submitted = false;
        let finished = false;
        try {
            const url = new URL(panel().querySelector('[data-dnf-refresh]').href);
            url.searchParams.set('view', view);
            if (action.packageName) url.searchParams.set('package', action.packageName);
            if (action.body) {
                status.textContent = 'Submitting DNF operation…';
                if (action.keyword) action.body.set('confirmation', input.value);
                const response = await request(action.endpoint, {method: 'POST', body: action.body, headers: {Accept: 'application/json'}});
                const result = await response.json();
                if (!response.ok) throw Error(Object.values(result.errors || {}).flat()[0] || result.message || 'DNF rejected the request.');

                submitted = true;
                output.hidden = true;
                output.textContent = '';
                run.hidden = confirm.hidden = true;
                const operation = String(action.body.get('operation'));
                const statusUrl = engineInstaller ? panel().dataset.dnfStatusUrl : url;
                const transaction = result.transaction;
                if (engineInstaller && !transaction) {
                    throw Error('The operation was submitted. Use Refresh to check its status.');
                }
                if (!operation.startsWith('automatic-')) {
                    dialog.style.setProperty('--asdig-dialog-max-width', '960px');
                    status.textContent = operation === 'setup-postgresql' ? 'Starting PostgreSQL setup…' : 'Starting DNF…';
                    progress.hidden = false;
                    progress.removeAttribute('value');
                    close.disabled = false;
                    const startDeadline = Date.now() + 30000;
                    let seenTransaction = false;
                    while (dialog.open) {
                        await new Promise(resolve => setTimeout(resolve, 1500));
                        if (!dialog.open) return;
                        const response = await request(statusUrl, {headers: {Accept: 'application/json'}});
                        if (!dialog.open) return;
                        if (!response.ok) throw Error('DNF status is unavailable. Use Refresh status to check the operation.');
                        const snapshot = await response.json();
                        if (!dialog.open) return;
                        if (engineInstaller && snapshot.transaction !== transaction) {
                            if (seenTransaction || Date.now() >= startDeadline) {
                                throw Error('The operation status is unavailable. Use Refresh to check Database Engines.');
                            }
                            continue;
                        }
                        seenTransaction = true;
                        showProgress(snapshot, operation);
                        if (snapshot.running === false) {
                            finished = true;
                            break;
                        }
                    }
                    if (!dialog.open) return;
                }
            }

            if (finished && engineInstaller) {
                completionUrl = url;
                close.textContent = 'Done';
                close.focus();
                return;
            }
            if (!finished) status.textContent = 'Refreshing DNF status…';
            await refresh(url);
            if (!finished) dialog.close();
        } catch (error) {
            progress.hidden = true;
            if (finished) {
                status.textContent += ' The package list could not be refreshed.';
                return;
            }
            status.textContent = error.name === 'TimeoutError' ? 'The request timed out. Refresh status before retrying.' : error.message;
            run.hidden = submitted || error.name === 'TimeoutError' || error instanceof TypeError || error instanceof SyntaxError;
        } finally {
            busy = false;
            close.disabled = run.disabled = false;
        }
    });

    close.addEventListener('click', async () => {
        if (!completionUrl) {
            dialog.close();
            return;
        }
        if (busy) return;
        busy = close.disabled = true;
        const message = status.textContent;
        try {
            await refresh(completionUrl);
            dialog.close();
        } catch (error) {
            status.textContent = message + ' Could not refresh Database Engines. Click Done to retry.';
        } finally {
            busy = close.disabled = false;
        }
    });
    dialog.addEventListener('cancel', event => {
        if (close.disabled || completionUrl) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        const trigger = action?.trigger;
        if (trigger?.isConnected) trigger.focus();
        else panel().querySelector('[data-dnf-refresh]')?.focus();
        action = null;
    });
    preparePanel();
})();

// Let the standalone MongoDB setup form submit to Laravel.
document.addEventListener('submit', event => {
    if (event.target.matches('form[data-asdig-mongo-native]')) {
        event.stopImmediatePropagation();
    }
}, true);

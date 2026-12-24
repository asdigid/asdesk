(() => {
    'use strict';
    const root = document.querySelector('[data-ssl-workspace]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';

    const find = selector => root.querySelector(selector);
    const lifetime = window.asdigWorkspaceSignal?.();
    const dialog = find('#web-site-progress');
    const progress = find('#web-site-progress-indicator');
    const progressStatus = find('#web-site-progress-status');
    const review = find('[data-ssl-review]');
    const notice = find('[data-ssl-status]');
    const noticeMessage = find('[data-ssl-status-message]');
    let busy = false, refreshing = false;

    function showNotice(title, message = '', focus = false) {
        find('[data-ssl-status-title]').textContent = title;
        noticeMessage.textContent = message;
        notice.hidden = false;
        if (focus) notice.focus();
    }
    document.addEventListener('asdig-workspace-leave', event => {
        if (busy && root.isConnected) event.preventDefault();
    }, {signal: lifetime});

    async function request(url, options = {}) {
        const target = new URL(url, location.href);
        if (target.origin !== location.origin) throw Error('Unexpected certificate endpoint.');
        const timeout = AbortSignal.timeout(20000);
        const response = await fetch(target, {
            credentials: 'same-origin', cache: 'no-store', ...options,
            signal: lifetime ? AbortSignal.any([lifetime, timeout]) : timeout,
        });
        if (response.redirected || response.status === 401 || response.status === 419) {
            throw Error('Your admin session expired. Reload the page, then retry.');
        }
        if (!response.ok) {
            const error = await response.json().catch(() => ({}));
            throw Error(Object.values(error.errors ?? {}).flat().join(' ') || (response.status < 500 ? error.message : null)
                || 'Certificate request failed (HTTP ' + response.status + ').');
        }
        return response;
    }

    const deletionBatchLimit = 20;

    function bindContent() {
        const deletionForm = find('[data-ssl-delete-preview]');
        if (deletionForm) {
            const tools = deletionForm.querySelector('[data-ssl-selection-tools]');
            const selectAll = tools.querySelector('[data-ssl-select-all]');
            const reset = tools.querySelector('[data-ssl-reset-selection]');
            const count = tools.querySelector('[data-ssl-selected-count]');
            const boxes = [...deletionForm.querySelectorAll('input[name="lineages[]"]')];
            const reviewButton = deletionForm.querySelector('button:not([type])');

            function updateSelection() {
                const selected = boxes.filter(box => box.checked).length;
                count.textContent = selected + ' selected · maximum ' + deletionBatchLimit + ' per batch';
                reviewButton.disabled = selected === 0 || selected > deletionBatchLimit;
                reset.disabled = selected === 0;
                selectAll.checked = boxes.every((box, index) => box.checked === (index < deletionBatchLimit));
                selectAll.indeterminate = selected > 0 && !selectAll.checked;
            }

            selectAll.addEventListener('change', () => {
                boxes.forEach((box, index) => {
                    box.checked = selectAll.checked && index < deletionBatchLimit;
                });
            });
            reset.addEventListener('click', () => {
                boxes.forEach(box => { box.checked = false; });
                updateSelection();
            });
            deletionForm.addEventListener('change', updateSelection);
            tools.hidden = false;
            updateSelection();
        }

        const source = find('[name="source"]');
        function syncSource() {
            for (const section of root.querySelectorAll('[data-ssl-source]')) {
                section.hidden = section.dataset.sslSource !== source.value;
                for (const input of section.querySelectorAll('input, select, textarea')) input.disabled = section.hidden;
            }
        }
        if (source) {
            source.addEventListener('change', syncSource);
            syncSource();
        }

        const upload = find('[data-ssl-pem-upload]');
        upload?.addEventListener('change', async () => {
            const file = upload.files[0];
            if (!file) return;
            if (file.size > 24576) {
                showNotice('Certificate file is too large', 'Choose a PEM file up to 24 KiB.');
                upload.value = '';
                return;
            }
            try {
                const pem = await file.text();
                if (!upload.isConnected || upload.files[0] !== file) return;
                if (/PRIVATE KEY/i.test(pem)) throw Error('Upload only the public certificate and chain.');
                find('[name="certificate"]').value = pem;
                showNotice('Certificate loaded', 'Select Validate and review.');
            } catch (error) {
                if (upload.isConnected) showNotice('Could not load certificate', error.message);
            } finally {
                if (upload.files[0] === file) upload.value = '';
            }
        });

        const website = find('[data-ssl-website]');
        function syncWebsite() {
            find('[data-ssl-website-submit]').disabled = !website.value || website.selectedOptions[0].disabled;
        }
        if (website) {
            website.addEventListener('change', syncWebsite);
            syncWebsite();
        }

        const filter = find('[data-ssl-filter]');
        const statusFilter = find('[data-ssl-status-filter]');
        function filterCertificates() {
            const query = filter.value.trim().toLowerCase();
            const rows = [...root.querySelectorAll('[data-ssl-row]')];
            for (const row of rows) {
                row.hidden = !row.textContent.toLowerCase().includes(query)
                    || Boolean(statusFilter.value && row.dataset.status !== statusFilter.value);
            }
            find('[data-ssl-empty]').hidden = rows.some(row => !row.hidden);
        }
        filter?.addEventListener('input', filterCertificates);
        statusFilter?.addEventListener('change', filterCertificates);
    }

    function confirm(message, title = 'Review certificate operation', button = 'Confirm') {
        find('[data-ssl-review-title]').textContent = title;
        review.querySelector('[value="apply"]').textContent = button;
        find('[data-ssl-review-text]').textContent = message;
        review.returnValue = 'cancel';
        review.showModal();
        return new Promise(resolve => review.addEventListener('close', () => resolve(review.returnValue === 'apply'), {once: true}));
    }

    function showResult(title, message) {
        find('#ssl-result-title').textContent = title;
        find('[data-ssl-result-message]').textContent = message;
        find('[data-ssl-result]').showModal();
    }

    let historySequence = 0;
    async function loadHistory(url, push = true) {
        const finishFilteredTable = window.asdigTableLoading?.(find('[data-ssl-content]'), "Updating certificate history") || (() => {});
        try {
        if (busy) return;
        const sequence = ++historySequence;
        const content = find('[data-ssl-content]');content.setAttribute('aria-busy', 'true');
        const loading = find('[data-ssl-history-loading]');if (loading) loading.hidden = false;
        try {
            const response = await request(url, {headers: {Accept: 'text/html'}});
            const documentPage = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = documentPage.querySelector('[data-ssl-content]');
            if (!next) throw Error('Certificate history could not be loaded.');
            if (sequence !== historySequence || !root.isConnected) return;
            content.replaceWith(next);bindContent();
            if (push) history.pushState({}, '', url);
        } catch (error) {if (sequence === historySequence && root.isConnected) showNotice('Could not load certificate history', error.message);}
        finally {if (sequence === historySequence) {find('[data-ssl-content]')?.removeAttribute('aria-busy');const loading = find('[data-ssl-history-loading]');if (loading) loading.hidden = true;}}
    
        } finally { finishFilteredTable(); }
    }
    root.addEventListener('submit', event => {
        if (!event.target.matches('[data-ssl-history-filter]')) return;
        event.preventDefault();const url = new URL(event.target.action, location.href);url.search = new URLSearchParams(new FormData(event.target)).toString();loadHistory(url.href);
    });
    root.addEventListener('change', event => {if (event.target.closest('[data-ssl-history-filter]')) event.target.form.requestSubmit();});
    root.addEventListener('click', event => {
        const link = event.target.closest('[data-ssl-history-link]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();event.stopPropagation();loadHistory(link.href);
    });
    window.addEventListener('popstate', () => {if (root.isConnected && new URL(location.href).searchParams.get('tab') === 'history') loadHistory(location.href, false);}, {signal: lifetime});

    async function refresh({automatic = false} = {}) {
        if (refreshing || (automatic && (busy || document.hidden || root.dataset.tab !== 'installed'
            || review.open || find('[data-ssl-result]')?.open || find('[data-ssl-filter]')?.value
            || find('[data-ssl-status-filter]')?.value || find('[data-ssl-delete-preview] input:checked')))) return;
        refreshing = true;
        const finishFilteredTable = window.asdigTableLoading?.(find('[data-ssl-content]'), "Updating certificates") || (() => {});
        try {
        const response = await request(location.href, {headers: {Accept: 'text/html'}});
        const documentPage = new DOMParser().parseFromString(await response.text(), 'text/html');
        const section = documentPage.querySelector('[data-ssl-content]');
        if (!section || !root.isConnected) throw Error('Certificate content could not be refreshed.');
        find('[data-ssl-content]').replaceWith(section);
        bindContent();
    
        } finally { finishFilteredTable(); refreshing = false; }
    }

    function refreshInstalledInventory() {
        if (root.dataset.tab !== 'installed' || document.hidden) return;
        refresh({automatic: true}).catch(error => {
            if (root.isConnected && !lifetime?.aborted) showNotice('Certificate snapshot refresh failed', error.message);
        });
    }
    const refreshTimer = setInterval(refreshInstalledInventory, 60_000);
    lifetime?.addEventListener('abort', () => clearInterval(refreshTimer), {once: true});
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshInstalledInventory(); }, {signal: lifetime});

    async function run(form, url) {
        progress.hidden = false;
        progressStatus.textContent = 'Waiting for the worker…';
        find('#web-site-progress-title').textContent = 'Certificate operation';
        dialog.showModal();
        try {
            const queued = await (await request(url, {method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}})).json();
            const deadline = Date.now() + 15 * 60 * 1000;
            while (root.isConnected && !lifetime?.aborted && Date.now() < deadline) {
                const operation = await (await request(queued.progress_url, {headers: {Accept: 'application/json'}})).json();
                progressStatus.textContent = operation.message ?? 'Processing certificate…';
                if (['succeeded', 'completed'].includes(operation.status)) return operation;
                if (['failed', 'cancelled'].includes(operation.status)) throw Error(operation.message || 'Certificate operation stopped.');
                await new Promise(resolve => setTimeout(resolve, 1800));
            }
            throw Error('Stopped waiting for the worker. Check Operation Review before retrying.');
        } finally {
            progress.hidden = true;
            if (dialog.open) dialog.close();
        }
    }

    root.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-ssl-action]')) return;
        event.preventDefault();
        if (busy) return;
        busy = true;
        notice.hidden = true;
        const installing = form.matches('[data-ssl-preview]');
        const deleting = form.matches('[data-ssl-delete-preview]');
        const showResultDialog = installing || deleting || form.hasAttribute('data-review')
            || form.matches('[data-ssl-website-form]');
        try {
            if (deleting && !new FormData(form).getAll('lineages[]').length) {
                showNotice('Select at least one certificate');
                return;
            }
            const website = form.matches('[data-ssl-website-form]') ? find('[data-ssl-website]') : null;
            const url = website ? website.value : form.getAttribute('action');
            if (!url || website?.selectedOptions[0].disabled) return;
            const message = website ? 'Apply AutoSSL to ' + website.selectedOptions[0].textContent.trim() + '?' : form.dataset.review;
            if (message && !await confirm(message)) return;
            let operation = await run(form, url);
            if (installing || deleting) {
                const result = operation.result;
                const details = deleting
                    ? result.certificates.map(item => item.hostname + ' · ' + item.name + '\n' + item.fingerprint).join('\n\n')
                    : Object.entries(result.certificate).map(([label, value]) => label + ' · ' + value).join('\n');
                const prompt = deleting
                    ? details + '\n\nDelete these certificates and their Certbot renewal entries?'
                    : result.hostname + ' · ' + result.label + '\n\n' + details
                        + (result.self_signed ? '\n\nSelf-signed certificate. Clients need to trust it explicitly.' : '');
                if (!await confirm(prompt, deleting ? 'Review certificate deletion' : 'Review certificate installation',
                    deleting ? 'Delete selected certificates' : 'Install certificate')) return;
                const apply = find('[data-ssl-install-form]').content.firstElementChild.cloneNode(true);
                if (deleting) apply.elements.namedItem('action').value = 'ssl_delete';
                apply.elements.review.value = operation.id;
                operation = await run(apply, apply.getAttribute('action'));
            }
            const hostname = operation.result?.hostname;
            const title = deleting ? 'Certificate deletion results'
                : installing ? 'Certificate installed' + (hostname ? ' for ' + hostname : '')
                    : 'Certificate operation finished';
            let messageText = [operation.message, ...(operation.result?.results ?? [])].filter(Boolean).join('\n');
            try {
                await refresh();
            } catch (error) {
                messageText += ' Refresh the page to see the latest details.';
            }
            if (!root.isConnected) return;
            if (showResultDialog) showResult(title, messageText);
            else showNotice(title, messageText);
        } catch (error) {
            if (root.isConnected && !lifetime?.aborted) {
                if (showResultDialog) showResult('Certificate operation stopped', error.message);
                else showNotice('Certificate operation stopped', error.message, true);
            }
        } finally {
            busy = false;
        }
    });

    bindContent();
})();

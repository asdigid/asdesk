(() => {
    'use strict';

    const panel = document.querySelector('[data-domain-redirects]');
    if (!panel) return;

    const find = name => panel.querySelector('[data-redirect-' + name + ']');
    const website = find('website');
    const rows = find('rules');
    const fields = find('fields');
    const acknowledge = find('ack');
    const save = fields.querySelector('[type=submit]');
    let sitesLoaded = false;
    let site = null;
    let busy = false;
    let dirty = false;

    function updateControls() {
        website.disabled = busy || dirty || website.options.length === 0;
        fields.disabled = busy || !site;
        find('add').disabled = rows.childElementCount >= 8;
        find('reset').disabled = !dirty;
        save.disabled = !dirty;
    }

    function showStatus(message, retry = false) {
        find('status').textContent = message;
        find('retry').hidden = !retry;
    }

    function addRow(rule = {source: '', target: '', code: 301}) {
        const row = find('rule').content.firstElementChild.cloneNode(true);
        for (const name of ['source', 'target', 'code']) {
            row.querySelector('[name=' + name + ']').value = rule[name];
        }
        rows.append(row);
        return row;
    }

    function resetDraft() {
        rows.replaceChildren();
        for (const rule of site?.redirect_rules ?? []) addRow(rule);
        dirty = false;
        acknowledge.checked = false;
        updateControls();
    }

    async function loadSite(successMessage) {
        if (busy || !website.value) return;
        const filename = website.value;
        busy = true;
        site = null;
        resetDraft();
        showStatus('Loading current redirects…');
        try {
            const result = await window.asdigLiveInventory(panel, 'website', filename);
            if (result.site?.name !== filename || !result.site.redirect_revision) {
                throw Error('The worker did not return editable redirect rules.');
            }
            site = result.site;
            resetDraft();
            showStatus(successMessage || 'Redirects loaded. Add, edit or remove rules, then save.');
        } catch (error) {
            if (error.name === 'AbortError') return;
            if ([
                'Website configuration was customized; automatic changes are refused.',
                'Website configuration differs from the managed template.',
            ].includes(error.message)) {
                showStatus('Redirect editing is unavailable for this website because its Nginx configuration differs from the ASDesk template. Review the configuration on the server or select another website.');
                return;
            }
            showStatus(error.message, true);
        } finally {
            busy = false;
            updateControls();
        }
    }

    async function json(url, options = {}) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            signal: AbortSignal.timeout(20000),
            ...options,
            headers: {Accept: 'application/json', ...options.headers},
        });
        if (response.redirected) throw Error('Your session has changed. Reload this page.');
        const body = await response.json();
        if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'The request failed.');
        return body;
    }

    async function loadWebsites() {
        if (busy || sitesLoaded || panel.hidden) return;
        busy = true;
        updateControls();
        showStatus('Loading managed websites…');
        try {
            await window.asdigLiveInventory(panel, 'web');
            const {inventory} = await json(panel.dataset.status);
            if (!inventory) throw Error('The worker did not return the website inventory.');
            const candidates = (inventory.sites ?? []).filter(item => item.status === 'inspected'
                && ['account', 'domain'].includes(item.kind)
                && item.server_names?.length === 1
                && (item.redirect_revision || (!inventory.host_picker_ready && item.sha256)));
            const counts = new Map();
            for (const item of candidates) {
                const hostname = item.server_names[0];
                counts.set(hostname, (counts.get(hostname) ?? 0) + 1);
            }
            for (const item of candidates.sort((a, b) => a.server_names[0].localeCompare(b.server_names[0]))) {
                if (counts.get(item.server_names[0]) === 1) {
                    website.add(new Option(item.server_names[0], item.name));
                }
            }
            sitesLoaded = true;
            if (!website.options.length) showStatus('No editable websites available.');
        } catch (error) {
            if (error.name !== 'AbortError') showStatus(error.message, true);
        } finally {
            busy = false;
            updateControls();
        }
        if (website.value) void loadSite();
    }

    website.addEventListener('change', () => void loadSite());
    find('retry').addEventListener('click', () => sitesLoaded ? void loadSite() : void loadWebsites());
    find('reset').addEventListener('click', resetDraft);
    find('add').addEventListener('click', () => {
        dirty = true;
        addRow().querySelector('input').focus();
        updateControls();
    });
    rows.addEventListener('input', () => {
        dirty = true;
        updateControls();
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-redirect-remove]');
        if (!remove) return;
        remove.parentElement.remove();
        dirty = true;
        updateControls();
    });

    panel.querySelector('form').addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !site || !dirty || !acknowledge.checked) return;
        if (typeof window.asdigCreationProgress !== 'function') {
            showStatus('Reload this page to load progress controls.');
            return;
        }

        const rules = Array.from(rows.children, row => ({
            source: row.querySelector('[name=source]').value,
            target: row.querySelector('[name=target]').value,
            code: Number(row.querySelector('[name=code]').value),
        }));

        busy = true;
        updateControls();
        showStatus('Submitting redirects…');
        try {
            const {operation_id: id} = await json(panel.dataset.store, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.csrf},
                body: JSON.stringify({
                    action: 'web_redirect_apply', site: site.name, revision: site.redirect_revision, rules, acknowledge: true,
                }),
            });
            if (!Number.isSafeInteger(id) || id < 1) throw Error('Unexpected response. Check recent operations before retrying.');
            window.asdigCreationProgress('/admin/server-operations/' + id, {
                onClose(result) {
                    if (!result || result.busy) return;
                    busy = false;
                    if (result?.completed && !result.failed && !result.attention) {
                        void loadSite('Redirects saved successfully.');
                        return;
                    }
                    acknowledge.checked = false;
                    showStatus(result.message || 'The redirect update stopped. Reload the rules before retrying.', true);
                    updateControls();
                },
            });
        } catch (error) {
            busy = false;
            showStatus(error.name === 'TimeoutError' ? 'Submission timed out. Check recent operations before retrying.' : error.message);
            updateControls();
        }
    });

    new MutationObserver(() => void loadWebsites()).observe(panel, {attributes: true, attributeFilter: ['hidden']});
    void loadWebsites();
})();

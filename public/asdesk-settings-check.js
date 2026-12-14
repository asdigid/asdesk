(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    onWorkspace(document, 'asdig-workspace-leave', event => { if (submitting) event.preventDefault(); });
    const selector = '[data-asdig-settings]';
    let operation = null;
    let operationButton = null;
    let submitting = false;

    function message(root, text) {
        const note = root.querySelector('[data-asdig-check-message]');
        note.textContent = text;
        note.hidden = !text;
    }

    async function request(url, options) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url, {...options, credentials: 'same-origin', cache: 'no-store', signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected) throw Error('Your session has changed. Reload the page.');
            return await options.parse(response);
        } finally {
            clearTimeout(timeout);
        }
    }

    function trackDatabaseSetup(root) {
        const setup = root?.querySelector('[data-database-setup-url]');
        if (!setup) return;
        const fieldset = setup.closest('[data-database-engine-setup]');
        const status = setup.querySelector('[data-database-setup-message]');
        const indicator = setup.querySelector('[data-database-setup-indicator]');
        const tools = setup.querySelector('[data-database-setup-tools]');
        const canPoll = () => setup.isConnected && !workspaceSignal?.aborted;

        function updateStatus(text) {
            if (status.textContent !== text) status.textContent = text;
        }

        async function poll() {
            if (!canPoll()) return;
            let delay = 2000;
            try {
                const result = await request(setup.dataset.databaseSetupUrl, {
                    headers: {Accept: 'application/json'},
                    async parse(response) {
                        if ([401, 403, 404].includes(response.status)) return null;
                        if (!response.ok) throw Error('Database setup status is temporarily unavailable.');
                        const data = await response.json();
                        if (data.action !== 'database_engine_install' || typeof data.busy !== 'boolean' ||
                            typeof data.message !== 'string' || !Array.isArray(data.enabled_engines)) {
                            throw Error('Unexpected database setup status.');
                        }
                        return data;
                    },
                });
                if (!canPoll()) return;
                if (result === null) {
                    updateStatus('Live status is unavailable. Sign in again or reopen General Settings to check setup.');
                    indicator.hidden = true;
                    return;
                }
                updateStatus(result.message);
                if (!result.busy) {
                    indicator.hidden = true;
                    fieldset.querySelector('[name="database_engines_present"]').disabled = false;
                    for (const engine of fieldset.querySelectorAll('[name="database_engines[]"]')) {
                        engine.checked = result.enabled_engines.includes(engine.value);
                        engine.disabled = false;
                    }
                    tools.hidden = !result.enabled_engines.some(engine => engine !== 'mysql');
                    return;
                }
            } catch (error) {
                if (!canPoll()) return;
                if (error.message === 'Your session has changed. Reload the page.') {
                    updateStatus('Sign in again to check database setup.');
                    indicator.hidden = true;
                    return;
                }
                updateStatus('Live status is temporarily unavailable. Reconnecting…');
                delay = 5000;
            }
            setTimeout(poll, delay);
        }

        poll();
    }

    trackDatabaseSetup(document.querySelector(selector));

    onWorkspace(document, 'asdig-server-settings-refresh', event => {
        const result = event.detail;
        if (result?.id !== operation || result.busy || (result.completed && !result.failed && !result.attention)) return;
        operation = null;
        const root = document.querySelector(selector);
        if (!root) return;
        if (operationButton) operationButton.disabled = false;
        operationButton = null;
        message(root, result.message || 'Server check stopped. Review the result.');
    });

    onWorkspace(document, 'submit', async event => {
        const form = event.target;
        if (!form.matches('[data-asdig-check]')) return;
        event.preventDefault();
        if (submitting || operation !== null) return;
        const root = form.closest(selector);
        const button = form.querySelector('button');
        if (typeof window.asdigCreationProgress !== 'function') {
            message(root, 'Progress controls are unavailable. Reload the page.');
            return;
        }
        submitting = true;
        button.disabled = true;
        message(root, '');
        try {
            const id = await request(form.getAttribute('action'), {
                method: 'POST', headers: {Accept: 'application/json'}, body: new FormData(form),
                async parse(response) {
                    const result = await response.json();
                    if (response.status !== 202 || !Number.isSafeInteger(result.operation_id) || result.operation_id < 1) {
                        throw Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Server check could not be queued.');
                    }
                    return result.operation_id;
                },
            });
            operation = id;
            operationButton = button;
            window.asdigCreationProgress('/admin/server-operations/' + id, {
                async onSuccess() {
                    if (workspaceSignal?.aborted) return;
                    try {
                        const next = await request(location.href, {
                            headers: {Accept: 'text/html'},
                            async parse(response) {
                                if (!response.ok) throw Error('Settings could not be loaded.');
                                const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                                const content = doc.querySelector(selector);
                                if (!content) throw Error('Unexpected settings response.');
                                return content;
                            },
                        });
                        if (root.isConnected) {
                            root.replaceWith(next);
                            trackDatabaseSetup(next);
                            const saved = form.elements.namedItem('action')?.value === 'dns_nameserver_setup';
                            const wizard = next.matches('[data-asdesk-wizard-nameservers]');
                            message(next, saved && wizard ? 'Nameserver defaults saved. You can continue setup.' :
                                saved ? 'Nameserver defaults saved. Use Check Nameservers to verify public DNS.' :
                                'Server check completed. Settings refreshed.');
                        }
                    } catch {
                        const text = 'Server check completed, but settings could not be refreshed. Reload this tab.';
                        if (root.isConnected) message(root, text);
                        throw Error(text);
                    } finally {
                        operation = null;
                        operationButton = null;
                        button.disabled = false;
                    }
                },
                onClose(result) {
                    if (result?.completed && !root.isConnected) {
                        const current = document.querySelector(selector);
                        (current?.querySelector('summary') || current?.querySelector('[data-asdig-check] button'))?.focus();
                    }
                },
            });
        } catch (error) {
            operation = null;
            operationButton = null;
            message(root, error.name === 'AbortError' ? 'The request timed out. Check recent server operations before retrying.' : error.message);
        } finally {
            submitting = false;
            if (operation === null) button.disabled = false;
        }
    });
})();

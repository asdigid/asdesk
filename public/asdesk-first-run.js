(() => {
    'use strict';

    const dialog = document.getElementById('asdesk-first-run-dialog');
    if (!dialog || dialog.dataset.initialized) return;
    dialog.dataset.initialized = 'true';
    if (typeof dialog.showModal === 'function') {
        dialog.removeAttribute('open');
        dialog.showModal();
    }

    const wizardPath = location.pathname;
    const navigation = '[data-first-run-navigation]';
    const nameserverSection = '[data-asdesk-wizard-nameservers]';
    const hostnameSection = '[data-first-run-hostname]';
    const content = '[data-first-run-content]';
    let busy = false;

    function showMessage(target, text) {
        target.textContent = text;
        target.hidden = !text;
    }

    function fetchPanel(url, options = {}) {
        return fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            signal: AbortSignal.timeout(15000),
            ...options,
        });
    }

    async function fragment(response, selector) {
        if (!response.ok) throw new Error('Could not refresh setup. Try again.');
        const documentFragment = new DOMParser().parseFromString(await response.text(), 'text/html');
        const section = documentFragment.querySelector(selector);
        if (!section) throw new Error('Setup changed or your session expired. Reload this page.');
        return section;
    }

    const statusUrl = new URL(location.href);
    statusUrl.searchParams.set('provisioning_status', '1');
    let checkingProvisioning = false;
    const provisioningTimer = setInterval(async () => {
        if (!dialog.isConnected) {
            clearInterval(provisioningTimer);
            return;
        }
        const current = dialog.querySelector(content);
        const help = current?.querySelector('#account-provisioning-help');
        if (busy || checkingProvisioning || document.hidden || !help) return;

        checkingProvisioning = true;
        try {
            const response = await fetchPanel(statusUrl, {headers: {Accept: 'application/json'}});
            if (!response.ok || response.redirected) return;
            const details = await response.json();
            if (!details.available && details.state === help.dataset.setupState) return;
            const updated = await fragment(await fetchPanel(location.href), content);
            const updatedHelp = updated.querySelector('#account-provisioning-help');
            if (!busy && current.isConnected && (!updatedHelp || updatedHelp.dataset.setupState !== help.dataset.setupState)
                && current.querySelector('[aria-current="step"]')?.textContent.trim()
                    === updated.querySelector('[aria-current="step"]')?.textContent.trim()) {
                const focused = current.contains(document.activeElement);
                current.replaceWith(updated);
                if (focused) updated.querySelector('[value="create"], [value="next"]')?.focus();
                if (!updatedHelp) showMessage(dialog.querySelector('[data-first-run-message]'), 'Account provisioning is available.');
            }
        } catch {
            // A temporary failure leaves existing controls in place until the next check.
        } finally {
            checkingProvisioning = false;
        }
    }, 5000);

    async function move(form, data) {
        const response = await fetchPanel(form.getAttribute('action'), {method: 'POST', body: data});
        const url = new URL(response.url);
        if (response.redirected && url.origin === location.origin && url.pathname !== wizardPath) {
            location.assign(url.href);
            return;
        }

        dialog.querySelector(content).replaceWith(await fragment(response, content));
        const heading = dialog.querySelector('[aria-current="step"]');
        if (heading) {
            heading.tabIndex = -1;
            heading.focus();
        }
    }

    async function saveSetting(form, data, selector, label) {
        const section = form.closest(selector);
        const status = section.querySelector('[data-asdig-check-message]');
        showMessage(status, 'Saving ' + label + '…');
        try {
            const response = await fetchPanel(form.getAttribute('action'), {
                method: 'POST',
                headers: {Accept: 'application/json'},
                body: data,
            });
            if (response.redirected) throw new Error('Your session changed. Reload this page.');
            const queued = await response.json();
            if (response.status !== 202) {
                throw new Error(Object.values(queued.errors || {}).flat().join(' ') || queued.message || 'Could not save ' + label + '.');
            }
            const progress = new URL(queued.progress_url, location.href);
            if (progress.origin !== location.origin || !/^\/admin\/setup-progress\/server-operation\/[1-9]\d*$/.test(progress.pathname)) {
                throw new Error('The save was queued. Check the result in Server Operations.');
            }

            const deadline = Date.now() + 60000;
            while (Date.now() < deadline) {
                const check = await fetchPanel(progress, {headers: {Accept: 'application/json'}});
                if (!check.ok || check.redirected) {
                    throw new Error('The save was queued. Check the result in Server Operations.');
                }
                const result = await check.json();
                if (!result.busy) {
                    if (!result.completed || result.failed || result.attention) {
                        throw new Error(result.message || 'Could not save ' + label + '.');
                    }
                    const updated = await fragment(await fetchPanel(location.href), selector);
                    section.replaceWith(updated);
                    showMessage(updated.querySelector('[data-asdig-check-message]'), result.message || 'Saved. You can continue setup.');
                    dialog.querySelector('[value="next"]')?.focus();
                    return;
                }
                await new Promise(resolve => setTimeout(resolve, 1000));
            }
            throw new Error('The save is still queued. Check its progress in Server Operations.');
        } catch (error) {
            showMessage(status, error.name === 'TimeoutError' ? 'The request timed out. Check Server Operations before retrying.' : error.message);
        }
    }

    dialog.addEventListener('submit', async event => {
        const form = event.target;
        const savingNameservers = form.matches('[data-first-run-save-nameservers]');
        const savingHostname = form.matches('[data-first-run-save-hostname]');
        if (!savingNameservers && !savingHostname && !form.matches(navigation)) return;
        event.preventDefault();
        if (busy) return;

        const data = new FormData(form, event.submitter);
        const buttons = [...dialog.querySelectorAll('button[type="submit"]:not(:disabled)')];
        const message = dialog.querySelector('[data-first-run-message]');
        showMessage(message, '');
        busy = true;
        buttons.forEach(button => { button.disabled = true; });
        dialog.setAttribute('aria-busy', 'true');
        try {
            if (savingNameservers) await saveSetting(form, data, nameserverSection, 'nameserver defaults');
            else if (savingHostname) await saveSetting(form, data, hostnameSection, 'hostname');
            else await move(form, data);
        } catch (error) {
            showMessage(message, error.name === 'TimeoutError' ? 'The request timed out. Reload setup to check the current step.' : error.message);
        } finally {
            busy = false;
            buttons.forEach(button => { button.disabled = false; });
            dialog.removeAttribute('aria-busy');
            if ((savingNameservers || savingHostname) && !form.isConnected) dialog.querySelector('[value="next"]')?.focus();
        }
    });

    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        if (!busy) location.assign(dialog.dataset.dashboardUrl);
    });
})();

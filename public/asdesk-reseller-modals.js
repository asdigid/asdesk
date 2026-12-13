(() => {
    'use strict';

    let dialog;
    let loading;
    let saving = false;
    const modalLink = '[data-reseller-modal], [data-reseller-modal-pagination] a';

    function settingsTab(root, name) {
        if (!['privileges', 'defaults'].includes(name)) return;
        root.dataset.settingsActive = name;
        for (const section of root.querySelectorAll('[data-reseller-settings-panel]')) {
            section.hidden = section.dataset.resellerSettingsPanel !== name;
        }
        for (const button of root.querySelectorAll('[data-reseller-settings-tab]')) {
            button.setAttribute('aria-pressed', String(button.dataset.resellerSettingsTab === name));
        }
    }

    function initializeSettings(root) {
        if (!root.matches('[data-reseller-settings]') || root.dataset.settingsInitialized) return;
        root.dataset.settingsInitialized = 'true';
        settingsTab(root, root.dataset.settingsStart || 'privileges');
        root.addEventListener('invalid', event => {
            const section = event.target.closest('[data-reseller-settings-panel]');
            if (section) settingsTab(root, section.dataset.resellerSettingsPanel);
        }, true);
    }

    function createDialog(trigger) {
        const panel = document.createElement('dialog');
        panel.className = 'asdig-modal asdig-reseller-dialog rounded-xl bg-white';
        panel.style.setProperty('--asdig-dialog-max-width', '960px');
        panel.setAttribute('aria-labelledby', 'asdig-reseller-modal-title');
        panel.innerHTML = '<header class="sticky top-0 z-10 flex items-center justify-between gap-4 border-b bg-white p-5"><h2 id="asdig-reseller-modal-title" class="text-lg font-semibold">Details</h2><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Close</button></header><div class="p-5"><p data-reseller-modal-status role="status"></p><p data-reseller-modal-error role="alert" class="text-sm text-red-700" hidden></p><div data-reseller-modal-body></div></div><footer data-reseller-footer hidden></footer>';
        panel.querySelector('button').addEventListener('click', () => { if (!saving) panel.close(); });
        panel.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
        panel.addEventListener('close', () => {
            loading?.abort();
            panel.remove();
            if (dialog === panel) dialog = undefined;
            if (trigger.isConnected) trigger.focus();
        }, {once: true});
        document.body.append(panel);
        dialog = panel;
        panel.showModal();
        return panel;
    }

    function error(panel, message) {
        const output = panel.querySelector('[data-reseller-modal-error]');
        output.textContent = message;
        output.hidden = !message;
    }

    async function load(link) {
        const url = new URL(link.href);
        if (url.origin !== location.origin) return;
        const panel = dialog?.open ? dialog : createDialog(link);
        const status = panel.querySelector('[data-reseller-modal-status]');
        loading?.abort();
        const request = new AbortController();
        loading = request;
        status.textContent = 'Loading details…';
        error(panel, '');
        try {
            const response = await fetch(url, {
                headers: {Accept: 'text/html'}, cache: 'no-store',
                signal: AbortSignal.any([request.signal, AbortSignal.timeout(15000)]),
            });
            if (!response.ok || response.redirected) throw Error('Could not load the details. Check your session and try again.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const overview = page.querySelector('template[data-reseller-overview-template]');
            const fragment = overview ? overview.content.firstElementChild.cloneNode(true)
                : page.querySelector('[data-reseller-modal-content]');
            if (!fragment) throw Error('The details could not be displayed.');
            if (request !== loading || !panel.open) return;
            fragment.querySelectorAll('script, style, link').forEach(node => node.remove());
            initializeSettings(fragment);
            const title = fragment.querySelector('h1, h2');
            panel.querySelector('header h2').textContent = overview ? 'Reseller details' : (fragment.matches('[data-reseller-settings]') ? 'Reseller details' : (title?.textContent.trim() || 'Reseller details'));
            if (!overview && title) title.hidden = true;
            const footer = panel.querySelector('[data-reseller-footer]');
            footer.replaceChildren();
            const resellerPath = url.pathname.match(/^\/admin\/resellers\/[1-9][0-9]*(?=\/|$)/)?.[0];
            if (resellerPath) {
                const full = document.createElement('a');
                full.href = new URL(resellerPath, location.origin).href;
                full.textContent = 'Open full reseller details →';
                full.dataset.resellerFullDetail = '';
                footer.append(full);
            }
            footer.hidden = !resellerPath;
            const actions = fragment.querySelector('[data-reseller-overview-actions]');
            if (actions) footer.prepend(actions);
            panel.querySelector('[data-reseller-modal-body]').replaceChildren(fragment);
            panel.scrollTop = 0;
        } catch (failure) {
            if (!request.signal.aborted && panel.open) error(panel, failure.message);
        } finally {
            if (request === loading) {
                loading = undefined;
                status.textContent = '';
            }
        }
    }

    document.addEventListener('click', event => {
        const full = event.target.closest?.('[data-reseller-full-detail]');
        if (!full || !dialog?.contains(full)) return;
        if (saving) event.preventDefault();
        else dialog.close();
        event.stopPropagation();
    }, {capture: true});

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const tab = event.target.closest?.('[data-reseller-settings-tab]');
        if (tab) {
            event.preventDefault();
            settingsTab(tab.closest('[data-reseller-settings]'), tab.dataset.resellerSettingsTab);
            return;
        }
        const link = event.target.closest?.(modalLink);
        const fromModal = link?.closest('.asdig-reseller-dialog');
        if (link && (fromModal || link.closest('#main-content') && link.hasAttribute('data-reseller-modal'))) {
            if (!window.HTMLDialogElement?.prototype.showModal || new URL(link.href).origin !== location.origin) return;
            event.preventDefault();
            if (!saving) void load(link);
            return;
        }
        const row = event.target.closest?.('[data-reseller-modal-row]');
        if (row && !event.target.closest('a, button, input, label, select')) row.querySelector('[data-reseller-modal]')?.click();
    });

    document.querySelectorAll('[data-reseller-settings]').forEach(initializeSettings);

    document.addEventListener('submit', async event => {
        const form = event.target;
        const panel = form.closest?.('dialog');
        if (!panel || panel !== dialog || !form.closest('[data-reseller-modal-content]') || form.method.toLowerCase() !== 'post') return;
        event.preventDefault();
        if (saving || loading || new URL(form.action).origin !== location.origin) return;
        const data = new FormData(form, event.submitter);
        const status = panel.querySelector('[data-reseller-modal-status]');
        const button = event.submitter;
        const close = panel.querySelector('header button');
        saving = true;
        if (button) button.disabled = true;
        close.disabled = true;
        status.textContent = 'Saving…';
        error(panel, '');
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: data, headers: {Accept: 'application/json'},
                signal: AbortSignal.timeout(20000),
            });
            if (response.redirected) throw Error('Your session changed. Check the table before retrying.');
            const result = await response.json();
            if (!response.ok) throw Error(Object.values(result.errors || {}).flat().join(' ') || 'The changes could not be saved.');
            panel.close();
            document.dispatchEvent(new CustomEvent('asdig-reseller-refresh', {detail: result.message || 'Changes saved.'}));
        } catch (failure) {
            error(panel, failure.name === 'TimeoutError' || failure instanceof TypeError
                ? 'The save result is uncertain. Check the table before retrying.' : failure.message);
        } finally {
            saving = false;
            if (button) button.disabled = false;
            close.disabled = false;
            status.textContent = '';
        }
    });
})();

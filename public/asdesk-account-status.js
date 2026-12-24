(() => {
    'use strict';

    let panel = document.getElementById('asdig-account-status');
    const note = document.getElementById('asdig-account-refresh-note');
    if (!panel || !note) return;

    const accountId = panel.dataset.accountId;
    const waiting = new Set(['pending', 'provisioning', 'ssl_pending']);
    let timer = null;
    let request = null;
    let stopped = false;
    let failures = 0;

    function message(text) {
        note.textContent = text;
    }

    function schedule() {
        clearTimeout(timer);
        timer = null;
        if (stopped || document.hidden) return;
        if (!waiting.has(panel.dataset.accountStatus)) {
            stopped = true;
            message('Account status is up to date.');
            return;
        }
        message(failures ? 'Connection interrupted. Retrying automatically…' : 'Account status updates automatically.');
        timer = setTimeout(refresh, Math.min(5000 * (2 ** failures), 60000));
    }

    async function refresh() {
        timer = null;
        if (stopped || document.hidden || request) return;
        const controller = new AbortController();
        request = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(window.location.href, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (stopped) return;
            if (response.redirected || [401, 403, 404, 419].includes(response.status)) {
                stopped = true;
                message('Status updates paused. Reload this page to check your session and account access.');
                return;
            }
            if (!response.ok) throw new Error('Status request failed.');
            const html = await response.text();
            if (stopped) return;
            const next = new DOMParser().parseFromString(html, 'text/html').getElementById('asdig-account-status');
            if (!next || next.dataset.accountId !== accountId) {
                stopped = true;
                message('Status updates paused. Reload this page.');
                return;
            }
            panel.replaceWith(next);
            panel = next;
            failures = 0;
        } catch (error) {
            if (!stopped) failures = Math.min(failures + 1, 4);
        } finally {
            clearTimeout(timeout);
            request = null;
            schedule();
        }
    }

    document.addEventListener('visibilitychange', () => {
        clearTimeout(timer);
        timer = null;
        if (!document.hidden && !request && !stopped) refresh();
    });
    window.addEventListener('pagehide', () => {
        stopped = true;
        clearTimeout(timer);
        if (request) request.abort();
    });
    schedule();
})();

(() => {
    'use strict';

    const root = document.querySelector('[data-web-terminal]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';
    const lifetime = window.asdigWorkspaceSignal?.();
    const authorize = root.dataset.terminalAuthorize;
    const endpoint = '/admin/web-terminal-session/';
    const main = root.querySelector('[data-terminal-content]');
    const status = root.querySelector('[data-terminal-status]');
    const reconnect = root.querySelector('[data-terminal-reconnect]');
    const disconnect = root.querySelector('[data-terminal-disconnect]');
    let frame;
    let poll;
    let attempt;

    function close(message) {
        clearInterval(poll);
        attempt?.abort();
        frame?.remove();
        frame = null;
        status.hidden = false;
        status.textContent = message;
        reconnect.disabled = false;
        disconnect.disabled = true;
    }

    async function open() {
        if (!root.isConnected || lifetime?.aborted) return;
        close('Opening console…');
        const request = new AbortController();
        attempt = request;
        reconnect.disabled = true;
        const signal = () => AbortSignal.any([request.signal, AbortSignal.timeout(10000)]);
        try {
            const response = await fetch(endpoint, {cache: 'no-store', signal: signal()});
            if (request.signal.aborted) return;
            void response.body?.cancel();
            if (response.status === 401 || response.status === 403) {
                close('Sign in to the admin panel and reconnect.');
                return;
            }
            if (!response.ok || response.redirected || response.headers.get('X-ASDIG-Web-Terminal') !== '1') {
                close('The web terminal service is unavailable.');
                return;
            }

            frame = document.createElement('iframe');
            frame.title = 'Interactive server terminal';
            frame.src = endpoint;
            main.append(frame);
            status.hidden = true;
            disconnect.disabled = false;
            reconnect.disabled = false;
            poll = setInterval(async () => {
                try {
                    const access = await fetch(authorize, {cache: 'no-store', signal: signal()});
                    if (!request.signal.aborted && access.status !== 204) close('Admin session ended. Sign in and reconnect.');
                } catch {
                    if (!request.signal.aborted) close('Unable to verify your admin session. Reconnect to continue.');
                }
            }, 15000);
        } catch {
            if (!request.signal.aborted) close('Unable to reach the web terminal. Reconnect to try again.');
        }
    }

    reconnect.addEventListener('click', open);
    disconnect.addEventListener('click', () => close('Disconnected.'));
    lifetime?.addEventListener('abort', () => close('Disconnected.'), {once: true});
    window.addEventListener('pagehide', () => close('Disconnected.'), {signal: lifetime});
    window.addEventListener('pageshow', event => { if (event.persisted) open(); }, {signal: lifetime});
    open();
})();

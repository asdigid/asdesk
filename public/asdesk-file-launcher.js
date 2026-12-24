(() => {
    'use strict';

    const launcher = document.querySelector('[data-file-launcher]');
    if (!launcher) return;
    const find = name => launcher.querySelector('[data-grant-' + name + ']');
    const token = find('token');
    const status = find('status');
    const open = find('open');
    let checking = false;

    async function check() {
        if (checking || document.hidden) return;
        checking = true;
        try {
            const response = await fetch(launcher.dataset.url, {
                method: 'POST',
                cache: 'no-store',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': launcher.dataset.csrf},
                body: JSON.stringify({action: 'grant_status', scope: 'server', server_token: token.value}),
                signal: AbortSignal.timeout(8000),
            });
            if (response.ok) {
                const {expires} = await response.json();
                open.hidden = false;
                status.textContent = 'Approved. Expires at ' + new Date(expires * 1000).toLocaleTimeString() + '.';
            } else {
                open.hidden = true;
                status.textContent = response.status === 422 ? 'Pending root approval or grant expired.' : 'Could not verify approval. Check your session or try again.';
            }
        } catch {
            open.hidden = true;
            status.textContent = 'Could not verify approval. Try again.';
        } finally {
            checking = false;
        }
    }
    find('check').addEventListener('click', check);
    find('reveal').addEventListener('click', event => {
        token.type = token.type === 'password' ? 'text' : 'password';
        event.currentTarget.textContent = token.type === 'password' ? 'Show token' : 'Hide token';
    });
    find('copy').addEventListener('click', async event => {
        const button = event.currentTarget;
        const command = find('command');
        try {
            await navigator.clipboard.writeText(command.value);
            button.textContent = 'Command copied';
        } catch {
            command.focus();
            command.select();
        }
    });
    void check();
    setInterval(check, 5000);
})();

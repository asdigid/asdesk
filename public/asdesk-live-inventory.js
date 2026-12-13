(() => {
    'use strict';
    const pause = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

    window.asdigLiveInventory = async (root, module, site) => {
        const workspaceSignal = window.asdigWorkspaceSignal?.();
        const deadline = Date.now() + 45000;
        const csrf = root.dataset.csrf;
        const assertActive = () => {
            if (!root.isConnected || workspaceSignal?.aborted) throw new DOMException('Workspace closed', 'AbortError');
            if (Date.now() >= deadline) throw Error('The server worker has not finished reading the current data. Try again.');
        };
        async function request(url, options = {}) {
            assertActive();
            const timeout = AbortSignal.timeout(Math.max(1, Math.min(12000, deadline - Date.now())));
            return fetch(url, {
                credentials: 'same-origin', cache: 'no-store', ...options,
                headers: {Accept: 'application/json', ...options.headers},
                signal: workspaceSignal ? AbortSignal.any([workspaceSignal, timeout]) : timeout,
            });
        }
        let id;
        while (id === undefined) {
            const response = await request('/admin/live-inventory', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
                body: JSON.stringify({module, ...(site ? {site} : {})}),
            });
            if (response.status === 409) {
                await pause(2500);
                continue;
            }
            if (!response.ok || response.redirected) throw Error('Current server data could not be requested.');
            id = (await response.json()).operation_id;
            if (!Number.isSafeInteger(id) || id < 1) throw Error('Unexpected inventory response.');
        }
        while (true) {
            const response = await request('/admin/live-inventory/' + id);
            if (!response.ok || response.redirected) throw Error('Current server data could not be loaded.');
            const body = await response.json();
            if (body.status === 'succeeded') return body;
            if (body.status !== 'queued' && body.status !== 'running') throw Error(body.message || 'The server could not read current data.');
            await pause(1500);
        }
    };
    window.asdigRefreshOnOpen = (root, module, reload, onFailure) => {
        window.asdigLiveInventory(root, module).then(() => {
            if (root.isConnected) reload();
        }).catch(error => {
            if (!root.isConnected || error.name === 'AbortError') return;
            const note = document.createElement('p');
            note.className = 'mb-3 text-sm text-amber-800';
            note.setAttribute('role', 'status');
            note.textContent = 'Automatic refresh did not finish. Use the page’s refresh control to retry.';
            root.prepend(note);
            onFailure?.();
        });
    };
})();

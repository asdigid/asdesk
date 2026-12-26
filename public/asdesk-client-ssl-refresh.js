(() => {
    if (window.asdigSslRefreshBound) {
        return;
    }

    window.asdigSslRefreshBound = true;

    let activeRefresh = null;

    async function refreshInventory(root, refreshList = false) {
        const button = root.querySelector('[data-client-ssl-refresh]');
        const status = root.querySelector('[data-client-ssl-refresh-status]');

        if (!button || !status) {
            throw new Error('Certificate refresh is unavailable on this page.');
        }

        button.disabled = true;
        status.textContent = 'Refreshing certificate metadata in the background…';

        try {
            const token = button.dataset.csrf || root.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('input[name="_token"]')?.value;

            if (!token) {
                throw new Error('Your session token is unavailable. Reload the page and try again.');
            }

            let queued = null;
            let rateLimitedAttempts = 0;

            for (let attempt = 0; attempt < 60; attempt++) {
                const response = await fetch(button.dataset.url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
                });
                const payload = await response.json().catch(() => ({}));

                if (response.ok) {
                    queued = payload;
                    break;
                }

                const errorMessage = Object.values(payload.errors || {}).flat().join(' ') || payload.message || 'Certificate refresh failed.';

                if (response.status === 429) {
                    rateLimitedAttempts++;

                    if (rateLimitedAttempts > 5) {
                        throw new Error(errorMessage);
                    }

                    const retryAfter = Number(response.headers.get('Retry-After'));
                    await new Promise(resolve => setTimeout(resolve, (Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter : 60) * 1000));
                    continue;
                }

                if (response.status === 422 && /another server operation is pending/i.test(errorMessage)) {
                    await new Promise(resolve => setTimeout(resolve, 5000));
                    continue;
                }

                throw new Error(errorMessage);
            }

            if (!queued?.progress_url) {
                throw new Error('Certificate refresh is still waiting for another server operation.');
            }

            for (let attempt = 0; attempt < 300; attempt++) {
                await new Promise(resolve => setTimeout(resolve, 2000));
                const response = await fetch(queued.progress_url, { headers: { Accept: 'application/json' } });

                if (!response.ok) {
                    throw new Error('Could not read certificate refresh progress.');
                }

                const result = await response.json();
                status.textContent = result.message || 'Refreshing certificate metadata…';

                if (result.failed) {
                    throw new Error(result.message || 'Certificate refresh failed.');
                }

                if (result.done) {
                    if (refreshList) {
                        document.querySelector('[data-client-domains][data-workspace="ssl"] [data-client-domain-filter]')?.requestSubmit();
                    }

                    return true;
                }
            }

            throw new Error('Certificate refresh is taking longer than expected. It will continue in the background.');
        } catch (error) {
            status.textContent = error.message;
            throw error;
        } finally {
            button.disabled = false;
        }
    }

    function startRefresh(root, refreshList = false) {
        if (activeRefresh) {
            return activeRefresh;
        }

        const request = refreshInventory(root, refreshList);
        activeRefresh = request;
        request.then(() => {
            if (activeRefresh === request) {
                activeRefresh = null;
            }
        }, () => {
            if (activeRefresh === request) {
                activeRefresh = null;
            }
        });

        return request;
    }

    window.asdigClientSslInventoryRefresh = () => {
        const root = document.querySelector('[data-client-domains][data-workspace="ssl"]');

        if (!root) {
            return Promise.resolve(false);
        }

        return startRefresh(root);
    };

    document.addEventListener('click', event => {
        const button = event.target.closest('[data-client-ssl-refresh]');

        if (!button || button.disabled) {
            return;
        }

        const root = button.closest('[data-client-domains]');

        if (root) {
            void startRefresh(root, true).catch(() => {});
        }
    });
})();

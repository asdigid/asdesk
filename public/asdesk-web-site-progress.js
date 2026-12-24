(() => {
    const root = document.querySelector('#web-workspace, [data-web-log-workspace]');
    if (!root) return;
    const get = id => root.querySelector('#' + id);
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const siteProgress = get('web-site-progress');
    const siteStatus = get('web-site-progress-status');
    const siteIndicator = get('web-site-progress-indicator');
    const siteResult = get('web-site-progress-result');
    if (!siteProgress || siteProgress.dataset.initialized) return;
    siteProgress.dataset.initialized = 'true';
    let sitePolling;
    let siteSubmission;
    let siteRefresh;
    const workspaceResult = root.querySelector('[data-monitoring-result]');

    function updateWorkspace(heading, message, fragment) {
        if (!workspaceResult) return;
        workspaceResult.querySelector('[data-monitoring-heading]').textContent = heading;
        workspaceResult.querySelector('[data-web-log-summary]').textContent = message;
        workspaceResult.querySelector('[data-monitoring-snapshot]').replaceChildren(
            ...Array.from(fragment?.childNodes ?? [], node => node.cloneNode(true))
        );
        workspaceResult.hidden = false;
    }

    async function siteRequest(url, options) {
        const response = await fetch(url, {cache: 'no-store', ...options});
        if (response.redirected) throw Error('Your session changed. Reopen this workspace.');
        const data = await response.json();
        if (!response.ok) throw Error(Object.values(data.errors ?? {}).flat()[0] || data.message || 'The website operation could not be loaded.');
        return data;
    }

    root.addEventListener('submit', async event => {
        const form = event.target;
        if (!siteProgress || !form.matches('[data-web-site-operation]')) return;
        event.preventDefault();
        if (siteProgress.open || siteSubmission || (workspaceResult && sitePolling)) return;

        const request = new AbortController();
        sitePolling = request;
        const body = new FormData(form, event.submitter);
        const signal = workspaceSignal ? AbortSignal.any([workspaceSignal, request.signal]) : request.signal;
        const title = event.submitter?.textContent.trim() || 'Check Website';
        get('web-site-progress-title').textContent = title;
        siteStatus.textContent = 'Submitting request…';
        siteIndicator.hidden = false;
        siteResult.replaceChildren();
        siteProgress.showModal();

        try {
            siteSubmission = siteRequest(form.action, {
                method: 'POST', body, headers: {Accept: 'application/json'}, signal: workspaceSignal,
            });
            const {progress_url: progressUrl} = await siteSubmission.finally(() => { siteSubmission = undefined; });

            for (let attempt = 0; attempt < 120 && !signal.aborted; attempt++) {
                const result = await siteRequest(progressUrl, {headers: {Accept: 'application/json'}, signal});
                if (signal.aborted) return;
                siteStatus.textContent = result.message;
                if (!result.busy) {
                    const fragment = result.html ? new DOMParser().parseFromString(result.html, 'text/html').body : null;
                    updateWorkspace(result.heading || title, result.message, fragment);
                    if (fragment) siteResult.replaceChildren(...fragment.childNodes);
                    return;
                }
                await new Promise(resolve => setTimeout(resolve, 1500));
            }
            if (!signal.aborted) {
                const message = 'The operation is still running. Open its status to check again.';
                siteStatus.textContent = message;
                const link = document.createElement('a');
                const statusURL = new URL(progressUrl, location.href);
                statusURL.searchParams.delete('progress');
                link.href = statusURL.href;
                link.textContent = 'Open snapshot status';
                link.className = 'text-blue-700 hover:underline';
                siteResult.replaceChildren(link);
                updateWorkspace(title, message, siteResult);
            }
        } catch (failure) {
            if (!signal.aborted) {
                siteStatus.textContent = failure.message;
                updateWorkspace(title, failure.message);
            }
        } finally {
            if (sitePolling === request) {
                sitePolling = undefined;
                siteIndicator.hidden = true;
            }
        }
    });

    siteProgress?.addEventListener('close', async () => {
        if (workspaceResult) return;
        sitePolling?.abort();
        siteRefresh?.abort();
        const request = new AbortController();
        siteRefresh = request;
        const signal = workspaceSignal ? AbortSignal.any([workspaceSignal, request.signal]) : request.signal;
        await siteSubmission?.catch(() => {});
        if (signal.aborted || !root.isConnected) return;
        root.dispatchEvent(new Event('asdig-web-site-operation-closed'));
        if (!root.querySelector('[data-web-diagnostic-result]')) return;
        try {
            const url = new URL(location.href);
            url.searchParams.set('tab', 'domains');
            const response = await fetch(url, {cache: 'no-store', signal});
            if (!response.ok || response.redirected) throw Error();
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const result = fragment.querySelector('[data-web-diagnostic-result]');
            if (!result) throw Error();
            if (!signal.aborted && root.isConnected) root.querySelector('[data-web-diagnostic-result]').replaceWith(result);
        } catch {
            if (!signal.aborted && root.isConnected) siteStatus.textContent = 'Could not refresh Domain Configuration. Reload the page to try again.';
        }
    });

})();

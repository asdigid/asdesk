(() => {
    'use strict';
    const root = document.querySelector('[data-cpanel-workspace]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';
    const signal = window.asdigWorkspaceSignal?.();
    let uploading = false;
    let pollTimer;
    let request;
    let active = true;

    function jobUrl(value) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.pathname !== '/admin/migration/cpanel'
            || !/^[a-f0-9]{32}$/.test(url.searchParams.get('job') || '')) {
            throw new Error('Unexpected migration response. Refresh the page to check the job.');
        }
        return url.href;
    }

    function stop() {
        active = false;
        clearTimeout(pollTimer);
        request?.abort();
    }
    signal?.addEventListener('abort', stop, {once: true});
    window.addEventListener('pagehide', stop, {once: true, signal});
    document.addEventListener('asdig-workspace-leave', event => {
        if (uploading) event.preventDefault();
    }, {signal});

    const form = root.querySelector('[data-cpanel-upload]');
    form?.addEventListener('submit', event => {
        if (!form.checkValidity() || !window.XMLHttpRequest) return;
        event.preventDefault();
        if (uploading) return;
        const file = form.elements.namedItem('backup').files[0];
        const server = form.elements.namedItem('archive').value.trim();
        const feedback = form.querySelector('[data-cpanel-upload-feedback]');
        const progress = form.querySelector('[data-cpanel-upload-progress]');
        const message = form.querySelector('[data-cpanel-upload-message]');
        feedback.hidden = false;
        if (Boolean(file) === Boolean(server)) {
            message.textContent = 'Choose a backup file or enter a server filename.';
            return;
        }
        if (file && file.size > 64 * 1024 * 1024) {
            message.textContent = 'The file exceeds 64 MiB. Transfer it over SSH and enter its server filename.';
            return;
        }
        uploading = true;
        const submit = form.querySelector('button');
        submit.disabled = true;
        form.setAttribute('aria-busy', 'true');
        progress.value = 0;
        message.textContent = file ? 'Uploading backup…' : 'Queueing inspection…';
        request = new XMLHttpRequest();
        request.open('POST', form.action);
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.upload.onprogress = event => {
            if (event.lengthComputable) {
                progress.value = Math.round(event.loaded / event.total * 100);
                message.textContent = progress.value === 100
                    ? 'Upload received. Securing the archive and queueing inspection…'
                    : 'Uploading backup · ' + progress.value + '%';
            }
        };
        request.onload = () => {
            try {
                if (request.status === 413) throw new Error('The server upload limit was exceeded. Use SSH transfer or adjust server upload limits.');
                if (request.status === 419) throw new Error('Your session expired. Reload the page and try again.');
                const data = JSON.parse(request.responseText);
                if (request.status !== 202) {
                    throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Could not queue inspection.');
                }
                location.assign(jobUrl(data.job_url));
            } catch (error) {
                message.textContent = error instanceof SyntaxError ? 'The server returned an unexpected response. Refresh the page and retry.' : error.message;
            }
        };
        request.onerror = () => {
            message.textContent = 'The connection stopped. Check the migration page before submitting again.';
        };
        request.onloadend = () => {
            uploading = false;
            submit.disabled = false;
            form.removeAttribute('aria-busy');
        };
        request.send(new FormData(form));
    }, {signal});

    const job = root.querySelector('[data-cpanel-job]');
    if (!job) return;
    const statusUrl = new URL(job.dataset.statusUrl, location.href);
    if (statusUrl.origin !== location.origin || !new RegExp('^/admin/migration/cpanel/jobs/[a-f0-9]{32}$').test(statusUrl.pathname)) return;
    async function poll() {
        if (!active || !root.isConnected) return;
        if (!document.hidden) {
            try {
                const response = await fetch(statusUrl.href, {
                    headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store',
                    signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(15000)]) : AbortSignal.timeout(15000),
                });
                if (response.ok) {
                    const data = await response.json();
                    const message = root.querySelector('[data-cpanel-auto-message]');
                    if (message && typeof data.message === 'string') message.textContent = data.message;
                    if (data.automation?.state === 'waiting_for_dns'
                        && root.dataset.cpanelAutoState !== 'waiting_for_dns') {
                        location.reload();
                        return;
                    }
                    if (['complete', 'failed'].includes(data.state)) {
                        location.reload();
                        return;
                    }
                }
            } catch (error) {
                if (error.name === 'AbortError') return;
            }
        }
        if (active) pollTimer = setTimeout(poll, 4000);
    }
    pollTimer = setTimeout(poll, 3000);
})();

(() => {
    'use strict';
    const get = id => document.getElementById(id), root = get('tools-workspace');
    if (!root) return;
    const dialog = get('tools-dialog');
    let inventory = {}, busy = true, submitting = false, reading = false, reviewed = null, timer;
    const node = (tag, text) => {const element = document.createElement(tag); element.textContent = text; return element;};
    const error = message => {get('tools-error').textContent = message; get('tools-error').hidden = !message;};
    function controls() {
        root.dataset.submitting = String(submitting);
        root.dataset.busy = String(busy);
        for (const id of ['tools-refresh', 'tools-review', 'tools-open-plan', 'tools-install']) get(id).disabled = submitting || busy;
        get('tools-cancel').disabled = submitting;
        get('tools-review').hidden = !!inventory.ready;
        get('tools-open-plan').hidden = !inventory.plan || !!inventory.plan.noop;
    }
    function codecs() {
        const search = get('tools-search').value.trim().toLowerCase();
        const lines = (inventory.codecs || '').split('\n').filter(Boolean);
        const matches = lines.filter(line => line.toLowerCase().includes(search));
        get('tools-codecs').textContent = matches.join('\n') || 'No matching codec information. Refresh after installing FFmpeg.';
        get('tools-count').textContent = matches.length + ' of ' + lines.length + ' lines shown. D = decoding; E = encoding. Codec support must meet your application requirements.';
    }
    function showPlan() {
        if (busy || submitting || !inventory.plan) return;
        if (inventory.plan.noop) {get('tools-status').textContent = 'FFmpeg is already installed and verified. No installation needed.'; return;}
        reviewed = JSON.parse(JSON.stringify(inventory.plan));
        get('tools-impact').textContent = reviewed.packages.length + ' packages · ' + (reviewed.download_bytes / 1048576).toFixed(1) + ' MiB download. No package changes have been made yet.';
        const rows = get('tools-packages'); rows.replaceChildren();
        for (const pkg of reviewed.packages) {
            const row = node('tr', '');
            for (const text of [pkg.nevra, pkg.repository]) {const cell = node('td', text); cell.className = 'p-3'; row.append(cell);}
            rows.append(row);
        }
        get('tools-confirmation').value = ''; get('tools-ack').checked = false;
        dialog.showModal(); controls();
    }
    async function request(url, payload) {
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(url, {credentials:'same-origin', cache:'no-store', ...(payload ? {method:'POST', body:JSON.stringify(payload)} : {}), headers:{Accept:'application/json', ...(payload ? {'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.csrf} : {})}, signal:controller.signal});
            if (response.redirected) throw Error('Session changed. Sign in again before retrying.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Media tools request failed.');
            return body;
        } finally {clearTimeout(timeout);}
    }
    async function load() {
        if (reading || root.isConnected === false) return;
        reading = true; clearTimeout(timer);
        try {
            const body = await request(root.dataset.status);
            if (root.isConnected === false) return;
            if (!body.inventory || !Array.isArray(body.operations) || typeof body.busy !== 'boolean') throw Error('Unexpected FFmpeg inventory.');
            inventory = body.inventory; busy = body.busy;
            get('tools-status').textContent = inventory.error || (inventory.ready ? inventory.version + ' · ' + inventory.probe_version : 'FFmpeg is not installed or not verified. Review installation or refresh status.');
            if (inventory.checked_at) get('tools-status').textContent += ' · Checked: ' + inventory.checked_at;
            codecs();
            const history = get('tools-history'); history.replaceChildren();
            for (const operation of body.operations) {
                const row = node('div', ''); row.className = 'flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 text-sm';
                row.append(node('span', '#' + operation.id + ' · ' + operation.status + ' · ' + operation.message + ' · Created: ' + operation.created_at + ' UTC' + (operation.finished_at ? ' · Finished: ' + operation.finished_at + ' UTC' : '')));
                const button = node('button', 'View Progress'); button.type = 'button'; button.className = 'text-blue-700 underline';
                button.addEventListener('click', () => progress(operation.id, operation.action === 'ffmpeg_plan')); row.append(button); history.append(row);
            }
            controls();
        } catch (failure) {if (root.isConnected !== false) {busy = true; controls(); error(failure.name === 'AbortError' ? 'FFmpeg inventory timed out. Try Refresh Status shortly.' : failure.message); get('tools-refresh').disabled = submitting;}}
        finally {reading = false; if (root.isConnected !== false) timer = setTimeout(load, busy ? 3000 : 15000);}
    }
    function progress(id, review) {
        window.asdigCreationProgress('/admin/server-operations/' + id, {onClose:async result => {
            if (root.isConnected === false) return;
            await load();
            if (review && result?.completed && inventory.plan?.plan_id === id) showPlan();
        }});
    }
    async function queue(payload, review = false) {
        if (submitting || (busy && payload.action !== 'ffmpeg_scan')) return;
        if (typeof window.asdigCreationProgress !== 'function') {error('Reload this page to load modal progress.'); return;}
        submitting = true; controls(); error('');
        const finish = () => {};
        try {
            const body = await request(root.dataset.store, payload);
            if (root.isConnected === false) return;
            if (!Number.isSafeInteger(body.operation_id) || body.operation_id < 1) throw Error('Unexpected operation response.');
            busy = true; progress(body.operation_id, review);
        } catch (failure) {if (root.isConnected !== false) error('Check recent operations before submitting again; the request may already be queued. ' + (failure.name === 'AbortError' ? 'Submission timed out.' : failure.message));}
        finally {finish(); submitting = false; if (root.isConnected !== false) {controls(); load();}}
    }
    get('tools-refresh').addEventListener('click', () => queue({action:'ffmpeg_scan'}));
    get('tools-review').addEventListener('click', () => queue({action:'ffmpeg_plan'}, true));
    get('tools-open-plan').addEventListener('click', showPlan);
    get('tools-search').addEventListener('input', codecs);
    get('tools-cancel').addEventListener('click', () => {if (!submitting) dialog.close();});
    dialog.addEventListener('cancel', event => event.preventDefault());
    get('tools-confirm').addEventListener('submit', event => {
        event.preventDefault();
        if (!reviewed || reviewed.noop || !get('tools-ack').checked || get('tools-confirmation').value !== 'INSTALL') return;
        queue({action:'ffmpeg_install', plan_id:reviewed.plan_id, revision:reviewed.revision, confirmation:'INSTALL', acknowledge:true});
    });
    controls(); load();
    window.asdigRefreshOnOpen?.(root, 'php-tools', load);
})();
// ASDIG stacked-progress lifecycle v1.

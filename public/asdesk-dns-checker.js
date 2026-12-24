(() => {
    'use strict';
    const root = document.querySelector('[data-dns-checker]');
    if (!root) return;

    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const find = name => root.querySelector('[data-dns-check-' + name + ']');
    const form = find('form');
    const report = find('report');
    const status = find('status');
    const submit = form.querySelector('button');
    const workerReady = !submit.disabled;
    let pending = false;

    function answerText(answer) {
        if (!answer) return 'Not checked';
        const descriptions = {
            ok: '',
            noerror: 'No record at this name',
            nxdomain: 'Name does not exist',
            not_authoritative: 'Local server did not answer authoritatively',
            lookup_failed: 'Lookup failed',
            truncated: 'Showing the first 32 answers',
        };
        return [...answer.values, descriptions[answer.status], 'Resolver: ' + answer.resolver]
            .filter(Boolean).join('\n');
    }

    function showReport(result) {
        find('heading').textContent = 'DNS records for ' + result.domain;
        const local = result.local_status === 'not_managed' ? 'This name is outside approved local zones. '
            : result.local_status === 'unavailable' ? 'Local zone inventory was unavailable. ' : '';
        find('description').textContent = local + 'Answers are for the exact name. Comparison ignores TTLs. Public resolver caches can differ.';
        const rows = result.records.map(record => {
            const row = document.createElement('tr');
            row.className = 'border-t border-slate-100';
            for (const value of [record.type, answerText(record.local), answerText(record.public),
                record.matches === true ? 'Match' : record.matches === false ? 'Different' : 'Not compared']) {
                const cell = document.createElement('td');
                cell.className = 'whitespace-pre-wrap break-all p-3 align-top';
                cell.textContent = value;
                row.append(cell);
            }
            return row;
        });
        find('rows').replaceChildren(...rows);
        find('view').hidden = false;
        report.showModal();
    }

    async function check(input) {
        if (!workerReady || pending) return;
        if (typeof window.asdigCreationProgress !== 'function') {
            status.textContent = 'Reload DNS Zones to enable operation progress.';
            return;
        }
        pending = true;
        submit.disabled = true;
        status.textContent = 'Submitting DNS check…';
        const data = new FormData(form);
        data.set('record_domain', input.trim().toLowerCase().replace(/\.$/, ''));
        data.set('action', 'dns_records');
        try {
            const timeout = AbortSignal.timeout(15000);
            const response = await fetch(form.action, {
                method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' },
                signal: workspaceSignal ? AbortSignal.any([workspaceSignal, timeout]) : timeout,
            });
            if (response.redirected) throw Error('Your session changed. Sign in again.');
            const body = await response.json();
            if (response.status !== 202 || !Number.isSafeInteger(body.operation_id) || body.operation_id < 1) {
                throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'DNS check could not be queued.');
            }
            status.textContent = 'DNS check queued.';
            window.asdigCreationProgress('/admin/server-operations/' + body.operation_id, {
                onClose(progress) {
                    pending = false;
                    submit.disabled = false;
                    if (!root.isConnected) return;
                    status.textContent = progress?.message || 'The check may still be running. Reopen progress for its result.';
                    if (progress?.completed && progress.result?.records) showReport(progress.result);
                },
            });
        } catch (error) {
            status.textContent = error.name === 'TimeoutError' ? 'Request timed out. Check recent server operations before retrying.' : error.message;
            pending = false;
            submit.disabled = false;
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        check(form.elements.record_domain.value);
    });
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-dns-check-domain]');
        if (root.isConnected && button && !button.disabled) check(button.dataset.dnsCheckDomain);
    }, { signal: workspaceSignal });
    find('view').addEventListener('click', () => report.showModal());
})();

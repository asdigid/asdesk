(() => {
    const page = document.querySelector('[data-firewall-overview]');
    if (!page) return;

    const select = (selector) => page.querySelector(selector);
    const refresh = select('[data-firewall-refresh]');
    const feedback = select('[data-firewall-feedback]');
    const search = select('[data-firewall-search]');
    let access = null;

    function element(tag, value, className) {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = value;
        return node;
    }

    function renderAccess() {
        const term = search.value.trim().toLowerCase();
        for (const group of ['saved', 'trial']) {
            const rows = (access ?? []).filter((rule) => (rule.state === 'Saved') === (group === 'saved')
                && [rule.source, rule.zone, rule.port, rule.protocol, rule.state].join(' ').toLowerCase().includes(term));
            const body = select('[data-firewall-access="' + group + '"]');
            body.replaceChildren();
            for (const rule of rows) {
                const row = element('tr', '', 'border-t border-slate-100');
                for (const value of [rule.source, rule.zone, rule.port + '/' + rule.protocol, rule.state]) {
                    row.append(element('td', value, 'p-2'));
                }
                body.append(row);
            }
            if (rows.length === 0) {
                const row = element('tr', '', 'border-t border-slate-100');
                const cell = element('td', access === null ? 'Inventory unavailable' : 'No matching rules', 'p-2 text-slate-600');
                cell.colSpan = 4;
                row.append(cell);
                body.append(row);
            }
        }
    }

    function renderPorts(ports) {
        for (const protocol of ['tcp', 'udp']) {
            const items = (ports ?? []).filter((item) => item.protocol === protocol);
            const list = select('[data-firewall-ports="' + protocol + '"]');
            list.replaceChildren(...items.map((item) => element('li',
                item.port + ' · ' + item.zone + ' · ' + item.state, 'break-all')));
            if (items.length === 0) {
                list.append(element('li', ports === null ? 'Inventory unavailable' : 'No explicit entries', 'text-slate-600'));
            }
        }
    }

    async function load() {
        if (refresh.disabled) return;
        refresh.disabled = true;
        feedback.textContent = 'Checking firewall status…';
        const controller = new AbortController();
        const workspace = window.asdigWorkspaceSignal?.();
        const signal = workspace && AbortSignal.any
            ? AbortSignal.any([controller.signal, workspace]) : controller.signal;
        const timeout = setTimeout(() => controller.abort(), 24000);
        let failed = false;
        try {
            for (const section of page.querySelectorAll('[data-firewall-section]')) {
                if (signal.aborted) break;
                let data = null;
                try {
                    const response = await fetch(section.dataset.url, {cache: 'no-store', signal, headers: {Accept: 'application/json'}});
                    if (!response.ok || response.redirected) throw new Error('Status unavailable');
                    const payload = await response.json();
                    if (typeof payload.status === 'string' && payload.status !== 'Status unavailable'
                        && Array.isArray(payload.ports) && Array.isArray(payload.access)) data = payload;
                } catch {
                    // Other sections can still return their own status.
                }
                failed ||= data === null;
                const status = data?.status ?? 'Status unavailable';
                if (section.dataset.firewallSection === 'firewall-rules') {
                    select('[data-firewall-ports-status]').textContent = status;
                    renderPorts(data?.ports ?? null);
                } else if (section.dataset.firewallSection === 'access-rules') {
                    select('[data-firewall-access-status]').textContent = status;
                    access = data?.access ?? null;
                    renderAccess();
                } else {
                    select('[data-firewall-waf]').textContent = 'ModSecurity · ' + status;
                }
            }
            feedback.textContent = failed || signal.aborted ? 'Some firewall statuses could not be read.' : 'Firewall status refreshed.';
        } finally {
            clearTimeout(timeout);
            refresh.disabled = false;
        }
    }

    search.addEventListener('input', renderAccess);
    refresh.addEventListener('click', load);
    load();
})();

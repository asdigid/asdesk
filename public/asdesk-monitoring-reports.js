(() => {
    'use strict';
    const root = document.querySelector('[data-monitoring-report]');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';
    const view = root.dataset.monitoringReport;
    const form = root.querySelector('[data-report-form]');
    const output = root.querySelector('[data-report-content]');
    const status = root.querySelector('[data-report-status]');
    const dialog = root.querySelector('#web-site-progress');
    const dialogStatus = root.querySelector('#web-site-progress-status');
    const indicator = root.querySelector('#web-site-progress-indicator');
    const columns = [['cpu', 'CPU used (%)'], ['memory', 'Memory used (%)'],
        ['rx', 'Received (KiB/s)'], ['tx', 'Sent (KiB/s)']];
    const chartPalette = {
        cpu: '--asdesk-data-primary',
        memory: '--asdesk-data-comparison',
        rx: '--asdesk-data-primary',
        tx: '--asdesk-data-secondary',
    };
    let pending = false;

    function element(tag, className, value) {
        const node = document.createElement(tag);
        node.className = className;
        if (value !== undefined) node.textContent = value;
        return node;
    }

    function table(samples) {
        const container = element('div', 'max-h-96 overflow-auto rounded-lg border border-slate-200 bg-white');
        container.tabIndex = 0;
        const grid = element('table', 'w-full text-left text-sm');
        const heading = grid.createTHead().insertRow();
        for (const label of ['Server time', ...columns.map(([, label]) => label)]) {
            const cell = element('th', 'sticky top-0 bg-slate-100 px-3 py-2', label);
            cell.scope = 'col';
            heading.append(cell);
        }
        const body = grid.createTBody();
        for (const sample of samples) {
            const row = body.insertRow();
            for (const value of [sample.time, ...columns.map(([key]) => sample[key] ?? '—')]) {
                row.append(element('td', 'border-b border-slate-100 px-3 py-2', value));
            }
        }
        container.append(grid);
        return container;
    }

    function chart(samples, key, label) {
        const card = element('section', 'rounded-lg border border-slate-200 bg-white p-4');
        card.append(element('h2', 'mb-2 text-sm font-semibold', label));
        const values = samples.map(row => row[key]).filter(Number.isFinite);
        if (!values.length) {
            card.append(element('p', 'text-sm text-slate-600', 'No samples for this metric.'));
            return card;
        }
        const ceiling = ['cpu', 'memory'].includes(key) ? 100 : Math.max(1, ...values);
        const canvas = element('canvas', 'h-40 w-full');
        canvas.width = 720;
        canvas.height = 160;
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', label + ', peak ' + Math.max(...values));
        const context = canvas.getContext('2d');
        const palette = getComputedStyle(root);
        context.fillStyle = palette.getPropertyValue(chartPalette[key]).trim() || palette.getPropertyValue('--color-primary').trim() || context.fillStyle;
        const width = canvas.width / 1440;
        for (const row of samples) {
            if (!Number.isFinite(row[key])) continue;
            const clock = row.time.slice(11).split(':').map(Number);
            const x = (clock[0] * 60 + clock[1] + clock[2] / 60) * width;
            const height = Math.max(1, row[key] / ceiling * canvas.height);
            context.fillRect(x, canvas.height - height, Math.max(2, width), height);
        }
        const axis = element('div', 'flex justify-between text-xs text-slate-600');
        axis.append(...['00:00', '06:00', '12:00', '18:00', '24:00'].map(time => element('span', '', time)));
        card.append(element('p', 'mb-1 text-xs text-slate-600', 'Scale 0–' + ceiling), canvas, axis);
        return card;
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending) return;
        pending = true;
        const module = form.elements.period?.value ?? 'netdata';
        root.querySelector('#web-site-progress-title').textContent = 'Reading monitoring data';
        dialogStatus.textContent = 'Waiting for the server worker…';
        indicator.hidden = false;
        dialog.showModal();
        output.replaceChildren();

        try {
            const {report} = await window.asdigLiveInventory(root, module);
            if (!root.isConnected) return;
            if (!report) throw Error('The server did not return a report.');
            const message = report.notice ?? (view === 'netdata'
                ? 'Connected to the local Netdata Agent.'
                : report.date + ' · ' + report.samples.length + ' samples in server local time.');
            status.textContent = message;
            dialogStatus.textContent = message;
            if (view === 'netdata') {
                if (report.available) {
                    output.append(element('p', 'rounded-lg border border-slate-200 bg-white p-4 text-sm',
                        report.hostname + ' · Netdata ' + report.version));
                    const samples = report.cpu ?? [];
                    const latest = samples.at(-1);
                    output.append(element('p', 'text-sm text-slate-600', latest
                        ? 'Latest CPU sample: ' + latest.value + '% at ' + new Date(latest.timestamp * 1000).toLocaleString()
                        : 'No Netdata CPU samples are available.'));
                }
            } else if (report.samples.length && view === 'graphs') {
                const grid = element('div', 'grid gap-4 lg:grid-cols-2');
                grid.append(...columns.map(([key, label]) => chart(report.samples, key, label)));
                output.append(grid);
                const tableDetail = element('details', 'space-y-2');
                tableDetail.append(element('summary', 'cursor-pointer text-sm font-medium', 'View sample values'), table(report.samples));
                output.append(tableDetail);
            } else if (report.samples?.length) {
                output.append(table(report.samples));
            }
        } catch (error) {
            if (root.isConnected && error.name !== 'AbortError') {
                status.textContent = error.message;
                dialogStatus.textContent = error.message;
            }
        } finally {
            pending = false;
            indicator.hidden = true;
        }
    });
})();

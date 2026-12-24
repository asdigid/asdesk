<script>
(() => {
    document.addEventListener('toggle', event => {
        const details = event.target;
        if (details.matches?.('[data-dashboard-disclosure]')) {
            details.querySelector('summary').setAttribute('aria-expanded', String(details.open));
        }
    }, true);

    const formatNumber = new Intl.NumberFormat(undefined, {maximumFractionDigits: 2});
    const size = bytes => formatNumber.format(bytes / 1048576) + ' MiB';

    function breakdown(title, rows) {
        const heading = document.createElement('h3');
        heading.textContent = title;
        const list = document.createElement('dl');
        list.className = 'customer-information';
        for (const {path, bytes} of rows) {
            const row = document.createElement('div');
            const name = document.createElement('dt');
            const value = document.createElement('dd');
            name.textContent = path;
            value.textContent = size(bytes);
            row.append(name, value);
            list.append(row);
        }
        if (!rows.length) {
            const empty = document.createElement('p');
            empty.textContent = 'No entries.';
            return [heading, empty];
        }
        return [heading, list];
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-storage-refresh]');
        if (!button || button.disabled) return;
        const card = button.closest('[data-home-storage]');
        const status = card.querySelector('[data-storage-status]');
        const details = card.querySelector('[data-storage-details]');

        button.disabled = true;
        status.textContent = 'Measuring readable home files…';
        try {
            const response = await fetch(card.dataset.url, {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (!data.ok || !Number.isFinite(data.bytes) || !Number.isFinite(data.scanned_at)) throw new Error();

            const measuredAt = new Date(data.scanned_at * 1000).toISOString();
            details.replaceChildren(
                ...breakdown('Largest folders', data.folders ?? []),
                ...breakdown('Largest files', data.largest ?? []),
            );
            details.hidden = false;
            card.querySelector('[data-storage-total]').textContent = size(data.bytes);
            card.querySelector('[data-storage-time]').textContent = measuredAt.slice(0, 16).replace('T', ' ') + ' UTC';
            status.textContent = (data.partial ? 'Partial scan.' : 'Scan completed.') +
                ' Entries: ' + data.entries + '. Skipped: ' + data.skipped + '.';
        } catch {
            status.textContent = 'Could not measure storage. Try again.';
        } finally {
            button.disabled = false;
        }
    });
})();
</script>

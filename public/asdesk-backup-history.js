(() => {
    'use strict';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const onWorkspace = (target, type, listener, options) =>
        target.addEventListener(type, listener, {...options, signal: workspaceSignal});
    const button = document.getElementById('backup-history-more');
    const rows = document.getElementById('backup-history-rows');
    const note = document.getElementById('backup-history-note');
    if (!button || !rows || !note) return;
    const filters = document.getElementById('backup-history-filters');
    let parameters = {};
    let cursor = button.dataset.before;
    let mismatched = false;
    let busy = false;
    let generation = 0;
    let active = null;
    async function load(refresh = false) {
        const finishFilteredTable = window.asdigTableLoading?.(rows.closest('table'), "Updating backup history") || (() => {});
        try {
        if (!refresh && (busy || button.hidden || mismatched)) return;
        const before = Number(cursor);
        if (!refresh && !cursor) return;
        if (refresh && active) active.abort();
        const current = ++generation;
        busy = true;
        button.disabled = true;
        note.textContent = refresh ? 'Updating backup results…' : 'Loading older backup results…';
        const controller = new AbortController();
        active = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const url = new URL(button.dataset.url, location.href);
            for (const [key, value] of Object.entries(parameters)) if (value) url.searchParams.set(key, value);
            if (!refresh) url.searchParams.set(Number.isSafeInteger(before) && before > 0 ? 'before' : 'cursor', String(cursor));
            const response = await fetch(url.href, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}, signal: workspaceSignal ? AbortSignal.any([workspaceSignal, controller.signal]) : controller.signal});
            if (response.redirected || [401, 403, 419].includes(response.status)) throw new Error('Sign in again to update backup results.');
            const data = await response.json();
            if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join(' ') : 'Backup results could not be updated. Existing results were preserved.');
            if (current !== generation) return;
            if (typeof data.html !== 'string' || typeof data.has_more !== 'boolean' || (data.has_more && !((Number.isSafeInteger(data.next_cursor) && data.next_cursor > 0) || (typeof data.next_cursor === 'string' && data.next_cursor.length > 0)))) throw new Error('Unexpected history response. Existing results were preserved.');
            if (refresh) {
                const scroller = rows.closest('[data-history-scroll]');
                const position = scroller ? scroller.scrollTop : 0;
                rows.innerHTML = data.html;
                if (scroller) scroller.scrollTop = position;
            } else rows.insertAdjacentHTML('beforeend', data.html);
            mismatched = false;
            document.dispatchEvent(new CustomEvent('asdig-backup-history-rendered'));
            button.hidden = !data.has_more;
            if (data.has_more) cursor = button.dataset.before = String(data.next_cursor);
            note.textContent = refresh ? 'Backup results updated.' : data.has_more ? 'Older results added. Load more to continue.' : 'All backup results are shown.';
        } catch (error) {
            if (current === generation) note.textContent = error.name === 'AbortError' ? 'History request timed out. Existing results were preserved.' : error.message;
        } finally {
            clearTimeout(timeout);
            if (current === generation) {
                active = null;
                busy = false;
                button.disabled = mismatched;
            }
        }
    
        } finally { finishFilteredTable(); }
    }
    if (filters) {
        function applyFilters(event) {
            if (event) event.preventDefault();
            for (const name of ['account', 'status', 'from', 'to']) parameters[name] = filters.elements.namedItem(name).value;
            mismatched = true;
            return load(true);
        }
        filters.addEventListener('submit', applyFilters);
        filters.addEventListener('change', applyFilters);
        filters.addEventListener('reset', () => {
            parameters = {};
            document.querySelectorAll('[data-backup-sort]').forEach(item => { item.closest('th').setAttribute('aria-sort', 'none'); item.querySelector('[data-sort-indicator]').textContent = '↕'; });
            setTimeout(() => applyFilters(), 0);
        });
        document.querySelectorAll('[data-backup-sort]').forEach(header => header.addEventListener('click', () => {
            const sort = header.dataset.backupSort;
            parameters.direction = parameters.sort === sort && parameters.direction === 'asc' ? 'desc' : 'asc';
            parameters.sort = sort;
            document.querySelectorAll('[data-backup-sort]').forEach(item => {
                const selected = item === header;
                item.closest('th').setAttribute('aria-sort', selected ? (parameters.direction === 'asc' ? 'ascending' : 'descending') : 'none');
                item.querySelector('[data-sort-indicator]').textContent = selected ? (parameters.direction === 'asc' ? '↑' : '↓') : '↕';
            });
            mismatched = true;
            load(true);
        }));
    }
    button.addEventListener('click', () => load(false));
    onWorkspace(document, 'asdig-backup-list-refresh', () => load(true));
})();

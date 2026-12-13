(() => {
    'use strict';
    const path = '/admin/resellers';
    const preferences = 'asdig.reseller.hiddenColumns';
    let controller, timer, previousList;
    let updating = false;
    function list() { return document.querySelector('[data-reseller-list]'); }
    function message(text) {
        const status = document.querySelector('[data-reseller-list-status]');
        if (status) { status.textContent = text; status.hidden = !text; }
    }
    function hiddenColumns() {
        try {
            const saved = JSON.parse(localStorage.getItem(preferences) || '[]');
            return new Set(Array.isArray(saved) ? saved : []);
        } catch { return new Set(); }
    }
    let hidden = hiddenColumns();
    function applyColumns(root) {
        for (const cell of root.querySelectorAll('[data-reseller-column]')) {
            cell.hidden = cell.dataset.resellerColumn !== 'name' && hidden.has(cell.dataset.resellerColumn);
        }
        for (const choice of root.querySelectorAll('[data-reseller-column-choice]')) {
            choice.checked = !hidden.has(choice.dataset.resellerColumnChoice);
        }
        const visible = root.querySelectorAll('th[data-reseller-column]:not([hidden])');
        for (const link of root.querySelectorAll('[data-reseller-export]')) {
            const url = new URL(link.href);
            url.searchParams.delete('columns[]');
            for (const cell of visible) url.searchParams.append('columns[]', cell.dataset.resellerColumn);
            link.href = url.href;
        }
    }
    function prepare() {
        const root = list();
        if (!root || root === previousList) return;
        previousList = root;
        applyColumns(root);
        root.querySelector('[data-reseller-column-picker]').hidden = false;
        root.querySelector('[data-reseller-select-all]').hidden = false;
        const exportControls = root.querySelector('[data-reseller-export-controls]');
        if (exportControls) {
            exportControls.hidden = false;
            root.querySelector('[data-reseller-export-links]').hidden = true;
        }
    }
    function filterUrl(form) {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) if (value) url.searchParams.set(key, value);
        return url;
    }
    async function refresh(url, feedback = '') {
        const finishFilteredTable = window.asdigTableLoading?.(list(), "Updating resellers") || (() => {});
        try {
        const root = list();
        if (!root || url.origin !== location.origin || url.pathname !== path) return;
        controller?.abort();
        const request = new AbortController();
        controller = request;
        root.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {headers: {Accept: 'text/html'}, cache: 'no-store', signal: AbortSignal.any([request.signal, AbortSignal.timeout(15000)])});
            if (!response.ok || response.redirected) throw Error('Could not refresh the reseller list.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector('[data-reseller-list]');
            if (!next) throw Error('Could not read the reseller list.');
            if (controller !== request || !root.isConnected || location.pathname !== path) return;
            root.replaceWith(next);
            const filters = document.querySelector('[data-reseller-filters]');
            if (filters) {
                for (const key of ['sort', 'direction']) filters.elements.namedItem(key).value = url.searchParams.get(key) || (key === 'sort' ? 'name' : 'asc');
            }
            history.replaceState(history.state, '', url);
            message(feedback);
            prepare();
        } catch (error) {
            if (!request.signal.aborted && root.isConnected) message((feedback ? feedback + ' ' : '') + 'Could not refresh the list. Try again.');
        } finally {
            if (controller === request) root.removeAttribute('aria-busy');
        }
    
        } finally { finishFilteredTable(); }
    }
    function checkSelection(root) {
        const all = root.querySelector('[data-reseller-select-all]');
        const boxes = [...root.querySelectorAll('input[name="ids[]"]')];
        const count = boxes.filter(box => box.checked).length;
        all.checked = boxes.length > 0 && count === boxes.length;
        all.indeterminate = count > 0 && count < boxes.length;
    }
    document.addEventListener('input', event => {
        const form = event.target.closest?.('[data-reseller-filters]');
        if (!form || event.target.name !== 'q') return;
        clearTimeout(timer);
        timer = setTimeout(() => { if (form.isConnected && !updating) refresh(filterUrl(form)); }, 350);
    });
    document.addEventListener('change', event => {
        const packageSelect = event.target.closest?.('[data-reseller-package]');
        if (packageSelect) {
            const limits = JSON.parse(packageSelect.selectedOptions[0]?.dataset.limits ?? '{}');
            for (const [name, value] of Object.entries(limits)) {
                packageSelect.form.elements.namedItem(name).value = value;
            }
        }

        const target = event.target;
        const root = target.closest?.('[data-reseller-list]');
        if (target.matches?.('[data-reseller-filters] select') && !updating) {
            clearTimeout(timer);
            refresh(filterUrl(target.form));
        } else if (root && target.matches('[data-reseller-column-choice]')) {
            const key = target.dataset.resellerColumnChoice;
            if (target.checked) hidden.delete(key); else hidden.add(key);
            try { localStorage.setItem(preferences, JSON.stringify([...hidden])); } catch { /* Use in-memory preference. */ }
            applyColumns(root);
        } else if (root && target.matches('[data-reseller-select-all]')) {
            for (const box of root.querySelectorAll('input[name="ids[]"]')) box.checked = target.checked;
            checkSelection(root);
        } else if (root && target.matches('input[name="ids[]"]')) {
            checkSelection(root);
        }
    });
    document.addEventListener('click', event => {
        const root = list();
        const columns = root?.querySelector('[data-reseller-column-picker]');
        if (columns?.open && !columns.contains(event.target)) columns.open = false;
        const exportButton = event.target.closest?.('[data-reseller-export-button]');
        if (exportButton && root?.contains(exportButton)) {
            const format = root.querySelector('[data-reseller-export-format]').value;
            const link = [...root.querySelectorAll('[data-reseller-export]')].find(item => item.dataset.resellerExport === format);
            if (link) location.assign(link.href);
            return;
        }
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('[data-reseller-list-link], [data-reseller-pagination] a');
        if (link) {
            event.preventDefault();
            clearTimeout(timer);
            if (!updating) refresh(new URL(link.href));
            return;
        }
        const row = event.target.closest?.('[data-reseller-row]');
        if (row && !event.target.closest('a, button, input, label, select')) row.querySelector('[data-reseller-detail]').click();
    });
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (form.matches('[data-reseller-filters]')) {
            event.preventDefault();
            clearTimeout(timer);
            if (!updating) refresh(filterUrl(form));
            return;
        }
        if (!form.matches('[data-reseller-bulk]')) return;
        event.preventDefault();
        if (updating) return;
        const data = new FormData(form);
        if (!data.has('ids[]')) { message('Select at least one reseller.'); return; }
        clearTimeout(timer);
        controller?.abort();
        updating = true;
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const response = await fetch(form.action, {method: 'POST', headers: {Accept: 'application/json'}, body: data, signal: AbortSignal.timeout(20000)});
            if (response.redirected) throw Error('Your session changed. Check the list before retrying.');
            const body = await response.json();
            if (!response.ok) throw Error(Object.values(body.errors || {}).flat().join(' ') || body.message || 'Could not apply bulk action.');
            if (form.isConnected) await refresh(new URL(location.href), body.message);
        } catch (error) {
            if (form.isConnected) message(error.name === 'TimeoutError' || error instanceof TypeError
                ? 'The result is uncertain. Refresh the list before retrying.' : error.message);
        } finally {
            updating = false;
            button.disabled = false;
        }
    });
    new MutationObserver(prepare).observe(document.getElementById('main-content')?.parentNode ?? document.body, {childList: true, subtree: true});
    prepare();
})();

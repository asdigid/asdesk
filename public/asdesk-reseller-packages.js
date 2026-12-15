(() => {
    const filter = document.querySelector('[data-package-filter]');
    const dialog = document.querySelector('[data-package-dialog]');
    if (!filter || !dialog?.showModal) return;
    const body = dialog.querySelector('[data-package-body]');
    const heading = dialog.querySelector('h2');
    const error = dialog.querySelector('[data-package-error]');
    const status = document.querySelector('[data-package-status]');
    let filterRequest, timer, editorRequest, saving = false;

    async function refresh(url, push = false) {
        filterRequest?.abort();
        const request = new AbortController();
        filterRequest = request;
        try {
            const response = await fetch(url, {signal: request.signal, cache: 'no-store'});
            if (!response.ok || response.redirected) throw new Error('Could not load packages.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const results = page.querySelector('[data-package-results]');
            if (!results) throw new Error('Could not load packages.');
            if (request.signal.aborted) return;
            document.querySelector('[data-package-results]').replaceWith(results);
            if (push) history.pushState(null, '', url);
        } catch (failure) {
            if (!request.signal.aborted) status.textContent = failure.message;
        }
    }

    function search() {
        const url = new URL(filter.action);
        const query = filter.elements.q.value.trim();
        if (query) url.searchParams.set('q', query);
        void refresh(url, true);
    }

    filter.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(search, 300);
    });
    filter.addEventListener('submit', event => {
        event.preventDefault();
        clearTimeout(timer);
        search();
    });
    window.addEventListener('popstate', () => {
        clearTimeout(timer);
        filter.elements.q.value = new URL(location.href).searchParams.get('q') || '';
        void refresh(location.href);
    });

    document.addEventListener('click', async event => {
        if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('[data-package-editor], [data-package-pagination] a');
        if (link?.closest('[data-package-pagination]')) {
            event.preventDefault();
            clearTimeout(timer);
            void refresh(link.href, true);
        } else if (link) {
            event.preventDefault();
            editorRequest?.abort();
            const request = new AbortController();
            editorRequest = request;
            heading.textContent = link.textContent.trim();
            error.textContent = '';
            body.textContent = 'Loading package…';
            if (!dialog.open) dialog.showModal();
            try {
                const response = await fetch(link.href, {signal: request.signal, cache: 'no-store'});
                if (!response.ok || response.redirected) throw new Error('Could not open the package form.');
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const form = page.querySelector('[data-package-form]');
                if (!form) throw new Error('Could not open the package form.');
                if (request.signal.aborted || !dialog.open) return;
                body.replaceChildren(form);
                form.elements.name.focus();
            } catch (failure) {
                if (!request.signal.aborted) {
                    body.replaceChildren();
                    error.textContent = failure.message;
                }
            }
        } else {
            const row = event.target.closest('[data-package-row]');
            if (!row) return;
            heading.textContent = row.querySelector('[data-package-manage]').textContent.trim();
            error.textContent = '';
            body.replaceChildren(row.querySelector('template').content.cloneNode(true));
            dialog.showModal();
        }
    });
    dialog.querySelector('[data-package-close]').addEventListener('click', () => { if (!saving) dialog.close(); });
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    dialog.addEventListener('close', () => editorRequest?.abort());
    dialog.addEventListener('click', event => {
        const cancel = event.target.closest('[data-package-form] a');
        if (!cancel || cancel.href !== filter.action) return;
        event.preventDefault();
        if (!saving) dialog.close();
    });
    dialog.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        const form = event.target;
        const button = form.querySelector('button');
        saving = true;
        button.disabled = true;
        error.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST', headers: {Accept: 'application/json'}, body: new FormData(form),
            });
            if (response.redirected) throw new Error('Could not save the package.');
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Could not save the package.');
            dialog.close();
            status.textContent = result.message;
            await refresh(location.href);
        } catch (failure) {
            error.textContent = failure.message;
        } finally {
            saving = false;
            button.disabled = false;
        }
    });
})();

(() => {
    'use strict';
    if (window.asdigZoneSearchMounted) return;
    window.asdigZoneSearchMounted = true;
    let timer, pending, sequence = 0;
    function feedback(form, message) {
        const main = form.closest('#main-content');
        const note = main?.querySelector('[data-dns-feedback]');
        if (note) note.textContent = message;
    }
    async function update(form, explicitURL) {
        clearTimeout(timer);
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const id = ++sequence;
        const url = explicitURL || new URL(form.getAttribute('action') || location.pathname, location.href);
        if (url.origin !== location.origin) return;
        if (!explicitURL) {
            url.search = new URLSearchParams(new FormData(form)).toString();
            url.searchParams.delete('page');
        }
        feedback(form, 'Searching…');
        const timeout = setTimeout(() => request.abort(), 15000);
        try {
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest',
                    ...(!form.hasAttribute('data-dns-record-search') ? {'X-ASDIG-DNS-Results': 'zones'} : {})},
                signal: request.signal});
            if (response.redirected || !response.ok) throw Error('Search failed. Reload DNS Zones and retry.');
            const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-dns-results]');
            if (!next) throw Error('Search returned an unexpected response. Reload DNS Zones.');
            if (id !== sequence || !form.isConnected) return;
            const current = form.closest('#main-content')?.querySelector('[data-dns-results]');
            if (!current) return;
            current.replaceWith(next);
            const state = next.querySelector('[data-dns-source]');
            if (state) {
                for (const button of document.querySelectorAll('[data-dns-add], [data-dns-multi], [data-dns-text]')) {
                    button.disabled = state.dataset.editable !== '1' || state.dataset.busy === '1';
                }
            }
            const defaults = {sort: 'name', direction: 'asc', per_page: '25', cleanup: '0', cleanup_scope: 'candidates'};
            for (const field of form.elements) {
                if (field.name) {
                    const value = url.searchParams.get(field.name) ?? defaults[field.name] ?? '';
                    if (field.value !== value) field.value = value;
                }
            }
            history.replaceState(null, '', url.pathname + url.search);
            feedback(form, 'Results updated.');
            document.dispatchEvent(new CustomEvent('asdig-dns-results-updated'));
        } catch (error) {
            if (id === sequence && form.isConnected) feedback(form, error.name === 'AbortError' ? 'Search timed out. Try again.' : error.message);
        } finally { clearTimeout(timeout); }
    }
    let loadingEditor = false;
    document.addEventListener('click', async event => {
        const button = event.target.closest?.('[data-dns-add], [data-dns-delete-record], [data-dns-record] button');
        const dialog = document.querySelector('[data-dns-dialog]');
        if (!button || button.disabled || !dialog || dialog.dataset.editorReady === '1') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (loadingEditor) return;
        loadingEditor = true;
        const form = document.querySelector('form[data-dns-record-search]');
        try {
            await new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = '/asdesk-dns-manager.js?v=editor-boot-1';
                script.onload = () => { script.remove(); resolve(); };
                script.onerror = () => { script.remove(); reject(Error('The record editor could not load. Reload the page and retry.')); };
                document.head.append(script);
            });
            if (dialog.dataset.editorReady !== '1') throw Error('The record editor could not initialize. Reload the page and retry.');
            if (button.isConnected) button.click();
        } catch (error) { if (form) feedback(form, error.message); }
        finally { loadingEditor = false; }
    }, true);
    document.addEventListener('input', event => {
        const form = event.target.closest?.('form[data-dns-zone-search]');
        if (!form || event.target.name !== 'q' || event.isComposing) return;
        clearTimeout(timer);
        ++sequence;
        pending?.abort();
        feedback(form, 'Searching…');
        timer = setTimeout(() => update(form), 200);
    });
    for (const type of ['change', 'search', 'compositionend', 'submit']) {
        document.addEventListener(type, event => {
            const form = event.target.closest?.('form[data-dns-zone-search]');
            if (!form) return;
            if (type === 'submit') event.preventDefault();
            void update(form);
        });
    }
    document.addEventListener('click', event => {
        const link = event.target.closest?.('[data-dns-link], [data-dns-pagination] a');
        const form = document.querySelector('form[data-dns-zone-search]');
        if (!link || !form || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href, location.href);
        const action = new URL(form.getAttribute('action') || location.pathname, location.href);
        if (url.origin !== action.origin || url.pathname !== action.pathname) return;
        event.preventDefault();
        if (!link.closest('[data-dns-pagination]') && url.searchParams.has('sort')) {
            const current = new URLSearchParams(new FormData(form));
            current.set('sort', url.searchParams.get('sort'));
            current.set('direction', url.searchParams.get('direction') || 'asc');
            current.delete('page');
            url.search = current.toString();
        }
        if (!link.closest('[data-dns-pagination]') && !url.search) form.reset();
        void update(form, url);
    });
})();

(() => {
    'use strict';
    const form = document.querySelector('[data-account-filters]');
    const note = document.querySelector('[data-account-list-message]');
    const navigation = document.querySelector('[data-account-tabs]');
    const createAccount = document.querySelector('[data-account-list-create]');
    const tabStatus = document.querySelector('[data-account-tab-status]');
    const loaderSlot = document.querySelector('[data-account-tab-loader]');
    const startTabLoader = () => window.asdigContentLoading?.(loaderSlot, 'Loading tab…', {tab: true}) || (() => {});
    let tabRequest;
    if (!window.fetch) return;
    let controller = null, version = 0, debounce = null;
    const tabs = [...(navigation?.querySelectorAll('[data-account-tab]') || [])];
    const panels = () => [...document.querySelectorAll('[data-account-tab-panel]')];
    const tabParam = 'account_tab';
    const currentTab = url => tabs.some(tab => tab.dataset.accountTab === url.searchParams.get(tabParam))
        ? url.searchParams.get(tabParam) : 'list';
    function renderTab(url) {
        const active = currentTab(url);
        if (createAccount) createAccount.hidden = active !== 'list';
        for (const panel of panels()) panel.hidden = panel.dataset.accountTabPanel !== active;
        for (const tab of tabs) {
            if (tab.dataset.accountTab === active) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
            const link = new URL(url);
            if (tab.dataset.accountTab === 'list') link.searchParams.delete(tabParam);
            else link.searchParams.set(tabParam, tab.dataset.accountTab);
            tab.href = link.href;
        }
    }

    const results = () => document.getElementById('asdig-account-results');
    const listURL = new URL(form?.getAttribute('action') || location.pathname, location.href);
    const canLoadList = Boolean(form && note && results());
    function target(value) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.pathname !== listURL.pathname) throw new Error('Invalid account-list URL.');
        return url;
    }
    function urlFromForm() {
        const url = target(listURL);
        for (const [key, value] of new FormData(form)) if (String(value)) url.searchParams.set(key, value);
        return url;
    }
    function updateAdvancedCount() {
        const badge = form.querySelector('[data-account-advanced-count]');
        if (!badge) return;
        const count = [...form.querySelectorAll('[data-account-advanced-filter]')].filter(select => select.value !== '').length;
        badge.textContent = `(${count})`;
        badge.hidden = count === 0;
    }
    function syncForm(url) {
        for (const input of form.querySelectorAll('input[name], select[name]')) {
            input.value = url.searchParams.get(input.name) || (input.name === 'sort' ? 'id' : input.name === 'direction' ? 'desc' : input.name === 'per_page' ? '20' : '');
        }
        updateAdvancedCount();
    }
    async function load(value, push = true) {
        clearTimeout(debounce); debounce = null;
        const generation = ++version;
        controller?.abort(); controller = new AbortController();
        const ownController = controller;
        const url = target(value);
        url.searchParams.delete(tabParam);
        const finishListLoading = window.asdigContentLoading?.(results().querySelector('section') || results(), 'Updating accounts', {tab: false}) || (() => {});
        results().setAttribute('aria-busy', 'true'); note.textContent = 'Updating accounts…';
        document.dispatchEvent(new CustomEvent('asdig-account-selection-clear'));
        const timeout = setTimeout(() => ownController.abort(), 15000);
        try {
            const response = await fetch(url.href, { credentials:'same-origin',cache:'no-store', headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'},signal:ownController.signal });
            if (response.redirected || [401,403,419].includes(response.status)) throw new Error('Session expired or access refused. Reload this page.');
            if (!response.ok) throw new Error('Accounts could not be updated. Previous results are still displayed.');
            const html = new DOMParser().parseFromString(await response.text(),'text/html');
            const fragment = html.getElementById('asdig-account-results');
            if (!fragment) throw new Error('Unexpected account-list response. Reload this page.');
            if (generation !== version) return;
            results().replaceWith(fragment);
            document.dispatchEvent(new CustomEvent('asdig-creation-list-refreshed',{detail:{kind:'account'}}));
            for (const count of document.querySelectorAll('[data-account-count]')) count.textContent = fragment.dataset.total;
            for (const count of document.querySelectorAll('[data-account-pending]')) count.textContent = fragment.dataset.pending;
            if (push && currentTab(new URL(location.href)) === 'list' && url.href !== location.href) {
                history.pushState({}, '', url.href);
                renderTab(url);
            }
            form.querySelector('[name="sort"]').value = url.searchParams.get('sort') || 'id';
            form.querySelector('[name="direction"]').value = url.searchParams.get('direction') || (url.searchParams.get('sort') ? 'asc' : 'desc');
            note.textContent = `${fragment.dataset.total} matching accounts. Updated.`;
            document.dispatchEvent(new CustomEvent('asdig-account-list-updated'));
        } catch (error) {
            if (generation !== version) return;
            note.textContent = error.name === 'AbortError' ? 'The update timed out. Previous results are still displayed.' : error.message;
        } finally {
            clearTimeout(timeout);
            finishListLoading();
            if (generation === version) { results().removeAttribute('aria-busy'); controller = null; }
        }
    }
    async function loadTab(url) {
        tabRequest?.abort();
        tabRequest = null;
        if (tabStatus) tabStatus.textContent = '';
        const active = currentTab(url);
        if (active === 'list') {
            if (canLoadList) {
                const finish = startTabLoader();
                try {
                    syncForm(url);
                    await load(url, false);
                    if (url.href === location.href) renderTab(url);
                } finally {
                    finish();
                }
            } else renderTab(url);
            return;
        }

        const controller = new AbortController();
        tabRequest = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        const finish = startTabLoader();
        try {
            const response = await fetch(url.href, {
                credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) throw Error('The tab could not be refreshed. Check your session.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = [...page.querySelectorAll('[data-account-tab-panel]')]
                .find(panel => panel.dataset.accountTabPanel === active);
            if (!next) throw Error('The server did not return the selected tab.');
            if (tabRequest !== controller) return;
            panels().find(panel => panel.dataset.accountTabPanel === active)?.replaceWith(next);
            renderTab(url);
            if (tabStatus) tabStatus.textContent = '';
        } catch (error) {
            if (tabRequest !== controller) return;
            if (tabStatus) tabStatus.textContent = error.name === 'AbortError'
                ? 'The tab request timed out. Select the tab again to retry.' : error.message;
        } finally {
            clearTimeout(timeout);
            finish();
            if (tabRequest === controller) tabRequest = null;
        }
    }

    renderTab(new URL(location.href));
    navigation?.addEventListener('click', event => {
        const tab = event.target.closest?.('[data-account-tab]');
        if (!tabs.includes(tab) || event.defaultPrevented || event.button > 0
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(location.href);
        if (tab.dataset.accountTab === 'list') url.searchParams.delete(tabParam);
        else url.searchParams.set(tabParam, tab.dataset.accountTab);
        event.preventDefault();
        clearTimeout(debounce);
        if (url.href !== location.href) history.pushState({}, '', url.href);
        void loadTab(url);
    });
    window.addEventListener('popstate', () => void loadTab(target(location.href)));
    if (navigation) navigation.dataset.accountAjax = 'ready';
    if (!canLoadList) return;
    form.addEventListener('submit', event => {
        if (event.submitter?.hasAttribute('formaction')) return;
        event.preventDefault(); load(urlFromForm());
    });
    form.addEventListener('input', event => {
        if (event.target.name !== 'q') return;
        clearTimeout(debounce); debounce = setTimeout(() => load(urlFromForm()),350);
    });
    form.addEventListener('change', event => {
        if (!event.target.matches('select')) return;
        updateAdvancedCount();
        load(urlFromForm());
    });
    document.addEventListener('click', event => {
        const anchor = event.target.closest('[data-account-sort], [data-account-pagination] a, [data-account-reset]');
        if (!anchor || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        event.preventDefault();
        const url = target(anchor.href);
        if (anchor.hasAttribute('data-account-reset')) syncForm(url);
        load(url);
    });
    document.addEventListener('asdig-account-list-refresh', () => load(target(location.href),false));
})();

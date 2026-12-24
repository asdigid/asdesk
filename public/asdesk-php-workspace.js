(() => {
    'use strict';
    if (window.asdigPhpWorkspaceReady) return;
    window.asdigPhpWorkspaceReady = true;
    let loading = false, activeURL = location.href;
    const modules = {settings: '/asdesk-php-settings.js?v=live-inventory-1', runtime: '/asdesk-php-runtime.js?v=live-inventory-1', versions: '/asdesk-php-versions.js?v=live-inventory-1', tools: '/asdesk-php-tools.js?v=live-inventory-1', ini: '/asdesk-php-ini-editor.js?v=3'};
    function urlFor(value) {
        const url = new URL(value, location.href);
        if (url.origin !== location.origin || url.username || url.password || url.hash || !['/admin/php-settings', '/admin/php-runtime', '/admin/php-versions', '/admin/php-ini', '/admin/php-tools'].includes(url.pathname)) throw Error('Unexpected PHP tab URL.');
        for (const [key, value] of url.searchParams) {
            if (!['section', 'version', 'editor'].includes(key) || !/^[a-z0-9.]+$/.test(value)) throw Error('Unexpected PHP tab parameters.');
        }
        return url;
    }
    async function navigate(value, push = true) {
        const current = document.querySelector('[data-php-page]');
        if (!current || loading) return;
        if (current.querySelector('[data-submitting="true"]')) return;
        const dirty = current.querySelector('[data-dirty="true"]');
        if (dirty && (typeof window.asdigConfirmDiscard !== 'function' || !await window.asdigConfirmDiscard(current.querySelector('dialog[open]')))) {if (!push) history.pushState({}, '', activeURL); return;}
        let url;
        try {url = urlFor(value);} catch {return;}
        loading = true;
        const controls = [...current.querySelectorAll('input,select,textarea,button')].map(control => [control, control.disabled]);
        controls.forEach(([control]) => {control.disabled = true;});
        const finish = window.asdigContentLoading?.(current, 'Loading PHP tab…', {tab: true}) || (() => {});
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url.href, {credentials: 'same-origin', headers: {Accept: 'text/html'}, signal: controller.signal, cache: 'no-store'});
            if (!response.ok || response.redirected) throw Error('PHP tab could not be loaded. Check your session and retry.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector('[data-php-page]'), source = next && modules[next.dataset.phpModule];
            if (!next || !source) throw Error('Unexpected PHP tab response.');
            finish();
            current.replaceWith(next);
            document.title = page.title;
            if (push) history.pushState({}, '', url.href);
            activeURL = url.href;
            const script = document.createElement('script'); script.src = source; script.dataset.phpModuleAsset = 'true';
            script.onerror = () => {const error = document.createElement('p'); error.setAttribute('role', 'alert'); error.textContent = 'The PHP interface script could not be loaded. Reload this page.'; next.prepend(error);};
            document.querySelectorAll('[data-php-module-asset]').forEach(old => old.remove()); document.body.append(script);
        } catch (failure) {
            let error = current.querySelector('[data-php-navigation-error]');
            if (!error) {error = document.createElement('p'); error.dataset.phpNavigationError = 'true'; error.setAttribute('role', 'alert'); error.className = 'mb-4 text-sm text-red-800'; current.prepend(error);}
            error.textContent = failure.name === 'AbortError' ? 'PHP tab request timed out. Retry the tab.' : failure.message;
        } finally {clearTimeout(timeout); finish(); controls.forEach(([control, disabled]) => {if (control.isConnected) control.disabled = disabled;}); loading = false;}
    }
    document.addEventListener('click', event => {
        const link = event.target.closest?.('[data-php-tab]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
        event.preventDefault(); navigate(link.href);
    });
    window.addEventListener('popstate', () => navigate(location.href, false));
})();

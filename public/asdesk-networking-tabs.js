(() => {
    'use strict';

    const workspace = '[data-asdig-settings]';
    const tabs = 'nav[aria-label="Networking tabs"]';
    const paths = new Set(['/admin/asdig-settings/ip-manager', '/admin/asdig-settings/ip-nat']);
    let pending;

    async function openTab(url, push, focusTab = false) {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        const root = document.querySelector(workspace);
        root?.setAttribute('aria-busy', 'true');
        const note = root?.querySelector('[data-asdig-check-message]');
        if (note) {
            note.textContent = 'Loading Networking tab…';
            note.hidden = false;
        }

        try {
            const response = await fetch(url.href, {
                headers: {Accept: 'text/html'},
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });
            if (response.redirected) throw new Error('The tab request was redirected. Sign in again if your session expired.');
            if (!response.ok) throw new Error(`The tab returned HTTP ${response.status}.`);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector(workspace);
            const heading = page.querySelector('[data-workspace-breadcrumb]');
            if (!next?.querySelector(tabs)) throw new Error('The response did not contain the Networking workspace.');
            if (pending !== controller) return;

            document.querySelector(workspace).replaceWith(next);
            const breadcrumb = document.querySelector('[data-workspace-breadcrumb]');
            if (breadcrumb && heading) breadcrumb.textContent = heading.textContent;
            document.title = page.title;
            if (push && location.href !== url.href) history.pushState(null, '', url.href);
            if (focusTab) next.querySelector(tabs + ' [aria-current="page"]')?.focus();
        } catch (error) {
            if (pending === controller) {
                const status = document.querySelector(workspace)?.querySelector('[data-asdig-check-message]');
                if (status) {
                    const detail = error.name === 'AbortError' ? 'The request timed out.' : error.message;
                    status.textContent = detail + ' Select the tab again to retry.';
                    status.hidden = false;
                }
            }
        } finally {
            clearTimeout(timeout);
            if (pending === controller) {
                pending = undefined;
                document.querySelector(workspace)?.removeAttribute('aria-busy');
            }
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest(tabs + ' a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href);
        if (url.origin !== location.origin || !paths.has(url.pathname)) return;

        event.preventDefault();
        openTab(url, true, true);
    });

    window.addEventListener('popstate', () => {
        const url = new URL(location.href);
        if (paths.has(url.pathname)) openTab(url, false);
    });
})();

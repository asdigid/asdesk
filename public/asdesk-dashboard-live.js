(() => {
    'use strict';

    const overview = document.querySelector('[data-dashboard-overview]');
    if (!overview || overview.dataset.liveInitialized) return;
    overview.dataset.liveInitialized = 'true';
    const workspaceSignal = window.asdigWorkspaceSignal?.();
    const url = new URL(location.href);
    url.searchParams.set('dashboard_cards', '1');
    const updatedAt = new Map();
    const refreshLink = overview.querySelector('[data-dashboard-refresh]');
    const status = overview.querySelector('[data-dashboard-refresh-status]');
    let pending = false;
    let refreshRequested = false;
    let timer;

    function markStale() {
        const now = Date.now() / 1000;
        for (const reading of overview.querySelectorAll('[data-dashboard-checked]')) {
            const timestamp = Number(reading.dataset.dashboardChecked);
            const label = reading.querySelector('[data-dashboard-stale]');
            if (label) label.hidden = !(timestamp > 0 && now - timestamp > Number(reading.dataset.maxAge));
        }
    }

    function updateCard(card, incoming) {
        const focused = document.activeElement?.closest('summary')?.parentElement?.dataset.dashboardDetail;
        const details = new Map([...card.querySelectorAll('[data-dashboard-detail]')]
            .map(element => [element.dataset.dashboardDetail, element.open]));
        const scrollPositions = [...card.querySelectorAll('[role="region"]')]
            .map(region => [region.scrollLeft, region.scrollTop]);
        card.replaceChildren(...incoming.childNodes);
        for (const element of card.querySelectorAll('[data-dashboard-detail]')) {
            if (details.has(element.dataset.dashboardDetail)) element.open = details.get(element.dataset.dashboardDetail);
            if (focused === element.dataset.dashboardDetail) element.querySelector('summary')?.focus({preventScroll: true});
        }
        [...card.querySelectorAll('[role="region"]')].forEach((region, index) => {
            if (scrollPositions[index]) region.scrollTo(...scrollPositions[index]);
        });
    }

    async function refresh(force = false) {
        if (!overview.isConnected || document.hidden) return;
        if (pending) {
            refreshRequested ||= force;
            return;
        }
        pending = true;
        try {
            const requestTimeout = AbortSignal.timeout(10000);
            const response = await fetch(url, {
                cache: 'no-store',
                credentials: 'same-origin',
                signal: workspaceSignal ? AbortSignal.any([workspaceSignal, requestTimeout]) : requestTimeout,
            });
            if (!response.ok || response.redirected) throw new Error('Dashboard refresh failed.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (!page.querySelector('[data-dashboard-overview]')) throw new Error('Dashboard cards are unavailable.');
            const now = Date.now();
            for (const card of overview.querySelectorAll('[data-dashboard-update]')) {
                const key = card.dataset.dashboardUpdate;
                const interval = (Number(card.dataset.refreshSeconds) || 10) * 1000;
                if (!force && now - (updatedAt.get(key) ?? 0) < interval) continue;
                if ((key !== 'health' && card.contains(document.activeElement)) || card.querySelector('button:disabled')) continue;
                if ((key === 'health' || key === 'maintenance') && overview.querySelector('[data-maintenance-dialog][open]')) continue;
                const incoming = page.querySelector('[data-dashboard-update="' + key + '"]');
                if (incoming) {
                    const currentCheck = Number(card.querySelector('[data-dashboard-checked]')?.dataset.dashboardChecked ?? 0);
                    const nextCheck = Number(incoming.querySelector('[data-dashboard-checked]')?.dataset.dashboardChecked ?? 0);
                    if (nextCheck < currentCheck) continue;
                    if (card.innerHTML !== incoming.innerHTML) updateCard(card, incoming);
                    updatedAt.set(key, now);
                }
            }
            if (force && status) status.textContent = 'Overview refreshed.';
        } catch {
            if (force && status) status.textContent = 'Could not refresh the overview. Try again.';
        } finally {
            pending = false;
            markStale();
            if (force) refreshLink?.removeAttribute('aria-busy');
            if (refreshRequested) {
                refreshRequested = false;
                void refresh(true);
            }
        }
    }

    refreshLink?.addEventListener('click', event => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (refreshLink.hasAttribute('aria-busy')) return;
        refreshLink.setAttribute('aria-busy', 'true');
        if (status) status.textContent = 'Refreshing overview…';
        void refresh(true);
    });

    timer = setInterval(() => {
        if (!overview.isConnected || workspaceSignal?.aborted) {
            clearInterval(timer);
            return;
        }
        markStale();
        refresh();
    }, 10000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refresh();
    }, {signal: workspaceSignal});
})();

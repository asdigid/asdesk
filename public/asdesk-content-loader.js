(() => {
    'use strict';
    if (window.asdigContentLoading) return;
    const centeredTabs = document.currentScript?.dataset.centeredTabs === 'true';
    const style = document.createElement('style');
    style.textContent = `
.asdig-unified-loader{position:fixed!important;inset:50% auto auto 50%!important;transform:translate(-50%,-50%)!important;width:min(200px,calc(100vw - 32px))!important;height:auto!important;max-height:calc(100dvh - 32px)!important;box-sizing:border-box!important;margin:0!important;padding:24px!important;z-index:2147483000!important;display:grid!important;place-content:center!important;justify-items:center!important;gap:16px!important;background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;color:var(--color-on-primary)!important;border:1px solid var(--color-border)!important;border-radius:12px!important;box-shadow:0 8px 30px color-mix(in srgb, var(--color-shadow) 12%, transparent)!important;pointer-events:none!important;font:600 14px/1.5 system-ui,sans-serif!important}
.asdig-unified-loader .asdig-tab-loader-spinner{display:block!important;box-sizing:content-box!important;width:64px!important;height:64px!important;border:4px solid color-mix(in srgb, var(--color-on-primary) 34.9%, transparent)!important;border-top-color:white!important;border-radius:50%!important;animation:asdig-calm-spin .9s linear infinite!important}
.asdig-unified-loader .asdig-tab-loader-label{animation:none!important;clip-path:none!important;white-space:nowrap!important}
.asdig-unified-loader .asdig-tab-loader-label::after{content:none!important;animation:none!important}
.asdig-section-loader{position:absolute;left:0;right:0;top:0;bottom:0;z-index:5;display:flex;align-items:center;justify-content:center;gap:10px;margin:0;padding:16px;box-sizing:border-box;background:var(--asdig-dark-panel,var(--color-surface));color:var(--asdig-dark-accent,var(--color-link));font:500 13px/1.5 system-ui,sans-serif;pointer-events:auto}
.asdig-section-loader .asdig-tab-loader-spinner{box-sizing:border-box;display:block;flex:none;width:24px;height:24px;border:3px solid color-mix(in srgb, var(--color-border) 18.82%, transparent);border-top-color:currentColor;border-radius:50%;animation:asdig-calm-spin .9s linear infinite}
body[data-customer-role="client"] .asdig-unified-loader{background:color-mix(in srgb, var(--color-primary) 70%, transparent)!important;border-color:var(--color-border)!important}
body[data-customer-role="client"] .asdig-section-loader{color:var(--color-link)}
html[data-client-theme="dark"] body[data-customer-role="client"] .asdig-section-loader{background:var(--color-surface);color:var(--color-link)}
body[data-customer-role="client"] .asdig-section-loader .asdig-tab-loader-spinner{border-color:color-mix(in srgb, var(--color-border) 18.82%, transparent);border-top-color:currentColor}
body[data-customer-role="client"] :is(#customer-global-loader,#customer-navigation-loader,#client-email-loader,#client-database-loader,#client-files-loader){box-sizing:border-box!important;width:min(200px,calc(100vw - 32px))!important;padding:24px!important;gap:16px!important;border-radius:12px!important}
body[data-customer-role="client"] :is(#customer-global-loader,#customer-navigation-loader,#client-email-loader,#client-database-loader,#client-files-loader) :is(.customer-loader-spinner,.customer-navigation-spinner,.client-mail-spinner,.client-db-spinner,.client-files-spinner){box-sizing:content-box!important;width:64px!important;height:64px!important;border-width:4px!important}
body[data-customer-role="client"] :is(#customer-global-loader,#customer-navigation-loader,#client-email-loader,#client-database-loader,#client-files-loader) :is(.customer-loader-text,.customer-navigation-label,.client-mail-loader-label,.client-db-loader-label,.client-files-label){animation:none!important;clip-path:none!important;font-family:system-ui,sans-serif!important}
body[data-customer-role="client"] :is(#customer-global-loader,#customer-navigation-loader,#client-email-loader,#client-database-loader,#client-files-loader) :is(.customer-loader-text,.customer-navigation-label,.client-mail-loader-label,.client-db-loader-label,.client-files-label)::after{content:none!important;animation:none!important}
@keyframes asdig-calm-spin{to{transform:rotate(360deg)}}
@media(prefers-reduced-motion:reduce){.asdig-unified-loader .asdig-tab-loader-spinner,.asdig-section-loader .asdig-tab-loader-spinner{animation:none!important}}
`;
    document.head.append(style);
    const active = new Map();
    let navigationRequests = 0, navigationTimer, navigationStatus;

    function indicator(global, text) {
        const node = document.createElement('div');
        node.className = global ? 'asdig-tab-loader asdig-unified-loader' : 'asdig-section-loader';
        node.setAttribute('role', 'status');
        node.setAttribute('aria-live', 'polite');
        const spinner = document.createElement('span');
        spinner.className = 'asdig-tab-loader-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        const label = document.createElement('span');
        label.className = 'asdig-tab-loader-label';
        label.textContent = global ? 'Loading content' : 'Loading data…';
        node.append(spinner, label);
        return node;
    }

    function startNavigation() {
        if (navigationRequests++ === 0) {
            navigationTimer = setTimeout(() => {
                navigationStatus = indicator(true, 'Loading content');
                document.body.append(navigationStatus);
            }, document.body.dataset.customerRole === 'client' ? 80 : 300);
        }
        let stopped = false;
        return () => {
            if (stopped) return;
            stopped = true;
            if (--navigationRequests === 0) {
                clearTimeout(navigationTimer);
                navigationStatus?.remove();
                navigationStatus = null;
            }
        };
    }

    function tableFor(target) {
        const direct = target?.matches?.('table,thead,tbody,tr') ? target.closest('table') : target?.querySelector?.('table');
        const visible = table => table && (typeof table.getClientRects !== 'function' || table.getClientRects().length > 0);
        if (visible(direct)) return direct;
        const adjacent = target?.parentElement?.querySelector?.('table');
        return visible(adjacent) ? adjacent : null;
    }

    function mountTableIndicator(host, node, table) {
        const saved = ['position', 'min-height', 'overflow', 'overflow-x', 'overflow-y'].map(name => [name, host.style.getPropertyValue(name), host.style.getPropertyPriority(name)]);
        if (getComputedStyle(host).position === 'static') host.style.setProperty('position', 'relative');
        host.style.setProperty('overflow', 'hidden', 'important');
        node.style.setProperty('overflow', 'hidden', 'important');
        node.style.setProperty('min-width', '0', 'important');
        function position() {
            if (!host.isConnected) return;
            const rect = host.getBoundingClientRect();
            const header = table?.tHead?.getBoundingClientRect();
            const headerHeight = header ? Math.max(0, Math.min(host.clientHeight, header.bottom - rect.top)) : 0;
            const minimum = headerHeight + 96;
            if (host.clientHeight < minimum) host.style.setProperty('min-height', minimum + 'px', 'important');
            const available = Math.max(0, Math.min(host.clientHeight, Math.max(0, innerHeight - Math.max(0, rect.top))) - headerHeight);
            node.style.top = ((host.scrollTop || 0) + headerHeight) + 'px';
            node.style.left = (host.scrollLeft || 0) + 'px';
            node.style.right = 'auto';
            node.style.width = host.clientWidth + 'px';
            node.style.bottom = 'auto';
            node.style.height = available + 'px';
        }
        host.append(node);
        position();
        host.addEventListener('scroll', position, {passive: true});
        window.addEventListener('resize', position);
        return () => {
            host.removeEventListener('scroll', position);
            window.removeEventListener('resize', position);
            node.remove();
            for (const [name, value, priority] of saved) {
                if (value) host.style.setProperty(name, value, priority);
                else host.style.removeProperty(name);
            }
        };
    }

    window.asdigContentLoading = (target, text = 'Updating content', options = {}) => {
        if (!target) return () => {};
        const global = options.global === true || options.tab === true;
        const table = global ? null : tableFor(target);
        if (!global && table?.parentElement) target = table.parentElement;
        let entry = active.get(target);
        if (!entry) {
            entry = {count: 0, previousBusy: target.getAttribute('aria-busy'), localCount: 0, node: null, timer: null};
            active.set(target, entry);
            target.setAttribute('aria-busy', 'true');
        }
        entry.count++;
        const stopGlobal = global ? startNavigation() : () => {};
        if (!global && entry.localCount++ === 0) {
            entry.timer = setTimeout(() => {
                if (!target.isConnected) return;
                entry.node = indicator(false, text);
                entry.unmount = mountTableIndicator(target, entry.node, table);
            }, 300);
        }
        let stopped = false;
        return () => {
            if (stopped) return;
            stopped = true;
            stopGlobal();
            if (!global && --entry.localCount === 0) {
                clearTimeout(entry.timer);
                entry.unmount?.();
                entry.unmount = null;
                entry.node = null;
            }
            if (--entry.count === 0) {
                if (entry.previousBusy === null) target.removeAttribute('aria-busy');
                else target.setAttribute('aria-busy', entry.previousBusy);
                active.delete(target);
            }
        };
    };
    window.asdigLoaderTabChanged = (destination, current, keys, defaults = {}) => {
        const next = new URL(destination, location.href), previous = new URL(current, location.href);
        return keys.some(key => (next.searchParams.get(key) || defaults[key] || '') !== (previous.searchParams.get(key) || defaults[key] || ''));
    };
    window.asdigTableLoading = (target, text = 'Updating results') => {
        const table = target?.matches?.('table,thead,tbody,tr') ? target.closest('table') : target?.querySelector?.('table');
        const visible = table && (typeof table.getClientRects !== 'function' || table.getClientRects().length > 0);
        return window.asdigContentLoading(visible ? table.parentElement : target, text, {tab: false});
    };
    if (centeredTabs && window.navigation) {
        let finishNavigation;
        window.navigation.addEventListener('navigate', event => {
            const destination = event.destination;
            if (event.defaultPrevented || event.signal.aborted || destination.sameDocument || event.hashChange || event.downloadRequest !== null || new URL(destination.url).origin !== location.origin) return;
            finishNavigation?.();
            const stop = startNavigation();
            const finish = () => {
                clearTimeout(timeout);
                event.signal.removeEventListener('abort', finish);
                if (finishNavigation !== finish) return;
                finishNavigation = null;
                stop();
            };
            const timeout = setTimeout(finish, 15000);
            finishNavigation = finish;
            event.signal.addEventListener('abort', finish, {once: true});
        });
        window.addEventListener('pagehide', () => finishNavigation?.());
    }
    document.querySelectorAll('.customer-loader-text,.customer-navigation-label,.client-mail-loader-label,.client-db-loader-label,.client-files-label').forEach(label => label.textContent = 'Loading content');
})();

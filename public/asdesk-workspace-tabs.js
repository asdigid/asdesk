(() => {
    'use strict';
    const resellerPages = /^\/admin\/(?:hosting-feature-sets(?:\/(?:create|[1-9][0-9]*\/edit))?|resellers(?:\/(?:ownership|packages|lifecycle|create|[1-9][0-9]*(?:\/(?:edit|settings|lifecycle))?))?)$/;
    const sqlPages = /^\/admin\/sql\/databases$/;
    const backupPages = /^\/admin\/(?:backups(?:\/scheduled(?:\/users)?)?|restore-backup)$/;
    const groups = [
        sqlPages,
        /^\/admin\/security\/(?:scan-overview|login-security|user-monitoring|selinux|process-security|resource-limits|user-limits|malware-scanner|rkhunter|lynis|symlink-scanner|shell-access|ssh-configuration|ssh-keys|ssh-login-manager|firewall-rules|modsecurity|access-rules|ssl-certificates|firewall-overview|csf-firewall)$/,
        /^\/admin\/asdig-settings(?:\/(?:general|api-manager|themes-languages))?$/,
        /^\/admin\/(?:asdig-settings\/(?:ip-manager|ip-nat)|network-configuration)$/,
        /^\/admin\/(?:server-settings|date-time|disk-quota|root-password)$/,
        /^\/admin\/(?:file-manager|sftp-accounts|disk-usage)$/,
        /^\/admin\/(?:web-server|workspaces\/monitoring)$/,
        /^\/admin\/(?:account-limits|packages(?:\/(?:create|[1-9][0-9]*\/edit))?)$/,
        /^\/admin\/(?:startup-services|service-monitor(?:\/(?:monit|terminal|shell-commands|screen-sessions))?)$/,
        resellerPages,
        /^\/admin\/(?:maintenance-mode|reboot-server)$/,
        backupPages,
        /^\/admin\/(?:root-crontab|user-crontabs)$/,
        /^\/admin\/dns\/zones(?:\/(?:[1-9][0-9]*|create|configuration|nameservers|secondary|cluster|advanced|providers|external))?$/,
    ];
    const allowedScripts = new Set([
        '/asdesk-service-monitor.js', '/asdesk-service-tools.js', '/asdesk-web-terminal.js',
        '/asdesk-dnf-dialog.js', '/asdesk-crontab.js',
        '/asdesk-sql-workspace-navigation.js', '/asdesk-sql-bulk.js',
        '/asdesk-modsecurity-install-modal.js',
        '/asdesk-modsecurity-site-status.js',
        '/asdesk-ssl-certificates.js', '/asdesk-security-scan-overview.js', '/asdesk-firewall-overview.js', '/asdesk-csf-install-guide.js',
        '/asdesk-settings-check.js', '/asdesk-server-settings.js', '/asdesk-date-time.js',
        '/asdesk-file-server-launcher.js', '/asdesk-disk-usage.js', '/asdesk-backup-history.js', '/asdesk-backup-delete.js',
        '/asdesk-backup-create.js', '/asdesk-backup-restore.js', '/asdesk-dns-manager.js',
        '/asdesk-bind-editor.js', '/asdesk-dns-advanced.js', '/asdesk-dns-checker.js', '/asdesk-dns-zone-delete.js', '/asdesk-dns-restore.js', '/asdesk-web-server.js', '/asdesk-live-inventory.js', '/asdesk-live-monitor.js', '/asdesk-monitoring-reports.js', '/asdesk-web-conf-editor.js', '/asdesk-web-site-progress.js', '/asdesk-disk-quota.js',
    ]);
    const accountPickers = {
        '/admin/user-crontabs': '[data-user-crontab-picker]',
        '/admin/security/ssh-keys': '[data-ssh-key-account-picker]',
    };
    const resellerFilter = '[data-reseller-package-filter], [data-reseller-lifecycle-filter]';
    const main = () => document.getElementById('main-content');
    const group = groups.find(pattern => pattern.test(location.pathname));
    if (!group || !main() || !window.fetch || !AbortSignal.any) return;

    let lifetime = new AbortController();
    let activeURL = new URL(location.href);
    let pending;
    let mounting = false;
    let dnsListURL;
    const dnsList = '/admin/dns/zones';
    window.asdigWorkspaceSignal = () => lifetime.signal;

    function status(message) {
        let note = main().querySelector('[data-workspace-tab-error]');
        if (!note) {
            note = document.createElement('p');
            note.dataset.workspaceTabError = '';
            note.className = 'mb-4 text-sm text-red-700';
            note.setAttribute('role', 'alert');
            main().prepend(note);
        }
        note.textContent = message;
    }

    function canLeave(push) {
        const dialog = document.querySelector('dialog[open]');
        const allowed = !mounting && !dialog && document.dispatchEvent(new Event('asdig-workspace-leave', {cancelable: true}));
        if (!allowed) {
            if (!push && location.href !== activeURL.href) history.pushState(null, '', activeURL.href);
            if (!mounting && !dialog) status('Finish or discard the current changes before switching tabs.');
        }
        return allowed;
    }

    async function navigate(url, push, {searchForm, notice, tabNavigation = false} = {}) {
        if (!canLeave(push)) return;
        if (push) activeURL = new URL(location.href);
        if (activeURL.pathname === dnsList) dnsListURL = activeURL;
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        const current = main();
        current.querySelector('[data-workspace-tab-error]')?.remove();
        const tabs = [...current.querySelectorAll('[data-workspace-tabs], [data-workspace-sections], [data-asdig-settings] > nav, nav[aria-label="Networking tabs"]')].filter(nav => nav.querySelector('a[href]')).at(-1);
        const slot = tabs ? document.createElement('div') : null;
        if (slot) tabs.after(slot);
        const stopLoader = window.asdigContentLoading?.(slot || current, 'Loading tab…', {tab: tabNavigation}) || (() => {});
        const finish = () => { stopLoader(); slot?.remove(); };
        try {
            const response = await fetch(url.href, {
                credentials: 'same-origin', cache: 'no-store',
                headers: {Accept: 'text/html'}, signal: controller.signal,
            });
            if (pending !== controller) return;
            if (response.redirected) {
                const destination = new URL(response.url);
                if (destination.origin === location.origin && /^\/admin\/(?:login|mfa)\/?$/.test(destination.pathname)) {
                    location.assign(url.href);
                    return;
                }
            }
            if (response.redirected || !response.ok) throw Error('The tab could not be loaded. Check your session and retry.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.getElementById('main-content');
            if (!next?.querySelector('h1')) throw Error('The server returned an unexpected workspace.');
            const scripts = [...next.querySelectorAll('script')].flatMap(script => {
                const value = script.getAttribute('src');
                script.remove();
                if (!value) return [];
                const source = new URL(value, url);
                if (!allowedScripts.has(source.pathname) && !/^\/asdesk-module-assets\/[a-z][a-z0-9-]*\/[A-Za-z0-9][A-Za-z0-9._-]*$/.test(source.pathname)) return [];
                return [source.pathname + source.search];
            });
            if (pending !== controller) return;
            if (searchForm && [...new FormData(searchForm)].some(([key, value]) => value !== (url.searchParams.get(key) || ''))) return;
            if (!canLeave(push)) return;
            mounting = true;
            lifetime.abort();
            lifetime = new AbortController();
            if (!tabNavigation) finish();
            const field = searchForm?.contains(document.activeElement) ? document.activeElement.name : null;
            current.replaceWith(next);
            enableSshAccountSearch();
            if (push && url.href !== location.href) history.pushState(null, '', url.href);
            activeURL = url;
            document.title = page.title;
            const breadcrumb = document.querySelector('[data-workspace-breadcrumb]');
            const nextBreadcrumb = page.querySelector('[data-workspace-breadcrumb]');
            if (breadcrumb && nextBreadcrumb) breadcrumb.textContent = nextBreadcrumb.textContent;
            for (const source of scripts) {
                await new Promise((resolve, reject) => {
                    const script = document.createElement('script');
                    script.src = source;
                    script.onload = () => { script.remove(); resolve(); };
                    script.onerror = () => { script.remove(); reject(Error('A tab control failed to load. Reload this tab.')); };
                    document.head.append(script);
                });
            }
            const search = field ? next.querySelector([resellerFilter, ...Object.values(accountPickers)].join(', '))?.elements.namedItem(field) : null;
            const destinationTab = [...next.querySelectorAll('nav a[aria-current="page"]')].find(link => link.href === url.href);
            const selected = search || destinationTab || next.querySelector('nav [aria-current="page"]') || next.querySelector('h1');
            if (!selected.hasAttribute('href')) selected.tabIndex = -1;
            selected.focus({preventScroll: true});
            if (search?.type === 'search') {
                const value = search.value;
                search.value = '';
                search.value = value;
            }
            if (notice) {
                const message = document.createElement('p');
                message.className = 'mb-4 text-sm text-emerald-800';
                message.setAttribute('role', 'status');
                message.textContent = notice;
                const tabs = next.querySelector('[data-workspace-tabs]');
                if (tabs) tabs.after(message);
                else next.prepend(message);
            }
            if (push && !searchForm) window.scrollTo(0, 0);
        } catch (error) {
            if (pending !== controller) return;
            if (!push && location.href !== activeURL.href) history.pushState(null, '', activeURL.href);
            status(error.name === 'AbortError' ? 'The tab request timed out. Select the tab again to retry.' : error.message);
        } finally {
            clearTimeout(timeout);
            finish();
            if (pending === controller) {
                pending = null;
                mounting = false;
            }
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest?.('#main-content a[href]');
        if (!link || link.hasAttribute('data-dns-manage') || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        let url = new URL(link.getAttribute('href'), location.href);
        if (url.origin !== location.origin || !group.test(url.pathname) || link.hasAttribute('download') || link.target && link.target !== '_self') return;
        const backupNavigation = group === backupPages;
        const packageNavigation = group === resellerPages && link.closest('[data-reseller-package-list]')
            && !link.hasAttribute('data-reseller-modal');
        const lifecycleNavigation = group === resellerPages
            && link.closest('[data-reseller-lifecycle-link], [data-reseller-lifecycle-pages]');
        const dnsNavigation = group.test(dnsList) && url.pathname !== location.pathname
            && (link.closest('[data-workspace-tabs]') || url.pathname === dnsList || /^\/admin\/dns\/zones\/[1-9][0-9]*$/.test(url.pathname));
        if (group === resellerPages && !packageNavigation && !lifecycleNavigation && !link.closest('[data-workspace-tabs]')) return;
        if (!link.closest('nav') && !link.hasAttribute('data-security-tool-link') && !dnsNavigation && !packageNavigation && !lifecycleNavigation && !backupNavigation) return;
        event.preventDefault();
        if (dnsNavigation && url.pathname === dnsList && !url.search && dnsListURL) url = dnsListURL;
        if (url.href !== location.href) void navigate(url, true, {tabNavigation: Boolean(link.closest('nav'))});
    });
    if (group === resellerPages) {
        document.addEventListener('asdig-reseller-refresh', event => { void navigate(new URL(location.href), false, {notice: event.detail}); });
        let resellerFilterTimer;
        document.addEventListener('input', event => {
            const form = event.target.closest?.(resellerFilter);
            if (!form || event.target.type !== 'search') return;
            clearTimeout(resellerFilterTimer);
            resellerFilterTimer = setTimeout(() => {
                if (form.isConnected) filterResellers(form);
            }, 300);
        });
        document.addEventListener('change', event => {
            const form = event.target.closest?.(resellerFilter);
            if (!form || !event.target.matches('select')) return;
            clearTimeout(resellerFilterTimer);
            filterResellers(form);
        });
        document.addEventListener('submit', event => {
            if (!event.target.matches(resellerFilter)) return;
            event.preventDefault();
            clearTimeout(resellerFilterTimer);
            filterResellers(event.target);
        });
    }

    function enableSshAccountSearch() {
        const picker = main().querySelector(accountPickers['/admin/security/ssh-keys']);
        const field = picker?.querySelector('[data-ssh-account-search-field]');
        if (!field || !field.hidden) return;

        const input = field.querySelector('input');
        const select = picker.elements.account;
        const placeholder = select.options[0];
        const accounts = Array.from(select.options).slice(1);
        const submit = picker.querySelector('button');
        const status = picker.querySelector('[data-ssh-account-search-status]');

        input.addEventListener('input', () => {
            const query = input.value.trim().toLowerCase();
            const matches = accounts.filter(option => option.textContent.toLowerCase().includes(query));
            const selected = select.value;

            select.replaceChildren(placeholder, ...matches);
            select.value = matches.some(option => option.value === selected) ? selected : '';
            submit.disabled = matches.length === 0;
            status.hidden = query === '';
            status.textContent = matches.length === 0
                ? 'No matching accounts.'
                : matches.length + (matches.length === 1 ? ' matching account.' : ' matching accounts.');
        });
        field.hidden = false;
    }

    enableSshAccountSearch();

    document.addEventListener('submit', event => {
        const picker = accountPickers[activeURL.pathname];
        const form = event.target;
        if (event.defaultPrevented || !picker || !form.matches(picker)) return;
        const url = new URL(form.action);
        if (url.origin !== location.origin || url.pathname !== activeURL.pathname) return;

        event.preventDefault();
        url.searchParams.set('account', new FormData(form).get('account'));
        void navigate(url, true, {searchForm: form, tabNavigation: true});
    });

    document.addEventListener('asdig-csf-refresh', event => {
        if (activeURL.pathname !== '/admin/security/csf-firewall') return;
        event.preventDefault();
        void navigate(new URL(activeURL.pathname, location.origin), false);
    });

    function filterResellers(form) {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) {
            if (value) url.searchParams.set(key, value);
        }
        void navigate(url, true, {searchForm: form});
    }

    window.addEventListener('popstate', () => {
        const url = new URL(location.href);
        if (group === sqlPages && group.test(url.pathname)) {
            const engine = url.searchParams.get('engine') || 'mysql';
            const currentEngine = activeURL.searchParams.get('engine') || 'mysql';
            if (engine === 'mysql' && currentEngine === 'mysql' && main().querySelector('[data-sql-ajax="ready"]')) {
                activeURL = url;
            } else if (url.href !== activeURL.href) {
                void navigate(url, false, {tabNavigation: true});
            }
            return;
        }
        const sslTabChanged = url.pathname === '/admin/security/ssl-certificates' && url.search !== activeURL.search;
        const webTabChanged = group.test('/admin/web-server') && url.searchParams.get('tab') !== activeURL.searchParams.get('tab');
        const modsecurityTabChanged = url.pathname === '/admin/security/modsecurity' && url.searchParams.get('view') !== activeURL.searchParams.get('view');
        const selectedAccountChanged = Object.hasOwn(accountPickers, url.pathname)
            && url.searchParams.get('account') !== activeURL.searchParams.get('account');
        if (group.test(url.pathname) && (url.pathname !== activeURL.pathname || selectedAccountChanged || sslTabChanged || webTabChanged || modsecurityTabChanged || group === resellerPages && url.search !== activeURL.search || group.test('/admin/disk-usage') && url.search !== activeURL.search)) {
            void navigate(url, false, {tabNavigation: !selectedAccountChanged || url.pathname === '/admin/security/ssh-keys'});
        }
    });
})();

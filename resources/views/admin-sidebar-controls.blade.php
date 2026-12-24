<style>
    #desktop-sidebar #desktop-sidebar-toggle { display: none !important; }
    @media(max-width:900px) { .asdig-workspace > header #desktop-sidebar-toggle { display:none!important; } }
    @media(min-width:901px) {
        .asdig-workspace > header #desktop-sidebar-toggle { display:inline-flex!important; position:static!important; align-items:center;justify-content:center;flex-shrink:0;width:32px;height:32px;padding:5px; }
        .asdig-workspace > header #desktop-sidebar-toggle svg {width:18px;height:18px;}
        #desktop-sidebar .asdig-sidebar-brand-row {padding-right:0;}
        html[data-sidebar="collapsed"] #desktop-sidebar .asdig-brand-icon {display:block;}
        html[data-sidebar="collapsed"] #desktop-sidebar .asdig-brand {width:100%;justify-content:center;padding:.875rem 0!important;gap:0;}
    }

    @media (min-width: 901px) {
        /* Match the client panel's desktop breakpoint without rebuilding Vite. */
        #desktop-sidebar { display: flex !important; }
        html:not([data-sidebar="collapsed"]) #desktop-sidebar { width: var(--asdig-sidebar-width, 14.5rem); }
        html:not([data-sidebar="collapsed"]) .asdig-workspace { padding-left: var(--asdig-sidebar-width, 14.5rem); }
        html[data-sidebar="collapsed"] #desktop-sidebar { width: 5rem; }
        html[data-sidebar="collapsed"] #desktop-sidebar .asdig-sidebar-children { display: none; }
        .asdig-workspace > header button[aria-controls="mobile-navigation"],
        #mobile-navigation { display: none !important; }

        html[data-sidebar="collapsed"] .asdig-sidebar { width: 5rem; }
        html[data-sidebar="collapsed"] .asdig-workspace { padding-left: 5rem; }
        html[data-sidebar="collapsed"] .asdig-sidebar .asdig-nav-label,
        html[data-sidebar="collapsed"] .asdig-sidebar .asdig-nav-planned,
        html[data-sidebar="collapsed"] .asdig-sidebar .asdig-sidebar-note { display: none; }
        html[data-sidebar="collapsed"] .asdig-sidebar .asdig-brand { padding-left: 1.25rem; padding-right: 1.25rem; }
        html[data-sidebar="collapsed"] .asdig-sidebar .asdig-nav-link { justify-content: center; gap: 0; }
        html[data-sidebar="collapsed"] .asdig-collapse-icon { transform: rotate(180deg); }
    }
</style>
<script>
    (() => {
        const storageKey = 'asdig.sidebar.collapsed';
        try {
            if (localStorage.getItem(storageKey) === 'true') {
                document.documentElement.dataset.sidebar = 'collapsed';
            }
        } catch (error) {
            // Navigation still works when browser storage is unavailable.
        }
        document.addEventListener('DOMContentLoaded', () => {
            const toggle = document.getElementById('desktop-sidebar-toggle');
            if (!toggle) return;
            toggle.innerHTML = '<svg class="asdig-collapse-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';
            const headerLeft = document.querySelector('.asdig-workspace > header > div > div:first-child');
            if(headerLeft) headerLeft.prepend(toggle);

            const desktop = window.matchMedia('(min-width: 901px)');
            const synchronizeViewport = () => {
                const mobile = document.getElementById('mobile-navigation');
                if (desktop.matches && mobile?.open) {
                    mobile.close();
                    toggle.focus({preventScroll:true});
                }
            };
            desktop.addEventListener('change', synchronizeViewport);
            synchronizeViewport();
            const synchronize = () => {
                const collapsed = document.documentElement.dataset.sidebar === 'collapsed';
                toggle.setAttribute('aria-expanded', String(!collapsed));
                toggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
                toggle.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
            };
            synchronize();
            toggle.addEventListener('click', () => {
                const collapsed = document.documentElement.dataset.sidebar !== 'collapsed';
                document.documentElement.dataset.sidebar = collapsed ? 'collapsed' : 'expanded';
                try { localStorage.setItem(storageKey, String(collapsed)); } catch (error) {}
                synchronize();
            });
        });
    })();
</script>

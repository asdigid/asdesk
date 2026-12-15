<style>
#cm-root #cm-metrics .cm-metric {
    font-size: 16px;
    line-height: 1.4;
    color: var(--customer-accent);
}
html[data-client-theme="dark"] #cm-root .cm-note {
    color: var(--customer-muted);
}
body[data-customer-role="client"] .customer-content .client-db-tool-launch {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 14px;
    border: 1px solid var(--customer-border);
    border-radius: 6px;
    background-color: var(--color-surface);
    color: var(--color-text);
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content .client-db-tool-launch {
    background-color: var(--color-surface) !important;
    color: var(--color-text) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content .client-db-tool-launch:is(:hover, :focus-visible),
body[data-customer-role="client"] .customer-content .client-db-tool-launch:is(:hover, :focus-visible) {
    background-color: var(--customer-soft) !important;
    border-color: var(--customer-accent) !important;
}
body[data-customer-role="client"] .customer-content .client-db-tool-launch:focus-visible {
    outline: 2px solid var(--customer-accent);
    outline-offset: 2px;
}

.customer-topbar [data-client-appearance-form] {
    display: flex;
    align-items: center;
    gap: 6px;
    position: relative;
}
.customer-topbar [data-client-appearance-form] select {
    padding: 5px;
    font-size: 12px;
    max-width: 90px;
}
.customer-topbar .customer-language-select{position:relative}
.customer-topbar .customer-language-select select{appearance:none!important;padding-inline-end:1.5rem}
.customer-topbar .customer-language-select svg{position:absolute;right:.375rem;top:50%;transform:translateY(-50%) rotate(90deg);pointer-events:none}
.customer-topbar [data-client-theme-toggle] {
    position: relative;
    display: grid;
    place-items: center;
    min-width: 36px;
    min-height: 36px;
    padding: 6px;
}
.customer-theme-tooltip{display:none;position:absolute;inset:calc(100% + 4px) 0 auto auto;z-index:2;white-space:nowrap;padding:4px 8px;border:1px solid var(--customer-border);border-radius:6px;background:var(--customer-soft);color:var(--customer-muted)}
[data-client-theme-toggle]:is(:hover,:focus-visible) .customer-theme-tooltip{display:block}
.customer-topbar [data-client-theme-toggle] svg { display: block; width: 18px; height: 18px; }
.client-lamp-lit { color: var(--color-warning); }
@supports (appearance: base-select) and selector(::picker(select)) {
    body[data-customer-role="client"] select:not([multiple]):is(:not([size]), [size="1"]),
    body[data-customer-role="client"] select:not([multiple]):is(:not([size]), [size="1"])::picker(select) {
        appearance: base-select;
    }
    body[data-customer-role="client"] select::picker(select) {
        background: var(--color-surface);
        color: var(--color-text);
        border: 1px solid var(--customer-border);
        border-radius: 8px;
    }
    html[data-client-theme="dark"] body[data-customer-role="client"] select::picker(select) {
        background: var(--customer-table-surface, var(--color-surface));
        color: var(--color-text);
    }
    body[data-customer-role="client"] select option:checked {
        background: var(--customer-soft);
        color: var(--customer-accent);
    }
    body[data-customer-role="client"] select option:is(:hover, :focus-visible):not(:disabled) {
        background: var(--customer-soft);
        color: var(--customer-accent);
        outline: none;
    }
}
.customer-topbar [data-client-appearance-status] {
    position: absolute;
    top: 100%;
    right: 0;
    width: max-content;
    max-width: 220px;
    padding: 8px;
    background: Canvas;
    color: CanvasText;
}
@media (max-width: 900px) {
    body[data-customer-role="client"] .customer-topbar { gap: 6px; }
    .customer-topbar .customer-breadcrumb strong {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
}

html[data-client-theme="dark"] { color-scheme: dark; }
html[data-client-theme="dark"] body[data-customer-role="client"] {
    background: var(--color-bg);
    color: var(--color-text);
}
html[data-client-theme="dark"] body[data-customer-role="client"] :is(
    .customer-sidebar, .customer-topbar, .customer-workspace-switch,
    .customer-content section, .customer-content dialog,
    .customer-content input, .customer-content select, .customer-content textarea,
    .customer-content button, .customer-menu-toggle, .customer-sidebar-collapse,
    .customer-content thead, .customer-content th
):not(:where(#file-workspace dialog[data-editor-size], #file-workspace dialog[data-editor-size] *)) {
    background-color: var(--color-surface) !important;
    border-color: var(--customer-border) !important;
    color: var(--color-text) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content .client-mail-filters {
    background-color: transparent !important;
    border-color: var(--customer-border) !important;
}
html[data-client-theme="dark"] #cft-root .cft-note {
    color: var(--customer-muted);
}
html[data-client-theme="dark"] #cft-root #cft-log {
    background-color: var(--customer-table-surface);
    color: inherit;
    box-shadow: inset 0 0 0 1px var(--customer-border);
}
html[data-client-theme="dark"] #cm-root .cm-cron-preview {
    background-color: var(--customer-table-surface);
    border-color: var(--customer-border);
    color: inherit;
}
html[data-client-theme="dark"] #cft-root .cft-alert {
    background-color: var(--color-surface-subtle);
    border-color: var(--color-border);
    color: var(--color-text);
}
html[data-client-theme="dark"] #cft-root #cft-status {
    background-color: var(--customer-table-surface);
    border-color: var(--customer-border);
    color: var(--customer-muted);
}
html[data-client-theme="dark"] #cft-root #cft-status[data-state="ready"] {
    background-color: var(--color-surface-subtle);
    border-color: var(--color-border);
    color: var(--color-text);
}
html[data-client-theme="dark"] #cft-root #cft-status[data-state="loading"] {
    background-color: var(--color-surface-subtle);
    border-color: var(--color-border);
    color: var(--color-text);
}
html[data-client-theme="dark"] #cft-root #cft-status[data-state="error"] {
    background-color: var(--color-surface-subtle);
    border-color: var(--color-border);
    color: var(--color-text);
}
html[data-client-theme="dark"] #cft-root .cft-error {
    color: var(--color-text);
}
html[data-client-theme="dark"] #file-workspace .asdig-file-browser {
    background-color: var(--customer-table-surface);
    border-color: var(--customer-border);
}
html[data-client-theme="dark"] #file-workspace :is(
    .asdig-file-top, .asdig-file-toolbar, .asdig-file-address-row, .asdig-file-address-row nav,
    .asdig-file-grid > aside, .asdig-file-main, .asdig-file-scroll, .asdig-file-scroll table,
    .asdig-file-footer, .asdig-file-address-suggestions, .asdig-file-menu
) {
    background-color: var(--customer-table-surface);
    border-color: var(--customer-border);
    color: var(--color-text);
}
html[data-client-theme="dark"] #file-workspace section.asdig-file-favorites {
    background-color: transparent !important;
    border-color: var(--customer-border) !important;
}
html[data-client-theme="dark"] #file-workspace .asdig-file-favorites h2 {
    color: var(--color-text);
}
html[data-client-theme="dark"] #file-workspace .asdig-file-favorites p {
    color: var(--customer-muted);
}
html[data-client-theme="dark"] #file-workspace :is(
    .asdig-file-tree-item, .asdig-file-favorite-row, .asdig-file-crumbs, .asdig-file-scroll
) button {
    background-color: transparent !important;
}
html[data-client-theme="dark"] #file-workspace .asdig-file-tree-item:has(button[aria-current]),
html[data-client-theme="dark"] #file-workspace .asdig-file-tree-item button[aria-current],
html[data-client-theme="dark"] #file-workspace :is(.asdig-file-tree-item, .asdig-file-crumbs, .asdig-file-favorite-row) button:is(:hover, :focus-visible):not(:disabled),
html[data-client-theme="dark"] #file-workspace .asdig-file-toolbar button:is(:hover, :focus-visible):not(:disabled) {
    background-color: var(--customer-soft) !important;
    color: var(--customer-accent) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content .client-mail .client-mail-filters .client-mail-reset {
    display: inline-flex;
    justify-content: center;
    border: 1px solid var(--customer-border);
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content a:is(
    .client-domain-filter-reset, .client-db-reset, .client-filter-reset, .client-mail-reset, .client-mail-export
) {
    background-color: var(--color-surface) !important;
    border-color: var(--customer-border) !important;
    color: var(--color-text) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content a:is(
    .client-domain-filter-reset, .client-db-reset, .client-filter-reset, .client-mail-reset, .client-mail-export
):is(:hover, :focus-visible) {
    background-color: var(--color-row-hover) !important;
    border-color: var(--customer-accent) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content a:is(
    .client-domain-filter-reset, .client-db-reset, .client-filter-reset, .client-mail-reset, .client-mail-export
):focus-visible {
    outline: 2px solid var(--customer-accent);
    outline-offset: 2px;
}
html[data-client-theme="dark"] .customer-content .cs-primary {
    background-color: var(--color-primary) !important;
    color: var(--color-on-primary) !important;
}
html[data-client-theme="dark"] :is(.customer-brand, .customer-breadcrumb strong, .customer-sidebar nav a, .customer-sidebar nav summary) {
    color: var(--color-text) !important;
}
html[data-client-theme="dark"] .customer-sidebar nav :is(a, summary)[aria-current] {
    color: var(--customer-accent) !important;
}
html[data-client-theme="dark"] :is(.cs-card p, .customer-brand small, .customer-topbar-user small) {
    color: var(--customer-muted);
}
html[data-client-theme="dark"] body[data-customer-role="client"] :is(
    .customer-content label, .customer-sidebar .customer-planned-item
) {
    color: var(--customer-muted) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content :is(tbody tr, .asdig-trash-row) {
    background-color: var(--customer-table-surface) !important;
    color: var(--color-text) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content :is(tbody tr, .asdig-trash-row):nth-child(even) {
    background-color: var(--color-surface-subtle) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content tbody tr:is([data-selected], [data-highlighted], [aria-selected="true"]) {
    background-color: var(--color-active-bg) !important;
}
html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content tbody td {
    background-color: transparent !important;
    border-color: var(--customer-border) !important;
    color: inherit !important;
}
/* Highlight the entire row even when a workspace sets cell backgrounds. */
@media (hover: hover) {
    body[data-customer-role="client"] .customer-content tbody tr:hover,
    body[data-customer-role="client"] .customer-content tbody tr:hover > :is(td, th) {
        background-color: var(--color-row-hover) !important;
    }
    html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content tbody tr:hover,
    html[data-client-theme="dark"] body[data-customer-role="client"] .customer-content tbody tr:hover > :is(td, th) {
        background-color: var(--color-row-hover) !important;
    }
}
</style>
<script>
(() => {
    const root = document.documentElement;
    const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
    let theme = @json(request()->attributes->get('asdig_client_theme'));
    const apply = () => {
        const effectiveTheme = theme === 'system' ? (systemTheme.matches ? 'dark' : 'light') : theme;
        root.dataset.clientTheme = effectiveTheme;
        const lamp = document.querySelector('[data-client-theme-toggle]');
        if (!lamp) return;
        const dark = effectiveTheme === 'dark';
        lamp.title = dark ? lamp.dataset.titleLight : lamp.dataset.titleDark;
        lamp.setAttribute('aria-label', lamp.title);
        lamp.setAttribute('aria-pressed', String(dark));
        lamp.querySelector('[data-client-lamp-on]').hidden = !dark;
        lamp.querySelector('[data-client-lamp-off]').hidden = dark;
        lamp.hidden = false;
    };
    apply();
    systemTheme.addEventListener('change', apply);

    document.addEventListener('DOMContentLoaded', () => {
        const forms = [...document.querySelectorAll('[data-client-appearance-form]')];
        const language = root.lang;
        let saving = false;
        apply();

        const save = async form => {
            if (saving) return;
            saving = true;
            const values = new FormData(form);
            const status = form.querySelector('[data-client-appearance-status]');
            const controls = forms.flatMap(item => [...item.querySelectorAll('select, button')]);
            controls.forEach(control => { control.disabled = true; });
            status.hidden = true;

            try {
                const response = await fetch(form.getAttribute('action'), {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: values,
                });
                if (!response.ok) throw new Error(form.dataset.error);
                const result = await response.json();
                theme = values.get('client_theme');
                apply();

                if (language !== values.get('client_language')) {
                    location.reload();
                    return;
                }
                status.textContent = result.message;
                status.hidden = form.dataset.quick === 'true';
            } catch {
                status.textContent = form.dataset.error;
                status.hidden = false;
            } finally {
                forms.forEach(item => {
                    item.elements.client_theme.value = theme;
                    item.elements.client_language.value = language;
                });
                controls.forEach(control => { control.disabled = false; });
                saving = false;
            }
        };

        forms.forEach(form => {
            form.addEventListener('submit', event => {
                event.preventDefault();
                save(form);
            });
            if (form.dataset.quick === 'true') {
                form.addEventListener('change', () => save(form));
                form.querySelector('[data-client-theme-toggle]')?.addEventListener('click', () => {
                    if (saving) return;
                    form.elements.client_theme.value = root.dataset.clientTheme === 'dark' ? 'light' : 'dark';
                    save(form);
                });
            }
        });
    });
})();
</script>

<!doctype html><html lang="{{ app()->getLocale() }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>File Manager · ASDIG Panel for Client</title>
@include('asdesk-color-tokens')
@vite(['resources/css/app.css','resources/js/app.js'])
@include('customer-workspace-assets')
<style>
    .asdig-file-page { margin:0; background:#f1f5f9; color:#0f172a; }
    .asdig-file-page dialog { width:min(900px, calc(100% - 2rem)); max-height:90vh; overflow:auto; border:1px solid #cbd5e1; border-radius:8px; margin:auto; }
    .asdig-file-page dialog::backdrop { background:#0f172a66; }
    .asdig-file-browser { border:1px solid #dbe4ee; border-radius:8px; overflow:hidden; background:white; font-size:.875rem; }
    .asdig-file-top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem 1rem; background:var(--asdig-accent); color:white; padding:.4rem .75rem; }
    .asdig-file-controls { display:flex; align-items:center; flex-wrap:wrap; gap:.25rem; }
    .asdig-file-controls .asdig-header-icon { position:relative; display:inline-grid; place-items:center; width:1.85rem; height:1.85rem; border-radius:4px; color:white; }
    .asdig-header-icon:hover, .asdig-header-icon:focus-visible { background:#ffffff24; }
    .asdig-header-icon[aria-pressed=true] { background:#ffffff24; color:#fde68a; }
    .asdig-header-icon[aria-pressed=true]::after { content:''; position:absolute; inset:.2rem .2rem auto auto; width:.35rem; height:.35rem; border-radius:50%; background:#fbbf24; }
    .asdig-header-icon svg { width:1.05rem; height:1.05rem; fill:none; stroke:currentColor; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-address-row { display:flex; align-items:center; flex-wrap:wrap; gap:.5rem; padding:.4rem .65rem; border-bottom:1px solid #dbe4ee; background:#fff; font-size:.75rem; }
    .asdig-file-address-row nav, .asdig-file-address { flex:1 1 17rem; min-width:0; }
    .asdig-file-address-row label { flex:0 1 16rem; min-width:0; }
    .asdig-file-address-row input, .asdig-file-address-row nav { width:100%; min-width:0; border:1px solid #cbd5e1; border-radius:4px; background:#fff; padding:.3rem .5rem; }
    .asdig-file-address-row nav { display:flex; align-items:center; gap:.25rem; padding:.15rem .35rem; }
    .asdig-file-crumbs { display:flex; align-items:center; gap:.15rem; overflow:auto; flex:1; white-space:nowrap; cursor:text; }
    .asdig-file-crumbs :is(button,span) { padding:.2rem .3rem; }
    .asdig-file-crumbs .asdig-file-crumb-divider { padding:0; color:#64748b; }
    .asdig-file-crumbs button { cursor:pointer; }
    .asdig-file-crumbs [aria-current] { cursor:text; }
    .asdig-file-crumbs [aria-current] { font-weight:600; }
    .asdig-file-crumbs button:hover, .asdig-file-favorite:hover { background:var(--asdig-accent-soft); }
    .asdig-file-address-row .asdig-file-favorite { flex:none; }
    .asdig-file-favorite[aria-pressed=true] svg { fill:#fbbf24; }
    .asdig-file-favorite[aria-pressed=true] { color:#92400e; background:#fef3c7; }
    .asdig-file-favorites { flex:none; padding-bottom:.5rem; border-bottom:1px solid #dbe4ee; }
    [data-file-favorites] { min-height:1.5rem; max-height:7rem; overflow:auto; resize:vertical; padding-bottom:.3rem; }
    [data-file-favorites]:has(.asdig-file-favorite-row:nth-child(5)) { height:6rem; }
    @media (min-width:900px) {
        [data-file-favorites] { max-height:40dvh; }
    }
    .asdig-file-favorite-row { display:flex; align-items:center; gap:.35rem; }
    .asdig-file-favorite-row button:first-child { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; text-align:left; }
    .asdig-file-favorite-row button:last-child { padding:.15rem .35rem; }
    .asdig-file-favorites p { font-size:.75rem; color:#475569; }
    .asdig-file-scroll th[aria-sort=ascending] button,
    .asdig-file-scroll th[aria-sort=descending] button { text-decoration:underline; text-underline-offset:.2em; }
    .asdig-file-address[hidden], .asdig-file-menu[hidden] { display:none; }
    .asdig-file-address { display:flex; align-items:center; gap:.4rem; }
    .asdig-file-address-field { position:relative; flex:1; min-width:0; }
    .asdig-file-address-suggestions { position:absolute; z-index:5; inset:calc(100% + .25rem) 0 auto; max-height:15rem; overflow:auto; margin:0; padding:.25rem; list-style:none; background:white; border:1px solid #cbd5e1; border-radius:4px; box-shadow:0 6px 16px #0f172a26; }
    .asdig-file-address-suggestions [role=option] { padding:.3rem .5rem; cursor:pointer; overflow-wrap:anywhere; }
    .asdig-file-address-suggestions [role=option]:hover,
    .asdig-file-address-suggestions [aria-selected=true] { background:var(--color-blue-100); color:#1e3a8a; }
    .asdig-file-address button { white-space:nowrap; font-size:inherit; }
    .asdig-file-address-row nav[hidden] { display:none; }
    .asdig-file-toolbar button:focus-visible, .asdig-trash-dialog button:focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    .asdig-file-toolbar [data-file-action=trash] { color:var(--asdig-accent); background:var(--asdig-accent-soft); }
    .asdig-file-favorite-row button:first-child:hover { background:#e0f2fe; border-radius:4px; }
    .asdig-trash-dialog { max-width:40rem; padding:1rem; }
    .asdig-trash-header, .asdig-trash-row { display:flex; align-items:center; justify-content:space-between; gap:.65rem; }
    .asdig-trash-header h2 { font-weight:600; }
    .asdig-trash-path, .asdig-trash-row small { color:#475569; font-size:.75rem; overflow-wrap:anywhere; }
    .asdig-trash-list { max-height:50dvh; overflow:auto; margin-top:.65rem; }
    .asdig-trash-row { flex-wrap:wrap; padding:.5rem; border-bottom:1px solid #e2e8f0; }
    .asdig-trash-row:nth-child(odd) { background:#f8fafc; }
    .asdig-trash-row strong { display:block; overflow-wrap:anywhere; font-size:.8125rem; }
    .asdig-trash-row > div:first-child { flex:1 1 10rem; min-width:0; }
    .asdig-trash-dialog button { padding:.25rem .45rem; border:1px solid #cbd5e1; border-radius:4px; font-size:.75rem; }
    .asdig-trash-dialog button:hover:not(:disabled) { background:#e0f2fe; }
    .asdig-trash-dialog [data-permanent] { color:#991b1b; }
    .asdig-trash-dialog button:disabled { opacity:.5; }
    .asdig-file-menu { position:fixed; z-index:30; min-width:10rem; max-height:calc(100vh - .5rem); overflow:auto; padding:.2rem; border:1px solid #dbe4ee; border-radius:6px; background:#fff; box-shadow:0 5px 18px #0f172a22; font:400 .75rem/1.2 system-ui,sans-serif; }
    .asdig-file-menu button { display:flex; align-items:center; gap:.5rem; width:100%; min-height:1.55rem; padding:.2rem .45rem; border-radius:3px; color:#0f172a; text-align:left; text-decoration:none; }
    .asdig-file-menu button:is(:hover,:focus-visible) { background:#edf5ff; text-decoration:none; }
    .asdig-file-menu button:focus-visible { outline:1px solid var(--color-blue-300); outline-offset:-1px; }
    .asdig-file-menu svg { width:.875rem; height:.875rem; flex:none; fill:none; stroke:#475569; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-menu hr { margin:.15rem .25rem; border:0; border-top:1px solid #e2e8f0; }
    .asdig-file-grid { display:grid; min-height:calc(100vh - 10rem); }
    .asdig-file-grid > aside { display:flex; flex-direction:column; min-height:0; background:#f8fafc; border-bottom:1px solid #dbe4ee; padding:.75rem; max-height:12rem; overflow:hidden; }
    .asdig-file-grid[data-sidebar-collapsed] { grid-template-columns:minmax(0,1fr); }
    .asdig-file-grid[data-sidebar-collapsed] > aside { display:none; }
    .asdig-file-grid > aside nav { flex:1 1 auto; min-height:0; overflow:auto; margin-top:.5rem; }
    .asdig-file-main { min-width:0; }
    .asdig-file-toolbar { display:flex; flex-wrap:wrap; gap:.35rem; padding:.35rem .55rem; background:#f8fafc; border-bottom:1px solid #dbe4ee; }
    .asdig-file-toolbar button[hidden], .asdig-file-toolbar-group:not(:has(button:not([hidden]))) { display:none; }
    .asdig-file-toolbar > [data-file-toolbar] { display:contents; }
    .asdig-file-toolbar-group { display:flex; align-items:center; gap:.35rem; padding-inline:.45rem; border-inline-end:1px solid #dbe4ee; }
    .asdig-file-toolbar-group:last-of-type { border-inline-end:0; }
    .asdig-file-toolbar button { border:1px solid #cbd5e1; border-radius:5px; width:2.1rem; height:2.1rem; padding:0; background:white; }
    .asdig-file-toolbar button svg { width:1.2rem; height:1.2rem; }
    .asdig-file-toolbar button:hover:not(:disabled) { background:var(--color-blue-100); }
    .asdig-file-toolbar button:disabled { opacity:.45; }
    .asdig-file-scroll { overflow:auto; max-height:65vh; }
    .asdig-file-scroll table { width:100%; min-width:800px; border-collapse:collapse; text-align:left; }
    .asdig-file-scroll :is(th,td) { padding:.35rem .55rem; border-bottom:1px solid #edf2f7; }
    .asdig-file-scroll table.asdig-file-columns-resized { table-layout:fixed; min-width:0; }
    .asdig-file-columns-resized :is(td,th) { overflow-wrap:anywhere; }
    .asdig-file-scroll th:has(.asdig-file-column-resize) { padding-inline-end:.85rem; }
    .asdig-file-column-resize { position:absolute; inset:0 0 0 auto; width:.65rem; cursor:col-resize; touch-action:none; }
    .asdig-file-column-resize::after { content:''; position:absolute; inset:20% 0 20% auto; width:1px; background:#b6c6d6; }
    .asdig-file-column-resize:is(:hover,:focus-visible)::after { width:2px; background:var(--asdig-accent); }
    .asdig-file-column-resize:focus-visible { outline:2px solid var(--asdig-accent); outline-offset:-2px; }
    .asdig-file-scroll th { position:sticky; top:0; background:#eef3f8; color:var(--asdig-accent); font-size:.75rem; }
    .asdig-file-scroll tbody tr:nth-child(odd) { background:#f8fafc; }
    .asdig-file-scroll tbody tr:hover { background:var(--asdig-accent-soft); }
    .asdig-file-scroll tbody tr[data-highlighted] { background:var(--asdig-accent-soft); outline:1px solid #60a5fa; outline-offset:-1px; }
    .asdig-file-scroll tbody tr[data-cut] { opacity:.55; }
    .asdig-file-scroll tbody tr[data-selected] { background:var(--color-blue-100); }
    .asdig-file-actions { white-space:nowrap; }
    .asdig-file-link { color:var(--asdig-accent); text-align:left; overflow-wrap:anywhere; }
    .asdig-file-link:hover { text-decoration:underline; }
    .asdig-file-selectable { cursor:pointer; user-select:none; }
    .asdig-file-rename input { user-select:text; }
    .asdig-file-icon { display:inline-grid; place-items:center; width:1.7rem; height:1.7rem; border-radius:4px; color:var(--asdig-accent); }
    .asdig-file-with-icon { display:inline-flex; align-items:center; gap:.35rem; }
    .asdig-file-with-icon svg { width:.9rem; height:.9rem; flex:none; fill:var(--asdig-accent); }
    .asdig-file-with-icon .asdig-icon-folder { fill:#f59e0b; }
    .asdig-file-icon:has(.asdig-icon-delete) { color:#64748b; }
    .asdig-file-icon:hover { background:var(--color-blue-100); }
    .asdig-file-icon:disabled { opacity:.5; }
    .asdig-file-icon svg { width:1rem; height:1rem; fill:none; stroke:currentColor; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-actions button + button { margin-left:.2rem; }
    .asdig-file-rename { display:flex; align-items:center; gap:.25rem; }
    .asdig-file-rename input { min-width:6rem; width:100%; border:1px solid #94a3b8; border-radius:4px; padding:.2rem .4rem; }
    .asdig-file-page dialog[data-editor-size] { width:min(760px, calc(100% - 2rem)); padding:1rem; }
    .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=light]) { color-scheme:light; background:#fff; color:#0f172a; }
    .asdig-file-page dialog[data-editor-size=wide] { width:min(1200px, calc(100% - 2rem)); }
    .asdig-file-page dialog[data-editor-size=fullscreen] { inset:0; margin:0; width:100%; height:100%; max-width:none; max-height:none; border:0; border-radius:0; }
    .asdig-file-page dialog[data-editor-size=fullscreen] textarea[data-file-text] { height:calc(100dvh - 10rem); min-height:8rem; resize:none; }
    .asdig-code-view-controls { display:flex; flex-wrap:wrap; gap:.35rem; margin-inline-start:auto; }
    .asdig-code-frame {
        --editor-control-hover: #f0fdfa;
        --editor-control-active: #ccfbf1;
        --editor-control-border: #5aa99f;
        --editor-control-ink: #115e59;
    }
    #file-workspace .asdig-code-view-controls button:hover:not(:disabled) {
        background: var(--editor-control-hover);
        border-color: var(--editor-control-border);
        color: var(--editor-control-ink);
    }
    #file-workspace .asdig-code-view-controls button[aria-pressed=true] {
        background: var(--editor-control-active);
        border-color: var(--editor-control-border);
        color: var(--editor-control-ink);
    }
    #file-workspace .asdig-code-view-controls button:focus-visible {
        outline: 2px solid var(--editor-control-ink);
        outline-offset: 2px;
    }
    .asdig-file-dialog-header { display:flex; align-items:center; justify-content:space-between; gap:.75rem; }
    dialog[data-editor-size] .asdig-file-dialog-header h2 { font-size:.875rem; overflow-wrap:anywhere; }
    [data-file-editor-close] { display:none; }
    dialog[data-editor-size] [data-file-editor-close] { display:grid; place-items:center; flex:none; width:1.75rem; height:1.75rem; border:1px solid #cbd5e1; border-radius:4px; }
    [data-file-editor-close]:hover { background:#e2e8f0; }
    dialog[data-editor-size] .asdig-file-dialog-actions button { font-size:.75rem; padding:.3rem .65rem; border-radius:4px; }
    .asdig-code-frame { overflow:hidden; border:1px solid #dbe4ee; border-radius:6px; background:#fff; }
    .asdig-code-tools { display:flex; flex-wrap:wrap; align-items:center; gap:.35rem; padding:.45rem .55rem; border-bottom:1px solid #dbe4ee; background:#f8fafc; font-size:.75rem; }
    .asdig-code-tools[hidden] { display:none; }
    .asdig-file-page dialog[data-editor-size=fullscreen]:has([data-file-replace-tools]:not([hidden])) textarea[data-file-text] { height:calc(100dvh - 12.5rem); }
    .asdig-code-tools button { background:#fff; color:#334155; font-weight:500; }
    .asdig-code-tools button:hover { background:var(--asdig-accent-soft); }
    .asdig-code-footer { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.3rem 1rem; min-height:1.75rem; padding:.3rem .55rem; border-top:1px solid #dbe4ee; background:#f8fafc; font-size:.6875rem; color:#475569; }
    .asdig-code-footer [role=status] { font-weight:600; color:var(--asdig-accent); }
    .asdig-code-tools input, .asdig-code-tools button { border:1px solid #cbd5e1; border-radius:4px; padding:.25rem .5rem; }
    .asdig-code-tools [data-file-line] { width:5rem; }
    #file-workspace .asdig-code-frame .asdig-code-tools input {
        background: #fff;
        color: #0f172a;
    }
    #file-workspace .asdig-code-frame .asdig-code-tools input::placeholder { color:#526176; }
    #file-workspace dialog[data-editor-size]:has([data-file-editor]) .asdig-file-dialog-actions button[type=submit] {
        background: #0f766e;
        border: 1px solid #0f766e;
        color: #fff;
    }
    #file-workspace dialog[data-editor-size]:has([data-file-editor]) .asdig-file-dialog-actions button[type=submit]:hover:not(:disabled) {
        background: #115e59;
        border-color: #115e59;
    }
    #file-workspace dialog[data-editor-size]:has([data-file-editor]) .asdig-file-dialog-actions button[type=submit]:disabled {
        background: #e2e8f0;
        border-color: #cbd5e1;
        color: #475569;
    }
    #file-workspace dialog[data-editor-size]:has([data-file-editor]) .asdig-file-dialog-actions button[type=submit]:focus-visible {
        outline: 2px solid #0d9488;
        outline-offset: 2px;
    }
    .asdig-code-editor { display:flex; overflow:hidden; font:.75rem/1.2rem ui-monospace, SFMono-Regular, Consolas, monospace; }
    .asdig-code-gutter { flex:0 0 2.75rem; position:relative; overflow:hidden; border-inline-end:1px solid #e2e8f0; background:#f8fafc; color:#64748b; text-align:right; }
    .asdig-code-gutter pre { position:absolute; inset:.5rem .5rem auto 0; margin:0; font:inherit; }
    .asdig-code-surface { position:relative; flex:1; min-width:0; }
    .asdig-code-surface :is(pre,textarea) { display:block; box-sizing:border-box; width:100%; border:0; margin:0; padding:.5rem; font:inherit; letter-spacing:normal; tab-size:4; white-space:pre; overflow:auto; }
    .asdig-code-surface pre { position:absolute; inset:0; pointer-events:none; color:#0f172a; overflow:hidden; }
    .asdig-code-surface textarea { position:relative; resize:vertical; background:white; }
    .asdig-code-surface textarea[data-syntax-active] { background:transparent; color:transparent; caret-color:#0f172a; }
    .asdig-code-surface textarea[data-syntax-active]::selection { background:#60a5fa55; }
    #file-workspace .asdig-code-surface textarea[data-file-text] { box-sizing:border-box; border:0; border-radius:0; margin:0; padding:.5rem; font:inherit; line-height:inherit; letter-spacing:normal; tab-size:4; background:#fff; color:#0f172a; caret-color:#0f172a; cursor:text; }
    #file-workspace .asdig-code-surface textarea[data-file-text][data-syntax-active] { background:transparent; color:transparent; caret-color:#0f172a; }
    #file-workspace .asdig-code-surface :is(pre[data-file-syntax],textarea[data-file-text]) { font:400 .75rem/1.2rem ui-monospace, SFMono-Regular, Consolas, monospace; font-kerning:none; font-variant:normal; font-feature-settings:normal; font-variation-settings:normal; font-variant-ligatures:none; letter-spacing:0; word-spacing:0; text-indent:0; text-transform:none; tab-size:4; white-space:pre; padding:.5rem; border:0; }
    #file-workspace pre[data-file-syntax] span { font:inherit; letter-spacing:inherit; word-spacing:inherit; }
    @media (forced-colors:none) {
        #file-workspace [data-theme=dark] .asdig-code-surface { background:#0f172a; }
        #file-workspace [data-theme=dark] .asdig-code-surface textarea[data-file-text]:not([data-syntax-active]) { background:#0f172a; color:#e2e8f0; caret-color:#f8fafc; }
        #file-workspace [data-theme=dark] textarea[data-file-text][data-syntax-active] { background:transparent; color:transparent; caret-color:#f8fafc; }
    }
    @media (forced-colors:active) {
        #file-workspace .asdig-code-surface textarea[data-file-text] { background:Canvas; color:CanvasText; caret-color:CanvasText; }
    }
    .asdig-code-comment { color:#64748b; }
    .asdig-code-string { color:#166534; }
    .asdig-code-keyword { color:#6d28d9; }
    .asdig-code-number { color:#9a3412; }
    .asdig-code-footer [data-file-editor-position] { font-variant-numeric:tabular-nums; white-space:nowrap; }
    .asdig-code-tools :focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    @media (forced-colors:none) {
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) { color-scheme:dark; background:#111827; color:#e2e8f0; border-color:#334155; }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) :is([data-file-editor-close],[data-file-cancel]) { background:#1e293b; color:#e2e8f0; border-color:#475569; }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) :is([data-file-editor-close],[data-file-cancel]):hover { background:#334155; }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) [data-file-error] { color:#fca5a5; }
        [data-theme=dark] .asdig-code-surface textarea:focus-visible { outline:1px solid #60a5fa; outline-offset:-1px; }
        .asdig-code-frame[data-theme=dark] { color-scheme:dark; background:#0f172a; color:#e2e8f0; border-color:#334155; }
        [data-theme=dark] :is(.asdig-code-tools,.asdig-code-footer,.asdig-code-gutter) { background:#172337; border-color:#334155; color:#cbd5e1; }
        [data-theme=dark] .asdig-code-tools :is(button,input) { background:#1e293b; border-color:#475569; color:#e2e8f0; }
        [data-theme=dark] .asdig-code-tools button:hover { background:#334155; }
        .asdig-code-frame[data-theme=dark] {
            --editor-control-hover: #22514e;
            --editor-control-active: #173c3c;
            --editor-control-border: #4b8a83;
            --editor-control-ink: #a8f3e7;
        }
        #file-workspace .asdig-code-frame[data-theme=dark] .asdig-code-tools input {
            background: #1e293b;
            border-color: #475569;
            color: #e2e8f0;
        }
        #file-workspace .asdig-code-frame[data-theme=dark] .asdig-code-tools input::placeholder { color:#a8b8ca; }
        #file-workspace dialog[data-editor-size]:has([data-file-editor][data-theme=dark]) .asdig-file-dialog-actions button[type=submit] {
            background: #173c3c;
            border-color: #4b8a83;
            color: #d9fbf6;
        }
        #file-workspace dialog[data-editor-size]:has([data-file-editor][data-theme=dark]) .asdig-file-dialog-actions button[type=submit]:hover:not(:disabled) {
            background: #22514e;
            border-color: #5eead4;
        }
        #file-workspace dialog[data-editor-size]:has([data-file-editor][data-theme=dark]) .asdig-file-dialog-actions button[type=submit]:disabled {
            background: #1e293b;
            border-color: #475569;
            color: #a8b8ca;
        }
        [data-theme=dark] .asdig-code-footer [role=status] { color:#b8cbe5; }
        [data-theme=dark] .asdig-code-surface pre,
        [data-theme=dark] .asdig-code-surface textarea:not([data-syntax-active]) { color:#e2e8f0; background:#0f172a; }
        [data-theme=dark] .asdig-code-surface textarea[data-syntax-active] { caret-color:#f8fafc; }
        [data-theme=dark] .asdig-code-comment { color:#a1b1c5; }
        [data-theme=dark] .asdig-code-string { color:#86efac; }
        [data-theme=dark] .asdig-code-keyword { color:#d8b4fe; }
        [data-theme=dark] .asdig-code-number { color:#fdba74; }
    }
    @media (forced-colors:active) {
        .asdig-code-surface pre { display:none; }
        .asdig-code-surface textarea[data-syntax-active] { color:CanvasText; caret-color:auto; }
    }
    .asdig-file-tree-item { display:flex; align-items:baseline; gap:.3rem; padding-block:.2rem; }
    .asdig-file-tree-toggle { flex:0 0 1.1rem; text-align:center; color:#475569; }
    .asdig-file-tree-item [aria-current] { font-weight:700; }
    .asdig-file-footer { padding:.55rem .75rem; border-top:1px solid #dbe4ee; color:#475569; }
    @media (min-width:900px) {
        .asdig-file-browser { display:flex; flex-direction:column; height:100dvh; }
        .asdig-file-grid { flex:1; min-height:0; grid-template-columns:255px minmax(0,1fr); grid-template-rows:minmax(0,1fr); }
        .asdig-file-grid > aside { border-bottom:0; border-right:1px solid #dbe4ee; max-height:none; }
        .asdig-file-scroll { height:100%; max-height:none; }
    }
    .asdig-file-page dialog.asdig-compact-dialog:not([data-editor-size]) { width:min(27rem, calc(100% - 2rem)); padding:1rem; border-radius:6px; background:#fff; color:#0f172a; box-shadow:0 14px 36px #0f172a33; font-size:.8125rem; }
    .asdig-file-page dialog.asdig-compact-dialog[data-file-trash-dialog] { width:min(40rem, calc(100% - 2rem)); }
    .asdig-compact-dialog:not([data-editor-size]) h2 { font-size:.875rem; line-height:1.3; overflow-wrap:anywhere; }
    .asdig-compact-dialog:not([data-editor-size]) :is([data-file-confirmation],[data-file-error],.asdig-dialog-help) { font-size:.75rem; }
    .asdig-compact-dialog:not([data-editor-size]) form > * + * { margin-block-start:.65rem; }
    .asdig-compact-dialog label:not([hidden]) { display:grid; gap:.3rem; font-size:.75rem; font-weight:500; }
    .asdig-compact-dialog :is([data-file-conflict] select,[data-file-mode],[data-file-name]) { border:1px solid #cbd5e1; border-radius:4px; background:#fff; padding:.35rem .5rem; font-size:.75rem; }
    .asdig-compact-dialog [data-file-conflict] select { width:100%; }
    .asdig-compact-dialog [data-file-mode] { width:5rem; }
    .asdig-compact-dialog:not([data-editor-size]) :is(.asdig-file-dialog-actions button,.asdig-trash-header button,.asdig-trash-row button) { border:1px solid #cbd5e1; border-radius:4px; padding:.32rem .65rem; font-size:.75rem; font-weight:500; }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit] { background:var(--asdig-accent); color:white; border-color:var(--asdig-accent); }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit]:hover:not(:disabled) { background:#0c4a6e; }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=button]:hover { background:var(--asdig-accent-soft); }
    .asdig-compact-dialog:not([data-editor-size]) :is(button,input,select):focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    [data-layout-theme=explorer] dialog.asdig-compact-dialog:not([data-editor-size]) { background:#f8fafc; border-color:#b9cce0; }
    [data-layout-theme=explorer] .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit] { background:var(--asdig-accent-hover); border-color:var(--asdig-accent-hover); }
    .asdig-file-theme { color:#0f172a; background:#fff; border:1px solid #cbd5e1; border-radius:4px; padding:.2rem .35rem; font-size:.75rem; }
    .asdig-file-trash-label, .asdig-favorites-divider, .asdig-glyph-explorer { display:none; }
    [data-layout-theme=explorer] .asdig-glyph-classic { display:none; }
    [data-layout-theme=explorer] .asdig-glyph-explorer { display:inline; }
    [data-layout-theme=explorer] .asdig-file-toolbar button svg { width:1.25rem; height:1.25rem; }
    [data-layout-theme=explorer] .asdig-file-toolbar :is(.asdig-icon-open,.asdig-icon-mkdir,.asdig-icon-compress) { color:#996000; }
    [data-layout-theme=explorer] .asdig-file-toolbar :is(.asdig-icon-download,.asdig-icon-upload,.asdig-icon-extract) { color:#2458a0; }
    [data-layout-theme=explorer] .asdig-file-toolbar .asdig-icon-chmod { color:#0e766e; }
    [data-layout-theme=explorer] .asdig-file-with-icon .asdig-glyph-explorer { fill:#e3efff; stroke:#24588b; stroke-width:1.5; stroke-linejoin:round; }
    [data-layout-theme=explorer] .asdig-file-with-icon .asdig-icon-folder .asdig-glyph-explorer { fill:#fbbf24; stroke:#996000; }
    [data-layout-theme=explorer] .asdig-file-top { background:var(--asdig-accent-hover); }
    [data-layout-theme=explorer] .asdig-file-toolbar { background:#eef3f9; gap:.2rem; }
    [data-layout-theme=explorer] .asdig-file-toolbar button:not([hidden]) { border-color:transparent; background:transparent; }
    [data-layout-theme=explorer] .asdig-file-toolbar button:hover:not(:disabled) { background:var(--color-blue-100); }
    [data-layout-theme=explorer] .asdig-file-toolbar [data-file-action=trash]:not([hidden]) { display:inline-flex; gap:.35rem; width:auto; padding-inline:.55rem; align-items:center; background:#e1edf9; }
    [data-layout-theme=explorer] .asdig-file-trash-label { display:inline; }
    [data-layout-theme=explorer] .asdig-file-address-row :is(nav,input) { min-height:2rem; }
    [data-layout-theme=explorer] .asdig-file-grid > aside { background:#edf3f9; }
    [data-layout-theme=explorer] .asdig-file-tree-item:has([aria-current]) { background:#cfe4fc; border-radius:4px; box-shadow:inset 2px 0 var(--asdig-accent); }
    [data-layout-theme=explorer] .asdig-file-scroll th { background:#e4edf7; }
    [data-layout-theme=explorer] .asdig-file-scroll tbody td { height:2.125rem; }
    [data-layout-theme=explorer] .asdig-file-scroll tbody tr[data-highlighted] { background:#eaf4ff; }
    [data-layout-theme=explorer] .asdig-file-scroll tbody tr[data-selected] { background:#c9e3fc; }
    [data-layout-theme=explorer] .asdig-file-footer { background:#edf3f9; }
    [data-layout-theme=explorer] .asdig-file-menu { border-color:#cbd5e1; }
    [data-layout-theme=explorer] .asdig-trash-row button:first-child { background:var(--asdig-accent-soft); color:var(--asdig-accent); }
    [data-layout-theme=explorer] .asdig-code-view-controls { padding-inline-start:.45rem; border-inline-start:1px solid #94a3b8; }
    @media (min-width:900px) {
        [data-layout-theme=explorer] [data-file-favorites] { resize:none; height:var(--asdig-favorites-height, auto); }
        [data-layout-theme=explorer] [data-file-favorites]:has(.asdig-file-favorite-row:nth-child(5)) { height:var(--asdig-favorites-height, 6rem); }
        [data-layout-theme=explorer] .asdig-file-favorites { border-bottom:0; padding-bottom:0; }
        [data-layout-theme=explorer] .asdig-favorites-divider { display:grid; place-items:center; flex:0 0 .85rem; color:#475569; cursor:ns-resize; touch-action:none; border-top:1px solid #cbd5e1; margin-top:.25rem; }
        [data-layout-theme=explorer] .asdig-favorites-divider:is(:hover,:focus-visible) { background:var(--color-blue-100); }
    }
</style>
<style>
body[data-customer-role="client"]{--asdig-accent:var(--customer-accent);--asdig-accent-hover:#115e59;--asdig-accent-soft:var(--customer-soft)}
#file-workspace .asdig-file-grid{min-height:calc(100dvh - 250px)}
#file-workspace .asdig-file-top{background:var(--customer-accent)}
#file-workspace[data-layout-theme=explorer] .asdig-file-tree-item:has([aria-current]){background:#d7eee9;box-shadow:inset 2px 0 #0f766e}
#client-files-loader{position:fixed;left:var(--files-loader-x,50vw);top:var(--files-loader-y,50vh);transform:translate(-50%,-50%);z-index:2147483000;display:grid;justify-items:center;gap:16px;width:min(200px,calc(100vw - 32px));padding:24px;border:1px solid #0f766e;border-radius:12px;background:rgb(15 118 110 / 70%);color:white;font-size:14px;font-weight:600;pointer-events:none;box-shadow:0 8px 30px #17243b1f}#client-files-loader[hidden]{display:none!important}.client-files-spinner{width:64px;height:64px;border:4px solid #ffffff59;border-top-color:white;border-radius:50%;animation:client-files-spin .9s linear infinite}.client-files-label{font-family:ui-monospace,monospace;animation:none}@keyframes client-files-spin{to{transform:rotate(360deg)}}@keyframes client-files-type{0%{clip-path:inset(0 100% 0 0)}25%,100%{clip-path:inset(0)}}@media(prefers-reduced-motion:reduce){.client-files-spinner,.client-files-label{animation:none}}
</style>
<style>
/* ASDIG CLIENT FILE FULLSCREEN V1 */
#file-workspace .client-files-view-link{display:inline-flex;align-items:center;gap:.3rem;color:white;border:1px solid #ffffff80;border-radius:4px;padding:.3rem .55rem;text-decoration:none;font-size:.8rem;white-space:nowrap}
#file-workspace .client-files-view-link:hover{background:#ffffff26}
#file-workspace .client-files-view-link:focus-visible{outline:2px solid white;outline-offset:2px}
body.client-files-fullscreen .customer-sidebar,body.client-files-fullscreen .customer-menu-toggle,body.client-files-fullscreen .customer-topbar{display:none!important}
body.asdig-file-page.client-files-fullscreen #customer-content{margin:0!important;padding:12px!important;min-height:100dvh}
body.client-files-fullscreen #file-workspace{margin-top:0!important}
body.client-files-fullscreen #file-workspace .asdig-file-browser{display:flex;flex-direction:column;height:calc(100dvh - 24px);min-height:420px}
body.client-files-fullscreen #file-workspace .asdig-file-grid{flex:1;min-height:0}
body.client-files-fullscreen #file-workspace .asdig-file-main{min-height:0;overflow:hidden}
body.client-files-fullscreen #file-workspace .asdig-file-scroll{height:100%;max-height:none}
@media(max-width:899px){body.client-files-fullscreen #file-workspace .asdig-file-grid{grid-template-rows:auto minmax(0,1fr)}body.client-files-fullscreen #file-workspace .asdig-file-grid[data-sidebar-collapsed]{grid-template-rows:minmax(0,1fr)}}
</style>
<!-- ASDIG CLIENT FILE COMPACT V2 START -->
<style>
/* ASDIG CLIENT FILE COMPACT V2: isolate file-browser controls from customer form styles. */
#file-workspace .asdig-file-tree-item > :is(button,span):not([aria-current]) {font-weight:400!important}
#file-workspace .asdig-file-tree-item > button[aria-current] {font-weight:700!important}
#file-workspace .asdig-file-scroll button.asdig-file-link {font-weight:400!important}

#file-workspace .asdig-file-grid {font-size:13px;line-height:1.45}
#file-workspace .asdig-file-grid > aside {padding:10px;background:#f5f8fa}
#file-workspace section.asdig-file-favorites {background:transparent;border:0;border-bottom:1px solid #e2e8f0;border-radius:0;padding:0 2px 10px;box-shadow:none}
#file-workspace .asdig-file-favorites h2 {font-size:12px;line-height:1.5;margin:0 0 5px;font-weight:600;color:#334155}
#file-workspace .asdig-file-favorites p {font-size:12px;line-height:1.5;margin:0;color:#64748b}
#file-workspace :is(.asdig-file-tree-item,.asdig-file-favorite-row) {align-items:center;gap:3px;padding-block:1px;min-height:28px}
#file-workspace :is(.asdig-file-tree-item,.asdig-file-favorite-row) button,
#file-workspace .asdig-file-scroll button,
#file-workspace .asdig-file-crumbs button {appearance:none;border:0;border-radius:3px;background:transparent;box-shadow:none;padding:3px 5px;min-height:0;font:inherit;font-weight:400;color:inherit;filter:none}
#file-workspace .asdig-file-tree-item > button:not(.asdig-file-tree-toggle) {flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:left}
#file-workspace .asdig-file-tree-item .asdig-file-tree-toggle {flex:0 0 1.1rem;width:1.1rem;height:auto;padding:0;color:#64748b}
#file-workspace .asdig-file-tree-item > span {min-width:0;white-space:nowrap}
#file-workspace .asdig-file-tree-item {gap:.3rem;padding-block:.2rem;min-height:0;font-weight:400}
#file-workspace .asdig-file-tree-item > button:not(.asdig-file-tree-toggle) {padding:0;font-weight:400;color:#0f766e}
#file-workspace .asdig-file-tree-item > button[aria-current]:not(.asdig-file-tree-toggle) {font-weight:700}
#file-workspace .asdig-file-tree-item .asdig-file-with-icon {gap:.35rem}
#file-workspace .asdig-file-toolbar {gap:.2rem;padding:.35rem .55rem}
#file-workspace .asdig-file-toolbar-group {gap:.35rem;padding-inline:.45rem}
#file-workspace .asdig-file-toolbar button:not([hidden]) {display:inline-grid;place-items:center;box-sizing:border-box;width:2.1rem;height:2.1rem;min-height:0;margin:0;padding:0;font-weight:400}
#file-workspace .asdig-file-toolbar [data-file-action=trash]:not([hidden]) {display:inline-flex;align-items:center;justify-content:center;gap:.35rem;width:auto;padding-inline:.55rem}
#file-workspace .asdig-file-scroll .asdig-file-actions .asdig-file-icon {display:inline-grid;place-items:center;box-sizing:border-box;width:1.7rem;height:1.7rem;padding:0;margin:0}
#file-workspace .asdig-file-actions button + button {margin-left:.2rem}
#file-workspace .asdig-file-tree-item button[aria-current] {background:transparent;color:#0f766e;font-weight:700}
#file-workspace :is(.asdig-file-tree-item,.asdig-file-favorite-row) button:hover:not(:disabled),
#file-workspace .asdig-file-crumbs button:hover {background:#e5efed;color:#0f766e}
#file-workspace .asdig-file-scroll table {font-size:13px;background:#fff}
#file-workspace .asdig-file-scroll :is(th,td) {padding:6px 9px;border-bottom:1px solid #edf1f5;vertical-align:middle;line-height:1.45}
#file-workspace .asdig-file-scroll th {font-size:12px;background:#eef3f6;color:#475569;font-weight:600}
#file-workspace .asdig-file-scroll th button[data-file-sort] {font-size:12px;font-weight:600;padding:3px 0;white-space:nowrap}
#file-workspace .asdig-file-scroll .asdig-file-link {display:inline-flex;align-items:center;gap:5px;max-width:100%;padding:2px 0;text-align:left;color:#0f766e;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
#file-workspace .asdig-file-scroll .asdig-file-link:hover {background:transparent;text-decoration:underline}
#file-workspace .asdig-file-icon {width:18px;height:18px;flex:none;border-radius:0;background:transparent}
#file-workspace .asdig-file-scroll tbody tr {background:#fff}
#file-workspace .asdig-file-scroll tbody tr:nth-child(even) {background:#f8fafb}
#file-workspace .asdig-file-scroll tbody tr:hover {background:#edf7f4}
#file-workspace .asdig-file-scroll tbody tr:is([data-selected],[data-highlighted]) {background:#dff1ec}
#file-workspace .asdig-file-scroll button.asdig-file-column-resize {position:absolute;inset:0 0 0 auto;width:10px;height:100%;padding:0;border:0;border-radius:0;background:transparent;box-shadow:none;cursor:col-resize;touch-action:none}
#file-workspace .asdig-file-scroll input[type=checkbox] {width:14px;height:14px;margin:0;vertical-align:middle;accent-color:#0f766e}
#file-workspace .asdig-file-scroll button:focus-visible,
#file-workspace .asdig-file-tree-item button:focus-visible,
#file-workspace .asdig-file-favorite-row button:focus-visible {outline:2px solid #0f766e;outline-offset:1px}

/* ASDESK CLIENT FILE BLUE REFINEMENT V1 */
body[data-customer-role="client"] {--asdig-accent:var(--color-primary);--asdig-accent-hover:var(--color-primary-hover);--asdig-accent-soft:var(--color-active-bg)}
#file-workspace .asdig-file-browser {border-color:var(--color-border);background:var(--color-surface)}
#file-workspace .asdig-file-top {min-height:28px;gap:4px 8px;padding:4px 8px;background:var(--color-link);color:var(--color-on-primary)}
#file-workspace .asdig-file-top h1 {margin:0;color:var(--color-on-primary)!important;font-size:12px;line-height:16px}
#file-workspace .asdig-file-top .asdig-file-controls {gap:4px}
#file-workspace .asdig-file-top .asdig-file-controls select {appearance:none;box-sizing:border-box;height:26px;min-height:26px!important;padding:2px 24px 2px 8px!important;border:1px solid var(--color-border);border-radius:2px;background-color:var(--color-surface);background-image:url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20width=%2212%22%20height=%2212%22%20viewBox=%220%200%2012%2012%22%3E%3Cpath%20d=%22m3%204.5%203%203%203-3%22%20fill=%22none%22%20stroke=%22%23334155%22%20stroke-width=%221.5%22%20stroke-linecap=%22round%22%20stroke-linejoin=%22round%22/%3E%3C/svg%3E");background-position:right 8px center;background-repeat:no-repeat;color:var(--color-text);font-size:12px!important;line-height:16px}
#file-workspace .asdig-file-top select[data-file-storage-root] {min-width:72px}
#file-workspace .asdig-file-top select[data-file-layout-theme] {min-width:88px}
#file-workspace .asdig-file-top select[data-file-layout-theme] option {min-height:22px;padding:3px 8px 3px 18px;font-size:12px}
#file-workspace .asdig-file-top select[data-file-layout-theme] option:checked {background:var(--color-link);color:var(--color-on-primary)}
#file-workspace .asdig-file-toolbar,
#file-workspace .asdig-file-grid > aside,
#file-workspace .asdig-file-footer {background:var(--color-surface-subtle)}
#file-workspace .asdig-file-toolbar {border-bottom:1px solid var(--color-border)}
#file-workspace .asdig-file-scroll :is(th,td) {border-bottom-color:var(--color-border)}
#file-workspace .asdig-file-scroll th {background:var(--color-surface-subtle);color:var(--asdig-accent)}
#file-workspace .asdig-file-scroll tbody tr:nth-child(odd) {background:var(--color-surface-subtle)}
#file-workspace .asdig-file-scroll tbody tr:nth-child(even) {background:var(--color-surface)}
#file-workspace .asdig-file-scroll tbody tr:nth-child(odd) > :is(td,th) {background-color:var(--color-surface-subtle)}
#file-workspace .asdig-file-scroll tbody tr:nth-child(even) > :is(td,th) {background-color:var(--color-surface)}
#file-workspace[data-layout-theme="explorer"] .asdig-file-top {background:var(--color-link)}
#file-workspace[data-layout-theme="explorer"] .asdig-file-tree-item:has([aria-current]) {background:var(--color-active-bg);border-radius:4px;box-shadow:inset 3px 0 var(--color-brand-green)!important}
#file-workspace .asdig-file-tree-item:has(> button[aria-current]) {background:var(--color-active-bg);border-radius:4px;box-shadow:inset 3px 0 var(--color-brand-green)!important}
#file-workspace .asdig-file-tree-item > button[aria-current]:not(.asdig-file-tree-toggle) {color:var(--color-link);font-weight:700!important}
#file-workspace .asdig-file-tree-item > button:not(.asdig-file-tree-toggle),
#file-workspace .asdig-file-scroll .asdig-file-link,
#file-workspace .asdig-file-tree-item button[aria-current] {color:var(--asdig-accent)}
#file-workspace :is(.asdig-file-tree-item,.asdig-file-favorite-row) button:hover:not(:disabled),
#file-workspace .asdig-file-crumbs button:hover,
#file-workspace .asdig-file-scroll tbody tr:hover {background:var(--asdig-accent-soft);color:var(--asdig-accent)}
#file-workspace .asdig-file-scroll tbody tr[data-highlighted],
#file-workspace .asdig-file-scroll tbody tr[data-highlighted] > :is(td,th) {background-color:var(--asdig-accent-soft)!important}
#file-workspace .asdig-file-scroll tbody tr[data-highlighted] {outline:1px solid var(--color-focus-ring);outline-offset:-1px}
#file-workspace .asdig-file-scroll tbody tr[data-selected],
#file-workspace .asdig-file-scroll tbody tr[data-selected] > :is(td,th) {background-color:var(--color-blue-100)!important}
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll tbody tr[data-highlighted],
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll tbody tr[data-highlighted] > :is(td,th) {background-color:var(--color-surface-subtle)!important}
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll tbody tr[data-selected],
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll tbody tr[data-selected] > :is(td,th) {background-color:var(--color-active-bg)!important}
#file-workspace .asdig-file-scroll input[type=checkbox] {accent-color:var(--asdig-accent)}
#file-workspace .asdig-file-scroll button:focus-visible,
#file-workspace .asdig-file-tree-item button:focus-visible,
#file-workspace .asdig-file-favorite-row button:focus-visible {outline-color:var(--color-focus-ring)}
#file-workspace[data-layout-theme="classic"] .asdig-file-grid > aside {padding:8px;background:var(--color-surface);border-right:1px solid var(--color-border)}
#file-workspace[data-layout-theme="classic"] .asdig-file-tree-item {min-height:24px;padding-block:1px}
#file-workspace[data-layout-theme="classic"] .asdig-file-scroll :is(th,td) {padding:4px 8px}
#file-workspace[data-layout-theme="classic"] .asdig-file-scroll tbody tr {height:30px}
#file-workspace[data-layout-theme="explorer"] .asdig-file-grid > aside {padding:12px;background:color-mix(in srgb,var(--color-primary) 8%,var(--color-surface));border-right:1px solid var(--color-border)}
#file-workspace[data-layout-theme="explorer"] .asdig-file-tree-item {min-height:32px;padding-block:4px;border-radius:4px}
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll :is(th,td) {padding:9px 12px}
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll tbody tr {height:38px}
#file-workspace[data-layout-theme="explorer"] .asdig-file-scroll th {border-bottom:2px solid color-mix(in srgb,var(--color-primary) 22%,var(--color-border))}
#client-files-loader {border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 72%,transparent)}
body.asdig-file-page.client-files-fullscreen #customer-content {padding:8px!important}
body.client-files-fullscreen #customer-content > * + * {margin-top:0!important}
#file-workspace .client-files-view-link {display:inline-grid;place-items:center;flex:none;width:32px;height:32px;padding:0;border-color:var(--color-primary-hover);background:var(--color-primary-hover);color:var(--color-on-primary)}
#file-workspace .client-files-view-link:hover {background:var(--color-primary-active)}
#file-workspace .client-files-view-link svg {width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}

</style>
<!-- ASDIG CLIENT FILE COMPACT V2 END -->
</head><body data-customer-role="client" class="asdig-file-page {{ request()->boolean('fullscreen') ? 'client-files-fullscreen' : '' }}">
@include('customer-workspace-sidebar',['workspaceRole'=>'client'])
<main id="customer-content" class="customer-content space-y-6 p-6">
@include('customer-client-header',['clientPageTitle'=>'File Manager'])

<div id="file-workspace" data-url="{{ route('client.files.operate', absolute: false) }}" data-token="{{ csrf_token() }}" data-accounts="{{ $accounts->toJson() }}" data-admin-mode="false" data-storage-scope="{{ auth()->id() }}" data-backup-root="{{ $backupRoot }}">
    <div class="asdig-file-browser">
        <header class="asdig-file-top">
            <h1 class="text-base font-semibold">Files</h1>
            <div class="asdig-file-controls">
                <label class="sr-only" for="client-file-storage-root">Storage location</label>
                <select id="client-file-storage-root" data-file-storage-root aria-label="Storage location" title="Storage location">
                    <option value="home">Home</option>
                    <option value="backup">Backups</option>
                </select>
                            <select data-file-layout-theme class="asdig-file-theme" aria-label="File Manager theme" title="File Manager theme">
                    <option value="classic">Classic</option>
                    <option value="explorer">Explorer</option>
                </select>

                @if (request()->boolean('fullscreen'))
                <a data-client-files-view data-base-url="{{ route('client.files.index', absolute: false) }}" href="{{ route('client.files.index', absolute: false) }}" class="client-files-view-link" aria-label="Back to panel" title="Back to panel"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 10 9-7 9 7"/><path d="M5 9v11h14V9M9 20v-6h6v6"/></svg></a>
                @else
                <a data-client-files-view data-base-url="{{ route('client.files.index', absolute: false) }}?fullscreen=1" href="{{ route('client.files.index', absolute: false) }}?fullscreen=1" target="_blank" rel="noopener noreferrer" class="client-files-view-link" aria-label="Open fullscreen File Manager in a new tab" title="Open fullscreen File Manager in a new tab"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M3 16v3a2 2 0 0 0 2 2h3m8 0h3a2 2 0 0 0 2-2v-3"/></svg></a>
                @endif
            </div>
        </header>
        <div class="asdig-file-toolbar" role="group" aria-label="File toolbar">
            <div class="asdig-file-toolbar-group" role="group" aria-label="Navigation">
                <button type="button" data-file-action="sidebar" aria-controls="file-folder-sidebar" aria-expanded="true">Hide folder sidebar</button>
                @foreach (['back' => 'Back', 'forward' => 'Forward', 'up' => 'Up', 'refresh' => 'Refresh'] as $action => $label)
                    <button type="button" data-file-action="{{ $action }}" disabled>{{ $label }}</button>
                @endforeach
            </div>
            <div data-file-toolbar class="contents">
                @foreach ([
                    'File actions' => ['open' => 'Open folder', 'edit' => 'Edit code', 'rename' => 'Rename', 'download' => 'Download', 'chmod' => 'Permissions'],
                    'Clipboard' => ['copy' => 'Copy', 'cut' => 'Cut', 'paste' => 'Paste'],
                    'Archives' => ['compress' => 'Compress to ZIP', 'extract' => 'Extract ZIP'],
                    'Create and upload' => ['upload' => 'Upload', 'mkdir' => 'New folder', 'create' => 'New file'],
                    'Selection' => ['all' => 'Select all', 'none' => 'Clear selection', 'delete-selected' => 'Move selection to Trash'],
                    'Recovery' => ['trash' => 'Open Trash for this folder'],
                ] as $group => $actions)
                    <div class="asdig-file-toolbar-group" role="group" aria-label="{{ $group }}">
                        @foreach ($actions as $action => $label)
                            <button type="button" data-file-action="{{ $action }}" disabled>{{ $label }}</button>
                        @endforeach
                    </div>
                @endforeach
                <input type="file" data-file-upload hidden>
            </div>
        </div>
        <div class="asdig-file-address-row">
            <nav data-file-path aria-label="Current directory"></nav>
            <form data-file-address class="asdig-file-address" hidden>
                <div class="asdig-file-address-field">
                    <input data-file-address-input aria-label="Absolute folder path" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="file-address-suggestions" autocomplete="off" spellcheck="false" maxlength="2048" required>
                    <ul id="file-address-suggestions" data-file-address-suggestions class="asdig-file-address-suggestions" role="listbox" aria-label="Folder suggestions" hidden></ul>
                </div>
                <button type="submit">Go</button>
                <button type="button" data-file-address-cancel>Cancel</button>
            </form>
            <label>
                <span class="sr-only">Find in this folder</span>
                <input type="search" data-file-search placeholder="Find in this folder" disabled>
            </label>
        </div>
        <div class="asdig-file-grid" data-file-grid>
            <aside id="file-folder-sidebar">
                <section class="asdig-file-favorites" aria-labelledby="file-favorites-title">
                    <h2 id="file-favorites-title" class="text-xs font-semibold">Favorites</h2>
                    <div id="file-favorites-list" data-file-favorites></div>
                </section>
                <div data-file-favorites-divider class="asdig-favorites-divider" role="separator" tabindex="0" aria-label="Resize Favorites" aria-orientation="horizontal" aria-controls="file-favorites-list"><span aria-hidden="true">⠿</span></div>
                <nav data-file-tree aria-label="File Manager folders"></nav>
            </aside>
            <div class="asdig-file-main">
                <div class="asdig-file-scroll" role="region" aria-label="Website files" tabindex="0">
                    <table>
                        <thead><tr>
                            <th scope="col"><span class="sr-only">Select</span></th>
                            @foreach (['name' => 'Name', 'size' => 'Size', 'modified' => 'Modified', 'owner' => 'Owner', 'group' => 'Group', 'mode' => 'Permissions', 'kind' => 'Type'] as $column => $label)
                                <th scope="col"><button type="button" data-file-sort="{{ $column }}" title="Sort by {{ $label }}">{{ $label }}</button></th>
                            @endforeach
                            <th scope="col">Actions</th>
                        </tr></thead>
                        <tbody data-file-entries></tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="asdig-file-footer" data-file-status role="status">Open a website from the tree to browse its files.</div>
    </div>
    <div data-file-menu class="asdig-file-menu" role="group" aria-label="File actions" hidden></div>
    <dialog data-file-trash-dialog class="asdig-compact-dialog asdig-trash-dialog bg-white" aria-labelledby="file-trash-title">
        <div class="asdig-trash-header">
            <h2 id="file-trash-title">Folder Trash</h2>
            <form method="dialog"><button>Close</button></form>
        </div>
        <p data-file-trash-path class="asdig-trash-path"></p>
        <p data-file-trash-status role="status" class="mt-2 text-xs"></p>
        <ul data-file-trash-list class="asdig-trash-list"></ul>
    </dialog>
    <dialog data-file-dialog aria-labelledby="file-dialog-title" class="asdig-compact-dialog bg-white p-5">
        <form data-file-form class="space-y-3">
            <div class="asdig-file-dialog-header">
                <h2 id="file-dialog-title" class="font-semibold"></h2>
                <button type="button" data-file-editor-close aria-label="Close editor" title="Close editor">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                </button>
            </div>
            <p data-file-confirmation class="break-all text-sm text-slate-600" hidden></p>
            <p data-file-error role="alert" class="text-sm text-red-700" hidden></p>
            <label data-file-conflict hidden>When an item with the same name exists
                <select class="rounded border px-2 py-1">
                    <option value="skip">Skip existing items</option>
                    <option value="replace">Replace existing files</option>
                    <option value="keep">Keep both</option>
                </select>
            </label>
            <label data-file-mode-field hidden>Permission mode
                <input data-file-mode type="text" inputmode="numeric" maxlength="3" pattern="[0-7]{3}" class="rounded border px-2 py-1">
                <span class="block text-xs text-slate-600">Enter three octal digits, such as 644 for a file or 755 for a folder.</span>
            </label>
            <input data-file-name aria-label="File or folder name" maxlength="255" class="w-full rounded border px-3 py-2">
            <div data-file-editor class="asdig-code-frame" hidden>
                <div class="asdig-code-tools text-sm">
                    <input type="search" data-file-find aria-label="Find text" placeholder="Find text">
                    <button type="button" data-file-find-next>Find next</button>
                    <button type="button" data-file-replace-toggle aria-expanded="false" aria-controls="file-replace-tools">Replace…</button>
                    <span data-file-find-count role="status"></span>
                    <input type="text" inputmode="numeric" data-file-line aria-label="Line number" placeholder="Line">
                    <button type="button" data-file-go-line>Go to line</button>
                    <div class="asdig-code-view-controls" role="group" aria-label="Editor view">
                        <button type="button" data-file-editor-theme>Dark theme</button>
                        <button type="button" data-file-editor-wide aria-pressed="false">Wide</button>
                        <button type="button" data-file-editor-full aria-pressed="false">Full screen</button>
                    </div>
                </div>
                <div id="file-replace-tools" class="asdig-code-tools" data-file-replace-tools hidden>
                    <input data-file-replace-text aria-label="Replacement text" placeholder="Replace with">
                    <button type="button" data-file-replace-one>Replace</button>
                    <button type="button" data-file-replace-all>Replace all</button>
                </div>
                <div class="asdig-code-editor">
                    <div class="asdig-code-gutter" aria-hidden="true"><pre data-file-lines></pre></div>
                    <div class="asdig-code-surface">
                        <pre data-file-syntax aria-hidden="true"></pre>
                        <textarea data-file-text aria-label="File source code" aria-describedby="file-editor-shortcuts" rows="19" wrap="off" spellcheck="false" autocapitalize="off" autocomplete="off"></textarea>
                    </div>
                </div>
                <div class="asdig-code-footer">
                    <p id="file-editor-shortcuts">Tab indents · Shift+Tab moves focus · Ctrl+F finds · Ctrl+S saves (⌘ on Mac)</p>
                    <span data-file-editor-state role="status"></span>
                    <span data-file-editor-position>Ln 1, Col 1</span>
                </div>
            </div>
            <div class="asdig-file-dialog-actions flex gap-2">
                <button type="submit" class="rounded-md bg-blue-600 px-4 py-2 text-sm text-white">Confirm</button>
                <button type="submit" data-file-save-close hidden class="rounded-md bg-blue-600 px-4 py-2 text-sm text-white">Save and close</button>
                <button type="button" data-file-cancel class="rounded-md border px-4 py-2 text-sm">Cancel</button>
            </div>
        </form>
    </dialog>
</div></main>
<div id="client-files-loader" role="status" aria-live="polite" hidden><span class="client-files-spinner" aria-hidden="true"></span><span class="client-files-label">Loading content…</span></div>
@include('customer-workspace-script')
@php
    $fileWorkspaceScript = 'asdig-client-file-workspace.js';
    $fileWorkspaceScriptPath = public_path($fileWorkspaceScript);
    $fileWorkspaceScriptVersion = is_readable($fileWorkspaceScriptPath)
        ? hash_file('sha256', $fileWorkspaceScriptPath)
        : null;
@endphp
<script src="{{ asset($fileWorkspaceScript) }}{{ $fileWorkspaceScriptVersion ? '?v='.$fileWorkspaceScriptVersion : '' }}" defer></script>
</body></html>

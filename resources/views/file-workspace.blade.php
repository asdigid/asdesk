<!doctype html>
@php($adminTheme = request()->attributes->get('asdig_admin_theme', 'light'))
<html lang="{{ app()->getLocale() }}" data-asdig-theme="{{ $adminTheme }}">
<head>
@include('asdesk-color-tokens')
    @include('asdesk-favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>File Manager · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="{{ asset('asdesk-soft-progress-navigation.css') }}?v=account-checkboxes-1">
<style>
    .asdig-file-page { margin:0; background:var(--color-surface-subtle); color:var(--color-text); }
    .asdig-file-page dialog { width:min(900px, calc(100% - 2rem)); max-height:90vh; overflow:auto; border:1px solid var(--color-border); border-radius:8px; margin:auto; }
    .asdig-file-page dialog::backdrop { background:color-mix(in srgb, var(--color-overlay) 40%, transparent); }
    .asdig-file-browser { border:1px solid var(--color-border); border-radius:8px; overflow:hidden; background:var(--color-surface); font-size:.875rem; }
    .asdig-file-top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem 1rem; background:var(--color-primary); color:var(--color-on-primary); padding:.4rem .75rem; }
    .asdig-file-controls { display:flex; align-items:center; flex-wrap:wrap; gap:.25rem; }
    .asdig-file-controls .asdig-header-icon { position:relative; display:inline-grid; place-items:center; width:1.85rem; height:1.85rem; border-radius:4px; color:var(--color-on-primary); }
    .asdig-header-icon:hover, .asdig-header-icon:focus-visible { background:color-mix(in srgb, var(--color-on-primary) 14.12%, transparent); }
    .asdig-header-icon[aria-pressed=true] { background:color-mix(in srgb, var(--color-on-primary) 14.12%, transparent); color:var(--color-warning); }
    .asdig-header-icon[aria-pressed=true]::after { content:''; position:absolute; inset:.2rem .2rem auto auto; width:.35rem; height:.35rem; border-radius:50%; background:var(--color-warning-bg); }
    .asdig-header-icon svg { width:1.05rem; height:1.05rem; fill:none; stroke:currentColor; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-address-row { display:flex; align-items:center; flex-wrap:wrap; gap:.5rem; padding:.4rem .65rem; border-bottom:1px solid var(--color-border); background:var(--color-surface); font-size:.75rem; }
    .asdig-file-address-row nav, .asdig-file-address { flex:1 1 17rem; min-width:0; }
    .asdig-file-address-row label { flex:0 1 16rem; min-width:0; }
    .asdig-file-address-row input, .asdig-file-address-row nav { width:100%; min-width:0; border:1px solid var(--color-border); border-radius:4px; background:var(--color-surface); padding:.3rem .5rem; }
    .asdig-file-address-row nav { display:flex; align-items:center; gap:.25rem; padding:.15rem .35rem; }
    .asdig-file-crumbs { display:flex; align-items:center; gap:.15rem; overflow:auto; flex:1; white-space:nowrap; cursor:text; }
    .asdig-file-crumbs :is(button,span) { padding:.2rem .3rem; }
    .asdig-file-crumbs .asdig-file-crumb-divider { padding:0; color:var(--color-text-secondary); }
    .asdig-file-crumbs button { cursor:pointer; }
    .asdig-file-crumbs [aria-current] { cursor:text; }
    .asdig-file-crumbs [aria-current] { font-weight:600; }
    .asdig-file-crumbs button:hover, .asdig-file-favorite:hover { background:var(--asdig-accent-soft); }
    .asdig-file-address-row .asdig-file-favorite { flex:none; }
    .asdig-file-favorite[aria-pressed=true] svg { fill:var(--color-warning); }
    .asdig-file-favorite[aria-pressed=true] { color:var(--color-warning); background:var(--color-warning-bg); }
    .asdig-file-favorites { flex:none; padding-bottom:.5rem; border-bottom:1px solid var(--color-border); }
    [data-file-favorites] { min-height:1.5rem; max-height:7rem; overflow:auto; resize:vertical; padding-bottom:.3rem; }
    [data-file-favorites]:has(.asdig-file-favorite-row:nth-child(5)) { height:6rem; }
    @media (min-width:900px) {
        [data-file-favorites] { max-height:40dvh; }
    }
    .asdig-file-favorite-row { display:flex; align-items:center; gap:.35rem; }
    .asdig-file-favorite-row button:first-child { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; text-align:left; }
    .asdig-file-favorite-row button:last-child { padding:.15rem .35rem; }
    .asdig-file-favorites p { font-size:.75rem; color:var(--color-text-secondary); }
    .asdig-file-scroll th[aria-sort=ascending] button,
    .asdig-file-scroll th[aria-sort=descending] button { text-decoration:underline; text-underline-offset:.2em; }
    .asdig-file-address[hidden], .asdig-file-menu[hidden] { display:none; }
    .asdig-file-address { display:flex; align-items:center; gap:.4rem; }
    .asdig-file-address-field { position:relative; flex:1; min-width:0; }
    .asdig-file-address-suggestions { position:absolute; z-index:5; inset:calc(100% + .25rem) 0 auto; max-height:15rem; overflow:auto; margin:0; padding:.25rem; list-style:none; background:var(--color-surface); border:1px solid var(--color-border); border-radius:4px; box-shadow:0 6px 16px color-mix(in srgb, var(--color-shadow) 14.9%, transparent); }
    .asdig-file-address-suggestions [role=option] { padding:.3rem .5rem; cursor:pointer; overflow-wrap:anywhere; }
    .asdig-file-address-suggestions [role=option]:hover,
    .asdig-file-address-suggestions [aria-selected=true] { background:var(--color-blue-100); color:var(--color-link); }
    .asdig-file-address button { white-space:nowrap; font-size:inherit; }
    .asdig-file-address-row nav[hidden] { display:none; }
    .asdig-file-toolbar button:focus-visible, .asdig-trash-header button:focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    .asdig-file-toolbar [data-file-action=trash] { color:var(--asdig-accent); background:var(--asdig-accent-soft); }
    .asdig-file-favorite-row button:first-child:hover { background:var(--color-active-bg); border-radius:4px; }
    .asdig-trash-header { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.65rem; padding:.65rem; }
    .asdig-trash-header h2 { font-weight:600; }
    .asdig-trash-controls, .asdig-trash-actions { display:flex; gap:.5rem; }
    .asdig-trash-path { color:var(--color-text-secondary); font-size:.75rem; overflow-wrap:anywhere; }
    .asdig-trash-header button { padding:.3rem .55rem; border:1px solid var(--color-border); border-radius:4px; font-size:.75rem; }
    .asdig-trash-header button:hover:not(:disabled) { background:var(--color-active-bg); }
    .asdig-file-page [data-permanent] { color:var(--color-danger); }
    .asdig-trash-header button:disabled { opacity:.5; }
    .asdig-file-scroll table[data-file-trash-table] { min-width:34rem; }
    [data-file-trash-table] td { overflow-wrap:anywhere; }
    .asdig-trash-actions .asdig-file-icon[data-permanent] { color:var(--color-danger); }
    .asdig-trash-actions .asdig-file-icon:focus-visible { outline:2px solid var(--color-focus-ring); outline-offset:2px; }
    .asdig-file-scroll table[hidden] { display:none; }
    .asdig-file-menu { position:fixed; z-index:30; min-width:10rem; max-height:calc(100vh - .5rem); overflow:auto; padding:.2rem; border:1px solid var(--color-border); border-radius:6px; background:var(--color-surface); box-shadow:0 5px 18px color-mix(in srgb, var(--color-shadow) 13.33%, transparent); font:400 .75rem/1.2 system-ui,sans-serif; }
    .asdig-file-menu button { display:flex; align-items:center; gap:.5rem; width:100%; min-height:1.55rem; padding:.2rem .45rem; border-radius:3px; color:var(--color-text); text-align:left; text-decoration:none; }
    .asdig-file-menu button:is(:hover,:focus-visible) { background:var(--color-row-hover); text-decoration:none; }
    .asdig-file-menu button:focus-visible { outline:1px solid var(--color-blue-300); outline-offset:-1px; }
    .asdig-file-menu svg { width:.875rem; height:.875rem; flex:none; fill:none; stroke:var(--color-text-secondary); stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-menu hr { margin:.15rem .25rem; border:0; border-top:1px solid var(--color-border); }
    .asdig-file-grid { display:grid; min-height:calc(100vh - 10rem); }
    .asdig-file-grid > aside { display:flex; flex-direction:column; min-height:0; background:var(--color-surface-subtle); border-bottom:1px solid var(--color-border); padding:.75rem; max-height:12rem; overflow:hidden; }
    .asdig-file-grid[data-sidebar-collapsed] { grid-template-columns:minmax(0,1fr); }
    .asdig-file-grid[data-sidebar-collapsed] > aside { display:none; }
    .asdig-file-grid > aside nav { flex:1 1 auto; min-height:0; overflow:auto; margin-top:.5rem; }
    .asdig-file-sidebar-footer { flex:none; border-top:1px solid var(--color-border); padding-top:.35rem; }
    .asdig-file-sidebar-footer button { width:100%; padding:.3rem .4rem; border-radius:4px; color:var(--color-link); text-align:left; }
    .asdig-file-sidebar-footer button:hover:not(:disabled) { background:var(--color-row-hover); }
    .asdig-file-sidebar-footer button:focus-visible { outline:2px solid var(--color-focus-ring); outline-offset:2px; }
    .asdig-file-main { min-width:0; }
    .asdig-file-toolbar { display:flex; flex-wrap:wrap; gap:.35rem; padding:.35rem .55rem; background:var(--color-surface-subtle); border-bottom:1px solid var(--color-border); }
    .asdig-file-toolbar button[hidden], .asdig-file-toolbar-group:not(:has(button:not([hidden]))) { display:none; }
    .asdig-file-toolbar > [data-file-toolbar] { display:contents; }
    .asdig-file-toolbar-group { display:flex; align-items:center; gap:.35rem; padding-inline:.45rem; border-inline-end:1px solid var(--color-border); }
    .asdig-file-toolbar-group:last-of-type { border-inline-end:0; }
    .asdig-file-toolbar button { border:1px solid var(--color-border); border-radius:5px; width:2.1rem; height:2.1rem; padding:0; background:var(--color-surface); }
    .asdig-file-toolbar button svg { width:1.2rem; height:1.2rem; }
    .asdig-file-toolbar button:hover:not(:disabled) { background:var(--color-blue-100); }
    .asdig-file-toolbar button:disabled { opacity:.45; }
    .asdig-file-scroll { overflow:auto; max-height:65vh; }
    .asdig-file-scroll table { width:100%; min-width:800px; border-collapse:collapse; text-align:left; }
    .asdig-file-scroll :is(th,td) { padding:.35rem .55rem; border-bottom:1px solid var(--color-border); }
    .asdig-file-scroll table.asdig-file-columns-resized { table-layout:fixed; min-width:0; }
    .asdig-file-columns-resized :is(td,th) { overflow-wrap:anywhere; }
    .asdig-file-scroll th:has(.asdig-file-column-resize) { padding-inline-end:.85rem; }
    .asdig-file-column-resize { position:absolute; inset:0 0 0 auto; width:.65rem; cursor:col-resize; touch-action:none; }
    .asdig-file-column-resize::after { content:''; position:absolute; inset:20% 0 20% auto; width:1px; background:var(--color-surface-subtle); }
    .asdig-file-column-resize:is(:hover,:focus-visible)::after { width:2px; background:var(--asdig-accent); }
    .asdig-file-column-resize:focus-visible { outline:2px solid var(--asdig-accent); outline-offset:-2px; }
    .asdig-file-scroll th { position:sticky; top:0; background:var(--color-surface-subtle); color:var(--asdig-accent); font-size:.75rem; }
    .asdig-file-scroll tbody tr:nth-child(odd) { background:var(--color-surface-subtle); }
    .asdig-file-scroll tbody tr:hover { background:var(--asdig-accent-soft); }
    .asdig-file-scroll tbody tr[data-highlighted] { background:var(--asdig-accent-soft); outline:1px solid var(--color-focus-ring); outline-offset:-1px; }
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
    .asdig-file-with-icon .asdig-icon-folder { fill:var(--color-file-folder); }
    .asdig-file-icon:has(.asdig-icon-delete) { color:var(--color-text-secondary); }
    .asdig-file-icon:hover { background:var(--color-blue-100); }
    .asdig-file-icon:disabled { opacity:.5; }
    .asdig-file-icon svg { width:1rem; height:1rem; fill:none; stroke:currentColor; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; }
    .asdig-file-actions button + button { margin-left:.2rem; }
    .asdig-file-rename { display:flex; align-items:center; gap:.25rem; }
    .asdig-file-rename input { min-width:6rem; width:100%; border:1px solid var(--color-border); border-radius:4px; padding:.2rem .4rem; }
    .asdig-file-page dialog[data-editor-size] { width:min(760px, calc(100% - 2rem)); padding:1rem; }
    .asdig-file-page dialog[data-editor-size=wide] { width:min(1200px, calc(100% - 2rem)); }
    .asdig-file-page dialog[data-editor-size=fullscreen] { inset:0; margin:0; width:100%; height:100%; max-width:none; max-height:none; border:0; border-radius:0; }
    .asdig-file-page dialog[data-editor-size=fullscreen] textarea[data-file-text] { height:calc(100dvh - 10rem); min-height:8rem; resize:none; }
    .asdig-code-view-controls { display:flex; flex-wrap:wrap; gap:.35rem; margin-inline-start:auto; }
    .asdig-code-tools .asdig-code-view-controls button[aria-pressed=true] { background:var(--color-blue-100); border-color:var(--color-blue-300); color:var(--asdig-accent); }
    .asdig-file-dialog-header { display:flex; align-items:center; justify-content:space-between; gap:.75rem; }
    dialog[data-editor-size] .asdig-file-dialog-header h2 { font-size:.875rem; overflow-wrap:anywhere; }
    [data-file-editor-close] { display:none; }
    dialog[data-editor-size] [data-file-editor-close] { display:grid; place-items:center; flex:none; width:1.75rem; height:1.75rem; border:1px solid var(--color-border); border-radius:4px; }
    [data-file-editor-close]:hover { background:var(--color-row-hover); }
    dialog[data-editor-size] .asdig-file-dialog-actions button { font-size:.75rem; padding:.3rem .65rem; border-radius:4px; }
    .asdig-code-frame { overflow:hidden; border:1px solid var(--color-border); border-radius:6px; background:var(--color-surface); }
    .asdig-code-tools { display:flex; flex-wrap:wrap; align-items:center; gap:.35rem; padding:.45rem .55rem; border-bottom:1px solid var(--color-border); background:var(--color-surface-subtle); font-size:.75rem; }
    .asdig-code-tools[hidden] { display:none; }
    .asdig-file-page dialog[data-editor-size=fullscreen]:has([data-file-replace-tools]:not([hidden])) textarea[data-file-text] { height:calc(100dvh - 12.5rem); }
    .asdig-code-tools button { background:var(--color-surface); color:var(--color-text-secondary); font-weight:500; }
    .asdig-code-tools button:hover { background:var(--asdig-accent-soft); }
    .asdig-code-footer { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.3rem 1rem; min-height:1.75rem; padding:.3rem .55rem; border-top:1px solid var(--color-border); background:var(--color-surface-subtle); font-size:.6875rem; color:var(--color-text-secondary); }
    .asdig-code-footer [role=status] { font-weight:600; color:var(--asdig-accent); }
    .asdig-code-tools input, .asdig-code-tools button { border:1px solid var(--color-border); border-radius:4px; padding:.25rem .5rem; }
    .asdig-code-tools [data-file-line] { width:5rem; }
    .asdig-code-editor { display:flex; overflow:hidden; font:.75rem/1.2rem ui-monospace, SFMono-Regular, Consolas, monospace; }
    .asdig-code-gutter { flex:0 0 2.75rem; position:relative; overflow:hidden; border-inline-end:1px solid var(--color-border); background:var(--color-surface-subtle); color:var(--color-text-secondary); text-align:right; }
    .asdig-code-gutter pre { position:absolute; inset:.5rem .5rem auto 0; margin:0; font:inherit; }
    .asdig-code-surface { position:relative; flex:1; min-width:0; }
    .asdig-code-surface :is(pre,textarea) { display:block; box-sizing:border-box; width:100%; border:0; margin:0; padding:.5rem; font:inherit; letter-spacing:normal; tab-size:4; white-space:pre; overflow:auto; }
    .asdig-code-surface pre { position:absolute; inset:0; pointer-events:none; color:var(--color-text); overflow:hidden; }
    .asdig-code-surface textarea { position:relative; resize:vertical; background:var(--color-surface); }
    .asdig-code-surface textarea[data-syntax-active] { background:transparent; color:transparent; caret-color:var(--color-text); }
    .asdig-code-surface textarea[data-syntax-active]::selection { background:color-mix(in srgb, var(--color-surface-subtle) 33.33%, transparent); }
    .asdig-code-comment { color:var(--color-text-secondary); }
    .asdig-code-string { color:var(--color-success); }
    .asdig-code-keyword { color:var(--color-text); }
    .asdig-code-number { color:var(--color-text); }
    .asdig-code-footer [data-file-editor-position] { font-variant-numeric:tabular-nums; white-space:nowrap; }
    .asdig-code-tools :focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button {
        background: var(--color-surface);
        border: 1px solid var(--color-border);
        color: var(--color-text-secondary);
    }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button:hover:not(:disabled),
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button[aria-pressed=true] {
        background: var(--color-row-hover);
        border-color: var(--color-border);
        color: var(--color-link);
    }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button[type=submit] {
        background: var(--color-primary);
        border-color: var(--color-border);
        color: var(--color-on-primary);
    }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button[type=submit]:hover:not(:disabled) {
        background: var(--color-primary);
        border-color: var(--color-border);
    }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button:disabled {
        background: var(--color-surface-subtle);
        border-color: var(--color-border);
        color: var(--color-text-secondary);
        opacity: 1;
    }
    .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]) button:focus-visible {
        outline: 2px solid var(--color-focus-ring);
        outline-offset: 2px;
    }
    @media (forced-colors:none) {
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) { color-scheme:dark; background:var(--color-surface-subtle); color:var(--color-text); border-color:var(--color-border); }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) :is([data-file-editor-close],[data-file-cancel]) { background:var(--color-surface-subtle); color:var(--color-text); border-color:var(--color-border); }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) :is([data-file-editor-close],[data-file-cancel]):hover { background:var(--color-row-hover); }
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) .asdig-file-dialog-actions button[type=submit] {
            background: var(--color-surface-subtle);
            border: 1px solid var(--color-border);
            color: var(--color-text);
        }
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) .asdig-file-dialog-actions button[type=submit]:hover:not(:disabled) {
            background: var(--color-row-hover);
            border-color: var(--color-border);
        }
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) .asdig-file-dialog-actions button[type=submit]:disabled {
            background: var(--color-surface-subtle);
            border-color: var(--color-border);
            color: var(--color-text-muted);
        }
        .asdig-file-page dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) .asdig-file-dialog-actions button[type=submit]:focus-visible {
            outline: 2px solid var(--color-focus-ring);
            outline-offset: 2px;
        }
        dialog[data-editor-size]:has(.asdig-code-frame[data-theme=dark]) [data-file-error] { color:var(--color-danger); }
        [data-theme=dark] .asdig-code-surface textarea:focus-visible { outline:1px solid var(--color-focus-ring); outline-offset:-1px; }
        .asdig-code-frame[data-theme=dark] { color-scheme:dark; background:var(--color-surface-subtle); color:var(--color-text); border-color:var(--color-border); }
        [data-theme=dark] :is(.asdig-code-tools,.asdig-code-footer,.asdig-code-gutter) { background:var(--color-surface-subtle); border-color:var(--color-border); color:var(--color-text); }
        [data-theme=dark] .asdig-code-tools :is(button,input) { background:var(--color-surface-subtle); border-color:var(--color-border); color:var(--color-text); }
        [data-theme=dark] .asdig-code-tools button:hover { background:var(--color-row-hover); }
        [data-theme=dark] .asdig-code-tools .asdig-code-view-controls button[aria-pressed=true] { background:var(--color-surface-subtle); border-color:var(--color-border); color:var(--color-blue-200); }
        [data-theme=dark] .asdig-code-footer [role=status] { color:var(--color-text); }
        [data-theme=dark] .asdig-code-surface pre,
        [data-theme=dark] .asdig-code-surface textarea:not([data-syntax-active]) { color:var(--color-text); background:var(--color-surface-subtle); }
        [data-theme=dark] .asdig-code-surface textarea[data-syntax-active] { caret-color:var(--color-text); }
        [data-theme=dark] .asdig-code-comment { color:var(--color-text); }
        [data-theme=dark] .asdig-code-string { color:var(--color-success); }
        [data-theme=dark] .asdig-code-keyword { color:var(--color-text); }
        [data-theme=dark] .asdig-code-number { color:var(--color-text); }
    }
    @media (forced-colors:active) {
        .asdig-code-surface pre { display:none; }
        .asdig-code-surface textarea[data-syntax-active] { color:CanvasText; caret-color:auto; }
    }
    .asdig-file-tree-item { display:flex; align-items:baseline; gap:.3rem; padding-block:.2rem; }
    .asdig-file-tree-toggle { flex:0 0 1.1rem; text-align:center; color:var(--color-text-secondary); }
    .asdig-file-tree-item [aria-current] { font-weight:700; }
    .asdig-file-footer { padding:.55rem .75rem; border-top:1px solid var(--color-border); color:var(--color-text-secondary); }
    @media (min-width:900px) {
        .asdig-file-browser { display:flex; flex-direction:column; height:100dvh; }
        .asdig-file-grid { flex:1; min-height:0; grid-template-columns:255px minmax(0,1fr); grid-template-rows:minmax(0,1fr); }
        .asdig-file-grid > aside { border-bottom:0; border-right:1px solid var(--color-border); max-height:none; }
        .asdig-file-scroll { height:100%; max-height:none; }
    }
    .asdig-file-page dialog.asdig-compact-dialog:not([data-editor-size]) { width:min(27rem, calc(100% - 2rem)); padding:1rem; border-radius:6px; background:var(--color-surface); color:var(--color-text); box-shadow:0 14px 36px color-mix(in srgb, var(--color-shadow) 20%, transparent); font-size:.8125rem; }
    .asdig-compact-dialog:not([data-editor-size]) h2 { font-size:.875rem; line-height:1.3; overflow-wrap:anywhere; }
    .asdig-compact-dialog:not([data-editor-size]) :is([data-file-confirmation],[data-file-error],.asdig-dialog-help) { font-size:.75rem; }
    .asdig-compact-dialog:not([data-editor-size]) form > * + * { margin-block-start:.65rem; }
    .asdig-compact-dialog label:not([hidden]) { display:grid; gap:.3rem; font-size:.75rem; font-weight:500; }
    .asdig-compact-dialog :is([data-file-conflict] select,[data-file-mode],[data-file-name]) { border:1px solid var(--color-border); border-radius:4px; background:var(--color-surface); padding:.35rem .5rem; font-size:.75rem; }
    .asdig-compact-dialog [data-file-conflict] select { width:100%; }
    .asdig-compact-dialog [data-file-mode] { width:5rem; }
    .asdig-compact-dialog:not([data-editor-size]) :is(.asdig-file-dialog-actions button) { border:1px solid var(--color-border); border-radius:4px; padding:.32rem .65rem; font-size:.75rem; font-weight:500; }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit] { background:var(--color-primary); color:var(--color-on-primary); border-color:var(--asdig-accent); }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit]:hover:not(:disabled) { background:var(--color-row-hover); }
    .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=button]:hover { background:var(--asdig-accent-soft); }
    .asdig-compact-dialog:not([data-editor-size]) :is(button,input,select):focus-visible { outline:2px solid var(--asdig-accent); outline-offset:2px; }
    [data-layout-theme=explorer] dialog.asdig-compact-dialog:not([data-editor-size]) { background:var(--color-surface-subtle); border-color:var(--color-border); }
    [data-layout-theme=explorer] .asdig-compact-dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit] { background:var(--asdig-accent-hover); border-color:var(--asdig-accent-hover); }
    .asdig-file-theme { color:var(--color-text); background:var(--color-surface); border:1px solid var(--color-border); border-radius:4px; padding:.2rem .35rem; font-size:.75rem; }
    .asdig-file-trash-label, .asdig-favorites-divider, .asdig-glyph-explorer { display:none; }
    [data-layout-theme=explorer] .asdig-glyph-classic { display:none; }
    [data-layout-theme=explorer] .asdig-glyph-explorer { display:inline; }
    [data-layout-theme=explorer] .asdig-file-toolbar button svg { width:1.25rem; height:1.25rem; }
    [data-layout-theme=explorer] .asdig-file-toolbar :is(.asdig-icon-open,.asdig-icon-mkdir,.asdig-icon-compress) { color:var(--color-file-folder-outline); }
    [data-layout-theme=explorer] .asdig-file-toolbar :is(.asdig-icon-download,.asdig-icon-upload,.asdig-icon-extract) { color:var(--color-text); }
    [data-layout-theme=explorer] .asdig-file-toolbar .asdig-icon-chmod { color:var(--color-text); }
    [data-layout-theme=explorer] .asdig-file-with-icon .asdig-glyph-explorer { fill:var(--color-text); stroke:var(--color-text); stroke-width:1.5; stroke-linejoin:round; }
    [data-layout-theme=explorer] .asdig-file-with-icon .asdig-icon-folder .asdig-glyph-explorer { fill:var(--color-file-folder-explorer); stroke:var(--color-file-folder-outline); }
    [data-layout-theme=explorer] .asdig-file-top { background:var(--asdig-accent-hover); }
    [data-layout-theme=explorer] .asdig-file-toolbar { background:var(--color-surface-subtle); gap:.2rem; }
    [data-layout-theme=explorer] .asdig-file-toolbar button:not([hidden]) { border-color:transparent; background:transparent; }
    [data-layout-theme=explorer] .asdig-file-toolbar button:hover:not(:disabled) { background:var(--color-blue-100); }
    [data-layout-theme=explorer] .asdig-file-toolbar [data-file-action=trash]:not([hidden]) { display:inline-flex; gap:.35rem; width:auto; padding-inline:.55rem; align-items:center; background:var(--color-surface-subtle); }
    [data-layout-theme=explorer] .asdig-file-trash-label { display:inline; }
    [data-layout-theme=explorer] .asdig-file-address-row :is(nav,input) { min-height:2rem; }
    [data-layout-theme=explorer] .asdig-file-grid > aside { background:var(--color-active-bg); }
    [data-layout-theme=explorer] .asdig-file-tree-item:has([aria-current]) { background:var(--color-surface-subtle); border-radius:4px; box-shadow:inset 2px 0 var(--asdig-accent); }
    [data-layout-theme=explorer] .asdig-file-scroll th { background:var(--color-surface-subtle); }
    [data-layout-theme=explorer] .asdig-file-scroll tbody td { height:2.125rem; }
    [data-layout-theme=explorer] .asdig-file-scroll tbody tr[data-highlighted] { background:var(--color-surface-subtle); }
    [data-layout-theme=explorer] .asdig-file-scroll tbody tr[data-selected] { background:var(--color-active-bg); }
    [data-layout-theme=explorer] .asdig-file-footer { background:var(--color-active-bg); }
    [data-layout-theme=explorer] .asdig-file-menu { border-color:var(--color-border); }
    [data-layout-theme=explorer] .asdig-code-view-controls { padding-inline-start:.45rem; border-inline-start:1px solid var(--color-border); }
    @media (min-width:900px) {
        [data-layout-theme=explorer] [data-file-favorites] { resize:none; height:var(--asdig-favorites-height, auto); }
        [data-layout-theme=explorer] [data-file-favorites]:has(.asdig-file-favorite-row:nth-child(5)) { height:var(--asdig-favorites-height, 6rem); }
        [data-layout-theme=explorer] .asdig-file-favorites { border-bottom:0; padding-bottom:0; }
        [data-layout-theme=explorer] .asdig-favorites-divider { display:grid; place-items:center; flex:0 0 .85rem; color:var(--color-text-secondary); cursor:ns-resize; touch-action:none; border-top:1px solid var(--color-border); margin-top:.25rem; }
        [data-layout-theme=explorer] .asdig-favorites-divider:is(:hover,:focus-visible) { background:var(--color-blue-100); }
    }
</style>
@if ($adminTheme !== 'light')
<link rel="stylesheet" href="{{ asset('asdesk-admin-dark.css') }}?v=operation-review-rows-2" media="{{ $adminTheme === 'system' ? '(prefers-color-scheme: dark)' : 'all' }}">
<style media="{{ $adminTheme === 'system' ? '(prefers-color-scheme: dark)' : 'all' }}">
    html .asdig-file-page {
        background: var(--asdig-dark-page);
        color: var(--asdig-dark-text);
    }
    html .asdig-file-page :is(.asdig-file-browser, .asdig-file-address-row,
        .asdig-file-address-row nav, .asdig-file-menu, .asdig-file-address-suggestions,
        dialog.asdig-compact-dialog:not([data-editor-size])) {
        background: var(--asdig-dark-panel);
        border-color: var(--asdig-dark-line);
        color: var(--asdig-dark-text);
    }
    html .asdig-file-page :is(.asdig-file-top, .asdig-file-toolbar, .asdig-file-grid > aside,
        .asdig-file-footer, .asdig-file-scroll th, .asdig-file-scroll tbody tr:nth-child(odd),
        .asdig-file-theme, .asdig-file-toolbar button,
        .asdig-file-browser input:not([type=checkbox]), .asdig-file-browser select,
        dialog:not([data-editor-size]) :is(input, select)) {
        background: var(--asdig-dark-muted);
        border-color: var(--asdig-dark-line);
        color: var(--asdig-dark-text);
    }
    html .asdig-file-page :is(.asdig-file-scroll th, .asdig-file-scroll td, .asdig-file-toolbar-group,
        .asdig-file-favorites, .asdig-file-menu hr, .asdig-favorites-divider) {
        border-color: var(--asdig-dark-line);
    }
    html .asdig-file-page :is(.asdig-file-menu button, .asdig-file-favorites p, .asdig-trash-path,
        .asdig-file-crumbs .asdig-file-crumb-divider) {
        color: var(--asdig-dark-secondary);
    }
    html .asdig-file-page .asdig-file-menu svg { stroke: currentColor; }
    html .asdig-file-page :is(.asdig-file-scroll tbody tr:is(:hover, [data-highlighted], [data-selected]),
        .asdig-file-menu button:is(:hover, :focus-visible), .asdig-file-toolbar button:hover:not(:disabled),
        .asdig-file-toolbar [data-file-action=trash]:not([hidden]), .asdig-file-tree-item:has([aria-current]),
        .asdig-file-favorite-row button:first-child:hover, .asdig-file-icon:hover,
        .asdig-file-address-suggestions [role=option]:is(:hover, [aria-selected=true])) {
        background: var(--asdig-dark-accent-soft);
        color: var(--asdig-dark-text);
    }
    html .asdig-file-page dialog:not([data-editor-size]) .asdig-file-dialog-actions [type=submit] {
        background: var(--asdig-dark-accent-soft);
        border-color: var(--asdig-dark-line);
        color: var(--asdig-dark-accent);
    }
    html .asdig-file-page dialog[data-editor-size]:has([data-file-editor][data-theme=light]),
    html .asdig-file-page [data-file-editor][data-theme=light] .asdig-code-tools input {
        color-scheme: light;
        background: var(--color-surface);
        border-color: var(--color-border);
        color: var(--color-text);
    }
    @media (forced-colors: none) {
        html[data-asdig-theme] .asdig-file-page [data-file-editor][data-theme=light] textarea:not([data-syntax-active]) {
            background: var(--color-surface);
            color: var(--color-text);
        }
        html[data-asdig-theme] .asdig-file-page [data-file-editor] textarea[data-syntax-active] {
            background: transparent;
            color: transparent;
        }
    }
</style>
@endif
    @include('asdesk-theme-styles')
</head>
<body class="asdig-file-page">
<main id="file-workspace" data-url="{{ route('admin.file-workspace.operate', absolute: false) }}" data-token="{{ csrf_token() }}" data-accounts="{{ $accounts->toJson() }}" data-admin-mode="{{ $adminMode ? 'true' : 'false' }}">
    @if ($adminMode)
        <a data-server-file-verify @if ($adminMode) data-file-server-access aria-haspopup="dialog" @endif hidden href="{{ route('admin.file-workspace.server-access', absolute: false) }}" class="p-2 text-sm text-blue-700">Verify Server mode again</a>
    @endif
    <div class="asdig-file-browser">
        <header class="asdig-file-top">
            <h1 class="text-base font-semibold">ASDesk File Manager · {{ $adminMode ? 'Server mode (root)' : 'Normal mode' }}</h1>
            <div class="asdig-file-controls">
                @if ($adminMode)
                    <span data-server-file-expiry="{{ $serverModeSeconds }}" class="px-2 text-xs" aria-label="Server mode time remaining">{{ $serverModeSeconds }}s remaining</span>
                    <form method="POST" action="{{ route('admin.file-workspace.server-lock', absolute: false) }}">
                        @csrf
                        <button type="submit" class="rounded border border-white px-2 py-1 text-xs">Lock Server mode</button>
                    </form>
                @endif
                <select data-file-layout-theme class="asdig-file-theme" aria-label="File Manager theme" title="File Manager theme">
                    <option value="classic">Classic</option>
                    <option value="explorer">Explorer</option>
                </select>
                <a @unless ($adminMode) data-file-server-access aria-haspopup="dialog" @endunless href="{{ route($adminMode ? 'admin.file-workspace.explorer' : 'admin.file-workspace.server-access', absolute: false) }}" class="asdig-header-icon" aria-label="{{ $adminMode ? 'Open Normal mode' : 'Open Server mode (root)' }}" title="{{ $adminMode ? 'Open Normal mode' : 'Open Server mode (root)' }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v6H4zM4 14h16v6H4zM7 7h1m-1 10h1m4-10h5m-5 10h5"/></svg>
                </a>
                <a href="{{ route('admin.file-workspace.index', absolute: false) }}" class="asdig-header-icon" aria-label="Back to panel" title="Back to panel">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4zM4 9h16m-7 3-3 2.5 3 2.5m-3-2.5h6"/></svg>
                </a>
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
                <div class="asdig-file-sidebar-footer">
                    <button type="button" data-file-sidebar-trash disabled>Trash</button>
                </div>
            </aside>
            <div class="asdig-file-main">
                <section data-file-trash-panel hidden aria-labelledby="file-trash-title">
                    <div class="asdig-trash-header">
                        <div>
                            <h2 id="file-trash-title">Folder Trash</h2>
                            <select data-file-trash-account aria-label="Hosting account for Trash" hidden></select>
                            <p data-file-trash-path class="asdig-trash-path"></p>
                            <p data-file-trash-status role="status" class="text-xs"></p>
                        </div>
                        <div class="asdig-trash-controls">
                            <button type="button" data-file-trash-empty data-permanent disabled>Empty Trash</button>
                            <button type="button" data-file-trash-close>Back to files</button>
                        </div>
                    </div>
                </section>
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
                    <table data-file-trash-table hidden aria-labelledby="file-trash-title">
                        <thead><tr>
                            <th scope="col">Name</th>
                            <th scope="col">Size</th>
                            <th scope="col">Deleted time</th>
                            <th scope="col">Original path</th>
                            <th scope="col">Actions</th>
                        </tr></thead>
                        <tbody data-file-trash-list></tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="asdig-file-footer" data-file-status role="status">Open a website from the tree to browse its files.</div>
    </div>
    <div data-file-menu class="asdig-file-menu" role="group" aria-label="File actions" hidden></div>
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
    <dialog data-file-server-verification
        data-qr-script="{{ asset('asdesk-server-file-qr.js') }}"
        data-explorer-url="{{ route('admin.file-workspace.explorer', ['server' => 1], absolute: false) }}"
        aria-labelledby="file-server-verification-title"
        class="asdig-compact-dialog">
        <header class="mb-4 flex items-center justify-between gap-3">
            <h2 id="file-server-verification-title" class="font-semibold">Verify Server Access</h2>
            <form method="dialog">
                <button class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Close</button>
            </form>
        </header>
        <p data-verification-status role="status" class="text-sm text-slate-600"></p>
        <div data-verification-content></div>
    </dialog>
</main>
<script src="{{ asset('asdesk-server-file-verification.js') }}?v={{ hash_file('sha256', public_path('asdesk-server-file-verification.js')) }}" defer></script>
<script src="{{ asset('asdesk-file-workspace.js') }}?v={{ hash_file('sha256', public_path('asdesk-file-workspace.js')) }}" defer></script>
</body>
</html>

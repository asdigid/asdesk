@include('asdesk-favicon')
@include('asdesk-theme-styles')
@if(request()->attributes->has('asdig_client_theme'))
@include('client-appearance-assets')
@endif
<style>
/* Scoped customer workspace: admin styles are untouched. */
body[data-customer-role]{margin:0;background:var(--color-bg);color:var(--color-text);font:14px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
@foreach (app()->tagged(\App\Contracts\CustomerWorkspaceSidebarExtension::class) as $workspaceExtension)
    @if ($workspaceExtension->assetsView())
        @include($workspaceExtension->assetsView())
    @endif
@endforeach
[data-customer-role] *{box-sizing:border-box}
[data-customer-role] [hidden]{display:none!important}
.customer-sidebar{position:fixed;inset:0 auto 0 0;width:232px;background:var(--color-surface-subtle);border-right:1px solid var(--customer-border);padding:16px 10px;overflow:auto;z-index:30}
.customer-brand{display:flex;align-items:center;gap:10px;padding:0 6px 20px;font-weight:700;color:var(--color-text)!important;text-decoration:none!important}
.customer-brand-expanded{display:block;width:100%;min-width:0;text-align:center}
.customer-brand-wordmark{display:block;width:100%;height:auto;border-radius:8px}
.customer-brand-icon{display:none;width:32px;height:32px;flex-shrink:0}
html[data-client-theme="dark"] .customer-brand-wordmark{background:var(--color-surface)}
.customer-brand small{display:block;color:var(--customer-muted);font-size:12px;font-weight:400}
.customer-sidebar nav{display:grid;gap:4px}.customer-sidebar nav a{padding:10px 12px;border-radius:6px;color:var(--color-text-secondary);text-decoration:none;font-weight:500}
.customer-sidebar nav a:hover,.customer-menu-group>summary:hover{background:var(--customer-soft)}
.customer-sidebar nav a[aria-current],.customer-menu-group:has(a[aria-current])>summary{background:var(--customer-soft);color:var(--customer-accent);font-weight:600}
.customer-workspace-switch{display:grid;gap:8px;margin-top:32px;padding:14px;border:1px solid var(--customer-border);border-radius:8px}.customer-workspace-switch small{color:var(--customer-muted)}
.customer-content{margin-left:232px;padding:0 32px 32px;max-width:none;min-height:100vh}.customer-header{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;min-height:76px;border-bottom:1px solid var(--customer-border);padding:16px 0;margin-bottom:24px}
[data-customer-role] h1{font-size:20px;font-weight:600;line-height:1.4}[data-customer-role] h2{font-size:16px;font-weight:600}[data-customer-role] h3{font-size:14px;font-weight:600}
[data-customer-role] a,[data-customer-role] summary{color:var(--customer-accent)}
.customer-content section{border:1px solid var(--customer-border);border-radius:8px;background:var(--color-surface);padding:20px;scroll-margin-top:20px}
.customer-content :is(input:not([type=checkbox]):not([type=hidden]),select,textarea){border:1px solid var(--color-border);border-radius:6px;padding:8px 10px;max-width:100%;color:var(--color-text);background:var(--color-surface);font:inherit}
.customer-content label{font-size:13px;font-weight:500;color:var(--color-text-secondary)}.customer-content input[type=checkbox]{accent-color:var(--customer-accent)}
.customer-content button{border:1px solid var(--customer-border);border-radius:6px;padding:9px 14px;color:var(--customer-accent);background:var(--color-surface);font:inherit;font-weight:600;cursor:pointer}
.customer-content button[class*="bg-blue"]{background:var(--customer-accent);border-color:var(--customer-accent);color:var(--color-on-primary)}.customer-content button:hover{filter:brightness(.95)}
[data-customer-role] :is(a,button,input,select,textarea,summary):focus-visible{outline:2px solid var(--customer-accent);outline-offset:3px}
.customer-content table{width:100%;border-collapse:collapse;text-align:left;font-size:13px}.customer-content th{background:var(--color-surface-subtle);color:var(--color-text-secondary);font-size:12px;font-weight:600}.customer-content :is(th,td){padding:12px;border-bottom:1px solid var(--customer-border);vertical-align:top}.customer-content tbody tr:nth-child(even){background:var(--color-surface-subtle)}.customer-content tbody tr:hover{background:var(--customer-soft)}
.customer-content td form{margin-bottom:8px}.customer-content td label{display:block}.customer-content nav a[aria-current]{background:var(--customer-soft);color:var(--customer-accent);border-bottom:2px solid var(--customer-accent);border-radius:0}
.customer-menu-toggle{display:none}.customer-skip{position:fixed;top:-80px;left:16px;z-index:100;background:var(--color-surface);padding:12px}.customer-skip:focus{top:10px}
@media(max-width:900px){.customer-sidebar{transform:translateX(-100%);transition:transform .15s}.customer-sidebar[data-open]{transform:none;box-shadow:8px 0 30px color-mix(in srgb, var(--color-shadow) 14.9%, transparent)}.customer-content{margin-left:0;padding:72px 16px 24px}.customer-menu-toggle{display:block;position:fixed;top:12px;left:16px;z-index:40;background:var(--color-surface);color:var(--customer-accent);border:1px solid var(--customer-border);border-radius:6px;padding:8px 12px}.customer-brand{padding-top:48px}.customer-header{margin-top:0}.customer-content section{padding:16px}}
@media(prefers-reduced-motion:reduce){.customer-sidebar{transition:none}}

/* Keep layout independent of compiled utility ordering. */
body[data-customer-role] .customer-content{padding:0 32px 32px;margin-left:232px}
body[data-customer-role] .customer-content > * + *{margin-top:24px}
body[data-customer-role] .customer-content .customer-header{margin-top:0}
body[data-customer-role] .customer-content #database-tools{display:flex;flex-wrap:wrap;gap:8px;border-bottom:1px solid var(--customer-border);padding-bottom:12px}
body[data-customer-role] .customer-content #database-tools a{padding:8px 14px;text-decoration:none}
body[data-customer-role] .customer-content .customer-header>div{display:flex;align-items:center;gap:16px;flex-wrap:wrap}
body[data-customer-role] .customer-content section>h2{margin:0 0 12px}
@media(max-width:900px){body[data-customer-role] .customer-content{margin-left:0;padding:72px 16px 24px}}


.customer-menu-group{border:0;padding:0;background:transparent}
.customer-menu-group summary{display:flex;align-items:center;justify-content:space-between;list-style:none;cursor:pointer;padding:10px 12px;border-radius:6px;color:var(--color-text-secondary);font-weight:500}
.customer-menu-group summary::-webkit-details-marker{display:none}.customer-menu-group summary::after{content:'›';font-size:18px;line-height:1}.customer-menu-group[open] summary::after{transform:rotate(90deg)}
.customer-menu-group summary:hover{background:var(--customer-soft)}
.customer-menu-children{display:grid;gap:2px;margin:2px 8px 8px 15px;padding-left:10px;border-left:1px solid var(--customer-border)}
.customer-sidebar nav .customer-menu-children a{padding:8px;font-size:13px}
.customer-planned-item{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px;color:var(--color-text);font-size:13px}
.customer-planned-item small{flex-shrink:0;border:1px solid var(--color-border);background:var(--color-surface);color:var(--color-text-secondary);border-radius:4px;padding:1px 5px;font-size:10px;font-weight:500}
</style>

<style>
body[data-customer-role] .customer-secondary-icon{display:inline-block;width:16px;height:16px;min-width:16px;flex:0 0 16px;vertical-align:middle;color:inherit;pointer-events:none}
body[data-customer-role] .customer-menu-children>a,body[data-customer-role] .customer-menu-children>.customer-planned-item{display:flex;align-items:center;gap:8px}
body[data-customer-role="client"] :is(.client-db-tabs,.client-mail-tabs,.client-domain-tabs,[data-workspace-tabs],[data-customer-tabs])>a{display:inline-flex;align-items:center;gap:8px}
body[data-customer-role] .customer-menu-children .customer-secondary-icon{opacity:.85}
</style>
<style>
#customer-navigation-loader{position:fixed;left:var(--nav-loader-x,50vw);top:var(--nav-loader-y,50vh);transform:translate(-50%,-50%);z-index:2147483500;display:grid;justify-items:center;gap:16px;width:min(200px,calc(100vw - 32px));padding:24px;border:1px solid var(--color-border);border-radius:12px;background:color-mix(in srgb, var(--color-primary) 70%, transparent);color:var(--color-on-primary);font-size:14px;font-weight:600;pointer-events:none;box-shadow:0 8px 30px color-mix(in srgb, var(--color-shadow) 12.16%, transparent)}#customer-navigation-loader[hidden]{display:none!important}.customer-navigation-spinner{width:64px;height:64px;border:4px solid color-mix(in srgb, var(--color-on-primary) 34.9%, transparent);border-top-color:white;border-radius:50%;animation:customer-navigation-spin .9s linear infinite}.customer-navigation-label{font-family:ui-monospace,monospace;white-space:nowrap;animation:none}@keyframes customer-navigation-spin{to{transform:rotate(360deg)}}@keyframes customer-navigation-type{0%{clip-path:inset(0 100% 0 0)}25%,100%{clip-path:inset(0)}}@media(prefers-reduced-motion:reduce){.customer-navigation-spinner,.customer-navigation-label{animation:none}}
</style>
<style>
body[data-customer-role="client"]{background:var(--color-surface-subtle)}
body[data-customer-role="client"] .customer-content button{padding:7px 12px;font-size:13px;font-weight:500}
body[data-customer-role="client"] #customer-navigation-loader{border-color:var(--color-border);background:color-mix(in srgb, var(--color-primary) 70%, transparent)}
body[data-customer-role="client"] dialog[data-client-management-dialog]{color:var(--color-text)}
body[data-customer-role="client"] dialog[data-client-management-dialog] button{padding:7px 12px;font-size:13px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--color-link)}
body[data-customer-role="client"] dialog[data-client-management-dialog] .cm-primary{background:var(--color-primary);color:var(--color-on-primary)}
body[data-customer-role="client"] #cm-root .cm-primary{background:var(--color-primary);border-color:var(--color-border)}
body[data-customer-role="client"] :is(.customer-content,.customer-topbar,dialog) :is(button,input[type=submit],input[type=button],a[role=button]):not(:where(nav *,[role=tablist] *,[role=tab],.asdig-file-toolbar *,.asdig-file-tree-item *,.asdig-file-actions *,.asdig-file-menu *,.asdig-file-dialog-actions *,.asdig-trash-dialog *,[data-editor-size] *,.asdig-compact-dialog *,[data-file-sort],[data-file-column-resize],[aria-label]:has(svg))){box-sizing:border-box;min-height:34px;padding:6px 10px!important;font-size:13px!important;line-height:20px!important}
</style>

<script>
@include('client-table-loader-runtime')
</script>
@if(request()->routeIs('client.*'))
<script>{!! file_get_contents(public_path('asdesk-content-loader.js')) !!}</script>
@endif

@if(request()->routeIs('client.*'))
<script>
@include('client-dns-actions-runtime')
</script>
@endif

<style>
body[data-customer-role] .customer-sidebar{display:flex;flex-direction:column;overflow:hidden;padding-bottom:0}
body[data-customer-role] .customer-sidebar nav{min-height:0;overflow:auto;align-content:start}
body[data-customer-role] .customer-sidebar > :is(.customer-drawer-brand-row,.customer-workspace-switch,.customer-sidebar-footer){flex-shrink:0}
.customer-sidebar-footer{margin-top:auto;padding:12px 16px;border-top:1px solid var(--customer-border);color:var(--customer-muted);font-size:11px;line-height:1.4}
.customer-sidebar-footer p{margin:0}
.customer-sidebar-footer .customer-sidebar-product{color:var(--color-text);font-size:12px;font-weight:500}
html[data-client-theme="dark"] .customer-sidebar-footer .customer-sidebar-product{color:var(--color-text)}
.customer-sidebar-version{color:var(--color-text-muted)}
@media(min-width:901px){
 body[data-customer-role][data-sidebar-collapsed] .customer-sidebar-footer{padding-inline:0;text-align:center}
 body[data-customer-role][data-sidebar-collapsed] :is(.customer-sidebar-product,.customer-sidebar-maker){display:none}
}
</style>

<style>
body[data-customer-role="client"] {
    --customer-footer-height: 40px;
    --customer-footer-inset: 0px;
    --customer-footer-gutter: 16px;
    --customer-back-to-top-size: 46px;
}
body[data-customer-role="client"] .customer-content {
    padding-bottom: calc(var(--customer-footer-height) + var(--customer-back-to-top-size) + 24px);
}
.customer-main-footer {
    position: fixed;
    inset: auto 0 0 var(--customer-footer-inset);
    z-index: 20;
    box-sizing: border-box;
    height: var(--customer-footer-height);
    padding: 6px var(--customer-footer-gutter);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 12px;
    border-top: 1px solid var(--customer-border);
    background: var(--color-bg);
    color: var(--customer-muted);
    font-size: 12px;
}
.customer-main-footer nav{display:flex;align-items:center;gap:8px}
.customer-main-footer a{color:inherit;text-decoration:none}
.customer-main-footer a:hover{text-decoration:underline}
.customer-back-to-top {
    position: fixed;
    z-index: 20;
    right: calc(var(--customer-footer-gutter) + 8px);
    bottom: calc(var(--customer-footer-height) + 12px);
    display: grid;
    place-items: center;
    width: var(--customer-back-to-top-size);
    height: var(--customer-back-to-top-size);
    border: 1px solid var(--color-border);
    border-radius: 12px;
    background: var(--color-primary);
    color: var(--color-on-primary);
    font-size: 22px;
    line-height: 1;
    text-decoration: none;
}
.customer-back-to-top[hidden],
body.client-files-fullscreen :is(.customer-main-footer, .customer-back-to-top) { display: none; }
.customer-main-footer a:focus-visible,
.customer-back-to-top:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: 2px; }
@media(min-width:901px){
    body[data-customer-role="client"] { --customer-footer-inset: 208px; --customer-footer-gutter: 32px; }
    body[data-customer-role="client"][data-sidebar-collapsed] { --customer-footer-inset: 80px; }
}
@media(max-width:640px){
    body[data-customer-role="client"] { --customer-footer-height: 56px; }
    .customer-main-footer { flex-direction: column; justify-content: center; text-align: center; }
}
</style>

<style>
details.customer-workspace-switch summary{display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;list-style:none;color:inherit}
details.customer-workspace-switch summary::-webkit-details-marker{display:none}
details.customer-workspace-switch summary :is(small,strong){display:block}
details.customer-workspace-switch[open] summary svg{transform:rotate(90deg)}
details.customer-workspace-switch summary:focus-visible{outline:2px solid var(--customer-accent);outline-offset:3px}
details.customer-workspace-switch{max-height:35dvh;overflow:auto}
details.customer-workspace-switch > a{display:block;overflow-wrap:anywhere}
</style>

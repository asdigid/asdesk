<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ $tools ? 'Database Tools' : $engineTabs[$engine] }} · ASDesk for Client</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
@include('client-databases-style')
</head><body data-customer-role="client">
@include('customer-workspace-sidebar', ['workspaceRole' => 'client', 'canOpenReseller' => auth()->user()->canAccessWorkspace('reseller'), 'canOpenClient' => true])
<main id="customer-content" class="customer-content space-y-6 p-6">
@include('customer-client-header', ['clientPageTitle' => $tools ? 'Database Tools' : $engineTabs[$engine]])
@include('client-databases-content')
</main>
<dialog id="client-database-dialog" class="client-db-dialog" aria-labelledby="client-database-dialog-title" closedby="none"><header><h2 id="client-database-dialog-title">Database operation</h2><button type="button" data-db-close>Close</button></header><p data-db-message role="status" aria-live="polite"></p><div data-db-body></div></dialog>
<div id="client-database-loader" role="status" aria-live="polite" hidden><span class="client-db-spinner" aria-hidden="true"></span><span class="client-db-loader-label">Loading content…</span></div>
@include('customer-workspace-script')
@include('client-databases-script')
</body></html>

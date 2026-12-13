<!doctype html>
<html lang="{{ app()->getLocale() }}"><head>
@include('asdesk-color-tokens')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ $groups[$group]['label'] }} · ASDesk for Client</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
@include('client-email-style')
</head><body data-customer-role="client">
@include('customer-workspace-sidebar', ['workspaceRole' => 'client', 'canOpenReseller' => auth()->user()->canAccessWorkspace('reseller'), 'canOpenClient' => true])
<main id="customer-content" class="customer-content space-y-6 p-6">
@include('customer-client-header', ['clientPageTitle' => $groups[$group]['label']])
@include('client-email-content')
</main>
<dialog id="client-email-dialog" class="client-mail-dialog" aria-labelledby="client-email-dialog-title" closedby="none"><header><h2 id="client-email-dialog-title">Mail operation</h2><button type="button" data-mail-close>Close</button></header><p data-mail-message role="status" aria-live="polite"></p><div data-mail-body></div></dialog>
<div id="client-email-loader" role="status" aria-live="polite" hidden><span class="client-mail-spinner" aria-hidden="true"></span><span class="client-mail-loader-label">Loading content…</span></div>
@include('customer-workspace-script')
@include('client-email-script')
</body></html>

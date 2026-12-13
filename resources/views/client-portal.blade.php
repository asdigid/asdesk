<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
@include('asdesk-color-tokens')
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard · ASDesk for Client</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@include('customer-workspace-assets')
</head>
<body class="bg-slate-50 text-slate-900" data-customer-role="client">
@include('customer-workspace-sidebar', ['workspaceRole' => 'client'])
<main id="customer-content" class="customer-content space-y-6 p-6">
    @include('customer-client-header')
    @include('customer-dashboard')
</main>
@include('customer-workspace-script')
@include('customer-page-loader')
<script src="{{ asset('asdesk-client-dashboard.js') }}?v=1" defer></script>
@include('customer-dashboard-storage-script')
</body>
</html>

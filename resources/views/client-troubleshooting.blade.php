<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
@include('asdesk-color-tokens')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Troubleshooting &amp; Repair · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('customer-workspace-assets')
</head>
<body data-customer-role="client">
    @include('customer-workspace-sidebar', ['workspaceRole' => 'client', 'canOpenClient' => true])
    <main id="customer-content" class="customer-content">
        @include('customer-client-header', ['clientPageTitle' => 'Troubleshooting & Repair'])
        <div class="customer-page-heading"><h1>Troubleshooting &amp; Repair</h1></div>
        @include('troubleshooting-checks')
    </main>
    @include('customer-workspace-script')
    @include('customer-page-loader')
</body>
</html>

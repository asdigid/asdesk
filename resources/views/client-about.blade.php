<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
@include('asdesk-color-tokens')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>About &amp; Version · ASDesk</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('customer-workspace-assets')
</head>
<body data-customer-role="client">
    @include('customer-workspace-sidebar', ['workspaceRole' => 'client', 'canOpenClient' => true])
    <main id="customer-content" class="customer-content">
        @include('customer-client-header', ['clientPageTitle' => 'About & Version'])
        <div class="customer-page-heading"><h1>About &amp; Version</h1></div>
        @include('about-version', ['showRuntime' => false])
    </main>
    @include('customer-workspace-script')
    @include('customer-page-loader')
</body>
</html>

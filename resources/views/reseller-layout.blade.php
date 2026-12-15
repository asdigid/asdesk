<!doctype html>
@php($theme = request()->attributes->get('asdig_client_theme', 'light'))
<html lang="{{ app()->getLocale() }}" data-client-theme="{{ $theme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · ASDesk</title>
    @include('asdesk-color-tokens')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('customer-workspace-assets')
    @stack('head')
</head>
<body data-customer-role="reseller">
    @include('customer-workspace-sidebar', ['workspaceRole' => 'reseller'])
    <main id="customer-content" class="customer-content space-y-6">
        @include('customer-client-header', ['clientPageTitle' => trim($__env->yieldContent('title'))])
        @if (session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
        @if ($errors->any())
            <ul role="alert" class="text-red-800">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @yield('content')
    </main>
    @include('customer-workspace-script')
    @stack('scripts')
</body>
</html>

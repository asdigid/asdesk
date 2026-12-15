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
    @if (request()->routeIs('reseller.accounts.index', 'reseller.accounts.packages', 'reseller.accounts.show', 'reseller.accounts.manage', 'reseller.accounts.edit'))
        <style>
            {!! file_get_contents(public_path('asdesk-account-workspace.css')) !!}
            {!! file_get_contents(public_path('asdesk-creation-flow.css')) !!}
            html[data-client-theme="dark"] :is([data-account-action-modal], #asdig-bulk-dialog) :is(.bg-white,.bg-slate-50) { background-color: var(--color-surface); }
            html[data-client-theme="dark"] [data-account-action-modal] :is(.text-slate-500,.text-slate-600,.text-slate-700) { color: var(--color-text-secondary); }
        </style>
    @endif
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
    @if (request()->routeIs('reseller.accounts.index', 'reseller.accounts.packages', 'reseller.accounts.show', 'reseller.accounts.manage', 'reseller.accounts.edit'))
        <script>
            {!! file_get_contents(public_path('asdesk-password-fields.js')) !!}
            {!! file_get_contents(public_path('asdesk-creation-flow.js')) !!}
            {!! file_get_contents(public_path('asdesk-account-actions.js')) !!}
        </script>
    @endif
    @stack('scripts')
</body>
</html>

@include('asdesk-color-tokens')
{{-- The public login proxy and the client port only serve a restricted set of external assets. --}}
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,{{ base64_encode(file_get_contents(public_path('asdesk-icon.svg'))) }}">
<style>
    {!! file_get_contents(public_path('asdesk-login.css')) !!}
    {!! file_get_contents(public_path('asdesk-buttons.css')) !!}
    @if ($compactLogin ?? false)
        {!! file_get_contents(public_path('asdesk-login-compact.css')) !!}
    @endif
    .asdesk-login {
        --asdesk-login-background: url('data:image/webp;base64,{{ base64_encode(file_get_contents(public_path('asdesk-login-background.webp'))) }}');
    }
</style>

@php
    $policy = \App\Support\PanelSecondFactor::policy();
    $enrolled = (bool) auth()->user()->client_totp_secret;
@endphp

@if (session('mfa_saved'))
    <p role="status" class="mb-4 text-sm text-green-700">Two-factor policy saved.</p>
@endif
@foreach ($errors->all() as $error)
    <p role="alert" class="mb-2 text-sm text-red-700">{{ $error }}</p>
@endforeach

<section class="mb-4 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Your authenticator</h2>
    @if ($enrolled)
        <p class="mt-2 text-sm">Enrolled</p>
        <a class="mt-2 inline-block text-sm text-blue-700" href="{{ route('admin.mfa.challenge', ['settings' => 1], absolute: false) }}">Verify authenticator</a>
    @endif
    @if (! $enrolled || \App\Support\PanelSecondFactor::verified(request(), auth()->user(), recent: true, key: 'security_settings_mfa'))
        <form method="post" action="{{ route('admin.mfa.enroll', absolute: false) }}" class="mt-3 space-y-3">
            @csrf
            <input type="hidden" name="action" value="setup">
            <label class="block text-sm">Current password
                <input name="current_password" type="password" required autocomplete="current-password" class="block rounded border border-slate-300 p-2">
            </label>
            <button class="rounded bg-blue-700 px-3 py-2 text-sm text-white">{{ $enrolled ? 'Replace authenticator' : 'Set up authenticator' }}</button>
        </form>
    @endif
    <p class="mt-3 text-sm text-slate-600">File Manager Server mode uses this same authenticator. Turning off Server Mode 2FA leaves the password unlock and selected duration in place.</p>
</section>

<section class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Require two-factor authentication</h2>
    <p class="mt-2 text-sm text-slate-600">Every active administrator must enroll before a policy can be enabled. Use Verify authenticator before saving security settings. Web Terminal verification is valid for 10 minutes.</p>
    <form method="post" action="{{ route('admin.mfa.policy', absolute: false) }}" class="mt-3 space-y-3">
        @csrf
        <label class="block text-sm"><input type="checkbox" name="client_authenticator_enabled" value="1" @checked($policy->client_authenticator_enabled ?? true) data-client-authenticator-toggle> Allow clients to use an authenticator</label>
        <p class="text-sm text-slate-600">When off, client authenticator enrollment and prompts are paused. Saved client enrollments are retained.</p>
        @foreach (['admin_login' => 'Admin Login', 'admin_files' => 'Admin File Manager', 'client_files' => 'Client File Manager', 'server_mode' => 'Server Mode 2FA', 'web_terminal' => 'Web Terminal 2FA', 'api_tokens' => 'API Token Creation 2FA'] as $key => $label)
            <label class="block text-sm"><input type="checkbox" name="{{ $key }}" value="1" @checked($policy->{$key} ?? false) @if ($key === 'client_files') data-client-files-requirement @disabled(! ($policy->client_authenticator_enabled ?? true)) @endif> {{ $label }}</label>
        @endforeach
        @if (property_exists($policy, 'server_mode_duration_minutes'))
            <label class="block text-sm">Default Server mode duration
                <select name="server_mode_duration_minutes" class="mt-1 block rounded border border-slate-300 p-2">
                    @foreach (\App\Support\PanelSecondFactor::SERVER_MODE_DURATIONS as $minutes)
                        <option value="{{ $minutes }}" @selected((int) old('server_mode_duration_minutes', $policy->server_mode_duration_minutes ?? 10) === $minutes)>{{ $minutes }} minutes</option>
                    @endforeach
                </select>
                <span class="mt-1 block text-slate-600">Preselected when unlocking Server mode. You can change it when verifying.</span>
            </label>
        @endif
        <label class="block text-sm">Current password
            <input name="current_password" type="password" required autocomplete="current-password" class="block rounded border border-slate-300 p-2">
        </label>
        <button class="rounded bg-blue-700 px-3 py-2 text-sm text-white">Save policy</button>
    </form>
</section>
<script>
(() => {
    const clientAuthenticatorToggle = document.querySelector('[data-client-authenticator-toggle]');
    const clientFilesRequirement = document.querySelector('[data-client-files-requirement]');
    clientAuthenticatorToggle?.addEventListener('change', () => {
        if (!clientFilesRequirement) return;
        clientFilesRequirement.disabled = !clientAuthenticatorToggle.checked;
        if (!clientAuthenticatorToggle.checked) clientFilesRequirement.checked = false;
    });
})();
</script>

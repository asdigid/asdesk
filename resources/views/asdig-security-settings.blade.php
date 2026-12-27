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
    <h2 class="font-semibold">Administrator authenticator</h2>
    @if ($enrolled)
        <p class="mt-2 text-sm">Enrolled</p>
        <a class="mt-2 inline-block text-sm text-blue-700" href="{{ route('admin.mfa.challenge', ['settings' => 1], absolute: false) }}">Verify authenticator</a>
    @endif
    @if (! $enrolled || \App\Support\PanelSecondFactor::verified(request(), auth()->user(), recent: true, key: 'security_settings_mfa'))
        <form method="post" action="{{ route('admin.mfa.enroll', absolute: false) }}" class="mt-3 space-y-3">
            @csrf
            <input type="hidden" name="action" value="setup">
            <label class="block text-sm">Current password
                <input name="current_password" type="password" required autocomplete="current-password" class="mt-1 block w-full max-w-2xl rounded border border-slate-300 p-2">
            </label>
            <button class="rounded bg-blue-700 px-3 py-2 text-sm text-white">{{ $enrolled ? 'Replace authenticator' : 'Set up authenticator' }}</button>
        </form>
    @endif
    <p class="mt-3 text-sm text-slate-600">Server Mode uses this authenticator when an administrator unlocks file management. Turning off that requirement keeps password unlock and the selected duration in place.</p>
</section>

<section class="rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">Two-factor requirements</h2>
    <p class="mt-2 text-sm text-slate-600">Use Verify authenticator before saving security settings. Every active administrator must enroll before an administrator requirement can be enabled. Web Terminal verification lasts 10 minutes.</p>
    <form method="post" action="{{ route('admin.mfa.policy', absolute: false) }}" class="mt-3 space-y-3">
        @csrf
        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-4">
            <legend class="px-1 font-medium">Administrator access</legend>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="admin_login" value="1" @checked($policy->admin_login ?? false)><span>Sign in Page</span></label>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="admin_files" value="1" @checked($policy->admin_files ?? false)><span>File Manager</span></label>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="server_mode" value="1" @checked($policy->server_mode ?? false)><span>Server Mode File Manager</span></label>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="web_terminal" value="1" @checked($policy->web_terminal ?? false)><span>Web Terminal access</span></label>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="api_tokens" value="1" @checked($policy->api_tokens ?? false)><span>API tokens</span></label>
        </fieldset>
        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-4">
            <legend class="px-1 font-medium">Client access</legend>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="client_authenticator_enabled" value="1" @checked($policy->client_authenticator_enabled ?? true) data-client-authenticator-toggle><span>Allow clients to use an authenticator</span></label>
            <p class="text-sm text-slate-600">When off, client enrollment and prompts are paused. Saved client enrollments are retained.</p>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="client_login" value="1" @checked($policy->client_login ?? false) data-client-requirement @disabled(! ($policy->client_authenticator_enabled ?? true))><span>Sign in Page</span></label>
            <label class="flex items-start gap-2 text-sm"><input class="mt-1" type="checkbox" name="client_files" value="1" @checked($policy->client_files ?? false) data-client-requirement @disabled(! ($policy->client_authenticator_enabled ?? true))><span>File Manager</span></label>
        </fieldset>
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
            <input name="current_password" type="password" required autocomplete="current-password" class="mt-1 block w-full max-w-2xl rounded border border-slate-300 p-2">
        </label>
        <button class="rounded bg-blue-700 px-3 py-2 text-sm text-white">Save policy</button>
    </form>
</section>
<script>
(() => {
    const clientAuthenticatorToggle = document.querySelector('[data-client-authenticator-toggle]');
    const clientRequirements = document.querySelectorAll('[data-client-requirement]');
    const syncClientRequirements = () => {
        clientRequirements.forEach((requirement) => {
            requirement.disabled = !clientAuthenticatorToggle?.checked;
            if (requirement.disabled) requirement.checked = false;
        });
    };
    clientAuthenticatorToggle?.addEventListener('change', syncClientRequirements);
    syncClientRequirements();
})();
</script>

@extends('admin-layout')
@section('title', 'Reseller Settings')
@section('content')
<div data-reseller-modal-content data-reseller-settings class="asdig-reseller-settings" data-settings-start="{{ in_array(old('mode'), ['save_preset', 'apply_preset'], true) ? 'defaults' : 'privileges' }}">
<div class="space-y-5">
    <h1 class="text-2xl font-semibold">Reseller settings</h1>
    <div class="asdig-reseller-identity">
        <div><h2>{{ $reseller->name }}</h2><p>{{ $reseller->contact_email }}</p></div>
        <span class="asdig-reseller-status">{{ $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Active' : 'Inactive') }}</span>
    </div>
    <nav class="asdig-reseller-tabs" aria-label="Reseller settings">
        <a data-reseller-modal href="{{ route('admin.resellers.show', $reseller, absolute: false) }}">Overview</a>
        <button type="button" data-reseller-settings-tab="privileges">Privileges</button>
        <button type="button" data-reseller-settings-tab="defaults">Defaults &amp; presets</button>
    </nav>
    @if(session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
    @if($errors->any())<ul role="alert" class="text-red-800">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <section id="reseller-sign-in" class="asdig-reseller-settings-card" aria-labelledby="reseller-sign-in-title">
        <h2 id="reseller-sign-in-title" class="font-semibold">Reseller sign-in</h2>
        <p class="text-sm">Use the linked ASDesk email and panel password on the Reseller sign-in page.</p>
        @if ($login)
            <p class="text-sm"><strong>Linked login:</strong> {{ $login->email }}</p>
        @endif
        @if (! $reseller->archived_at && ! $login?->is_admin)
            <form method="post" action="{{ route('admin.resellers.settings.save', $reseller) }}" class="asdig-reseller-settings-form">
                @csrf
                <input type="hidden" name="mode" value="login">
                @if ($login)
                    <input type="hidden" name="email" value="{{ $login->email }}">
                @else
                    <input type="hidden" name="link_existing_login" value="1">
                    <label for="linked-login-email" class="block text-sm font-medium">Existing ASDesk login email</label>
                    <input id="linked-login-email" type="email" name="email" value="{{ old('email') }}" required maxlength="254" class="block w-full rounded border p-2">
                @endif
                <label class="block text-sm">
                    <input type="checkbox" name="login_active" value="1" @checked(old('mode') === 'login' ? old('login_active') : ($login ? $reseller->login_enabled : true))>
                    Allow reseller sign-in
                </label>
                <div class="asdig-reseller-settings-actions">
                    <button class="asdig-reseller-settings-primary">{{ $login ? 'Save sign-in access' : 'Link existing login' }}</button>
                </div>
            </form>
        @elseif (! $login)
            <p class="text-sm">No linked login.</p>
        @endif
    </section>
    <form method="post" action="{{ route('admin.resellers.settings.save', $reseller) }}" class="asdig-reseller-settings-form">
        @csrf<input type="hidden" name="mode" value="profile">
        <div data-reseller-settings-panel="privileges"><fieldset class="asdig-reseller-settings-card"><legend>Limits and privileges</legend>
        @if ($reseller->featureSet)
            <p class="text-sm">Active feature set: {{ $reseller->featureSet->name }}. The individual privileges below apply when the feature set is removed.</p>
        @endif
        <a data-reseller-modal class="text-sm text-blue-700 underline" href="{{ route('admin.resellers.edit', $reseller, absolute: false) }}">Change assigned feature set</a>
        <p class="text-sm">Use 0 for unlimited. Account slots are enforced. Disk and bandwidth allowances are saved for reference.</p>
        <div class="asdig-reseller-settings-grid">
            @foreach(['account_limit' => 'Account limit', 'disk_quota_mb' => 'Disk quota (MiB)', 'bandwidth_limit_gb' => 'Monthly bandwidth (GiB)'] as $key => $label)
                <label>{{ $label }}<input type="number" min="0" required name="{{ $key }}" value="{{ old($key, $reseller->$key) }}" class="block w-full rounded border p-2"></label>
            @endforeach
        </div>
        <fieldset><legend class="font-medium">Allowed actions</legend>
            @foreach(\App\Models\Reseller::PRIVILEGES as $key => $label)
                <label class="mt-2 block"><input name="privileges[]" type="checkbox" value="{{ $key }}" @checked(in_array($key, (array) (old('mode') === 'profile' ? old('privileges', []) : $reseller->privileges)))> {{ $label }}</label>
            @endforeach
        </fieldset>
        <fieldset><legend class="font-medium">Approved hosting packages</legend>
            @forelse($packages as $package)
                <label class="mt-2 block"><input name="approved_packages[]" type="checkbox" value="{{ $package->id }}" @checked(in_array($package->id, (array) (old('mode') === 'profile' ? old('approved_packages', []) : $reseller->approved_packages)))> {{ $package->name }}</label>
            @empty<p class="text-sm text-slate-600">No active hosting packages.</p>@endforelse
        </fieldset>
        </fieldset>
        <div class="asdig-reseller-settings-actions"><button class="asdig-reseller-settings-primary">Apply Changes</button><a data-reseller-modal href="{{ route('admin.resellers.show', $reseller, absolute: false) }}">Cancel</a></div>
        </div>
        <div data-reseller-settings-panel="defaults"><fieldset class="asdig-reseller-settings-card"><legend>Provisioning defaults</legend>
        <p class="text-sm">Nameservers apply when provisioning creates a new DNS zone. Leave both blank to inherit. Enter external nameservers or nameservers with server-configured glue.</p>
        <div class="asdig-reseller-settings-grid">
            <label>Primary nameserver<input name="ns1" value="{{ old('ns1', $reseller->nameservers[0] ?? '') }}" class="block w-full rounded border p-2"></label>
            <label>Secondary nameserver<input name="ns2" value="{{ old('ns2', $reseller->nameservers[1] ?? '') }}" class="block w-full rounded border p-2"></label>
            <label>Shared IPv4<select name="shared_ip" class="block w-full rounded border p-2">
                <option value="">Inherit server shared IPv4</option>
                @foreach(array_unique(array_filter([$serverIp, $reseller->shared_ip])) as $ip)
                    <option value="{{ $ip }}" @selected(old('shared_ip', $reseller->shared_ip) === $ip)>{{ $ip }}</option>
                @endforeach
            </select></label>
        </div>
        <p class="text-sm">This server provisions on its configured shared IPv4.</p>
        </fieldset>
        <p class="asdig-reseller-settings-note">Changes save the reseller's limits, privileges and provisioning defaults together.</p>
        <div class="asdig-reseller-settings-actions"><button class="asdig-reseller-settings-primary">Apply Changes</button><a data-reseller-modal href="{{ route('admin.resellers.show', $reseller, absolute: false) }}">Cancel</a></div>
        </div>
    </form>
    <section data-reseller-settings-panel="defaults" class="asdig-reseller-settings-card asdig-reseller-presets">
        <h2 class="font-semibold">Reseller package presets</h2>
        <p class="text-sm">Presets copy saved limits and privileges. Approved hosting packages and provisioning defaults are set per reseller.</p>
        <form method="post" action="{{ route('admin.resellers.settings.save', $reseller) }}" class="flex flex-wrap items-center gap-2">
            @csrf<input type="hidden" name="mode" value="save_preset">
            <label>Preset name <input name="preset_name" required maxlength="120" class="rounded border p-2"></label>
            <button class="rounded-lg border px-4 py-2">Save current settings as preset</button>
        </form>
        @if($presets->isNotEmpty())
            <form method="post" action="{{ route('admin.resellers.settings.save', $reseller) }}" class="flex flex-wrap items-center gap-2">
                @csrf<input type="hidden" name="mode" value="apply_preset">
                <label>Preset <select name="preset_id" required class="rounded border p-2"><option value="">Choose preset</option>
                    @foreach($presets as $preset)<option value="{{ $preset->id }}">{{ $preset->name }}</option>@endforeach
                </select></label>
                <button class="rounded-lg border px-4 py-2">Apply preset</button>
            </form>
        @endif
    </section>
</div>
</div>
@endsection

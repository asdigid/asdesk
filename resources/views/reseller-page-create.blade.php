@extends('reseller-layout')
@section('title', 'Create Account')
@section('content')
<section id="create-account" class="rounded-xl border bg-white p-5">
            <h2 class="font-semibold">{{ \App\AdminAppearance::text('Create hosting account') }}</h2>
            @if (! $reseller->allows('create'))
                <p>Ask Admin to enable hosting account creation for this reseller.</p>
            @elseif ($remaining === 0)
                <p>All account slots are in use.</p>
            @else
            <form method="post" action="{{ route('reseller.accounts.store') }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf
                @foreach(['contact_name' => 'Contact name', 'contact_email' => 'Contact email', 'username' => 'Username', 'primary_domain' => 'Primary domain'] as $name => $label)
                    <label>{{ $label }}<input class="block w-full rounded border p-2" name="{{ $name }}" value="{{ old($name) }}" required></label>
                @endforeach
                <label>Password<input class="block w-full rounded border p-2" name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required></label>
                <label>Confirm password<input class="block w-full rounded border p-2" name="password_confirmation" type="password" autocomplete="new-password" required></label>
                <input type="hidden" name="php_version" value="default">
                <p class="text-sm">Website default PHP {{ $phpDefault }}</p>
                @if($reseller->allows('package'))
                    <label>Hosting package<select class="block w-full rounded border p-2" name="hosting_package_id"><option value="" data-backup-enabled="1">Server defaults</option>
                        @foreach($packages as $package)<option value="{{ $package->id }}" data-backup-enabled="{{ $package->backup_enabled ? 1 : 0 }}" @selected((string) old('hosting_package_id') === (string) $package->id)>{{ $package->name }}</option>@endforeach
                    </select></label>
                @endif
                @if($reseller->allows('backup'))
                <input type="hidden" name="backup_enabled" value="0"><label><input type="checkbox" name="backup_enabled" value="1" data-reseller-backup> Allow client backups</label>
                <script>(()=>{const checkbox=document.querySelector('[data-reseller-backup]');if(!checkbox)return;const form=checkbox.form,packages=form.querySelector('[name="hosting_package_id"]');function sync(){const allowed=!packages||packages.selectedOptions[0]?.dataset.backupEnabled==='1';checkbox.disabled=!allowed;checkbox.checked=allowed;}packages?.addEventListener('change',sync);sync();})();</script>
                @endif
                <label><input type="checkbox" name="ssl_requested" value="1" @checked(old('ssl_requested'))> Request SSL</label>
                <div><button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Queue provisioning</button></div>
            </form>
            @endif
        </section>
@endsection

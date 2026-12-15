@extends('admin-layout')
@section('title', $reseller->exists ? 'Edit Reseller' : 'Add Reseller')
@section('content')
<div data-reseller-modal-content>
<div class="mb-8"><a href="{{ route('admin.resellers.index', absolute: false) }}" class="text-sm font-medium text-blue-600 hover:underline">← Resellers</a><h1 class="mt-4 text-2xl font-semibold">{{ $reseller->exists ? 'Edit Reseller' : 'Add Reseller' }}</h1><p class="mt-3 text-sm leading-6 text-slate-500">Set the limits for accounts managed by this reseller.</p></div>
@if($errors->any())<div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800"><ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if(session('status'))<div role="status" class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</div>@endif<section class="rounded-2xl border border-slate-200 bg-white p-6"><form method="POST" action="{{ $reseller->exists ? route('admin.resellers.update', $reseller, absolute: false) : route('admin.resellers.store', absolute: false) }}" class="space-y-6">@csrf @if($reseller->exists) @method('PATCH') @endif
<label class="block text-sm font-medium">{{ $reseller->exists ? 'Linked hosting account' : 'Link an existing hosting account (optional)' }}
    <select name="hosting_account_id" @unless($reseller->exists) data-reseller-account @endunless class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
        <option value="">{{ $reseller->exists ? 'No linked hosting account' : 'Standalone reseller' }}</option>
        @foreach ($hostingAccounts as $account)
            <option value="{{ $account->id }}" data-reseller-name="{{ $account->username }}" data-reseller-email="{{ $account->contact_email }}" @selected((string) old('hosting_account_id', $reseller->hosting_account_id) === (string) $account->id)>{{ $account->username }} · {{ $account->primary_domain }}</option>
        @endforeach
    </select>
    @if ($reseller->exists)
        <span class="mt-2 block text-xs font-normal text-slate-500">Choose another account to replace the link, or choose No linked hosting account to remove it. Your linked sign-in email and assigned customer accounts stay as they are.</span>
        @if ($reseller->login_user_id === null)
            <span class="mt-2 block text-xs font-normal text-slate-500">Changing this link can change which hosting account’s ASDesk login has reseller access when reseller sign-in is enabled.</span>
        @endif
    @endif
</label>
@unless ($reseller->exists)
<label class="block text-sm font-medium" for="reseller-login-email">
    Existing ASDesk login email (optional)
    <input id="reseller-login-email" name="login_email" type="email" maxlength="254" value="{{ old('login_email') }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
    <span class="mt-2 block text-xs font-normal text-slate-500">The linked user signs in to the Reseller workspace with their existing ASDesk password.</span>
</label>
@endunless
<div class="grid gap-6 md:grid-cols-2"><div><label for="name" class="block text-sm font-medium text-slate-700">Reseller name</label><input id="name" name="name" required maxlength="120" value="{{ old('name', $reseller->name) }}" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:ring-blue-500"></div><div><label for="contact_email" class="block text-sm font-medium text-slate-700">Contact email</label><input id="contact_email" name="contact_email" type="email" required maxlength="254" value="{{ old('contact_email', $reseller->contact_email) }}" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-blue-500 focus:ring-blue-500"></div></div>
<fieldset class="space-y-3 rounded-xl border border-slate-200 p-4">
    <legend class="px-2 font-semibold">Reseller limits</legend>
    <p class="text-sm text-slate-600">Use 0 for unlimited. The account limit applies to new assignments, including queued transfers. Disk and bandwidth allowances cap package allocations when overselling is disabled.</p>
    @unless ($reseller->exists)
        <label class="block text-sm">Reseller package
            <select name="reseller_package_id" data-reseller-package class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="">Custom limits</option>
                @foreach ($resellerPackages as $package)
                    <option value="{{ $package->id }}" data-limits="{{ json_encode($package->limits(), JSON_THROW_ON_ERROR) }}" @selected((string) old('reseller_package_id') === (string) $package->id)>{{ $package->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="block text-sm"><input type="checkbox" name="customize_limits" value="1" @checked(old('customize_limits'))> Override the selected package limits</label>
    @endunless
    <div class="grid gap-4 sm:grid-cols-3">
        @foreach (\App\Models\ResellerPackage::LIMITS as $field => [$label, $maximum])
            <label class="block text-sm">{{ $label }}
                <input type="number" name="{{ $field }}" min="0" max="{{ $maximum }}" step="1" required value="{{ old($field, $reseller->$field ?? 0) }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
        @endforeach
    </div>
    @if ($reseller->exists)
        @php($oversellingChoice = old('overselling_override', $reseller->overselling_override === null ? '' : (int) $reseller->overselling_override))
        <div>
            <label for="reseller-overselling-override" class="block text-sm font-medium">Overselling</label>
            <select id="reseller-overselling-override" name="overselling_override" aria-describedby="reseller-overselling-override-help"
                class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="" @selected((string) $oversellingChoice === '')>Use global default ({{ \App\PanelFeatureSettings::resellerOversellingEnabled() ? 'Enabled' : 'Disabled' }})</option>
                <option value="1" @selected((string) $oversellingChoice === '1')>Enabled</option>
                <option value="0" @selected((string) $oversellingChoice === '0')>Disabled</option>
            </select>
            <p id="reseller-overselling-override-help" class="mt-2 text-sm text-slate-600">Controls whether this reseller can allocate package disk space and monthly bandwidth above their total allowances.</p>
        </div>
    @endif
</fieldset>
@include('reseller-feature-set')
<input type="hidden" name="is_active" value="0"><label class="flex items-center gap-3 text-sm"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $reseller->is_active)) class="rounded border-slate-300 text-blue-600">Available for account assignment</label><p class="text-xs text-slate-500">Deactivating a reseller hides it from new assignments and preserves its existing accounts.</p><button class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">{{ $reseller->exists ? 'Save Reseller' : 'Create Reseller' }}</button></form></section>
</div>
@endsection

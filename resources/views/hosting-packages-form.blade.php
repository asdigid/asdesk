@php
    $reseller = $reseller ?? null;
    $packagesRoute = $reseller ? 'reseller.accounts.packages' : 'admin.hosting-packages.index';
@endphp
@extends($reseller ? 'reseller-layout' : 'admin-layout')
@section('title', $package->exists ? 'Edit Package' : 'Create Package')
@section('content')
<div class="mb-8"><a href="{{ route($packagesRoute, absolute: false) }}" class="text-sm font-medium text-blue-600 hover:underline">← Packages</a><h1 class="mt-4 text-2xl font-semibold">{{ $package->exists ? 'Edit Package' : 'Create Package' }}</h1>@if($package->exists)<p class="mt-2 text-sm text-slate-500">Revision {{ $package->revision }} · {{ $package->accounts_count }} captured account assignments</p>@endif</div>
@if(session('status'))<div role="status" class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('status') }}</div>@endif
@if($errors->any())<div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800"><ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@unless ($reseller) @include('package-enforcement-note') @endunless
<form method="POST" action="{{ $package->exists ? ($reseller ? route('reseller.accounts.packages.update', ['edit' => $package->id], absolute: false) : route('admin.hosting-packages.update', $package, absolute: false)) : route($reseller ? 'reseller.accounts.packages.store' : 'admin.hosting-packages.store', absolute: false) }}" data-package-form class="space-y-6">
@csrf
@if($package->exists) @method('PATCH') @endif
<section class="rounded-2xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Package details</h2><div class="mt-5 grid gap-6 md:grid-cols-2"><div><label for="name" class="block text-sm font-medium text-slate-700">Name</label><input id="name" name="name" value="{{ old('name', $package->name) }}" required maxlength="80" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></div><div><label for="description" class="block text-sm font-medium text-slate-700">Description</label><input id="description" name="description" value="{{ old('description', $package->description) }}" maxlength="500" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></div></div><input type="hidden" name="is_active" value="0"><label class="mt-5 flex items-center gap-3 text-sm"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $package->is_active)) class="rounded border-slate-300 text-blue-600">Available for new accounts</label></section>
<section class="rounded-2xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Process and PHP limits</h2><div class="mt-5 grid gap-6 md:grid-cols-2 xl:grid-cols-4">
@foreach([
    ['process_limit', 'Total Linux processes / threads', 1, 4096, 'Saved only — account-wide enforcement is not active.'],
    ['php_max_children', 'PHP workers', 1, 16, 'Enforced per PHP-FPM pool.'],
    ['request_timeout', 'PHP request timeout (seconds)', 10, 600, 'Enforced for PHP-FPM requests, including post-response work.'],
    ['open_files', 'Open files per PHP worker', 256, 65536, 'Enforced per PHP-FPM child process.'],
] as [$field, $label, $minimum, $maximum, $help])
<div><label for="{{ $field }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label><input id="{{ $field }}" name="{{ $field }}" type="number" min="{{ $minimum }}" max="{{ $maximum }}" step="1" value="{{ old($field, $package->$field) }}" required class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><p class="mt-2 text-xs leading-5 {{ $field === 'process_limit' ? 'text-amber-700' : 'text-emerald-700' }}">{{ $help }}</p></div>
@endforeach
</div><p class="mt-4 text-xs text-slate-500">Total processes must be at least 1. PHP workers cannot exceed the configured total process limit.</p></section>
<section class="rounded-2xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Hosting allowances </h2><p class="mt-2 text-xs leading-5 text-slate-500">0 means unlimited for count and size allowances. See Account Limits for enforcement details.</p><div class="mt-5 grid gap-6 md:grid-cols-2 xl:grid-cols-3">
@foreach(['disk_space_mb' => 'Disk space (MiB)', 'bandwidth_gb' => 'Bandwidth (GiB / month)', 'domains_limit' => 'Additional domains', 'databases_limit' => 'Databases', 'mailboxes_limit' => 'Mailboxes', 'ftp_accounts_limit' => 'FTP accounts'] as $field => $label)
<div><label for="{{ $field }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label><input id="{{ $field }}" name="{{ $field }}" type="number" min="0" max="{{ in_array($field, ['disk_space_mb', 'bandwidth_gb'], true) ? 2147483647 : 100000 }}" step="1" value="{{ old($field, $package->$field) }}" required class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"></div>
@endforeach
</div></section>
<section class="rounded-2xl border border-slate-200 bg-white p-6"><h2 class="font-semibold">Service preferences</h2><div class="mt-5 flex flex-wrap gap-6">@foreach(['backup_enabled' => 'Enable scheduled backups by default for new accounts'] as $field => $label)<input type="hidden" name="{{ $field }}" value="0"><label class="flex items-center gap-3 text-sm text-slate-700"><input type="checkbox" name="{{ $field }}" value="1" @checked(old($field, $package->$field)) class="rounded border-slate-300 text-blue-600">{{ $label }}</label>@endforeach</div><p class="mt-3 text-xs text-slate-500">{{ $reseller ? "Allows client backups when the account and reseller permissions permit them." : "This preselects scheduled backups when an administrator chooses this package in Create Account. The administrator can change the selection before saving." }}</p></section>
<div class="flex flex-wrap gap-3"><button class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">{{ $package->exists ? 'Save package revision' : 'Create Package' }}</button><a href="{{ route($packagesRoute, absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-5 py-3 text-sm text-slate-600">Cancel</a></div>
</form>
@endsection

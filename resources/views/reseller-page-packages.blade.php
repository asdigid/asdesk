@extends('reseller-layout')
@section('title', 'Packages')
@section('content')
<div data-reseller-account-heading class="flex flex-wrap items-center justify-between gap-3">
    <div><h1 class="text-xl font-semibold">Packages</h1><p class="mt-1">Manage reusable hosting limits for customer accounts.</p></div>
    @if ($reseller->allows('package_management'))
        <a class="rounded-lg bg-blue-600 text-sm font-semibold text-white" data-account-list-create data-package-editor href="{{ route('reseller.accounts.packages', ['create' => 1], absolute: false) }}">Add Package</a>
    @endif
</div>
<form method="get" action="{{ route('reseller.accounts.packages', absolute: false) }}" data-package-filter>
    <label for="package-search" class="block text-sm">Search packages</label>
    <input id="package-search" name="q" type="search" value="{{ $search }}" maxlength="80" placeholder="Package name">
    <button type="submit">Search</button>
</form>
<p role="status" data-package-status></p>
<div data-package-results>
    <div class="overflow-x-auto rounded-lg border bg-white">
        <table aria-label="Hosting packages">
            <thead><tr><th>Package</th><th>Total processes</th><th>PHP workers</th><th>Timeout / open files</th><th>Accounts</th></tr></thead>
            <tbody>
                @forelse ($packages as $package)
                    <tr data-package-row class="cursor-pointer">
                        <td><button type="button" class="font-semibold" data-package-manage>{{ $package->name }}</button><p class="text-xs">Revision {{ $package->revision }} · {{ $package->is_active ? 'Active' : 'Inactive' }}</p>
                            <template>
                                @if ($package->description)<p>{{ $package->description }}</p>@endif
                                <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                                    @foreach (['disk_space_mb' => 'Disk quota (MiB)', 'bandwidth_gb' => 'Monthly bandwidth (GiB)', 'domains_limit' => 'Additional domains', 'databases_limit' => 'Databases', 'mailboxes_limit' => 'Mailboxes', 'ftp_accounts_limit' => 'FTP accounts'] as $limit => $label)
                                        <div><dt>{{ $label }}</dt><dd class="font-semibold">{{ $package->$limit ? number_format($package->$limit) : 'Unlimited' }}</dd></div>
                                    @endforeach
                                </dl>
                                @if ((int) $package->owner_reseller_id === $reseller->id && $reseller->allows('package_management'))
                                    <a class="customer-primary mt-4 inline-block rounded-lg px-3 py-2" data-package-editor href="{{ route('reseller.accounts.packages', ['edit' => $package->id], absolute: false) }}">Edit Package</a>
                                @endif
                            </template>
                        </td>
                        <td>{{ number_format($package->process_limit) }}</td><td>{{ number_format($package->php_max_children) }}</td>
                        <td>{{ $package->request_timeout }}s / {{ number_format($package->open_files) }}</td><td>{{ $package->accounts_count }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">{{ $search === '' ? 'No hosting packages have been approved.' : 'No packages match this search.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-package-pagination>{{ $packages->links() }}</div>
</div>
<dialog class="asdig-modal" data-package-dialog aria-labelledby="package-dialog-title">
    <header class="flex items-center justify-between border-b px-4 py-3">
        <h2 id="package-dialog-title" class="font-semibold">Package</h2>
        <button type="button" data-package-close>Close</button>
    </header>
    <p role="alert" class="px-4" data-package-error></p>
    <div class="p-4" data-package-body></div>
</dialog>
<style>
[data-package-dialog] { background: var(--color-surface); color: var(--color-text); }
[data-package-dialog] form > section { padding: .875rem; background: var(--color-surface); border-color: var(--color-border); }
[data-package-dialog] form > * + * { margin-top: .75rem; }
[data-package-dialog] form .grid { margin-top: .625rem; gap: .625rem .875rem; }
[data-package-dialog] form input:not([type="checkbox"], [type="hidden"]) { margin-top: .25rem; padding: .375rem .625rem; border-color: var(--color-border); }
[data-package-dialog] form label, [data-package-dialog] form p { color: var(--color-text-secondary); }
[data-package-dialog] form :is(button, a) { padding: .5rem .75rem; }
[data-package-error]:empty, [data-package-status]:empty { display: none; }
</style>
@endsection

@push('scripts')
<script>{!! file_get_contents(public_path('asdesk-reseller-packages.js')) !!}</script>
@endpush

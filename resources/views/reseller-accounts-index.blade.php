@extends('reseller-layout')
@section('title', 'Accounts')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1>Hosting Accounts</h1>
    @if ($reseller->allows('create'))
        <a class="customer-primary rounded-lg px-4 py-2" href="{{ route('reseller.accounts.create', absolute: false) }}">Create Account</a>
    @endif
</div>
<form method="GET" action="{{ route('reseller.accounts.index', absolute: false) }}" class="flex flex-wrap items-end gap-4 rounded-xl border bg-white p-4">
    <label>Search accounts<input class="block rounded border p-2" type="search" name="q" value="{{ $search }}" maxlength="120" placeholder="Username or domain"></label>
    <label>Status<select class="block rounded border p-2" name="status">
        <option value="">All statuses</option>
        @foreach ($states as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
    </select></label>
    <button>Filter</button>
    @if ($search !== '' || $status)<a class="underline" href="{{ route('reseller.accounts.index', absolute: false) }}">Reset</a>@endif
</form>
<section class="rounded-xl border bg-white p-5">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <caption class="sr-only">Assigned hosting accounts</caption>
            <thead><tr><th>Account</th><th>Domain</th><th>Package</th><th>Status</th><th>Disk (MiB)</th><th>Monthly bandwidth (GiB)</th></tr></thead>
            <tbody>
            @forelse ($accounts as $account)
                <tr>
                    <td><a class="font-semibold underline" href="{{ route('reseller.accounts.show', $account, absolute: false) }}">{{ $account->username }}</a></td>
                    <td>{{ $account->primary_domain }}</td><td>{{ $account->package_snapshot['name'] ?? 'Server defaults' }}</td><td>{{ $account->statusLabel() }}</td>
                    <td>{{ $usageReport['disk']['samples']->has($account->id) ? number_format($usageReport['disk']['samples'][$account->id] / 1048576, 2) : 'Unavailable' }}</td>
                    <td>{{ $usageReport['bandwidth']['samples']->has($account->id) ? number_format($usageReport['bandwidth']['samples'][$account->id] / 1073741824, 2) : 'Unavailable' }}</td>
                </tr>
            @empty
                <tr><td colspan="6">{{ $search !== '' || $status ? 'No accounts match these filters.' : 'No assigned accounts.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $accounts->links() }}
</section>
@endsection

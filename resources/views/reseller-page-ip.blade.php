@extends('reseller-layout')
@section('title', 'IP Assignment')
@section('content')
<section id="ip-assignment">
        <h2>{{ \App\AdminAppearance::text('IP Assignment') }}</h2>
        <p>Shared provisioning IP · {{ $reseller->shared_ip ?? $sharedIp ?? 'Unavailable' }}</p>
        @if (! $reseller->allows('dedicated_ip'))
            <p class="mt-2">Ask Admin to grant permission to assign dedicated IPs.</p>
        @else
            <p class="mt-2">Dedicated IPv4 applies to the account’s primary website. Use the shared IP before adding more websites or transferring the account. For external DNS, set the primary domain’s A record to the selected address after the operation succeeds.</p>
            @php($availableIps = $dedicatedIps->whereNull('hosting_account_id')->whereNull('reserved_by_operation'))
            <p>{{ $availableIps->count() }} available · {{ $dedicatedIps->whereNotNull('reserved_by_operation')->count() }} pending</p>
            @if ($dedicatedIps->isEmpty())
                <p>No dedicated IPv4 addresses have been allocated to this reseller.</p>
            @else
                <ul class="space-y-3">
                    @forelse ($accounts as $account)
                        @php($current = $dedicatedIps->firstWhere('hosting_account_id', $account->id))
                        <li>
                            <strong>{{ $account->username }}</strong> · {{ $account->primary_domain }} · {{ $current?->address ?? 'Shared' }}
                            @if (in_array($account->status, ['active', 'ssl_pending', 'suspended'], true) && ($current || $availableIps->isNotEmpty()))
                                <form method="post" action="{{ route('reseller.hosting.ip.assign', $account) }}" class="mt-1 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <label for="hosting-ip-{{ $account->id }}" class="sr-only">IPv4 address for {{ $account->username }}</label>
                                    <select id="hosting-ip-{{ $account->id }}" name="ip" class="rounded border p-2">
                                        <option value="">Shared IP</option>
                                        @foreach ($availableIps as $address)<option value="{{ $address->id }}">{{ $address->address }}</option>@endforeach
                                    </select>
                                    <button class="rounded border px-3 py-2">Queue IP change</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li>No assigned accounts.</li>
                    @endforelse
                </ul>
                <div>{{ $accounts->fragment('ip-assignment')->links() }}</div>
            @endif
        @endif
    </section>
@endsection

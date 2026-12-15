@extends('reseller-layout')
@section('title', 'Packages')
@section('content')
<h1>Packages</h1>
<section class="overflow-x-auto rounded-xl border bg-white p-5">
    <table class="w-full text-left">
        <caption class="sr-only">Packages approved for this reseller</caption>
        <thead><tr><th>Package</th><th>Disk quota (MiB)</th><th>Monthly bandwidth (GiB)</th><th>Domains</th><th>Databases</th><th>Mailboxes</th></tr></thead>
        <tbody>
            @forelse ($packages as $package)
                <tr>
                    <td class="font-semibold">{{ $package->name }}</td>
                    @foreach (['disk_space_mb', 'bandwidth_gb', 'domains_limit', 'databases_limit', 'mailboxes_limit'] as $limit)
                        <td>{{ $package->$limit ? number_format($package->$limit) : 'Unlimited' }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="6">No hosting packages have been approved.</td></tr>
            @endforelse
        </tbody>
    </table>
</section>
@endsection

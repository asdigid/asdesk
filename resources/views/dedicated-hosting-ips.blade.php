@extends('admin-layout')
@section('title', 'Dedicated IP Pools')
@section('content')
<div class="space-y-5">
    <h1 class="text-2xl font-semibold">Dedicated IP Pools</h1>
    <p>Allocate an additional public IPv4 already configured on this server. The selected reseller can assign it to a customer account with the dedicated IP privilege.</p>
    @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
    @foreach ($errors->all() as $error)<p role="alert" class="text-red-700">{{ $error }}</p>@endforeach

    @if ($candidates === [])
        <p>No unused dedicated IPv4 addresses are visible in the server inventory.</p>
    @else
        <form method="post" action="{{ route('admin.resellers.ips.allocate') }}" class="flex flex-wrap items-end gap-4 rounded-xl border bg-white p-4">
            @csrf
            <label>IPv4 address<select name="address" class="block w-full rounded border p-2">
                @foreach ($candidates as $address)<option>{{ $address }}</option>@endforeach
            </select></label>
            <label>Reseller<select name="reseller_id" required class="block w-full rounded border p-2">
                <option value="">Choose a reseller</option>
                @foreach ($resellers as $reseller)<option value="{{ $reseller->id }}">{{ $reseller->name }}</option>@endforeach
            </select></label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-white">Allocate IP</button>
        </form>
    @endif

    <div class="overflow-x-auto rounded-xl border bg-white">
        <table class="w-full text-left text-sm">
            <thead><tr><th class="p-3">IPv4 address</th><th class="p-3">Reseller</th><th class="p-3">Assignment</th><th class="p-3">Actions</th></tr></thead>
            <tbody class="divide-y">
                @forelse ($pool as $ip)
                    <tr>
                        <td class="p-3">{{ $ip->address }}</td>
                        <td class="p-3">{{ $ip->reseller_name }}</td>
                        <td class="p-3">{{ $ip->username ?? ($ip->reserved_by_operation ? 'Pending' : 'Available') }}</td>
                        <td class="p-3">
                            @if ($ip->hosting_account_id)
                                <form method="post" action="{{ route('admin.resellers.ips.restore', $ip->hosting_account_id) }}">
                                    @csrf<button class="underline">Return account to shared IP</button>
                                </form>
                            @elseif (! $ip->reserved_by_operation)
                                <form method="post" action="{{ route('admin.resellers.ips.release', $ip->id) }}">
                                    @csrf @method('DELETE')<button class="underline">Release IP</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-3">No addresses allocated.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

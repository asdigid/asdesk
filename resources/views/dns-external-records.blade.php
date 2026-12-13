@extends('admin-layout')
@section('title', 'Cloudflare DNS')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-2xl font-semibold">Cloudflare DNS</h1>
    <a href="{{ route('admin.dns.zones.providers', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm">Back to Check Public DNS</a>
</div>
@if(!$zone)
    <p class="mt-4 text-sm text-slate-600">Configure ASDIG_CLOUDFLARE_DNS_ZONE, ASDIG_CLOUDFLARE_DNS_ZONE_ID, and a zone-scoped ASDIG_CLOUDFLARE_DNS_TOKEN with DNS edit access on the server.</p>
@else
    <p class="mt-2 text-sm text-slate-600">Manage DNS records in {{ $zone }}. Changes are sent directly to Cloudflare.</p>
    @if(session('status'))<p role="status" class="mt-3 text-sm text-green-700">{{ session('status') }}</p>@endif
    @if($error || $errors->any())<p role="alert" class="mt-3 text-sm text-red-700">{{ $error ?? $errors->first() }}</p>@endif
    <details class="my-4 rounded-xl border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-semibold">Add Record</summary>
        @include('dns-external-record-form', ['record' => null, 'types' => $types, 'zone' => $zone])
    </details>
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50"><tr><th scope="col" class="p-3">Name</th><th scope="col" class="p-3">Type</th><th scope="col" class="p-3">Content</th><th scope="col" class="p-3">Actions</th></tr></thead>
            <tbody>
            @forelse($records as $record)
                <tr class="border-t border-slate-200">
                    <th scope="row" class="break-all p-3">{{ $record['name'] }}</th>
                    <td class="p-3">{{ $record['type'] }}</td>
                    <td class="break-all p-3">{{ $record['content'] }}</td>
                    <td class="p-3">
                        @if(in_array($record['type'], $types, true) && empty($record['meta']['managed_by_apps']) && empty($record['meta']['managed_by_argo_tunnel']))
                            <details>
                                <summary class="cursor-pointer text-blue-700">Edit or delete</summary>
                                @include('dns-external-record-form', ['record' => $record, 'types' => $types, 'zone' => $zone])
                                <form method="post" action="{{ route('admin.dns.zones.external.publish', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="operation" value="delete">
                                    <input type="hidden" name="record_id" value="{{ $record['id'] }}">
                                    <label>Type DELETE to confirm<input name="confirmation" required pattern="DELETE" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
                                    <button type="submit" class="rounded-lg border border-red-200 px-3 py-2 font-semibold text-red-700">Delete Record</button>
                                </form>
                            </details>
                        @else
                            Read-only
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="p-4 text-slate-500">No records to display.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($page > 1 || $page < $pages)
        <nav aria-label="Cloudflare record pages" class="mt-4 flex gap-4 text-sm">
            @if($page > 1)<a class="text-blue-700" href="{{ route('admin.dns.zones.external', ['page' => $page - 1], absolute: false) }}">Previous</a>@endif
            <span>Page {{ $page }} of {{ $pages }}</span>
            @if($page < $pages)<a class="text-blue-700" href="{{ route('admin.dns.zones.external', ['page' => $page + 1], absolute: false) }}">Next</a>@endif
        </nav>
    @endif
@endif
@endsection

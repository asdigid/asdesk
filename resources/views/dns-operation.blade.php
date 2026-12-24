@extends('admin-layout')
@section('title', 'DNS Change')
@section('content')
<section data-dns-operation data-operation-id="{{ $operation->id }}" data-progress-url="{{ route('admin.dns.operations.progress',$operation,absolute:false) }}" data-state="{{ $operation->status }}" class="rounded-xl border border-slate-200 bg-white p-6 sm:p-8">
<h1 class="text-xl font-semibold">{{ $operation->action === 'create_zone' ? 'Add DNS zone' : 'DNS change' }} · {{ $operation->zone_name }}</h1><p data-dns-op-status class="mt-3 font-medium text-blue-700">{{ ucfirst($operation->status) }}</p><p data-dns-op-message role="status" aria-live="polite" class="mt-3 text-sm text-slate-600">{{ $operation->message }}</p>
<ol class="my-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">@foreach(['queued'=>'Queued','validation'=>'Validation','backup'=>'Backup & Apply','reload'=>'Reload & Verify','complete'=>'Complete'] as $key=>$label)<li data-dns-op-step="{{ $key }}" class="rounded-lg border border-slate-200 p-4 text-sm"><span class="font-medium">{{ $label }}</span><span data-step-label class="mt-2 block text-xs text-slate-500">Waiting</span></li>@endforeach</ol>
<p data-dns-op-error role="alert" hidden class="mt-4 text-sm text-amber-800"></p><button data-dns-op-retry hidden class="mt-3 rounded-lg border border-slate-200 px-4 py-2 text-sm">Check again</button>
<a data-dns-op-close @if(in_array($operation->status,['queued','running'],true)) hidden @endif href="{{ $operation->action === 'create_zone' ? route('admin.dns.zones.index', absolute: false) : route('admin.dns.zones.show', $operation->dns_zone_id, absolute: false) }}" class="mt-5 inline-block rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white">{{ $operation->action === 'create_zone' ? 'Back to DNS Zones' : 'Close / Back to Zone' }}</a>
<p class="mt-5 text-xs text-slate-500">Changes continue if you leave. Public DNS caches can retain previous records until their TTL expires. Detailed backups remain root-only.</p>
</section><style>[data-dns-operation] [hidden]{display:none!important}</style>
<script src="{{ asset('asdesk-dns-operation.js') }}?v=3" defer></script>
@endsection

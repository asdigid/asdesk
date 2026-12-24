@extends('admin-layout')
@section('title', 'Domain Operation')
@section('content')
<section data-domain-operation-progress data-operation-id="{{ $operation->id }}" data-operation-state="{{ $operation->status }}" data-operation-url="{{ route('admin.domain-operations.progress', $operation, absolute: false) }}" class="rounded-xl border border-slate-200 bg-white p-6"><h1 class="text-xl font-semibold">{{ $operation->domain_name }}</h1><p data-operation-stage class="mt-3 text-sm font-semibold text-blue-700">{{ $operation->stage }}</p><p data-operation-message role="status" aria-live="polite" class="mt-3 text-sm text-slate-600">{{ $operation->message }}</p><a href="{{ route('admin.domains.index', absolute: false) }}" class="mt-6 inline-block rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Back to Domains</a></section>
<script src="{{ asset('asdesk-domain-workspace.js') }}?v={{ hash_file('sha256', public_path('asdesk-domain-workspace.js')) }}" defer></script>
@endsection

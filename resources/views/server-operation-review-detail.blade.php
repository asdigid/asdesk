@extends('admin-layout')
@section('title', 'Server Operation Details')
@section('content')
<div class="space-y-4">
    <a href="{{ $reviewUrl }}" class="text-sm font-medium text-[var(--asdig-accent)] hover:underline">Back to Operation Review</a>
    @fragment('detail')
    <section data-operation-detail-content class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-semibold tracking-tight">#{{ $operation->id }} · {{ ucfirst(str_replace('_', ' ', $operation->action)) }}</h1>
            <span class="asdig-status" data-tone="{{ $operation->status === 'failed' ? 'danger' : 'neutral' }}">{{ ucfirst($operation->status) }}</span>
        </header>

        <p class="mt-1 text-sm text-slate-500">{{ $label }}</p>
        <p class="mt-4 whitespace-pre-wrap break-words text-sm text-slate-700">{{ $operation->message ?: 'No operation message recorded.' }}</p>

        <dl class="mt-5 grid gap-4 border-t border-slate-200 pt-4 text-sm sm:grid-cols-2">
            <div>
                <dt class="font-medium">Stage</dt>
                <dd class="mt-1 text-slate-600">{{ ucfirst(str_replace('_', ' ', $operation->stage)) }}</dd>
            </div>
            <div>
                <dt class="font-medium">Requested</dt>
                <dd class="mt-1 text-slate-600">{{ $operation->created_at ? $displayTime($operation->created_at) : 'Unavailable' }}</dd>
            </div>
            <div>
                <dt class="font-medium">Last updated</dt>
                <dd class="mt-1 text-slate-600">{{ $operation->updated_at ? $displayTime($operation->updated_at) : 'Unavailable' }}</dd>
            </div>
            @if (!empty($operation->finished_at))
                <div>
                    <dt class="font-medium">Finished</dt>
                    <dd class="mt-1 text-slate-600">{{ $displayTime($operation->finished_at) }}</dd>
                </div>
            @endif
        </dl>
    </section>
    @endfragment
</div>
@endsection

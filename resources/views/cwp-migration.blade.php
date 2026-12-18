@extends('admin-layout')
@section('title', 'CWP Migration')
@section('content')
@include('migration-workspace-tabs', ['selectedMigration' => 'cwp'])
<div class="mb-4 flex flex-wrap items-start justify-between gap-2">
    <div>
        <h1 class="text-2xl font-bold">CWP Migration</h1>
        <p class="mt-1 text-sm text-slate-600">Review a CWP archive, map its components, and restore them to an ASDesk account.</p>
    </div>
    <a class="text-sm text-blue-700" href="{{ route('admin.migration.cwp.guide', absolute: false) }}">Migration guide</a>
</div>
@include('cwp-migration-form')
@if (! $available)
    <p role="status" class="rounded-xl border border-slate-200 bg-white p-4 text-sm">Migration status is temporarily unavailable.</p>
@elseif ($skipped)
    <p role="status" class="mb-4 text-sm text-slate-600">Some migration runs could not be read.</p>
@endif

@foreach ($runs as $run)
    <details class="mb-2 rounded-xl border border-slate-200 bg-white p-3">
        <summary class="cursor-pointer text-sm font-medium">{{ $run['account'] }} · Run {{ $run['id'] }} · {{ ($run['checks']['Operator sign-off'] ?? '') === 'Complete' ? 'Signed off' : ($run['checks']['Website publishing'] ?? 'Unknown') }}</summary>
        <p class="mt-2 text-xs text-slate-600">Account ID {{ $run['account_id'] }} · {{ $run['updated_at'] }} UTC</p>
        <form class="mt-2" method="post" action="{{ route('admin.cwp-migration.store', absolute: false) }}">
            @csrf
            <input type="hidden" name="operation" value="step">
            <input type="hidden" name="run" value="cwp-run-{{ $run['id'] }}">
            <input type="hidden" name="step" value="status">
            <button type="submit" class="text-sm text-blue-700">Open run</button>
        </form>
        <dl class="mt-2 grid gap-2 text-xs md:grid-cols-2">
            @foreach ($run['checks'] as $label => $status)
                <div>
                    <dt class="font-semibold">{{ $label }}</dt>
                    <dd>{{ $status }}</dd>
                </div>
            @endforeach
        </dl>
    </details>
@endforeach
@if ($available && $runs === [] && ! $skipped)
    <p role="status" class="rounded-xl border border-slate-200 bg-white p-4 text-sm">No migration runs yet.</p>
@endif
@endsection

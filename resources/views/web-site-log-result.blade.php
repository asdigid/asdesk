@extends('admin-layout')
@section('title', 'Log Snapshot')
@section('content')
<section class="space-y-4">
    <a href="{{ route('admin.planned-workspace', ['workspace' => 'monitoring', 'tab' => $logTab], absolute: false) }}" class="text-sm font-medium text-blue-700 hover:underline">Back to Monitoring & Logs</a>
    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
    <p role="status" class="text-sm text-slate-600">{{ $operation->message }}</p>
    @if (in_array($operation->status, ['queued', 'running'], true))
        <a href="{{ route('admin.web-server.site-log.show', $operation->id, absolute: false) }}" class="text-sm font-medium text-blue-700 hover:underline">Refresh result</a>
    @endif
    @fragment('snapshot')
    @if ($snapshot !== null)
        <a download href="{{ route('admin.web-server.site-log.show', ['operation' => $operation->id, 'download' => 1], absolute: false) }}" class="inline-block rounded-lg border border-blue-200 px-4 py-2 text-sm font-medium text-blue-700">Download snapshot</a>
        @if ($snapshot['truncated'])
            <p class="text-xs text-slate-600">The snapshot is limited to the latest entries.</p>
        @endif
        <pre tabindex="0" class="max-h-96 overflow-auto whitespace-pre-wrap break-words rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs">{{ $snapshot['text'] !== '' ? $snapshot['text'] : 'No log entries yet.' }}</pre>
    @endif
    @endfragment
</section>
@endsection

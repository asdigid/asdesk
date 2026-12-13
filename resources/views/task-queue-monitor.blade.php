@extends('admin-layout')
@section('title', 'Task Queue Monitor')
@section('content')
    <h1 class="text-2xl font-semibold">Task Queue Monitor</h1>
    <p class="mt-2 text-sm text-slate-600">Track queued, running, and recent tasks across ASDesk workers.</p>
    <nav aria-label="Task views" class="my-5 flex flex-wrap gap-2">
        <a href="{{ route('admin.task-queue.index', absolute: false) }}" @unless($recent) aria-current="page" @endunless class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold">Active tasks</a>
        <a href="{{ route('admin.task-queue.index', ['show' => 'recent'], absolute: false) }}" @if($recent) aria-current="page" @endif class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold">Last 7 days</a>
    </nav>
    @if(session('queue_notice'))
        <p role="status" class="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-sm">{{ session('queue_notice') }}</p>
    @endif
    @include('task-queue-results')
    @unless($recent)
        <p class="mt-4 text-sm text-slate-600">Wake a worker if queued work is waiting. The worker checks any interrupted task before continuing. A failed task needs review before you submit it again from its original page.</p>
    @endunless
    <script src="{{ asset('asdesk-task-queue.js') }}?v={{ hash_file('sha256', public_path('asdesk-task-queue.js')) }}" defer></script>
@endsection

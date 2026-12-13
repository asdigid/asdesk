@extends('admin-layout')
@section('title', 'Backup Configuration')
@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold">Backup Configuration</h1><p class="mt-2 text-sm text-slate-500">Choose local storage and an optional remote SSH destination.</p></div><a href="{{ route('admin.account-backups.index', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700">Account Backups</a></div>
@if (session('status'))<p role="status" class="mb-4 rounded-xl bg-blue-50 p-4 text-sm text-blue-800">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert" class="mb-4 rounded-xl bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</p>@endif
@if ($configurationError)<p role="alert" class="mb-4 rounded-xl bg-red-50 p-4 text-sm text-red-800">{{ $configurationError }}</p>@endif
@if (!isset($settings['revision']))<p id="backup-configuration-pending" class="mb-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-800">The server worker has not published backup settings yet. Settings will appear automatically when the worker finishes its next check.</p>@endif
<section aria-labelledby="backup-schedule-summary" class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-5">
    <div>
        <h2 id="backup-schedule-summary" class="font-semibold">Scheduled Backups</h2>
        @if ($enabledSchedules !== [])
            <p class="mt-1 text-sm font-semibold text-green-700">Enabled</p>
            <p class="mt-1 text-sm text-slate-600">Active schedules: {{ implode(', ', array_map('ucfirst', $enabledSchedules)) }}.</p>
            @if ($nextScheduledBackup)
                <p class="mt-1 text-sm text-slate-600">Next run: {{ $nextScheduledBackup }} UTC</p>
            @endif
        @elseif ($scheduleConfigured)
            <p class="mt-1 text-sm font-semibold text-red-700">Configured · OFF</p>
            <p class="mt-1 text-sm text-slate-600">All schedules are disabled.</p>
        @else
            <p class="mt-1 text-sm font-semibold text-slate-600">Not configured</p>
            <p class="mt-1 text-sm text-slate-600">Choose when to run account backups automatically.</p>
        @endif
    </div>
    <a href="{{ route('admin.scheduled-backups.index', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-blue-700">{{ $scheduleConfigured ? 'Manage schedules' : 'Configure schedules' }}</a>
</section>
<form id="backup-configuration-form" data-status-url="{{ route('admin.backup-configuration.status', absolute: false) }}" method="POST" action="{{ route('admin.backup-configuration.store', absolute: false) }}" class="space-y-6 rounded-xl border border-slate-200 bg-white p-6">
    @csrf
    <input type="hidden" name="expected_revision" value="{{ $settings['revision'] ?? '' }}">
    <section aria-labelledby="local-backup-settings" class="rounded-xl border border-slate-200 p-5"><h2 id="local-backup-settings" class="font-semibold">Local Backup Settings</h2><label for="local_directory" class="mt-4 block text-sm font-medium">Primary Local Backup Folder</label><input id="local_directory" name="local_directory" value="{{ old('local_directory', $settings['local_directory'] ?? '/backup') }}" required maxlength="240" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"><p class="mt-2 text-xs leading-5 text-slate-500">New account backups are stored here in separate account folders and count toward each account’s disk quota. Keep this folder on the same quota-enabled filesystem as /home. ASDesk removes the temporary build archive after verification. Existing backups remain restorable from their recorded locations. Deleted-account recovery copies are stored separately under /backup/deleted-account.</p></section>
    <section aria-labelledby="remote-backup-settings" class="space-y-4 rounded-xl border border-slate-200 p-5"><h2 id="remote-backup-settings" class="font-semibold">Remote Backup Settings</h2><input type="hidden" name="remote_enabled" value="0"><label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" name="remote_enabled" value="1" @checked(old('remote_enabled', $settings['remote_enabled'] ?? false))> Enable remote copies
        <span data-backup-remote-state class="{{ old('remote_enabled', $settings['remote_enabled'] ?? false) ? 'text-green-700' : 'text-red-700' }}">{{ old('remote_enabled', $settings['remote_enabled'] ?? false) ? 'ON' : 'OFF' }}</span>
    </label>
    <div class="grid gap-4 sm:grid-cols-2">
    @foreach (['remote_host' => ['Hostname / IPv4 address', ''], 'remote_port' => ['SSH port', 22], 'remote_user' => ['SSH username', 'root'], 'remote_directory' => ['Remote directory', '/backup/asdig-medina']] as $field => $definition)
        <div><label for="{{ $field }}" class="block text-sm font-medium">{{ $definition[0] }}</label><input id="{{ $field }}" name="{{ $field }}" type="{{ $field === 'remote_port' ? 'number' : 'text' }}" value="{{ old($field, $settings[$field] ?? $definition[1]) }}" @if($field !== 'remote_host') required @endif class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></div>
    @endforeach
    </div>
    <p class="rounded-lg bg-slate-50 p-4 text-sm leading-6 text-slate-600">SSH uses a dedicated root-owned key and pinned host key on this server. Enabling remote copies checks upload, checksum, and probe cleanup before saving. No password is stored in the panel. A remote transfer failure preserves the local backup and is reported in its operation details.</p>
    </section>
    <section aria-labelledby="deleted-account-retention" class="rounded-xl border border-slate-200 p-5">
        <h2 id="deleted-account-retention" class="font-semibold">Deleted-account recovery retention</h2>
        <label for="deleted_account_retention_days" class="mt-4 block text-sm font-medium">Retention in days</label>
        <input id="deleted_account_retention_days" name="deleted_account_retention_days" type="number" min="0" max="3650" step="1"
            value="{{ old('deleted_account_retention_days', $settings['deleted_account_retention_days'] ?? 0) }}"
            aria-describedby="deleted-account-retention-help" required class="mt-2 rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <p id="deleted-account-retention-help" class="mt-2 text-xs leading-5 text-slate-500">Enter 0 to keep indefinitely. A positive value expires the local recovery backup created by account deletion, counted from when the deletion succeeds. Manual and scheduled backups keep their existing retention.</p>
    </section>
    <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-4"><button name="action" value="backup_test" @disabled(!isset($settings['revision'])) class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-blue-700 disabled:opacity-50">Test Destinations</button><button name="action" value="backup_config" @disabled(!isset($settings['revision'])) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save Changes</button>
        <p id="backup-configuration-status" role="status" aria-live="polite" class="text-sm text-slate-600"></p>
    </div>
</form>
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-6"><div class="flex items-center justify-between gap-3"><h2 class="font-semibold">Recent destination checks</h2><span class="text-xs text-slate-500">Results update automatically</span></div>
<div id="backup-configuration-results">
@forelse ($operations as $operation)<div class="mt-4 border-t border-slate-100 pt-3 text-sm"><p class="font-medium">#{{ $operation->id }} · {{ $operation->action === 'backup_config' ? 'Save configuration' : 'Test destinations' }} · {{ ucfirst($operation->status) }}</p><p class="mt-1 text-slate-600">{{ $operation->message }}</p><p class="mt-1 text-xs text-slate-500">{{ $operation->created_at }}</p></div>@empty<p class="mt-3 text-sm text-slate-500">No destination checks yet.</p>@endforelse
</div>
</section>
<script src="{{ asset('asdesk-backup-configuration.js') }}?v=4" defer></script>
@endsection

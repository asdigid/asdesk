@extends('admin-layout')
@section('title', 'Scheduled Backups')
@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="text-2xl font-bold">Scheduled Backups</h1>
        <p class="mt-2 text-sm text-slate-500">Queue account backups automatically using the configured destinations.</p>
    </div>
    <a href="{{ route('admin.backup-configuration.index', absolute: false) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-blue-700">Backup Configuration</a>
</div>
@if (session('status'))
    <p role="status" class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
@endif
@if ($errors->any())
    <p role="alert" class="mb-4 text-sm text-red-700">{{ $errors->first() }}</p>
@endif
<form method="POST" action="{{ route('admin.scheduled-backups.store', absolute: false) }}" class="space-y-5 rounded-xl border border-slate-200 bg-white p-6">
    @csrf
    @foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label)
        <fieldset class="space-y-3 rounded-lg border border-slate-200 p-4">
            <legend class="px-2 font-semibold">{{ $label }}</legend>
            <input type="hidden" name="tiers[{{ $key }}][enabled]" value="0">
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" name="tiers[{{ $key }}][enabled]" value="1" @checked(old('tiers.'.$key.'.enabled', $tiers[$key]->enabled))>
                Enable {{ strtolower($label) }} backups
                <span class="{{ $tiers[$key]->enabled ? 'text-green-700' : 'text-red-700' }}">Saved: {{ $tiers[$key]->enabled ? 'ON' : 'OFF' }}</span>
            </label>
            <div class="grid gap-4 sm:grid-cols-3">
                @if ($key === 'weekly')
                    <label class="block text-sm">Weekday (UTC)
                        <select name="tiers[weekly][day]" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                            @foreach ([1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day => $weekday)
                                <option value="{{ $day }}" @selected((int) old('tiers.weekly.day', $tiers[$key]->day) === $day)>{{ $weekday }}</option>
                            @endforeach
                        </select>
                    </label>
                @elseif ($key === 'monthly')
                    <label class="block text-sm">Day of month (UTC)
                        <select name="tiers[monthly][day]" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                            @foreach (range(1, 31) as $day)
                                <option value="{{ $day }}" @selected((int) old('tiers.monthly.day', $tiers[$key]->day) === $day)>{{ $day }}</option>
                            @endforeach
                            <option value="0" @selected((int) old('tiers.monthly.day', $tiers[$key]->day) === 0)>Last day of the month</option>
                        </select>
                        <span class="mt-1 block text-xs text-slate-500">Shorter months use their last day.</span>
                    </label>
                @endif
                <label class="block text-sm">Run time (UTC)
                    <input type="time" name="tiers[{{ $key }}][run_time]" value="{{ old('tiers.'.$key.'.run_time', $tiers[$key]->run_time) }}" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
                <label class="block text-sm">Successful copies to keep per account
                    <input type="number" name="tiers[{{ $key }}][keep]" min="1" max="99" value="{{ old('tiers.'.$key.'.keep', $tiers[$key]->keep) }}" required class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
            </div>
            <p class="text-sm">Next run: {{ $tiers[$key]->next_run_at ? $tiers[$key]->next_run_at.' UTC' : 'Not scheduled' }}</p>
            <p class="text-sm">Last run: {{ $tiers[$key]->last_run_at ? $tiers[$key]->last_run_at.' UTC' : 'No run yet' }}</p>
            @if ($tiers[$key]->last_result)
                <p class="text-sm text-slate-600">{{ $tiers[$key]->last_result }}</p>
            @endif
        </fieldset>
    @endforeach
    <input type="hidden" name="prune_local" value="0">
    <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" name="prune_local" value="1" @checked(old('prune_local', $schedule->prune_local))>
        Automatically delete excess local copies created by these schedules
    </label>
    <p class="text-xs text-slate-500">Cleanup is off by default. Manual backups, backups created before this update, and remote copies are preserved.</p>
    <input type="hidden" name="keep_membership" value="1">
    <div class="rounded-lg border border-slate-200 p-4 text-sm">
        <p class="font-medium">Backup user selection</p>
        <p class="mt-1 text-slate-600">{{ count($selected) }} account(s) enrolled in enabled schedules.</p>
        <a href="{{ route('admin.scheduled-backups.users', absolute: false) }}" class="mt-2 inline-block text-blue-700 underline">Manage backup users</a>
    </div>
    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Save schedule</button>
</form>
<section class="mt-6 space-y-2 rounded-xl border border-slate-200 bg-white p-6 text-sm">
    <p class="text-slate-500">Queued backups and local cleanup results appear in the backup and server operation histories.</p>
    <a href="{{ route('admin.account-backups.index', absolute: false) }}" class="text-blue-700">View Account Backup history</a>
</section>
@endsection

@extends('admin-layout')
@section('title', 'Disk Quota')
@section('content')
<div data-disk-quota>
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Disk Quota Settings</h1>
            <p class="mt-2 text-sm text-slate-500">Choose the filesystem intended for per-account disk limits.</p>
        </div>
        <form data-quota-scan method="post" action="{{ route('admin.disk-usage.store', absolute: false) }}">
            @csrf
            <input type="hidden" name="action" value="disk_scan">
            <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm">Refresh inventory</button>
        </form>
    </div>
    <p data-quota-message role="status" class="mb-4 text-sm text-slate-600" hidden></p>
    <div data-quota-content>
        <p class="mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">Automatic limits for new accounts require a verified ext4 or XFS target and explicit activation by root. Existing accounts require a separate root review.</p>
        @if (session('status'))
            <p role="status" class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
        @endif
        <div class="grid gap-6 xl:grid-cols-2">
            <section class="rounded-xl border border-slate-200 bg-white p-6">
                <h2 class="font-semibold">Quota configuration</h2>
                <form method="post" action="{{ route('admin.disk-quota.store', absolute: false) }}" class="mt-4 space-y-4">
                    @csrf
                    <div>
                        <label for="quota-mount" class="block text-sm font-medium">Quota partition</label>
                        <select id="quota-mount" name="mount_point" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" required @disabled($targets === [])>
                            <option value="">Select a hosting filesystem</option>
                            @foreach ($targets as $target)
                                <option value="{{ $target['mount_point'] }}" @selected(old('mount_point', $saved?->mount_point) === $target['mount_point'])>{{ $target['mount_point'] }} · {{ $target['device'] }} · {{ strtoupper($target['filesystem']) }}</option>
                            @endforeach
                        </select>
                        @error('mount_point')<p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <p class="text-sm text-slate-600">The root check verifies whether user quota accounting and enforcement are active on ext4 or XFS.</p>
                    @if ($saved)
                        <p class="text-sm text-slate-700">Saved target <strong>{{ $saved->mount_point }}</strong> · {{ $saved->device }} · {{ strtoupper($saved->filesystem) }}</p>
                        @if (($targets[$saved->mount_point]['device'] ?? null) !== $saved->device || ($targets[$saved->mount_point]['filesystem'] ?? null) !== $saved->filesystem)
                            <p class="text-sm text-amber-800">The saved target does not match the current inventory.</p>
                        @endif
                    @endif
                    @if ($targets === [])
                        <p class="text-sm text-amber-800">No eligible hosting mount found. Refresh inventory. Your provider may need to expose local ext4 or XFS storage.</p>
                    @endif
                    <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" @disabled($targets === [])>Save quota target</button>
                </form>
            </section>
            <section class="min-w-0 rounded-xl border border-slate-200 bg-white p-6">
                <h2 class="font-semibold">Partitions</h2>
                <p class="mt-2 text-sm text-slate-500">Last checked {{ $inventory['checked_at'] ?? 'not yet' }}. Mount flags show configuration evidence only.</p>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col" class="p-2">Mount / device</th><th scope="col" class="p-2">Filesystem</th><th scope="col" class="p-2">User quota flags</th></tr></thead>
                        <tbody>
                        @forelse ($inventory['filesystems'] ?? [] as $mount)
                            <tr class="border-t border-slate-200">
                                <td class="p-2"><span class="block font-medium">{{ $mount['mount_point'] }}</span>{{ $mount['device'] }}</td>
                                <td class="p-2">{{ $mount['filesystem'] }}</td>
                                <td class="p-2">{{ !isset($mount['quota_mount_flags']) ? 'Refresh required' : (implode(', ', $mount['quota_mount_flags']) ?: 'None reported') }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-2 text-slate-500" colspan="3">No partition inventory yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>
<script src="/asdesk-disk-quota.js?v=1" defer></script>
@endsection

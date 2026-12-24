@extends('admin-layout')
@section('title', 'Backup User Selection')
@section('content')
<div class="mb-6 space-y-2">
    <a href="{{ route('admin.scheduled-backups.index', absolute: false) }}" class="text-sm text-blue-700 underline">← Scheduled Backups</a>
    <h1 class="text-2xl font-semibold">Backup User Selection</h1>
    <p class="text-sm text-slate-600">Choose which hosting accounts run on enabled backup schedules. Disabling an account affects future runs. Existing archives stay available.</p>
</div>
@if (session('status'))<p role="status" class="mb-4 text-sm text-green-700">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert" class="mb-4 text-sm text-red-700">{{ $errors->first() }}</p>@endif
<form method="GET" action="{{ route('admin.scheduled-backups.users', absolute: false) }}" class="mb-4 flex flex-wrap items-end gap-3">
    <label class="text-sm">Find a user account
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="253" placeholder="Username or domain" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
    </label>
    <label class="text-sm">Entries per page
        <select name="per_page" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
            @foreach ([10, 20, 50] as $size)<option value="{{ $size }}" @selected((int) ($filters['per_page'] ?? 10) === $size)>{{ $size }}</option>@endforeach
        </select>
    </label>
    <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Apply filters</button>
</form>
<section class="rounded-xl border border-slate-200 bg-white p-5">
    <p class="mb-3 text-sm text-slate-600">{{ count($selected) }} of {{ $maxAccounts }} account slots enrolled.</p>
    <div class="overflow-auto" style="max-height: 32rem" role="region" aria-label="Backup users" tabindex="0">
        <table class="w-full text-left text-sm">
            <thead class="sticky top-0 bg-slate-50"><tr><th scope="col" class="p-3">User</th><th scope="col" class="p-3">Domain</th><th scope="col" class="p-3">Scheduled backups</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($accounts as $account)
                    @php($enabled = in_array((int) $account->id, $selected, true))
                    <tr>
                        <td class="p-3 font-medium">{{ $account->username }}</td>
                        <td class="p-3">{{ $account->primary_domain }}</td>
                        <td class="p-3">
                            <form method="POST" action="{{ route('admin.scheduled-backups.users.update', ['hosting_account' => $account, ...$filters], absolute: false) }}">
                                @csrf
                                <button type="submit" name="enabled" value="{{ $enabled ? '0' : '1' }}" role="switch" aria-checked="{{ $enabled ? 'true' : 'false' }}" aria-label="Scheduled backups for {{ $account->username }}" @disabled(! $enabled && ! in_array($account->status, $selectableStates, true)) class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-1.5 disabled:opacity-50 {{ $enabled ? 'bg-blue-50 text-blue-800' : 'text-slate-600' }}">
                                    <span aria-hidden="true" class="inline-block h-2 w-2 rounded-full {{ $enabled ? 'bg-blue-600' : 'bg-slate-400' }}"></span>
                                    {{ $enabled ? 'Enabled' : 'Disabled' }}
                                </button>
                                @if (in_array($account->status, ['pending', 'provisioning'], true))<span class="ml-2 text-xs text-slate-500">Awaiting provisioning</span>@endif
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-3 text-slate-500">No matching accounts.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $accounts->links() }}</div>
</section>
@endsection

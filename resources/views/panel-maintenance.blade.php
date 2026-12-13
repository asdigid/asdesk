@extends('admin-layout')
@section('title', 'Maintenance Mode')
@section('content')
<div class="max-w-3xl space-y-4">
    <h1 class="text-2xl font-semibold">Maintenance Mode</h1>
    @if (session('maintenance_status'))
        <p role="status" class="rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ session('maintenance_status') }}</p>
    @endif
    @foreach ($errors->all() as $error)
        <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
    @endforeach
    <form method="post" action="{{ route('admin.maintenance-mode.store') }}" class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 text-sm">
        @csrf
        <p class="text-slate-600">Pause access to the reseller and client portals during maintenance. Administrators can still sign in and use the panel. Hosted websites and mail continue operating during the mode itself.</p>
        <label class="block">Status
            <select name="enabled" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2">
                <option value="0" @selected((string) old('enabled', (int) ($settings?->enabled ?? 0)) === '0')>Disabled</option>
                <option value="1" @selected((string) old('enabled', (int) ($settings?->enabled ?? 0)) === '1')>Enabled</option>
            </select>
        </label>
        <label class="block">Notice shown to resellers and clients
            <textarea name="message" maxlength="500" rows="3" class="mt-1 block w-full rounded-lg border border-slate-300 p-2">{{ old('message', $settings?->message) }}</textarea>
        </label>
        <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Save settings</button>
    </form>
</div>
@endsection
